<?php
/**
 * Field typing and discovery for per-language meta keys (3-level cascade: explicit/stored ->
 * Meta Box / ACF definition -> stored-value heuristic), plus Settings -> Content discovery.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\LangMeta;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Frontend\FieldSources;
use ZeroLingua\Frontend\PerLanguageMeta;
use ZeroLingua\Translate\MetaReadGate;

final class Fields {

	public const TYPE_ATTACHMENT = 'attachment';
	public const TYPE_POST       = 'post';
	public const TYPE_URL        = 'url';
	public const TYPE_TEXT       = 'text';

	private const ACF_TYPES = array(
		'file'        => self::TYPE_ATTACHMENT,
		'image'       => self::TYPE_ATTACHMENT,
		'gallery'     => self::TYPE_ATTACHMENT,
		'url'         => self::TYPE_URL,
		'link'        => self::TYPE_URL,
		'post_object' => self::TYPE_POST,
		'page_link'   => self::TYPE_POST,
		'email'       => self::TYPE_TEXT,
		'number'      => self::TYPE_TEXT,
	);

	/** @var array<string,array{type:string,source:string,label:string,mime:string}> per-request memo for resolveForPost(). */
	private static array $resolved_cache = array();

	/** @var array<int,array<string,array<string,mixed>>> per-request memo for acfFieldsForPost(). */
	private static array $acf_cache = array();

	/** Reset per-request memos (used by tests). */
	public static function resetCache(): void {
		self::$resolved_cache = array();
		self::$acf_cache      = array();
	}

	/**
	 * Active per-language keys for Settings -> Content (both saved and filter-pinned).
	 * `type` holds only the explicit/stored type ('' when untyped, so saving never stamps 'text').
	 *
	 * @return list<array{key:string,type:string,shown:string,label:string,pinned:bool,saved:bool}>
	 */
	public static function configured(): array {
		$choices = array();
		foreach ( self::choices() as $c ) {
			$choices[ $c['key'] ] = $c;
		}
		$out = array();
		foreach ( PerLanguageMeta::declared() as $key => $spec ) {
			$ch    = $choices[ $key ] ?? null;
			$shown = '' !== $spec['type'] ? $spec['type'] : ( $ch['type'] ?? self::guessFromKey( $key ) );
			$label = '' !== $spec['label'] ? $spec['label'] : ( $ch['label'] ?? self::humanize( $key ) );
			$out[] = array(
				'key'    => $key,
				'type'   => $spec['type'],
				'shown'  => $shown,
				'label'  => $label,
				'pinned' => $spec['pinned'],
				'saved'  => $spec['saved'],
			);
		}
		return $out;
	}

	/**
	 * Non-text custom fields registered in Meta Box and ACF for Settings -> Content.
	 * Only non-text fields are offered so nothing collides with the translation memory.
	 *
	 * @return list<array{key:string,type:string,label:string,postTypes:list<string>,provider:string}>
	 */
	public static function choices(): array {
		$found = array();
		self::collectMetaBoxChoices( $found );
		self::collectAcfChoices( $found );
		usort( $found, static fn( array $a, array $b ): int => strcasecmp( $a['label'], $b['label'] ) );
		return array_values( $found );
	}

	/**
	 * Per-language fields that apply to this post, with resolved type, label, shape and values.
	 *
	 * @return list<array{key:string,type:string,typeSource:string,label:string,mime:string,shape:string,editable:bool,original:list<mixed>,values:array<string,list<mixed>>}>
	 */
	public static function forPost( \WP_Post $post ): array {
		$declared = PerLanguageMeta::declared();
		if ( array() === $declared ) {
			return array();
		}
		$mb_fields  = FieldSources::metaboxFields( 'post', $post->ID );
		$acf_fields = self::acfFieldsForPost( $post );
		$map        = get_post_meta( $post->ID, PerLanguageMeta::MAP, true );
		$map        = is_array( $map ) ? $map : array();
		$out        = array();

		foreach ( $declared as $key => $spec ) {
			$mb   = $mb_fields[ $key ] ?? null;
			$acf  = $acf_fields[ $key ] ?? null;
			$orig = array_values( (array) MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $post->ID, $key, false ) ) );
			$vals = isset( $map[ $key ] ) && is_array( $map[ $key ] ) ? $map[ $key ] : array();
			if ( null === $mb && null === $acf && array() === $orig && array() === $vals ) {
				continue;
			}
			$info  = self::resolve( $key, $spec, $mb, $acf, $orig, $vals );
			$shape = self::storageShape( $orig, $mb, $acf );
			$out[] = array(
				'key'        => $key,
				'type'       => $info['type'],
				'typeSource' => $info['source'],
				'label'      => $info['label'],
				'mime'       => $info['mime'],
				'shape'      => $shape,
				'editable'   => self::isEditable( $info['type'], $shape, $orig, $vals, $mb, $acf ),
				'original'   => $orig,
				'values'     => $vals,
			);
		}
		return $out;
	}

	/**
	 * Resolve a key's type, source, human label and optional MIME hint (3-level cascade).
	 *
	 * @param array{type:string,label:string,mime:string,pinned?:bool,saved?:bool}|null $spec
	 * @param array<string,mixed>|null                                                  $mb
	 * @param array<string,mixed>|null                                                  $acf
	 * @param list<mixed>                                                               $original
	 * @param array<string,list<mixed>>                                                 $by_lang
	 * @return array{type:string,source:string,label:string,mime:string}
	 */
	public static function resolve( string $key, ?array $spec, ?array $mb, ?array $acf, array $original, array $by_lang = array() ): array {
		$type   = '';
		$source = 'heuristic';
		$label  = '';
		$mime   = '';

		if ( null !== $spec ) {
			if ( '' !== ( $spec['type'] ?? '' ) && in_array( $spec['type'], SiteOptions::LANG_META_TYPES, true ) ) {
				$type   = $spec['type'];
				$source = 'declared';
			}
			$label = (string) ( $spec['label'] ?? '' );
			$mime  = (string) ( $spec['mime'] ?? '' );
		}
		if ( null !== $mb ) {
			if ( '' === $label && is_string( $mb['name'] ?? null ) && '' !== trim( $mb['name'] ) ) {
				$label = trim( $mb['name'] );
			}
			$mb_type = self::metaboxType( is_scalar( $mb['type'] ?? null ) ? (string) $mb['type'] : '' );
			if ( '' === $type && '' !== $mb_type ) {
				$type   = $mb_type;
				$source = 'metabox';
			}
			if ( '' === $mime && is_string( $mb['mime_type'] ?? null ) && '' !== trim( $mb['mime_type'] ) ) {
				$mime = trim( $mb['mime_type'] );
			}
		}
		if ( null !== $acf ) {
			if ( '' === $label && is_string( $acf['label'] ?? null ) && '' !== trim( $acf['label'] ) ) {
				$label = trim( $acf['label'] );
			}
			$acf_type = self::ACF_TYPES[ is_scalar( $acf['type'] ?? null ) ? (string) $acf['type'] : '' ] ?? '';
			if ( '' === $type && '' !== $acf_type ) {
				$type   = $acf_type;
				$source = 'acf';
			}
			if ( '' === $mime && 'image' === ( $acf['type'] ?? '' ) ) {
				$mime = 'image';
			}
		}
		if ( '' === $type ) {
			$type = self::inferFromValues( $key, $original, $by_lang );
		}
		if ( '' === $mime && self::TYPE_ATTACHMENT === $type ) {
			$mime = self::mimeFromOriginal( $original );
		}
		if ( '' === $label ) {
			$label = self::humanize( $key );
		}
		return array( 'type' => $type, 'source' => $source, 'label' => $label, 'mime' => $mime );
	}

	/**
	 * Resolve a key's type and metadata for a given post (memoized per request).
	 *
	 * @param array<string,list<mixed>>                                                       $by_lang
	 * @param array<string,array{type:string,label:string,mime:string,pinned:bool,saved:bool}>|null $declared
	 * @return array{type:string,source:string,label:string,mime:string}
	 */
	public static function resolveForPost( string $key, ?\WP_Post $post, array $by_lang = array(), ?array $declared = null ): array {
		$pid       = $post instanceof \WP_Post ? $post->ID : 0;
		$cache_key = $pid . '|' . $key;
		if ( array() === $by_lang && isset( self::$resolved_cache[ $cache_key ] ) ) {
			return self::$resolved_cache[ $cache_key ];
		}
		$decl = $declared ?? PerLanguageMeta::declared();
		$spec = $decl[ $key ] ?? null;
		$mb   = $post instanceof \WP_Post ? ( FieldSources::metaboxFields( 'post', $post->ID )[ $key ] ?? null ) : null;
		$acf  = $post instanceof \WP_Post ? ( self::acfFieldsForPost( $post )[ $key ] ?? null ) : null;
		$orig = $post instanceof \WP_Post
			? array_values( (array) MetaReadGate::readingSource( static fn(): mixed => get_post_meta( $post->ID, $key, false ) ) )
			: array();
		$res  = self::resolve( $key, $spec, $mb, $acf, $orig, $by_lang );
		if ( array() === $by_lang ) {
			self::$resolved_cache[ $cache_key ] = $res;
		}
		return $res;
	}

	/**
	 * Pack a single sanitized value back into the post-meta list shape expected by PerLanguageMeta.
	 *
	 * @return list<mixed>
	 */
	public static function packValue( string $value, string $shape ): array {
		return 'array_list' === $shape ? array( array( $value ) ) : array( $value );
	}

	/**
	 * Extract the single display/edit scalar from a stored meta list, or '' when empty/complex.
	 *
	 * @param list<mixed> $values
	 */
	public static function scalarOf( array $values ): string {
		if ( 1 !== count( $values ) ) {
			return '';
		}
		$first = $values[0];
		if ( is_array( $first ) && 1 === count( $first ) && is_scalar( reset( $first ) ) ) {
			return (string) reset( $first );
		}
		return is_scalar( $first ) ? (string) $first : '';
	}

	/** Human-readable fallback label from a meta key (never raw underscores). */
	public static function humanize( string $key ): string {
		$clean = trim( (string) preg_replace( '/[_\-]+/', ' ', $key ) );
		return '' === $clean ? $key : ucfirst( $clean );
	}

	/** Map a Meta Box field type to a LangMeta type, or '' if text/unsupported. */
	public static function metaboxType( string $type ): string {
		if ( 'file_input' === $type || 'url' === $type || 'oembed' === $type ) {
			return self::TYPE_URL;
		}
		if ( in_array( $type, FieldSources::METABOX_ATTACHMENT_TYPES, true ) ) {
			return self::TYPE_ATTACHMENT;
		}
		if ( 'post' === $type ) {
			return self::TYPE_POST;
		}
		if ( in_array( $type, FieldSources::METABOX_NO_LANGUAGE_TYPES, true ) ) {
			return self::TYPE_TEXT;
		}
		return '';
	}

	/**
	 * @param list<mixed>               $original
	 * @param array<string,list<mixed>> $by_lang
	 */
	private static function inferFromValues( string $key, array $original, array $by_lang = array() ): string {
		$samples = array( self::scalarOf( $original ) );
		foreach ( $by_lang as $lang_vals ) {
			if ( is_array( $lang_vals ) ) {
				$samples[] = self::scalarOf( $lang_vals );
			}
		}
		foreach ( $samples as $sample ) {
			if ( '' === $sample ) {
				continue;
			}
			if ( ctype_digit( $sample ) && (int) $sample > 0 && function_exists( 'get_post' ) ) {
				$target = get_post( (int) $sample );
				if ( $target instanceof \WP_Post ) {
					return 'attachment' === $target->post_type ? self::TYPE_ATTACHMENT : self::TYPE_POST;
				}
			}
			if ( 1 === preg_match( '/^(https?:\/\/|\/|#)/i', $sample ) ) {
				return self::TYPE_URL;
			}
		}
		return self::guessFromKey( $key );
	}

	private static function guessFromKey( string $key ): string {
		return 1 === preg_match( '/(_url|_link|_href|^url)$/i', $key ) ? self::TYPE_URL : self::TYPE_TEXT;
	}

	/** @param list<mixed> $original */
	private static function mimeFromOriginal( array $original ): string {
		$first = self::scalarOf( $original );
		if ( '' === $first || ! ctype_digit( $first ) || ! function_exists( 'get_post_mime_type' ) ) {
			return '';
		}
		$mime = (string) get_post_mime_type( (int) $first );
		if ( str_starts_with( $mime, 'image/' ) ) {
			return 'image';
		}
		return $mime;
	}

	/**
	 * @param list<mixed>              $original
	 * @param array<string,mixed>|null $mb
	 * @param array<string,mixed>|null $acf
	 */
	private static function storageShape( array $original, ?array $mb, ?array $acf ): string {
		if ( 1 === count( $original ) && is_array( $original[0] ) ) {
			return 'array_list';
		}
		if ( null !== $acf && 'gallery' === ( $acf['type'] ?? '' ) ) {
			return 'array_list';
		}
		if ( null !== $mb && ! empty( $mb['multiple'] ) && 1 !== ( is_numeric( $mb['max_file_uploads'] ?? null ) ? (int) $mb['max_file_uploads'] : 0 ) ) {
			return 'rows';
		}
		return 'scalar';
	}

	/**
	 * @param list<mixed>                 $original
	 * @param array<string,list<mixed>>   $values
	 * @param array<string,mixed>|null    $mb
	 * @param array<string,mixed>|null    $acf
	 */
	private static function isEditable( string $type, string $shape, array $original, array $values, ?array $mb, ?array $acf ): bool {
		if ( self::TYPE_POST === $type ) {
			return false;
		}
		if ( count( $original ) > 1 || ( 1 === count( $original ) && is_array( $original[0] ) ) ) {
			return false;
		}
		if ( null !== $mb && ( 'group' === ( $mb['type'] ?? '' ) || ! empty( $mb['clone'] ) ) ) {
			return false;
		}
		if ( null !== $acf && ( 'gallery' === ( $acf['type'] ?? '' ) || 'link' === ( $acf['type'] ?? '' ) || ! empty( $acf['multiple'] ) ) ) {
			return false;
		}
		foreach ( $values as $lang_vals ) {
			if ( ! is_array( $lang_vals ) || count( $lang_vals ) > 1 || ( 1 === count( $lang_vals ) && is_array( $lang_vals[0] ) ) ) {
				return false;
			}
		}
		return 'array_list' !== $shape;
	}

	/** @param array<string,array{key:string,type:string,label:string,postTypes:list<string>,provider:string}> $found */
	private static function collectMetaBoxChoices( array &$found ): void {
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return;
		}
		$registry = rwmb_get_registry( 'field' );
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'get_by_object_type' ) ) {
			return;
		}
		$grouped = $registry->get_by_object_type( 'post' );
		foreach ( is_array( $grouped ) ? $grouped : array() as $post_type => $fields ) {
			foreach ( is_array( $fields ) ? $fields : array() as $key => $field ) {
				$key = (string) $key;
				if ( ! is_array( $field ) || '' === $key || str_starts_with( $key, '_' ) ) {
					continue;
				}
				$type = self::metaboxType( (string) ( $field['type'] ?? '' ) );
				if ( '' === $type || self::TYPE_TEXT === $type ) {
					continue;
				}
				$label = is_string( $field['name'] ?? null ) && '' !== trim( $field['name'] ) ? trim( $field['name'] ) : self::humanize( $key );
				if ( ! isset( $found[ $key ] ) ) {
					$found[ $key ] = array( 'key' => $key, 'type' => $type, 'label' => $label, 'postTypes' => array(), 'provider' => 'metabox' );
				}
				if ( is_string( $post_type ) && '' !== $post_type && ! in_array( $post_type, $found[ $key ]['postTypes'], true ) ) {
					$found[ $key ]['postTypes'][] = $post_type;
				}
			}
		}
	}

	/** @param array<string,array{key:string,type:string,label:string,postTypes:list<string>,provider:string}> $found */
	private static function collectAcfChoices( array &$found ): void {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return;
		}
		foreach ( (array) acf_get_field_groups() as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$pts = self::acfGroupPostTypes( $group );
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$key  = is_string( $field['name'] ?? null ) ? trim( $field['name'] ) : '';
				$type = self::ACF_TYPES[ (string) ( $field['type'] ?? '' ) ] ?? '';
				if ( '' === $key || str_starts_with( $key, '_' ) || '' === $type || self::TYPE_TEXT === $type ) {
					continue;
				}
				$label = is_string( $field['label'] ?? null ) && '' !== trim( $field['label'] ) ? trim( $field['label'] ) : self::humanize( $key );
				if ( ! isset( $found[ $key ] ) ) {
					$found[ $key ] = array( 'key' => $key, 'type' => $type, 'label' => $label, 'postTypes' => array(), 'provider' => 'acf' );
				}
				foreach ( $pts as $pt ) {
					if ( ! in_array( $pt, $found[ $key ]['postTypes'], true ) ) {
						$found[ $key ]['postTypes'][] = $pt;
					}
				}
			}
		}
	}

	/**
	 * @param array<string,mixed> $group
	 * @return list<string>
	 */
	private static function acfGroupPostTypes( array $group ): array {
		$pts = array();
		foreach ( (array) ( $group['location'] ?? array() ) as $or ) {
			foreach ( (array) $or as $rule ) {
				if ( is_array( $rule ) && 'post_type' === ( $rule['param'] ?? '' ) && '==' === ( $rule['operator'] ?? '' ) && is_string( $rule['value'] ?? null ) ) {
					$pts[] = $rule['value'];
				}
			}
		}
		return array_values( array_unique( $pts ) );
	}

	/** @return array<string,array<string,mixed>> */
	private static function acfFieldsForPost( \WP_Post $post ): array {
		if ( isset( self::$acf_cache[ $post->ID ] ) ) {
			return self::$acf_cache[ $post->ID ];
		}
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return self::$acf_cache[ $post->ID ] = array();
		}
		$out = array();
		foreach ( (array) acf_get_field_groups( array( 'post_id' => $post->ID, 'post_type' => $post->post_type ) ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				if ( is_array( $field ) && is_string( $field['name'] ?? null ) && '' !== $field['name'] ) {
					$out[ $field['name'] ] = $field;
				}
			}
		}
		return self::$acf_cache[ $post->ID ] = $out;
	}
}
