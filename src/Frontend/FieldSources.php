<?php
/**
 * An object's custom fields, read from STORAGE in the shape Etch hands its dynamic-data filter (`meta`, `acf`
 * formatted, `metabox`), so a site without Etch owns the same field strings.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

final class FieldSources {

	/**
	 * Meta Box types whose stored value is a key and whose printed value is a label
	 * (Meta Box 5.14 choice bases; `input_list` is the base of radio/checkbox_list).
	 * `button`, `custom_html`, `divider`, `heading` store nothing and are in no list.
	 */
	public const METABOX_CHOICE_TYPES = array( 'select', 'select_advanced', 'select_tree', 'radio', 'checkbox_list', 'input_list', 'button_group', 'image_select', 'autocomplete' );

	/*
	 * Meta Box types whose value is no text of the object's, excluded by TYPE (the Extractor cannot
	 * tell MIME types, colours or dates by shape). Of a choice only the label is collected, never the
	 * stored key (L25883). Detect\SwapWriter sets all three groups aside: keep in step. Kept as text
	 * (Meta Box 5.14): text-like inputs, wysiwyg, text_list, key_value, `link` for its title only.
	 */

	/**
	 * THE ATTACHMENT'S, NOT THE OBJECT'S. Stored as attachment ids or a file URL, and rwmb_get_value() EXPANDS
	 * them (file info, metadata, EXIF, alt, caption).
	 */
	public const METABOX_ATTACHMENT_TYPES = array( 'file', 'file_advanced', 'file_upload', 'file_input', 'image', 'image_advanced', 'image_upload', 'plupload_image', 'single_image', 'video', 'media' );

	/**
	 * No language at all: numbers, colours, booleans, dates (localizing one is a formatter's job), URLs,
	 * password hashes, coordinates and keys, and related-object ids (the name is that object's row).
	 */
	public const METABOX_NO_LANGUAGE_TYPES = array(
		'number', 'range', 'slider', 'date', 'datetime', 'time', 'color', 'checkbox', 'switch',
		'email', 'url', 'oembed', 'hidden', 'password', 'map', 'osm', 'background', 'icon', 'sidebar',
		'post', 'taxonomy', 'taxonomy_advanced', 'user',
	);

	/**
	 * A text type whose value is an ARRAY with one text in it. `link` keeps only `title`:
	 * a `target` of `_blank` would otherwise be owned by every post with such a link.
	 */
	private const METABOX_TEXT_KEYS = array( 'link' => array( 'title' ) );

	/** ACF's choice types: what each stores is a key, its label lives in `choices`. */
	private const ACF_CHOICE_TYPES = array( 'select', 'radio', 'checkbox', 'button_group' );

	/** Does a Meta Box field of this type hold no text of the object's? */
	public static function metaboxNotText( string $type ): bool {
		return in_array( $type, self::METABOX_ATTACHMENT_TYPES, true ) || in_array( $type, self::METABOX_NO_LANGUAGE_TYPES, true );
	}

	/**
	 * The same decision by one field's id (`$parent` names its group, at any depth), using the object's OWN Meta
	 * Box definitions.
	 *
	 * @param string $type post | term | user | option
	 */
	public static function metaboxFieldNotText( string $type, int $id, string $field_id, string $parent = '' ): bool {
		$fields = 'option' === $type ? self::metaboxFields( 'setting', 0 ) : self::metaboxFields( $type, $id );
		if ( '' !== $parent ) {
			$fields = self::groupFields( $fields, $parent );
		}
		$field_type = $fields[ $field_id ]['type'] ?? '';
		return self::metaboxNotText( is_scalar( $field_type ) ? (string) $field_type : '' );
	}

	/**
	 * @return array<string,mixed> Etch-shaped: `meta`, `acf`, `metabox` (each only when present).
	 */
	public static function forPost( int $post_id, bool $choice_labels = false ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		$data = array( 'meta' => self::flatten( self::rawMeta( 'post', $post_id ) ) );
		$acf  = self::acf( $post_id );
		if ( array() !== $acf ) {
			$data['acf'] = $acf;
		}
		$metabox = self::metabox( 'post', $post_id, $choice_labels );
		if ( array() !== $metabox ) {
			$data['metabox'] = $metabox;
		}
		return $data;
	}

	/** @return array<string,mixed> */
	public static function forTerm( int $term_id, bool $choice_labels = false ): array {
		if ( $term_id <= 0 ) {
			return array();
		}
		$data = array( 'meta' => self::flatten( self::rawMeta( 'term', $term_id ) ) );
		$term = function_exists( 'get_term' ) ? get_term( $term_id ) : null;
		$acf  = ( is_object( $term ) && isset( $term->taxonomy ) ) ? self::acf( $term->taxonomy . '_' . $term_id ) : array();
		if ( array() !== $acf ) {
			$data['acf'] = $acf;
		}
		$metabox = self::metabox( 'term', $term_id, $choice_labels );
		if ( array() !== $metabox ) {
			$data['metabox'] = $metabox;
		}
		return $data;
	}

	/** @return array<string,mixed> */
	public static function forUser( int $user_id, bool $choice_labels = false ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$data = array( 'meta' => self::flatten( self::rawMeta( 'user', $user_id ) ) );
		$acf  = self::acf( 'user_' . $user_id );
		if ( array() !== $acf ) {
			$data['acf'] = $acf;
		}
		$metabox = self::metabox( 'user', $user_id, $choice_labels );
		if ( array() !== $metabox ) {
			$data['metabox'] = $metabox;
		}
		return $data;
	}

	/**
	 * Etch's rule for `meta`, verbatim (DynamicData.php): a single stored value is unwrapped, a multi-value key
	 * stays a list, anything else is ''.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	public static function flatten( array $meta ): array {
		$flat = array();
		foreach ( $meta as $key => $value ) {
			if ( is_array( $value ) ) {
				$flat[ (string) $key ] = 1 === count( $value ) ? (string) reset( $value ) : array_map( 'strval', array_values( $value ) );
			} elseif ( is_string( $value ) ) {
				$flat[ (string) $key ] = $value;
			} else {
				$flat[ (string) $key ] = '';
			}
		}
		return $flat;
	}

	/** @return array<string,mixed> */
	private static function rawMeta( string $type, int $id ): array {
		if ( ! function_exists( 'get_metadata' ) ) {
			return array();
		}
		$meta = get_metadata( $type, $id );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * ACF, formatted — the same call Etch's ACFData trait makes. String leaves are what
	 * the walker takes; the rest is ignored by shape.
	 *
	 * @param int|string $acf_id A post id, `user_N`, `<taxonomy>_N` or `option`.
	 * @return array<string,mixed>
	 */
	private static function acf( $acf_id ): array {
		if ( ! function_exists( 'get_fields' ) ) {
			return array();
		}
		$fields = get_fields( $acf_id );
		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Meta Box through its own API, as Etch's adapter walks it, over metaboxFields().
	 *
	 * @return array<string,mixed>
	 */
	private static function metabox( string $object_type, int $id, bool $choice_labels, bool $every_type = false ): array {
		if ( ! function_exists( 'rwmb_get_value' ) ) {
			return array();
		}
		$fields = self::metaboxFields( $object_type, $id );
		$out    = array();
		foreach ( $fields as $key => $field ) {
			if ( ! isset( $field['type'] ) || ! is_scalar( $field['type'] ) ) {
				continue;
			}
			$type = (string) $field['type'];
			if ( ! $every_type && self::metaboxNotText( $type ) ) {
				continue;
			}
			$value = rwmb_get_value( $key, array( 'object_type' => $object_type ), $id );
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			$out[ $key ] = $value;
			if ( $choice_labels && in_array( $type, self::METABOX_CHOICE_TYPES, true ) && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
				$options = self::choiceLabels( $field['options'] );
				$labels  = array();
				foreach ( (array) $value as $v ) {
					if ( is_scalar( $v ) && isset( $options[ (string) $v ] ) ) {
						$labels[] = $options[ (string) $v ];
					}
				}
				if ( array() !== $labels ) {
						// A sibling leaf, not a replacement: the key stays where Etch keeps it.
					$out[ $key . ':label' ] = 1 === count( $labels ) ? $labels[0] : $labels;
				}
			}
		}
		if ( $every_type ) {
			return $out;
		}
		$clean = array();
		foreach ( self::textOnly( $out, $fields ) as $k => $v ) {
			$clean[ (string) $k ] = $v;
		}
		return $clean;
	}

	/**
	 * A post's Meta Box fields of every type, as each reader that may have stamped them holds them (Etch's
	 * adapter, asked rather than re-derived; Meta Box's own read), for DynamicFields::forgetWhatNoFieldOwns().
	 *
	 * @return array<string,\Closure():array<string,mixed>> reader => its `metabox` namespace, in the order worth asking
	 */
	public static function metaboxEveryType( \WP_Post $post ): array {
		$readers = array();
		$etch    = '\Etch\Adapters\MetaBoxDataAdapter';
		if ( class_exists( $etch ) && method_exists( $etch, 'get_data_for_post' ) && ! \ZeroLingua\Builders\Probe::off( 'etch-metabox' ) ) {
			$readers['etch'] = static function () use ( $etch, $post ): array {
				try {
					return (array) ( new $etch() )->get_data_for_post( $post );
				} catch ( \Throwable $e ) {
					return array(); // Meta Box's own read still answers.
				}
			};
		}
		$readers['metabox'] = static fn(): array => self::metabox( 'post', $post->ID, false, true );
		return $readers;
	}

	/**
	 * A choice's options as key => label, read as RWMB_Choice_Field::transform_options()
	 * does: `key => label`, or a list of `value`/`label`/`parent` arrays (select_tree).
	 *
	 * @param array<int|string,mixed> $options
	 * @return array<string,string>
	 */
	private static function choiceLabels( array $options ): array {
		$labels = array();
		foreach ( $options as $key => $option ) {
			if ( is_array( $option ) ) {
				if ( isset( $option['value'], $option['label'] ) && is_scalar( $option['value'] ) && is_string( $option['label'] ) ) {
					$labels[ (string) $option['value'] ] = $option['label'];
				}
			} elseif ( is_string( $option ) ) {
				$labels[ (string) $key ] = $option;
			}
		}
		return $labels;
	}

	/**
	 * An Etch-shaped array with every no-text Meta Box field taken out of `metabox` and `meta`, plus a choice's
	 * stored key (Meta Box, or ACF by its reference), so both doors own the same set.
	 *
	 * @param array<string,mixed> $data
	 * @param string              $type post | term | user | option
	 * @return array<string,mixed>
	 */
	public static function textOnlyFields( array $data, string $type, int $id ): array {
		if ( 'option' === $type ) {
			if ( isset( $data['metabox'] ) && is_array( $data['metabox'] ) ) {
				$fields = self::metaboxFields( 'setting', 0 );
				foreach ( $data['metabox'] as $page => $values ) {
					if ( is_array( $values ) ) {
						$data['metabox'][ $page ] = self::textOnly( $values, $fields );
					}
				}
			}
			if ( isset( $data['acf'] ) && is_array( $data['acf'] ) ) {
				$refs        = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
				$data['acf'] = self::stripFormattedAcfWysiwyg( $data['acf'], $refs, '', true );
			}
			return $data;
		}
		$fields = self::metaboxFields( $type, $id );
		if ( isset( $data['metabox'] ) && is_array( $data['metabox'] ) && array() !== $fields ) {
			$data['metabox'] = self::textOnly( $data['metabox'], $fields );
		}
		$refs = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
		foreach ( array( 'meta', 'acf' ) as $ns ) {
			if ( ! isset( $data[ $ns ] ) || ! is_array( $data[ $ns ] ) ) {
				continue;
			}
			$bucket = $data[ $ns ];
			foreach ( $bucket as $key => $value ) {
				$acf = self::acfChoice( $refs[ '_' . $key ] ?? null );
				if ( 'acf' === $ns && null !== $acf && 'value' !== ( $acf['return_format'] ?? 'value' ) ) {
					// Formatted as the label (`label`), or as both (`array`): the label stays.
					$bucket[ $key ] = is_array( $value ) ? ( $value['label'] ?? array_column( $value, 'label' ) ) : $value;
				} elseif ( null !== $acf || ( 'meta' === $ns && self::keyNotText( is_scalar( $fields[ $key ]['type'] ?? null ) ? (string) $fields[ $key ]['type'] : '' ) ) ) {
					unset( $bucket[ $key ] );
				}
			}
			$data[ $ns ] = $bucket;
		}
		if ( isset( $data['acf'] ) && is_array( $data['acf'] ) && array() !== $refs ) {
			$data['acf'] = self::stripFormattedAcfWysiwyg( $data['acf'], $refs );
		}
		return $data;
	}

	/**
	 * The same decision over RAW META (get_term_meta( $id ) shape: key => stored values), for TaxonomyTranslator
	 * via Translate\MetaStrings, which unserializes and takes every string leaf.
	 *
	 * @param array<string,mixed> $meta key => list of stored values
	 * @param string              $type post | term | user
	 * @return array<string,mixed>
	 */
	public static function textOnlyMeta( array $meta, string $type, int $id ): array {
		$fields = self::metaboxFields( $type, $id );
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( null !== self::acfChoice( ( (array) ( $meta[ '_' . $key ] ?? array() ) )[0] ?? null ) ) {
				unset( $meta[ $key ] );
				continue;
			}
			if ( ! isset( $fields[ $key ] ) ) {
				continue;
			}
			$kept = array();
			foreach ( (array) $values as $stored ) {
				$decided = self::textOnly( array( $key => is_string( $stored ) ? maybe_unserialize( $stored ) : $stored ), $fields );
				if ( array_key_exists( $key, $decided ) ) {
					$kept[] = $decided[ $key ];
				}
			}
			if ( array() === $kept ) {
				unset( $meta[ $key ] );
			} else {
				$meta[ $key ] = $kept;
			}
		}
		return $meta;
	}

	/**
	 * The Meta Box fields that apply to an object, id => definition: those registered under its OWN post type,
	 * taxonomy or `user` — the definitions rwmb_get_value() reads it with.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function metaboxFields( string $object_type, int $id ): array {
		if ( ! function_exists( 'rwmb_get_registry' ) ) {
			return array();
		}
		$registry = rwmb_get_registry( 'field' );
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'get_by_object_type' ) ) {
			return array();
		}
		$grouped = $registry->get_by_object_type( $object_type );
		if ( ! is_array( $grouped ) ) {
			return array();
		}
		$own = '';
		if ( 'post' === $object_type && function_exists( 'get_post_type' ) ) {
			$own = (string) get_post_type( $id );
		} elseif ( 'term' === $object_type && function_exists( 'get_term' ) ) {
			$term = get_term( $id );
			$own  = is_object( $term ) && isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
		} elseif ( 'user' === $object_type ) {
			$own = 'user';
		}
		if ( '' !== $own ) {
			$grouped = array( $grouped[ $own ] ?? array() );
		}
		$fields = array();
		foreach ( $grouped as $group ) {
			if ( is_array( $group ) ) {
				foreach ( $group as $key => $field ) {
					if ( is_array( $field ) ) {
						$fields[ (string) $key ] = $field;
					}
				}
			}
		}
		return $fields;
	}

	/**
	 * Walk values against their definitions: no-text types and a choice's key dropped, a group walked with its
	 * sub-fields, a METABOX_TEXT_KEYS type cut to its text keys.
	 *
	 * @param array<string|int,mixed>           $values
	 * @param array<string,array<string,mixed>> $fields id => definition
	 * @return array<string|int,mixed>
	 */
	private static function textOnly( array $values, array $fields ): array {
		foreach ( $values as $key => $value ) {
			if ( is_int( $key ) ) {
				if ( is_array( $value ) ) {
					$values[ $key ] = self::textOnly( $value, $fields );
				}
				continue;
			}
			$raw_type = $fields[ $key ]['type'] ?? '';
			$type     = is_scalar( $raw_type ) ? (string) $raw_type : '';
			if ( self::keyNotText( $type ) ) {
				unset( $values[ $key ] );
			} elseif ( 'group' === $type && is_array( $value ) ) {
				$values[ $key ] = self::textOnly( $value, self::subFields( $fields[ $key ] ) );
			} elseif ( isset( self::METABOX_TEXT_KEYS[ $type ] ) && is_array( $value ) ) {
				$values[ $key ] = self::keysOnly( $value, self::METABOX_TEXT_KEYS[ $type ] );
			}
		}
		return $values;
	}

	/** What a Meta Box field of this type stores is no text of the object's: no-text types, and a choice's key. */
	private static function keyNotText( string $type ): bool {
		return self::metaboxNotText( $type ) || in_array( $type, self::METABOX_CHOICE_TYPES, true );
	}

	/**
	 * The ACF choice field a `_<name>` reference (what ACF stores beside each value) names, or
	 * null: its stored value is a key, never the object's text. An option page has no reference.
	 *
	 * @param mixed $reference
	 * @return array<string,mixed>|null
	 */
	private static function acfChoice( $reference ): ?array {
		if ( ! is_string( $reference ) || ! str_starts_with( $reference, 'field_' ) || ! function_exists( 'acf_get_field' ) ) {
			return null;
		}
		$field = acf_get_field( $reference );
		return is_array( $field ) && in_array( $field['type'] ?? '', self::ACF_CHOICE_TYPES, true ) ? $field : null;
	}

	/**
	 * @param array<string|int,mixed> $acf
	 * @param array<string,mixed>     $refs
	 * @return array<string|int,mixed>
	 */
	private static function stripFormattedAcfWysiwyg( array $acf, array $refs, string $prefix = '', bool $from_options = false ): array {
		foreach ( $acf as $key => $value ) {
			$meta_key = '' === $prefix ? (string) $key : $prefix . '_' . $key;
			if ( is_array( $value ) ) {
				$acf[ $key ] = self::stripFormattedAcfWysiwyg( $value, $refs, $meta_key, $from_options );
				continue;
			}
			$in_refs = isset( $refs[ $meta_key ] ) || ( $from_options && isset( $refs[ 'options_' . $meta_key ] ) );
			$raw     = $refs[ $meta_key ] ?? ( $from_options ? ( $refs[ 'options_' . $meta_key ] ?? null ) : null );
			$ref     = $refs[ '_' . $meta_key ] ?? ( $from_options ? ( $refs[ '_options_' . $meta_key ] ?? null ) : null );
			if ( $from_options && ( null === $raw || null === $ref ) && function_exists( 'get_option' ) ) {
				$raw ??= get_option( 'options_' . $meta_key, null );
				$ref ??= get_option( '_options_' . $meta_key, null );
			}
			if ( is_string( $value ) && is_string( $raw ) && '' !== trim( $raw ) && self::isAcfWysiwyg( $ref, $raw, $value ) ) {
				if ( $in_refs ) {
					unset( $acf[ $key ] );
				} else {
					$acf[ $key ] = $raw;
				}
			}
		}
		return $acf;
	}

	/**
	 * @param mixed $reference
	 */
	private static function isAcfWysiwyg( $reference, string $raw, string $formatted ): bool {
		if ( ! is_string( $reference ) || ! str_starts_with( $reference, 'field_' ) || $formatted === $raw ) {
			return false;
		}
		if ( function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( $reference );
			if ( is_array( $field ) && isset( $field['type'] ) ) {
				return 'wysiwyg' === $field['type'];
			}
		}
		return false !== strpos( $formatted, '<' ) && ( false !== stripos( $formatted, '</p>' ) ? false === stripos( $raw, '</p>' ) : $formatted !== $raw );
	}

	/**
	 * A group's sub-fields, id => definition.
	 *
	 * @param array<string,mixed> $group
	 * @return array<string,array<string,mixed>>
	 */
	private static function subFields( array $group ): array {
		$subs = array();
		foreach ( (array) ( $group['fields'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && isset( $sub['id'] ) && is_scalar( $sub['id'] ) ) {
				$subs[ (string) $sub['id'] ] = $sub;
			}
		}
		return $subs;
	}

	/**
	 * The sub-fields of the group `$parent`, looked for at any depth: Bricks names a
	 * sub-field's tag by its immediate group only (provider-metabox.php, register_tag()).
	 *
	 * @param array<string,array<string,mixed>> $fields id => definition
	 * @return array<string,array<string,mixed>>
	 */
	private static function groupFields( array $fields, string $parent ): array {
		foreach ( $fields as $key => $field ) {
			if ( 'group' !== ( $field['type'] ?? '' ) ) {
				continue;
			}
			$subs  = self::subFields( $field );
			$found = (string) $key === $parent ? $subs : self::groupFields( $subs, $parent );
			if ( array() !== $found ) {
				return $found;
			}
		}
		return array();
	}

	/**
	 * @param array<string|int,mixed> $value one value, or a clone's list of them
	 * @param array<int,string>       $keep
	 * @return array<string|int,mixed>
	 */
	private static function keysOnly( array $value, array $keep ): array {
		if ( array_is_list( $value ) ) {
			return array_map( static fn( $one ) => is_array( $one ) ? self::keysOnly( $one, $keep ) : $one, $value );
		}
		return array_intersect_key( $value, array_fill_keys( $keep, true ) );
	}
}
