<?php
/**
 * Which of a component's props are identifiers: where its definition prints each one, and the leaves a prop
 * only a machine reads takes out of the tree (withoutIdentifiers()) (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Blocks;

final class EtchPropUses {

	/**
	 * WHERE A COMPONENT'S DEFINITION PRINTS A PROP, as bits so one prop's uses add up: somewhere a reader gets it
	 * (text, or an attribute a person reads), or somewhere only a machine reads it.
	 */
	private const USE_TEXT  = 1;
	private const USE_IDENT = 2;

	/** A repeater's mark in shapeOf(): a prop the component DEFINES, like `true`, but whose items nothing here follows (childUse()). */
	private const SHAPE_REPEATER = 'repeater';

	/**
	 * An attribute is read by a person when a word of its NAME ends in one of these, so `aria-valuetext` is text
	 * while `aria-labelledby` (ids) is not.
	 */
	private const TEXT_WORDS = array( 'alt', 'title', 'placeholder', 'label', 'description', 'text', 'content', 'caption', 'message', 'tooltip' );

	/**
	 * Etch's own blocks, whose attributes this class knows the destination of. A prop
	 * printed by anything else in a definition (a third-party block, core markup) is read
	 * as text: there is no telling where it goes.
	 */
	private const ETCH_BLOCKS = array(
		'etch/text'             => true,
		'etch/raw-html'         => true,
		'etch/element'          => true,
		'etch/dynamic-element'  => true,
		'etch/dynamic-image'    => true,
		'etch/svg'              => true,
		'etch/component'        => true,
		'etch/loop'             => true,
		'etch/condition'        => true,
		'etch/slot-placeholder' => true,
		'etch/slot-content'     => true,
		'etch/woo-cart'         => true,
		'etch/woo-product'      => true,
		'etch/woo-checkout'     => true,
		'etch/woo-hook'         => true,
		'etch/woo-checkout-part' => true,
	);

	/**
	 * A prop read by name — `props.a.b`, `props["a"]`, with whatever modifier follows —
	 * inside a `{…}` expression or bare, as a condition or a loop writes it. Not
	 * `item.props.x`: that is a loop item's field.
	 */
	private const PROP_REFERENCE = '/(?<![\w$.])props((?:\.[A-Za-z_$][\w$-]*|\[(?:"[^"]*"|\'[^\']*\')\])+)/';

	/** Markup that runs as code: a <script>, a <style>, or a directive (on*, Alpine, Vue, htmx) with its value. */
	private const CODE_IN_MARKUP = '/<(script|style)\b.*?<\/\1\s*>|\s(?:on[a-z]+|x-[\w:.-]+|v-[\w:.-]+|hx-[\w:.-]+|[:@][\w:.-]+)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*)/is';

	/** One step of such a read: `.key`, `["key"]` or `['key']`. */
	private const PROP_SEGMENT = '/\.([A-Za-z_$][\w$-]*)|\[(?:"([^"]*)"|\'([^\']*)\')\]/';

	/**
	 * The <input> types whose `value` a person reads: the label printed on a submit, button or
	 * reset, and the text a text field shows before anybody types — `text`, `search`, and no
	 * type at all, which HTML reads as `text`.
	 */
	private const READ_VALUE_TYPES = array( 'submit', 'button', 'reset', 'text', 'search', '' );

	public function __construct( private readonly EtchPropValues $values ) {}

	/**
	 * The type gate's other half: a string prop that is an IDENTIFIER (a meta key, a target ID, a slug) leaves the
	 * tree, so the page gets it as written; Etch types those exactly like a heading.
	 *
	 * @param array<string,mixed> $tree the type-gated tree
	 * @return array<string,mixed>
	 */
	public function withoutIdentifiers( int $component_id, array $tree ): array {
		$post    = get_post( $component_id );
		$content = $post instanceof \WP_Post ? (string) $post->post_content : '';
		// No read of a prop, and no nested component whose defaults could read one: nothing to decide.
		if ( ! str_contains( $content, 'props' ) && ! str_contains( $content, '<!-- wp:etch/component ' ) ) {
			return $tree;
		}
		$props = $this->values->propsMeta( $component_id );
		$shape = self::shapeOf( $props );
		$uses  = array();
		$this->usesInDefinition( $content, $tree, $shape, $uses );
		self::usesInDefaults( $props, $tree, $shape, $uses );
		return self::withoutIdentifierLeaves( $tree, $uses, '' );
	}

	/**
	 * The uses a definition makes of the props, read off its MARKUP — never parsed.
	 *
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses  leaf path => USE_* bits
	 */
	private function usesInDefinition( string $content, array $tree, array $shape, array &$uses ): void {
		$outside = '';
		foreach ( explode( '<!-- wp:', $content ) as $i => $piece ) {
			$end = 0 === $i ? false : strpos( $piece, '-->' );
			if ( false === $end ) {
				$outside .= $piece;
				continue;
			}
			$outside .= substr( $piece, $end + 3 );
			$opener   = substr( $piece, 0, $end );
			// A nested component is decoded whatever its opener says: what it leaves out takes
			// the child's defaults, and those may read this definition's props.
			if ( ! str_starts_with( $opener, 'etch/component ' ) && ( ! str_contains( $opener, 'props' ) || ! self::namesAKeyOf( $opener, $tree ) ) ) {
				continue;
			}
			$space = strpos( $opener, ' ' );
			$attrs = false === $space ? null : json_decode( trim( substr( $opener, $space ), " \t\n\r/" ), true );
			if ( is_array( $attrs ) ) {
				$name = substr( $opener, 0, (int) $space );
				$this->usesInBlock( str_contains( $name, '/' ) ? $name : 'core/' . $name, $attrs, $tree, $shape, $uses );
			} else {
				self::usesIn( $opener, self::USE_TEXT, $tree, $shape, $uses );
			}
		}
		self::usesInMarkup( $outside, $tree, $shape, $uses );
	}

	/**
	 * Markup a person reads, but for a prop inside the code it carries (CODE_IN_MARKUP): an identifier there.
	 *
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses
	 */
	private static function usesInMarkup( string $html, array $tree, array $shape, array &$uses ): void {
		preg_match_all( self::CODE_IN_MARKUP, $html, $code );
		self::usesIn( implode( "\n", $code[0] ), self::USE_IDENT, $tree, $shape, $uses );
		self::usesIn( (string) preg_replace( self::CODE_IN_MARKUP, '', $html ), self::USE_TEXT, $tree, $shape, $uses );
	}

	/**
	 * Could this opener read a prop the tree holds?
	 *
	 * @param array<string,mixed> $tree
	 */
	private static function namesAKeyOf( string $opener, array $tree ): bool {
		foreach ( $tree as $key => $node ) {
			if ( str_contains( $opener, (string) $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every prop a component DEFINES, whatever its type, in the tree's shape: key => true, or key => array for a
	 * group, or key => SHAPE_REPEATER for a repeater; a condition's children hoisted, as in the tree.
	 *
	 * @param array<int,mixed> $props
	 * @return array<string,mixed>
	 */
	private static function shapeOf( array $props ): array {
		$shape = array();
		foreach ( $props as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type     = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
			$children = is_array( $prop['properties'] ?? null ) ? $prop['properties'] : array();
			if ( 'condition' === ( $type['specialized'] ?? '' ) ) {
				$shape = $shape + self::shapeOf( $children );
				continue;
			}
			$key = (string) ( $prop['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			if ( 'object' === ( $type['primitive'] ?? '' ) && 'group' === ( $type['specialized'] ?? '' ) ) {
				$shape[ $key ] = self::shapeOf( $children );
			} else {
				$shape[ $key ] = self::isRepeater( $type ) ? self::SHAPE_REPEATER : true;
			}
		}
		return $shape;
	}

	/**
	 * The uses one block of a definition makes of the props, by where it prints them: an
	 * Etch block's `content` is text, its `attributes` go by name (attributeUse()), a
	 * nested component's go where the child puts them (usesThroughChild()), and the rest
	 * of an Etch block — a tag, a loop's target and params, a condition, a slot name — is
	 * machinery. Everything a block nobody knows carries is read as text.
	 *
	 * @param array<string,mixed> $attrs
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses  leaf path => USE_* bits
	 */
	private function usesInBlock( string $name, array $attrs, array $tree, array $shape, array &$uses ): void {
		$etch = isset( self::ETCH_BLOCKS[ $name ] );
		$ref  = is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
		if ( 'etch/component' === $name ) {
			$given = is_array( $attrs['attributes'] ?? null ) ? $attrs['attributes'] : array();
			$this->usesThroughChildDefaults( $ref, $this->values->propsMeta( $ref ), array(), $given, $tree, $shape, $uses );
		}
		foreach ( $attrs as $key => $value ) {
			if ( 'etch/component' === $name && 'attributes' === $key && is_array( $value ) ) {
				foreach ( $value as $prop => $given ) {
					$this->usesThroughChild( $ref, array( (string) $prop ), $given, $tree, $shape, $uses );
				}
			} elseif ( $etch && 'attributes' === $key && is_array( $value ) ) {
				foreach ( $value as $attribute => $given ) {
					// The name is judged only for a value that reads a prop: most attributes are static.
					if ( is_string( $given ) && str_contains( $given, 'props' ) ) {
						self::usesIn( $given, self::attributeUse( (string) $attribute, $attrs ), $tree, $shape, $uses );
					}
				}
			} elseif ( 'etch/raw-html' === $name && 'content' === $key && is_string( $value ) ) {
				self::usesInMarkup( $value, $tree, $shape, $uses );
			} else {
				$is_loop_target = 'etch/loop' === $name && 'target' === $key;
				self::usesIn( $value, $etch && 'content' !== $key && ! $is_loop_target ? self::USE_IDENT : self::USE_TEXT, $tree, $shape, $uses );
			}
		}
	}

	/**
	 * An Etch repeater (`array`/`repeater`, Etch's RepeaterGroupProperty): a list of items, each a bag of props.
	 *
	 * @param array<string,mixed> $type
	 */
	private static function isRepeater( array $type ): bool {
		return 'array' === ( $type['primitive'] ?? '' ) && 'repeater' === ( $type['specialized'] ?? '' );
	}

	/**
	 * A prop handed to a NESTED component goes where the child puts that prop: text when the child translates it,
	 * an identifier when the child defines it and does not.
	 *
	 * @param string[]            $path  the child's prop path this value lands on
	 * @param mixed               $given what the definition hands the child there
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses
	 */
	private function usesThroughChild( int $ref, array $path, $given, array $tree, array $shape, array &$uses ): void {
		if ( is_string( $given ) ) {
			if ( ! str_contains( $given, 'props' ) ) {
				return;
			}
			$decoded = EtchFormat::decodeGroupValue( $given );
			if ( ! is_array( $decoded ) ) {
				self::usesIn( $given, $this->childUse( $ref, $path ), $tree, $shape, $uses );
				return;
			}
			$given = $decoded;
		}
		if ( is_array( $given ) ) {
			foreach ( $given as $key => $item ) {
				$this->usesThroughChild( $ref, array_merge( $path, array( (string) $key ) ), $item, $tree, $shape, $uses );
			}
		}
	}

	/**
	 * Where the child puts what lands on `$path`: text (in its decided tree), an identifier (defined and left
	 * out), or nothing (not defined).
	 *
	 * @param string[] $path
	 */
	private function childUse( int $ref, array $path ): int {
		if ( $ref <= 0 ) {
			return self::USE_TEXT;
		}
		$known = self::shapeOf( $this->values->propsMeta( $ref ) );
		$node  = $this->values->translatableTree( $ref );
		foreach ( $path as $segment ) {
			if ( ! is_array( $known ) || ! array_key_exists( $segment, $known ) ) {
				return self::USE_TEXT;
			}
			$known = $known[ $segment ];
			if ( self::SHAPE_REPEATER === $known ) {
				return self::USE_TEXT;
			}
			$node = is_array( $node ) && array_key_exists( $segment, $node ) ? $node[ $segment ] : null;
			if ( null === $node ) {
				return self::USE_IDENT;
			}
			if ( true === $node ) {
				return self::USE_TEXT;
			}
		}
		return self::USE_TEXT;
	}

	/**
	 * A nested component's defaults are resolved in THIS definition: Etch 1.6.7 resolves a child's default against
	 * its parent's props, so `{props.slug}` in it reads ours.
	 *
	 * @param array<int,mixed>    $props the child's prop definitions at this level
	 * @param string[]            $path  the child's prop path of this level
	 * @param array<string,mixed> $given what this definition hands the child at this level
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses
	 */
	private function usesThroughChildDefaults( int $ref, array $props, array $path, array $given, array $tree, array $shape, array &$uses ): void {
		if ( $ref <= 0 ) {
			return;
		}
		foreach ( $props as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type     = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
			$children = is_array( $prop['properties'] ?? null ) ? $prop['properties'] : array();
			if ( 'condition' === ( $type['specialized'] ?? '' ) ) {
				$this->usesThroughChildDefaults( $ref, $children, $path, $given, $tree, $shape, $uses );
				continue;
			}
			$key = (string) ( $prop['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$here   = array_merge( $path, array( $key ) );
			$handed = array_key_exists( $key, $given ) && null !== $given[ $key ];
			$value  = $handed ? $given[ $key ] : ( $prop['default'] ?? null );
			if ( ! $handed ) {
				// The default, resolved here: read like a value handed in by name.
				$this->usesThroughChild( $ref, $here, $value, $tree, $shape, $uses );
			}
			if ( 'object' === ( $type['primitive'] ?? '' ) && 'group' === ( $type['specialized'] ?? '' ) ) {
				$this->usesThroughChildDefaults( $ref, $children, $here, self::groupHas( $value ), $tree, $shape, $uses );
			} elseif ( self::isRepeater( $type ) ) {
				foreach ( self::repeaterItems( $value ) as $i => $item ) {
					$this->usesThroughChildDefaults( $ref, $children, array_merge( $here, array( (string) $i ) ), $item, $tree, $shape, $uses );
				}
			}
		}
	}

	/**
	 * The leaves a group value sets, as Etch reads it (GroupProperty::safeParseGroupValue()): an object as it is,
	 * a string in Etch's group form or as JSON.
	 *
	 * @param mixed $value
	 * @return array<string,mixed>
	 */
	private static function groupHas( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return array();
		}
		$decoded = EtchFormat::decodeGroupValue( trim( $value ) ) ?? json_decode( trim( $value ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * The items of a repeater value, as Etch reads them (RepeaterGroupProperty:: parse_repeater_value()): a list,
	 * or a string holding one (`{[…]}` or bare JSON).
	 *
	 * @param mixed $value
	 * @return list<array<string,mixed>>
	 */
	private static function repeaterItems( $value ): array {
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$text  = trim( $value );
			$value = json_decode( str_starts_with( $text, '{[' ) && str_ends_with( $text, ']}' ) ? substr( $text, 1, -1 ) : $text, true );
			if ( ! is_array( $value ) ) {
				return array( array() );
			}
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return array();
		}
		return array_map( static fn( $item ) => is_array( $item ) ? $item : array(), $value );
	}

	/**
	 * A CONDITION prop's default is its expression (machinery), so what it reads is an identifier's use.
	 *
	 * @param array<int,mixed>    $props
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses
	 */
	private static function usesInDefaults( array $props, array $tree, array $shape, array &$uses ): void {
		foreach ( $props as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}
			$type = is_array( $prop['type'] ?? null ) ? $prop['type'] : array();
			if ( 'condition' === ( $type['specialized'] ?? '' ) ) {
				self::usesIn( $prop['default'] ?? null, self::USE_IDENT, $tree, $shape, $uses );
			}
			if ( is_array( $prop['properties'] ?? null ) ) {
				self::usesInDefaults( $prop['properties'], $tree, $shape, $uses );
			}
		}
	}

	/**
	 * Every prop a value reads, marked with the use this value's place makes of it.
	 *
	 * @param mixed               $value
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @param array<string,int>   $uses
	 */
	private static function usesIn( $value, int $kind, array $tree, array $shape, array &$uses ): void {
		foreach ( self::readsIn( $value, $tree, $shape ) as $leaf ) {
			$uses[ $leaf ] = ( $uses[ $leaf ] ?? 0 ) | $kind;
		}
	}

	/**
	 * The tree's leaves a value reads, as dotted paths.
	 *
	 * @param mixed               $value
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @return string[]
	 */
	private static function readsIn( $value, array $tree, array $shape ): array {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $item ) {
				$out = array_merge( $out, self::readsIn( $item, $tree, $shape ) );
			}
			return $out;
		}
		if ( ! is_string( $value ) || ! str_contains( $value, 'props' ) || ! preg_match_all( self::PROP_REFERENCE, $value, $reads ) ) {
			return array();
		}
		$out = array();
		foreach ( array_unique( $reads[1] ) as $read ) {
			if ( ! str_contains( $read, '[' ) ) {
				$path = explode( '.', substr( $read, 1 ) ); // `.a.b`, the common form
			} else {
				preg_match_all( self::PROP_SEGMENT, $read, $steps, PREG_SET_ORDER );
				$path = array();
				foreach ( $steps as $step ) {
					$path[] = '' !== ( $step[1] ?? '' ) ? $step[1] : ( '' !== ( $step[2] ?? '' ) ? $step[2] : ( $step[3] ?? '' ) );
				}
			}
			foreach ( self::leavesAt( $path, $tree, $shape ) as $leaf ) {
				$out[] = $leaf;
			}
		}
		return $out;
	}

	/**
	 * The tree's leaves a read reaches: the leaf it names, or every leaf of the group it names.
	 *
	 * @param string[]            $path
	 * @param array<string,mixed> $tree
	 * @param array<string,mixed> $shape
	 * @return string[] dotted leaf paths
	 */
	private static function leavesAt( array $path, array $tree, array $shape ): array {
		$node  = $tree;
		$known = $shape;
		$at    = array();
		foreach ( $path as $segment ) {
			if ( is_array( $node ) && array_key_exists( $segment, $node ) ) {
				$node  = $node[ $segment ];
				$known = is_array( $known ) ? ( $known[ $segment ] ?? null ) : null;
				$at[]  = $segment;
				if ( true === $node ) {
					break;
				}
				continue;
			}
			if ( is_array( $known ) && array_key_exists( $segment, $known ) ) {
				return array();
			}
			break;
		}
		return array() === $at ? array() : self::leafPaths( $node, implode( '.', $at ) );
	}

	/**
	 * @param mixed $node
	 * @return string[]
	 */
	private static function leafPaths( $node, string $path ): array {
		if ( ! is_array( $node ) || array_key_exists( EtchPropValues::LIST_NODE, $node ) || array_key_exists( EtchPropValues::ANY_NODE, $node ) ) {
			return array( $path );
		}
		$out = array();
		foreach ( $node as $key => $child ) {
			$out = array_merge( $out, self::leafPaths( $child, $path . '.' . $key ) );
		}
		return $out;
	}

	/**
	 * Is an attribute read by a person (its prop stays translated) or by a machine? See
	 * TEXT_WORDS, and valueIsRead() for the one machine-named attribute a person reads.
	 *
	 * @param array<string,mixed> $attrs the Etch block's own attributes: its tag and the element's `attributes`
	 */
	private static function attributeUse( string $name, array $attrs ): int {
		$name = strtolower( trim( $name ) );
		// A link's and a media's per-language rows are their own (URL_ATTRS): left as they were. Any other src loads code.
		$tag = is_scalar( $attrs['tag'] ?? null ) ? (string) $attrs['tag'] : '';
		// A directive runs what it reads (Alpine, Vue, htmx, on*); an href off a link loads code (NON_LINK_HREF_TAGS).
		if ( 1 === preg_match( '/^(?:x-|:|@|v-|hx-|on)/', $name ) || ( 'href' === $name && ! EtchFormat::isLinkTag( $tag ) ) ) {
			return self::USE_IDENT;
		}
		if ( ( in_array( $name, EtchFormat::URL_ATTRS, true ) && ( 'src' !== $name || EtchFormat::isSrcTag( $tag ) ) ) || ( 'value' === $name && self::valueIsRead( $attrs ) ) ) {
			return self::USE_TEXT;
		}
		foreach ( explode( '-', $name ) as $word ) {
			foreach ( self::TEXT_WORDS as $text ) {
				if ( str_ends_with( $word, $text ) ) {
					return self::USE_TEXT;
				}
			}
		}
		return self::USE_IDENT;
	}

	/**
	 * Is this element's `value` read by a person? Yes on an <input> of a READ_VALUE_TYPES type (a button's label,
	 * a text field's initial text); elsewhere it is what the form sends.
	 *
	 * @param array<string,mixed> $attrs
	 */
	private static function valueIsRead( array $attrs ): bool {
		$attributes = is_array( $attrs['attributes'] ?? null ) ? array_change_key_case( $attrs['attributes'] ) : array();
		$tag        = $attributes['tag'] ?? $attrs['tag'] ?? 'div';
		$type       = $attributes['type'] ?? '';
		$tag        = is_string( $tag ) ? strtolower( trim( $tag ) ) : '';
		$type       = is_string( $type ) ? strtolower( trim( $type ) ) : '';
		return ( 'input' === $tag || str_contains( $tag, '{' ) )
			&& ( in_array( $type, self::READ_VALUE_TYPES, true ) || str_contains( $type, '{' ) );
	}

	/**
	 * The tree without the leaves every use of which is an identifier's, and without the
	 * groups that leaves empty.
	 *
	 * @param array<string,mixed> $tree
	 * @param array<string,int>   $uses
	 * @return array<string,mixed>
	 */
	private static function withoutIdentifierLeaves( array $tree, array $uses, string $prefix ): array {
		foreach ( $tree as $key => $node ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $node ) && ! array_key_exists( EtchPropValues::LIST_NODE, $node ) && ! array_key_exists( EtchPropValues::ANY_NODE, $node ) ) {
				$node = self::withoutIdentifierLeaves( $node, $uses, $path );
				if ( array() === $node ) {
					unset( $tree[ $key ] );
				} else {
					$tree[ $key ] = $node;
				}
			} elseif ( self::USE_IDENT === ( $uses[ $path ] ?? 0 ) ) {
				unset( $tree[ $key ] );
			}
		}
		return $tree;
	}
}
