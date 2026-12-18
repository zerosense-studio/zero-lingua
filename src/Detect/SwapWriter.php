<?php
/**
 * The writers of the role swap: the canonical document rewritten one unit at a time
 * (docs/LANGUAGE-DETECT-DESIGN.md §3), with exactly the pieces the serving half trusts, so the two
 * never disagree about where a text lives. Each answers `foreign` for what it cannot reach (the plan
 * refuses whole). Identity is a precondition: content() writes the untouched tree both core's and
 * Etch's `--` way and refuses unless one reproduces the stored bytes (tests/unit/WriterIdentityTest.php).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Blocks\BlockFormat;
use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Blocks\EtchFormat;
use ZeroLingua\Blocks\GutenbergFormat;
use ZeroLingua\Blocks\MediaLibrary;
use ZeroLingua\Bricks\BricksTranslator;
use ZeroLingua\Bricks\Components as BricksComponents;
use ZeroLingua\Bricks\Frontier;
use ZeroLingua\Bricks\GlobalElements;
use ZeroLingua\Elementor\Frontier as ElementorFrontier;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\FieldSources;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Seo\MetaTemplateTranslator;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Resolver;

final class SwapWriter {

	/**
	 * The one field namespace whose leaf is the stored value (Frontend\FieldSources): `meta`, where a
	 * one-row key reads back as that row's exact string. `acf` is read formatted (a label where a key
	 * belongs) and refuses by key; Meta Box leaves are written through their stored rows (fields()).
	 */
	public const FIELD_NAMESPACE = 'meta';

	/** The Meta Box namespace of Frontend\FieldSources. */
	public const METABOX_NAMESPACE = 'metabox';

	/** Meta Box field types whose stored value is free text, written back where it was read. */
	private const METABOX_TEXT = array( 'text', 'textarea', 'wysiwyg' );

	/**
	 * Does a Meta Box field of this type hold no language of this post? FieldSources' groups, one list
	 * for the collector and the swap: choices (the label is the site's), attachments, and types with no
	 * language. Neither written nor a refusal; a type in no list and not METABOX_TEXT refuses.
	 */
	private static function metaboxNoLanguage( string $type ): bool {
		return in_array( $type, FieldSources::METABOX_CHOICE_TYPES, true ) || FieldSources::metaboxNotText( $type );
	}

	/**
	 * The same for ACF, by the type its field object declares — the field a leaf names, a sub field of a group or
	 * a repeater row included (acfType()).
	 */
	private const ACF_NOT_TEXT = array(
		'select', 'checkbox', 'radio', 'button_group', 'true_false',
		'image', 'file', 'gallery', 'post_object', 'page_link', 'relationship', 'taxonomy', 'user',
		'number', 'range', 'email', 'url', 'password', 'date_picker', 'date_time_picker', 'time_picker',
		'color_picker', 'google_map', 'oembed', 'icon_picker',
	);

	/** The ACF field types whose sub fields are stored as rows of their own, named under theirs. */
	private const ACF_CONTAINERS = array( 'group', 'repeater', 'flexible_content' );

	/**
	 * The type ACF declares for the field a leaf names, or '' when no prefix of it is a field.
	 *
	 * @param array<string,string> $acf meta key => ACF field type
	 */
	private static function acfType( string $leaf, array $acf ): string {
		$type = '';
		$name = '';
		foreach ( explode( '.', $leaf ) as $segment ) {
			$name = '' === $name ? $segment : $name . '_' . $segment;
			if ( ! isset( $acf[ $name ] ) ) {
				continue; // a row index (`faq_0`), or a sub field no reference row names
			}
			$type = (string) $acf[ $name ];
			if ( ! in_array( $type, self::ACF_CONTAINERS, true ) ) {
				break;
			}
		}
		return $type;
	}

	/** @var \Closure(string):array<int,array<string,mixed>> */
	private readonly \Closure $parse;

	/** @var \Closure(array<int,array<string,mixed>>):string */
	private readonly \Closure $serialize;

	/** @var \Closure(BlockFormat):bool */
	private readonly \Closure $writable;

	private ?MediaLibrary $media = null;

	/**
	 * @param \Closure(string):array<int,array<string,mixed>>|null  $parse     parse_blocks()
	 * @param \Closure(array<int,array<string,mixed>>):string|null  $serialize serialize_blocks()
	 * @param \Closure(BlockFormat):bool|null                       $writable  which formats may write: Gutenberg's and Etch's
	 */
	public function __construct( private readonly Extractor $extractor, ?\Closure $parse = null, ?\Closure $serialize = null, ?\Closure $writable = null ) {
		$this->parse     = $parse ?? static fn( string $document ): array => array_values( parse_blocks( $document ) );
		$this->serialize = $serialize ?? static fn( array $blocks ): string => serialize_blocks( $blocks );
		$this->writable  = $writable ?? static fn( BlockFormat $format ): bool => $format instanceof GutenbergFormat || $format instanceof EtchFormat;
	}

	/**
	 * A field that is one unit whole: the post title, the excerpt.
	 *
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 */
	public function text( string $value, \Closure $map ): string {
		if ( '' === trim( $value ) ) {
			return $value;
		}
		$swapped = $map( $value, false );
		return is_string( $swapped ) ? $swapped : $value;
	}

	/* ------------------------------------------------------------- custom fields == */

	/**
	 * An object's custom fields, walked with the reader's own walker (DynamicFields::mapStrings()), so collector
	 * and swap cannot drift.
	 *
	 * @param array<string,mixed>                        $sources FieldSources::forPost()/forTerm()
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param array{metabox?:array<string,array<string,mixed>>,acf?:array<string,string>} $schema SwapSources::fieldSchema()
	 * @return array{writes:array<string,string>,rows:list<array{0:string,1:mixed,2:mixed}>,foreign:list<string>,elsewhere:list<string>,sources:array<string,mixed>} rows: [key, old, new]
	 */
	public function fields( array $sources, \Closure $map, array $schema = array() ): array {
		$writes    = array();
		$reached   = array();
		$beyond    = array();
		$elsewhere = array();
		$stored    = is_array( $sources[ self::FIELD_NAMESPACE ] ?? null ) ? $sources[ self::FIELD_NAMESPACE ] : array();
		$metabox   = is_array( $schema['metabox'] ?? null ) ? $schema['metabox'] : array();
		$acf       = is_array( $schema['acf'] ?? null ) ? $schema['acf'] : array();
		/** @var array<string,array<int,mixed>> $work meta key => row index => the row as it will be stored */
		$work    = array();
		$touched = array();
		$after = $sources;
		foreach ( $sources as $ns => $leaves ) {
			if ( ! is_array( $leaves ) ) {
				continue;
			}
			$ns           = (string) $ns;
			$after[ $ns ] = DynamicFields::mapStrings(
				$leaves,
				function ( string $value, string $leaf ) use ( $ns, $leaves, $map, $stored, $metabox, $acf, &$work, &$touched, &$writes, &$reached, &$beyond, &$elsewhere ): string {
					$unit = $this->extractor->unit( $value );
					if ( null === $unit ) {
						return $value;
					}
					$hash = (string) $unit['hash'];
					$top  = explode( '.', $leaf )[0];
					if ( ( self::FIELD_NAMESPACE === $ns || 'acf' === $ns ) && in_array( self::acfType( $leaf, $acf ), self::ACF_NOT_TEXT, true ) ) {
						$elsewhere[ $hash ] = true;
						return $value;
					}
					if ( self::FIELD_NAMESPACE === $ns ) {
						$mb_type = isset( $metabox[ $top ]['type'] ) && is_scalar( $metabox[ $top ]['type'] ) ? (string) $metabox[ $top ]['type'] : '';
						if ( self::metaboxNoLanguage( $mb_type ) ) {
							$elsewhere[ $hash ] = true;
							return $value;
						}
						if ( ! is_string( $leaves[ $leaf ] ?? null ) ) {
							$beyond[ $hash ] ??= $ns . '.' . $leaf;
							return $value;
						}
						$reached[ $hash ] = true;
						$swapped          = $map( $value, false );
						if ( is_string( $swapped ) ) {
							$writes[ $leaf ] = $swapped;
							return $swapped;
						}
						return $value;
					}
					if ( self::METABOX_NAMESPACE !== $ns ) {
						$beyond[ $hash ] ??= $ns . '.' . $leaf;
						return $value;
					}
					$at = self::metaboxLeaf( $leaf, $metabox );
					if ( null === $at ) {
						$elsewhere[ $hash ] = true;
						return $value;
					}
					$rows = self::rowsOf( $stored[ $at['key'] ] ?? null );
					$row  = ( '' === $at['key'] || ( ! $at['multiple'] && 1 !== count( $rows ) ) ) ? null : self::row( $rows[ $at['row'] ] ?? null );
					if ( null === $row || self::at( $row, $at['path'] ) !== $value ) {
						$beyond[ $hash ] ??= $ns . '.' . $leaf;
						return $value;
					}
					$reached[ $hash ]         = true;
					$touched[ $at['key'] ]    = true;
					$swapped                  = $map( $value, false );
					if ( ! is_string( $swapped ) ) {
						return $value;
					}
					$work[ $at['key'] ][ $at['row'] ] = self::put( $work[ $at['key'] ][ $at['row'] ] ?? $row, $at['path'], $swapped );
					return $swapped;
				},
				$ns
			);
		}
		[ $rows, $clash ] = self::rowWrites( $work, $stored, $touched );
		$meta_after       = is_array( $after[ self::FIELD_NAMESPACE ] ?? null ) ? $after[ self::FIELD_NAMESPACE ] : array();
		foreach ( $rows as [ $key ] ) {
			$meta_after[ $key ] = self::storedAfter( $stored[ $key ] ?? null, $work[ $key ] );
		}
		if ( array() !== $rows ) {
			$after[ self::FIELD_NAMESPACE ] = $meta_after;
		}
		$foreign = $clash;
		foreach ( $beyond as $hash => $leaf ) {
			if ( ! isset( $reached[ $hash ] ) ) {
				$foreign[] = $leaf;
			}
		}
		sort( $foreign );
		return array(
			'writes'    => $writes,
			'rows'      => array() === $clash ? $rows : array(),
			'foreign'   => $foreign,
			'elsewhere' => array_keys( array_diff_key( $elsewhere, $reached, $beyond ) ),
			'sources'   => $after,
		);
	}

	/**
	 * Where a Meta Box leaf is stored, walked through the field's own definition. Pure.
	 *
	 * @param array<string,array<string,mixed>> $fields SwapSources::fieldSchema()['metabox']
	 * @return array{key:string,row:int,path:list<string>,multiple:bool}|null
	 */
	public static function metaboxLeaf( string $leaf, array $fields ): ?array {
		$beyond   = array(
			'key'      => '',
			'row'      => 0,
			'path'     => array(),
			'multiple' => false,
		);
		$segments = explode( '.', $leaf );
		$top      = $segments[0];
		// A choice's label, which FieldSources sets beside the key: the field definition's text.
		if ( str_contains( $top, ':label' ) ) {
			return null;
		}
		$field = $fields[ $top ] ?? null;
		if ( ! is_array( $field ) ) {
			return $beyond;
		}
		$i     = 1;
		$n     = count( $segments );
		$clone = ! empty( $field['clone'] );
		while ( $i < $n ) {
			if ( $clone ) {
				if ( 1 !== preg_match( '/^\d+$/', $segments[ $i ] ) ) {
					return $beyond;
				}
				++$i;
				$clone = false;
				continue;
			}
			$sub = ( 'group' === ( $field['type'] ?? '' ) && is_array( $field['fields'] ?? null ) ) ? ( $field['fields'][ $segments[ $i ] ] ?? null ) : null;
			if ( ! is_array( $sub ) ) {
				break;
			}
			$field = $sub;
			$clone = ! empty( $field['clone'] );
			++$i;
		}
		$type = (string) ( $field['type'] ?? '' );
		if ( self::metaboxNoLanguage( $type ) ) {
			return null;
		}
		if ( $i < $n || $clone || ! in_array( $type, self::METABOX_TEXT, true ) ) {
			return $beyond;
		}
		$multiple = ! empty( $fields[ $top ]['clone'] ) && ! empty( $fields[ $top ]['multiple'] );
		if ( $multiple && ! isset( $segments[1] ) ) {
			return $beyond;
		}
		return array(
			'key'      => $top,
			'row'      => $multiple ? (int) $segments[1] : 0,
			'path'     => array_values( array_slice( $segments, $multiple ? 2 : 1 ) ),
			'multiple' => $multiple,
		);
	}

	/**
	 * A key's stored rows as the all-keys read hands them over: one row is its string, several
	 * are a list (FieldSources::flatten()).
	 *
	 * @param mixed $stored
	 * @return list<string>
	 */
	private static function rowsOf( $stored ): array {
		if ( is_string( $stored ) ) {
			return array( $stored );
		}
		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();
	}

	/**
	 * One stored row as Meta Box reads it — or null when it would not be stored back as the same
	 * bytes (a float at another precision, an object), which is a row this writer does not touch.
	 *
	 * @param mixed $raw
	 * @return mixed
	 */
	private static function row( $raw ) {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$value = maybe_unserialize( $raw );
		return maybe_serialize( $value ) === $raw ? $value : null;
	}

	/**
	 * @param mixed        $node
	 * @param list<string> $path
	 * @return mixed
	 */
	private static function at( $node, array $path ) {
		foreach ( $path as $step ) {
			if ( ! is_array( $node ) || ! array_key_exists( $step, $node ) ) {
				return null;
			}
			$node = $node[ $step ];
		}
		return $node;
	}

	/**
	 * @param mixed        $node
	 * @param list<string> $path
	 * @return mixed
	 */
	private static function put( $node, array $path, string $value ) {
		if ( array() === $path ) {
			return $value;
		}
		$step          = array_shift( $path );
		$node          = is_array( $node ) ? $node : array();
		$node[ $step ] = self::put( $node[ $step ] ?? null, $path, $value );
		return $node;
	}

	/**
	 * The rows that change, [key, old, new], and the keys that cannot be written by their old
	 * value: one whose rows already repeat — asked of every key a text was reached in, so a plan
	 * says it before anybody drafts a word — or that the swap would make repeat.
	 *
	 * @param array<string,array<int,mixed>> $work
	 * @param array<string,mixed>            $stored
	 * @param array<string,bool>             $touched
	 * @return array{0:list<array{0:string,1:mixed,2:mixed}>,1:list<string>}
	 */
	private static function rowWrites( array $work, array $stored, array $touched ): array {
		$rows  = array();
		$clash = array();
		foreach ( array_keys( $touched ) as $key ) {
			$key     = (string) $key;
			$changed = $work[ $key ] ?? array();
			$raws    = self::rowsOf( $stored[ $key ] ?? null );
			$news    = array();
			foreach ( $changed as $index => $new ) {
				$old = self::row( $raws[ $index ] ?? null );
				if ( $new !== $old ) {
					$rows[]           = array( (string) $key, $old, $new );
					$news[ $index ] = maybe_serialize( $new );
				}
			}
			$repeat = count( array_unique( $raws ) ) !== count( $raws )
				|| count( array_unique( $news ) ) !== count( $news )
				|| array() !== array_intersect( $news, $raws );
			if ( $repeat ) {
				$clash[] = self::METABOX_NAMESPACE . '.' . $key . ' (two of its rows would hold the same value, and a row is written by its old value)';
			}
		}
		return array( $rows, $clash );
	}

	/**
	 * The key's stored rows after the swap, in the all-keys shape: what the reader would read.
	 *
	 * @param mixed            $stored
	 * @param array<int,mixed> $changed
	 * @return string|list<string>
	 */
	private static function storedAfter( $stored, array $changed ) {
		$raws = self::rowsOf( $stored );
		foreach ( $changed as $index => $row ) {
			$ser            = maybe_serialize( $row );
			$raws[ $index ] = is_scalar( $ser ) ? (string) $ser : '';
		}
		$list = array_values( $raws );
		return 1 === count( $list ) ? $list[0] : $list;
	}

	/* ----------------------------------------------------------------- SEO meta == */

	/**
	 * The SEO title and description, where the stored value is the template (variables kept, braces judged in
	 * SwapPlan::fit()).
	 *
	 * @param array<string,mixed>                        $leaves meta key => the stored template, or the stored array row
	 * @param array<string,string>                       $owned  hash => label, every SEO text the post owns
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{writes:array<string,mixed>,foreign:list<string>}
	 */
	public function seo( array $leaves, array $owned, \Closure $map ): array {
		$writes  = array();
		$reached = array();
		foreach ( $leaves as $key => $value ) {
			if ( is_array( $value ) ) {
				$row = $this->seoRow( $value, $owned, $map, $reached );
				if ( $row !== $value ) {
					$writes[ (string) $key ] = $row;
				}
				continue;
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = (string) $value;
			$unit  = '' === trim( $value ) ? null : $this->extractor->unit( $value );
			if ( null === $unit ) {
				continue;
			}
			$reached[ (string) $unit['hash'] ] = true;
			$swapped                           = $map( $value, false );
			// The belt to SwapPlan::fit(): a template whose variables did not survive is not
			// written, the unit does not move, and RoleSwap::whole() refuses the whole object.
			if ( is_string( $swapped ) && MetaTemplateTranslator::variablesSurvive( $value, $swapped ) ) {
				$writes[ (string) $key ] = $swapped;
			}
		}
		$foreign = array();
		foreach ( $owned as $hash => $label ) {
			if ( ! isset( $reached[ (string) $hash ] ) ) {
				$foreign[] = (string) $label;
			}
		}
		$foreign = array_values( array_unique( $foreign ) );
		sort( $foreign );
		return array(
			'writes'  => $writes,
			'foreign' => $foreign,
		);
	}

	/**
	 * One array row of an SEO plugin, its owned sub-keys swapped.
	 *
	 * @param array<mixed>                               $row
	 * @param array<string,string>                       $owned
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param array<string,bool>                         $reached
	 * @return array<mixed>
	 */
	private function seoRow( array $row, array $owned, \Closure $map, array &$reached ): array {
		foreach ( $row as $sub => $text ) {
			if ( ! is_string( $text ) || '' === trim( $text ) ) {
				continue;
			}
			$unit = $this->extractor->unit( $text );
			if ( null === $unit || ! isset( $owned[ (string) $unit['hash'] ] ) ) {
				continue;
			}
			$reached[ (string) $unit['hash'] ] = true;
			$swapped                           = $map( $text, false );
			if ( is_string( $swapped ) && MetaTemplateTranslator::variablesSurvive( $text, $swapped ) ) {
				$row[ $sub ] = $swapped;
			}
		}
		return $row;
	}

	/* ------------------------------------------------- WooCommerce attributes == */

	/**
	 * A product's custom attributes, back into `_product_attributes`, mirroring WooAttributes::unitsFromMeta();
	 * the array key, which variations and orders refer to, is never touched.
	 *
	 * @param array<mixed>                               $meta the stored `_product_attributes`
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{meta:array<mixed>,global:list<string>}|null null: the product has variations
	 */
	public function attributes( array $meta, bool $has_variations, \Closure $map ): ?array {
		$globals = array();
		foreach ( $meta as $key => $attribute ) {
			if ( ! is_array( $attribute ) ) {
				continue;
			}
			if ( ! empty( $attribute['is_taxonomy'] ) ) {
				$globals[] = (string) ( $attribute['name'] ?? $key );
				continue;
			}
			if ( $has_variations && array() !== WooAttributes::unitsFromMeta( array( $attribute ), $this->extractor ) ) {
				return null;
			}
			$name = (string) ( $attribute['name'] ?? '' );
			if ( '' !== trim( $name ) && null !== $this->extractor->unit( $name ) ) {
				$swapped = $map( $name, false );
				if ( is_string( $swapped ) ) {
					$attribute['name'] = $swapped;
				}
			}
			$attribute['value'] = $this->attributeValues( (string) ( $attribute['value'] ?? '' ), $map );
			$meta[ $key ]       = $attribute;
		}
		return array(
			'meta'   => $meta,
			'global' => array_values( array_unique( $globals ) ),
		);
	}

	/**
	 * `Wood | Steel` with one value swapped, and every other byte — the delimiter, the spaces around each value,
	 * an entity the editor typed — exactly where it was.
	 *
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 */
	private function attributeValues( string $raw, \Closure $map ): string {
		if ( '' === $raw ) {
			return $raw;
		}
		$delimiter = defined( 'WC_DELIMITER' ) && '' !== (string) WC_DELIMITER ? (string) WC_DELIMITER : '|';
		$pieces    = explode( $delimiter, $raw );
		foreach ( $pieces as $i => $piece ) {
			$text = trim( html_entity_decode( $piece, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $text || null === $this->extractor->unit( $text ) ) {
				continue;
			}
			$swapped = $map( $text, false );
			if ( ! is_string( $swapped ) ) {
				continue;
			}
			$lead        = substr( $piece, 0, strlen( $piece ) - strlen( ltrim( $piece ) ) );
			$trail       = substr( $piece, strlen( rtrim( $piece ) ) );
			$pieces[ $i ] = $lead . $swapped . $trail;
		}
		return implode( $delimiter, $pieces );
	}

	/**
	 * The post body, blocks or classic — walked with the formats a body is claimed by
	 * (BlockFormats::forBody()), the collectors' own, so a swap reaches exactly the units the
	 * post owns: under «auto» on an Etch install, WordPress' own blocks in a plain body. Only
	 * public types are swapped (the language scan's), and those are all bodies.
	 *
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{document:string,foreign:list<string>}|null null: the stored document does not
	 *         come back byte for byte through the parser and the serializer, so nothing may be written
	 */
	public function content( string $document, \Closure $map ): ?array {
		if ( '' === $document ) {
			return array(
				'document' => '',
				'foreign'  => array(),
			);
		}
		$blocks = ( $this->parse )( $document );
		// WordPress' way first, so a document that is the same either way is written core's way.
		$etch = null;
		foreach ( array( false, true ) as $convention ) {
			if ( $this->serialized( $blocks, $convention ) === $document ) {
				$etch = $convention;
				break;
			}
		}
		if ( null === $etch ) {
			return null;
		}
		$foreign = array();
		$blocks  = $this->blocks( $blocks, $map, $foreign, $this->extractor->formats()->forBody( $document ) );
		return array(
			'document' => $this->serialized( $blocks, $etch ),
			'foreign'  => array_values( array_unique( $foreign ) ),
		);
	}

	/**
	 * The document these blocks make, in one of the two conventions a stored document can be in:
	 * WordPress' serializer alone, or the same serializer plus the one step Etch takes after it
	 * (see the class docblock). content() decides which, by trying.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 */
	private function serialized( array $blocks, bool $etch ): string {
		$document = ( $this->serialize )( $blocks );
		return $etch ? str_replace( '\u002d', '-', $document ) : $document;
	}

	/**
	 * @param array<int,mixed>                           $blocks
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param list<string>                               $foreign
	 * @return array<int,array<string,mixed>>
	 */
	private function blocks( array $blocks, \Closure $map, array &$foreign, BlockFormats $formats ): array {
		$out = array();
		foreach ( $blocks as $i => $block ) {
			if ( is_array( $block ) ) {
				$out[ $i ] = $this->block( $block, $map, $foreign, $formats );
			}
		}
		return $out;
	}

	/**
	 * One block and its subtree — the walk Translate\Extractor::walk() makes, writing.
	 *
	 * @param array<string,mixed>                        $block
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param list<string>                               $foreign
	 * @return array<string,mixed>
	 */
	private function block( array $block, \Closure $map, array &$foreign, BlockFormats $formats ): array {
		$name     = isset( $block['blockName'] ) && is_scalar( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$whole    = false;
		$declared = array();
		// `translate="no"` (or the `notranslate` or `zl-notranslate` class): the subtree is
		// already in its own language and no collector owns it (Translate\NoTranslate) — the
		// plan never names it and it keeps its bytes, as the Extractor's walk leaves it.
		if ( '' !== $name && NoTranslate::block( $block ) ) {
			return $block;
		}
		if ( '' === $name ) {
			$block = self::classic( $block, $map );
		} elseif ( is_array( $block['attrs'] ?? null ) && ! empty( $block['attrs'][ Resolver::SERVED_BY_PARENT ] ) ) {
			// Its parent wrote its text; the marker is a render's, never the document's.
			unset( $block['attrs'][ Resolver::SERVED_BY_PARENT ] );
		} else {
			$format = $formats->format( $name );
			if ( null !== $format && ( $this->writable )( $format ) ) {
				foreach ( $format->fields( $block ) as $field ) {
					$declared[ (string) $field['value'] ] = true;
					$whole                                = $whole || ! empty( $field['subtree'] );
				}
				$block = $format->swap( $block, $this->declared( $name, $declared, $map, $foreign ) );
			} elseif ( null !== $format ) {
				foreach ( $format->fields( $block ) as $field ) {
					if ( null !== $this->extractor->unit( (string) $field['value'], ! empty( $field['url'] ) ) ) {
						$foreign[] = $name;
						break;
					}
				}
			}
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = $whole
				? $this->composed( $block['innerBlocks'], $declared, $map, $formats )
				: $this->blocks( $block['innerBlocks'], $map, $foreign, $formats );
		}
		return $block;
	}

	/**
	 * The children of a composed subtree (an Etch paragraph's runs), which are the parent's except for
	 * their own attributes (`href`, `title`), declared on the parent; this walk writes those, or
	 * RoleSwap::whole() would refuse every paragraph with a link. A child carrying
	 * `Resolver::SERVED_BY_PARENT` loses the marker and is left as the parent left it.
	 *
	 * @param array<int,mixed>                           $blocks
	 * @param array<string,true>                         $declared the parent's declared values
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array<int,mixed>
	 */
	private function composed( array $blocks, array $declared, \Closure $map, BlockFormats $formats ): array {
		foreach ( $blocks as $i => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ! empty( $block['attrs'][ Resolver::SERVED_BY_PARENT ] ) ) {
				unset( $block['attrs'][ Resolver::SERVED_BY_PARENT ] );
			} else {
				$format = $formats->format( (string) ( $block['blockName'] ?? '' ) );
				$mine   = array();
				if ( null !== $format && ( $this->writable )( $format ) ) {
					foreach ( $format->fields( $block ) as $field ) {
						if ( isset( $declared[ (string) $field['value'] ] ) ) {
							$mine[ (string) $field['value'] ] = true;
						}
					}
				}
				if ( array() !== $mine && null !== $format ) {
					$inside = array();
					$block  = $format->swap( $block, $this->declared( '', $mine, $map, $inside ) );
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->composed( $block['innerBlocks'], $declared, $map, $formats );
			}
			$blocks[ $i ] = $block;
		}
		return $blocks;
	}

	/**
	 * The map a writable format gets: its own declared values (fields()), and nothing else.
	 *
	 * @param array<string,true>                         $declared value => true
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param list<string>                               $foreign
	 * @return \Closure(string,bool=,bool=):(string|null)
	 */
	private function declared( string $name, array $declared, \Closure $map, array &$foreign ): \Closure {
		return function ( string $value, bool $is_url = false, bool $refused = false ) use ( $name, $declared, $map, &$foreign ): ?string {
			if ( $refused ) {
				return null;
			}
			if ( isset( $declared[ $value ] ) ) {
				return $map( $value, $is_url );
			}
			if ( null !== $this->extractor->unit( $value, $is_url ) ) {
				$foreign[] = $name . ' (text this block renders from a shared definition, not from this post)';
			}
			return null;
		};
	}

	/**
	 * A nameless block: what parse_blocks() hands back for a body that was never blocks, and for the freeform HTML
	 * between blocks.
	 *
	 * @param array<string,mixed>                        $block
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array<string,mixed>
	 */
	private static function classic( array $block, \Closure $map ): array {
		$chunks  = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
		$touched = false;
		foreach ( $chunks as $i => $chunk ) {
			if ( ! is_string( $chunk ) ) {
				continue;
			}
			$swapped = ClassicContent::swap( $chunk, static fn( string $value ): ?string => $map( $value, false ) );
			if ( $swapped !== $chunk ) {
				$chunks[ $i ] = $swapped;
				$touched      = true;
			}
		}
		if ( $touched ) {
			$block['innerContent'] = $chunks;
			$block['innerHTML']    = implode( '', array_filter( $chunks, 'is_string' ) );
		}
		return $block;
	}

	/* --------------------------------------------------------- the Bricks tree == */

	/**
	 * A Bricks document, swapped in its own three metas: the reader (Documents::unitsFor()) with a write at the
	 * end, settings through BricksTranslator::setPath() and overrides into `properties` (L17888).
	 *
	 * @param array<string,mixed>                        $trees meta key => the stored tree
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{writes:array<string,array<mixed>>,foreign:list<string>,shared:list<array{kind:string,id:string}>} writes: meta key => the new tree
	 */
	public function bricks( array $trees, \Closure $map ): array {
		$writes  = array();
		$foreign = array();
		$shared  = array();
		foreach ( $trees as $key => $tree ) {
			if ( ! is_array( $tree ) ) {
				continue;
			}
			$touched = false;
			// `translate="no"` and what is under it: the reader leaves it out (Documents::unitsFor),
			// so the writer does — already in its own language, it keeps its bytes.
			$refused = Frontier::refusedIn( $tree );
			foreach ( $tree as $i => $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				$beyond = self::beyondThisPost( $node );
				if ( null !== $beyond ) {
					$shared[ $beyond['kind'] . ':' . $beyond['id'] ] = $beyond;
				}
				// A node a global element renders in place of: its copy is no text of this page's,
				// so the reader leaves it out (Documents::unitsFor()) and the writer does.
				if ( ( is_scalar( $node['id'] ?? null ) && isset( $refused[ (string) $node['id'] ] ) ) || GlobalElements::rendersInPlaceOf( $node ) ) {
					continue;
				}
				$after = $this->bricksNode( $node, $map );
				if ( $after !== $node ) {
					$tree[ $i ] = $after;
					$touched    = true;
				}
			}
			if ( $touched ) {
				$writes[ (string) $key ] = $tree;
			}
		}
		$foreign = array_values( array_unique( $foreign ) );
		sort( $foreign );
		return array(
			// Never a partial swap, made structural: with anything in `foreign` there are no
			// writes at all, so no caller can be handed half a page to save.
			'writes'  => array() === $foreign ? $writes : array(),
			'foreign' => $foreign,
			'shared'  => array_values( $shared ),
		);
	}

	/**
	 * One node's own text, swapped where the map answers.
	 *
	 * @param array<string,mixed>                        $node
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array<string,mixed>
	 */
	private function bricksNode( array $node, \Closure $map ): array {
		$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
		$before   = $settings;
		$seen     = array();
		$element  = is_string( $node['name'] ?? null ) ? $node['name'] : '';
		// By piece, as the render serves it (a rich text by paragraph, Frontier::rewrite()).
		$one = fn( string $piece ): ?string => null === $this->extractor->unit( $piece ) ? null : $map( $piece, false );
		foreach ( Frontier::stringsIn( $node ) as $found ) {
			$value = (string) $found['value'];
			$mark  = $found['path'] . "\0" . $value;
			if ( isset( $seen[ $mark ] ) ) {
				continue;
			}
			$seen[ $mark ] = true;
			$swapped       = Frontier::rewrite( $element, (string) $found['path'], $value, $one );
			if ( $swapped !== $value ) {
				$settings = BricksTranslator::setPath( $settings, (string) $found['path'], $value, $swapped );
			}
		}
		if ( $settings !== $before ) {
			$node['settings'] = $settings;
		}
		$overrides = BricksComponents::instanceStrings( $node );
		if ( array() === $overrides || ! is_array( $node['properties'] ?? null ) ) {
			return $node;
		}
		$text = array_fill_keys( $overrides, true );
		foreach ( $node['properties'] as $prop => $value ) {
			if ( ! is_string( $value ) || ! isset( $text[ $value ] ) || null === $this->extractor->unit( $value ) ) {
				continue;
			}
			$swapped = $map( $value, false );
			if ( is_string( $swapped ) ) {
				$node['properties'][ $prop ] = $swapped;
			}
		}
		return $node;
	}

	/**
	 * What this node puts on the page that the post does not own: null, or `template` and its post id, or
	 * `component` and its cid (mirroring Bricks\Components::strings()).
	 *
	 * @param array<string,mixed> $node
	 * @return array{kind:string,id:string}|null
	 */
	private static function beyondThisPost( array $node ): ?array {
		$name = is_string( $node['name'] ?? null ) ? $node['name'] : '';
		if ( 'template' === $name ) {
			$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
			$id       = isset( $settings['template'] ) && is_numeric( $settings['template'] ) ? (int) $settings['template'] : 0;
			return $id > 0 ? array( 'kind' => 'template', 'id' => (string) $id ) : null;
		}
		$cid = is_string( $node['cid'] ?? null ) ? $node['cid'] : '';
		if ( '' === $cid ) {
			return null;
		}
		$shared = array( 'kind' => 'component', 'id' => $cid );
		$overrides = is_array( $node['properties'] ?? null ) ? $node['properties'] : array();
		foreach ( BricksComponents::all() as $component ) {
			$comp_id = isset( $component['id'] ) && is_scalar( $component['id'] ) ? (string) $component['id'] : '';
			if ( $comp_id !== $cid ) {
				continue;
			}
			$elements = (array) ( $component['elements'] ?? array() );
			$refused  = Frontier::refusedIn( $elements ); // `translate="no"` and what is under it, as the collector leaves it out
			foreach ( $elements as $element ) {
				if ( is_array( $element ) && ! ( is_scalar( $element['id'] ?? null ) && isset( $refused[ (string) $element['id'] ] ) ) && array() !== Frontier::stringsIn( $element ) ) {
					return $shared;
				}
			}
			foreach ( (array) ( $component['properties'] ?? array() ) as $prop ) {
				$type    = is_array( $prop ) ? (string) ( $prop['type'] ?? '' ) : '';
				$default = is_array( $prop ) ? ( $prop['default'] ?? null ) : null;
				$id      = is_array( $prop ) ? (string) ( $prop['id'] ?? '' ) : '';
				if ( ! in_array( $type, array( 'text', 'editor', 'textarea' ), true ) || ! is_string( $default ) || '' === trim( $default ) ) {
					continue;
				}
				if ( ! is_string( $overrides[ $id ] ?? null ) || '' === trim( (string) $overrides[ $id ] ) ) {
					return $shared;
				}
			}
		}
		return null;
	}

	/* ------------------------------------------------------ the Elementor tree == */

	/**
	 * An Elementor `_elementor_data` tree, swapped recursively node by node: claimed prose (WYSIWYG
	 * by paragraph), `_attributes` prose lines, `__dynamic__` affixes, plus external links and media
	 * URLs (passed with `$is_url = true` so the plan never refuses a page that carries them).
	 * `NoTranslate` subtrees keep their bytes; Global Widgets and template widgets go to `shared`.
	 *
	 * @param array<int,array<string,mixed>>             $tree
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @return array{tree:array<int,array<string,mixed>>,changed:bool,foreign:list<string>,shared:list<array{kind:string,id:string}>}
	 */
	public function elementor( array $tree, \Closure $map ): array {
		$shared  = array();
		$changed = false;
		$one     = fn( string $piece ): ?string => null === $this->extractor->unit( $piece ) ? null : $map( $piece, false );
		$after   = $this->elementorNodes( $tree, $map, $one, $shared, $changed );
		return array(
			'tree'    => $after,
			'changed' => $changed,
			'foreign' => array(),
			'shared'  => array_values( $shared ),
		);
	}

	/**
	 * @param array<int,mixed>                           $nodes
	 * @param \Closure(string,bool=,bool=):(string|null) $map
	 * @param \Closure(string):(?string)                 $one
	 * @param array<string,array{kind:string,id:string}> $shared
	 * @param-out array<string,array{kind:string,id:string}> $shared
	 * @param-out bool                                       $changed
	 * @return array<int,array<string,mixed>>
	 */
	private function elementorNodes( array $nodes, \Closure $map, \Closure $one, array &$shared, bool &$changed ): array {
		$out = array();
		foreach ( $nodes as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( ElementorFrontier::refuses( $node ) ) {
				$out[ $i ] = $node;
				continue;
			}
			$widget   = is_string( $node['widgetType'] ?? null ) ? $node['widgetType'] : '';
			$settings = is_array( $node['settings'] ?? null ) ? $node['settings'] : array();
			$tpl_id   = 'global' === $widget && is_numeric( $node['templateID'] ?? null )
				? (int) $node['templateID']
				: ( is_numeric( $settings['template_id'] ?? null ) ? (int) $settings['template_id'] : 0 );
			if ( $tpl_id > 0 ) {
				$shared[ 'template:' . $tpl_id ] = array( 'kind' => 'template', 'id' => (string) $tpl_id );
			}
			if ( array() !== $settings ) {
				$before = $settings;
				if ( '' !== $widget && isset( ElementorFrontier::ALLOW[ $widget ] ) ) {
					$settings = $this->elementorTextBranch( $widget, $settings, $settings, '', $one );
				}
				if ( is_string( $settings['_attributes'] ?? null ) && '' !== trim( $settings['_attributes'] ) ) {
					$settings['_attributes'] = ElementorFrontier::rewriteAttributes( $settings['_attributes'], $one );
				}
				$settings = $this->elementorDynamicBranch( $widget, $settings, $one );
				foreach ( ElementorFrontier::linkUrlsIn( $node ) as $url ) {
					$map( $url, true );
				}
				foreach ( ElementorFrontier::mediaUrlsIn( $node, $this->media ??= new MediaLibrary() ) as $url ) {
					$map( $url, true );
				}
				if ( $settings !== $before ) {
					$node['settings'] = $settings;
					$changed          = true;
				}
			}
			if ( is_array( $node['elements'] ?? null ) && array() !== $node['elements'] ) {
				$node['elements'] = $this->elementorNodes( $node['elements'], $map, $one, $shared, $changed );
			}
			$out[ $i ] = $node;
		}
		return $out;
	}

	/**
	 * @param array<string,mixed>        $root
	 * @param array<string,mixed>        $branch
	 * @param \Closure(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function elementorTextBranch( string $widget, array $root, array $branch, string $prefix, \Closure $one ): array {
		foreach ( $branch as $k => $v ) {
			$key = (string) $k;
			if ( '__dynamic__' === $key || '__globals__' === $key || ElementorFrontier::isDynamic( $branch, $key ) ) {
				continue;
			}
			$path = '' === $prefix ? $key : $prefix . '.' . $key;
			if ( is_string( $v ) && '' !== trim( $v ) && ElementorFrontier::allows( $widget, $path, $root ) ) {
				$branch[ $k ] = ElementorFrontier::rewrite( ElementorFrontier::ALLOW[ $widget ][ $path ], $v, $one );
			} elseif ( is_array( $v ) && array_is_list( $v ) && '' === $prefix ) {
				foreach ( $v as $idx => $item ) {
					if ( is_array( $item ) ) {
						$v[ $idx ] = $this->elementorTextBranch( $widget, $root, $item, $key . '[]', $one );
					}
				}
				$branch[ $k ] = $v;
			}
		}
		return $branch;
	}

	/**
	 * @param array<string,mixed>        $settings
	 * @param \Closure(string):(?string) $one
	 * @return array<string,mixed>
	 */
	private function elementorDynamicBranch( string $widget, array $settings, \Closure $one ): array {
		$media_keys = array_keys( ElementorFrontier::MEDIA[ $widget ] ?? array() );
		$rewrite    = static function ( array $dyn ) use ( $media_keys, $one ): array {
			foreach ( $dyn as $k => $tag ) {
				if ( is_string( $tag ) && '' !== trim( $tag ) && 'link' !== (string) $k && ! in_array( (string) $k, $media_keys, true ) ) {
					$dyn[ $k ] = ElementorFrontier::rewriteDynamicTag( $tag, $one );
				}
			}
			return $dyn;
		};
		if ( is_array( $settings['__dynamic__'] ?? null ) ) {
			$settings['__dynamic__'] = $rewrite( $settings['__dynamic__'] );
		}
		foreach ( $settings as $k => $v ) {
			if ( is_array( $v ) && array_is_list( $v ) ) {
				$updated = false;
				foreach ( $v as $idx => $item ) {
					if ( is_array( $item ) && is_array( $item['__dynamic__'] ?? null ) ) {
						$item['__dynamic__'] = $rewrite( $item['__dynamic__'] );
						$v[ $idx ]           = $item;
						$updated             = true;
					}
				}
				if ( $updated ) {
					$settings[ $k ] = $v;
				}
			}
		}
		return $settings;
	}

}
