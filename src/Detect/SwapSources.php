<?php
/**
 * Where the role swap's writers read from: storage, in the shape and by the same read their reader
 * counterpart uses (fields: FieldSources; seo: the SEO descriptors, pinned at source so a translated
 * request never hands back a translation; attributes: `_product_attributes`; bricks: Documents::nodes()'
 * metas). An SEO key is writable by its shape, so there is no second table to keep in step (L17783).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Admin\PostMetabox;
use ZeroLingua\Bricks\Components as BricksComponents;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Elementor\Documents as ElementorDocuments;
use ZeroLingua\Frontend\DynamicFields;
use ZeroLingua\Frontend\FieldSources;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WooAttributes;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Seo\MetaTemplateTranslator;
use ZeroLingua\Seo\SeoPlugin;
use ZeroLingua\Translate\PrintedSet;
use ZeroLingua\Translate\Status;

final class SwapSources {

	/**
	 * The custom fields of a post, exactly as Frontend\DynamicFields::collectObject() reads them.
	 *
	 * @return array<string,mixed>
	 */
	public static function fieldsOfPost( int $post_id ): array {
		return $post_id > 0 ? FieldSources::forPost( $post_id, BricksDocuments::active() ) : array();
	}

	/**
	 * The same for a term.
	 *
	 * @return array<string,mixed>
	 */
	public static function fieldsOfTerm( int $term_id ): array {
		return $term_id > 0 ? FieldSources::forTerm( $term_id, BricksDocuments::active() ) : array();
	}

	/**
	 * What each field is, as the field plugins declare it: Meta Box groups, clones and leaf types
	 * (FieldSources::metaboxFields()), and ACF field types via the `_<key>` reference row.
	 *
	 * @return array{metabox:array<string,array<string,mixed>>,acf:array<string,string>}
	 */
	public static function fieldSchema( string $type, int $id ): array {
		return array(
			'metabox' => self::metaboxSchema( $type, $id ),
			'acf'     => self::acfSchema( $type, $id ),
		);
	}

	/** @return array<string,array<string,mixed>> */
	private static function metaboxSchema( string $type, int $id ): array {
		$out = array();
		foreach ( $id > 0 ? FieldSources::metaboxFields( $type, $id ) : array() as $key => $field ) {
			$out[ (string) $key ] = self::metaboxField( $field );
		}
		return $out;
	}

	/**
	 * @param array<mixed> $field
	 * @return array<string,mixed>
	 */
	private static function metaboxField( array $field ): array {
		$out = array(
			'type'     => isset( $field['type'] ) && is_scalar( $field['type'] ) ? (string) $field['type'] : '',
			'clone'    => ! empty( $field['clone'] ),
			'multiple' => ! empty( $field['clone_as_multiple'] ),
		);
		if ( 'group' === $out['type'] ) {
			$out['fields'] = array();
			foreach ( (array) ( $field['fields'] ?? array() ) as $sub ) {
				if ( is_array( $sub ) && isset( $sub['id'] ) && is_scalar( $sub['id'] ) ) {
					$out['fields'][ (string) $sub['id'] ] = self::metaboxField( $sub );
				}
			}
		}
		return $out;
	}

	/** @return array<string,string> meta key => ACF field type */
	private static function acfSchema( string $type, int $id ): array {
		if ( $id <= 0 || ! function_exists( 'acf_get_field' ) || ! function_exists( 'get_metadata' ) ) {
			return array();
		}
		$meta = get_metadata( $type, $id );
		if ( ! is_array( $meta ) ) {
			return array();
		}
		$out  = array();
		foreach ( array_keys( $meta ) as $key ) {
			$ref = ( (array) ( $meta[ '_' . $key ] ?? array() ) )[0] ?? '';
			if ( ! is_string( $ref ) || ! str_starts_with( $ref, 'field_' ) ) {
				continue;
			}
			$field = acf_get_field( $ref );
			if ( is_array( $field ) && is_string( $field['type'] ?? null ) ) {
				$out[ (string) $key ] = $field['type'];
			}
		}
		return $out;
	}

	/**
	 * The field rows the swap may write (the `meta` namespace, SwapWriter::FIELD_NAMESPACE), one metadata read:
	 * what the plan's fingerprint uses, being cheap and holding only strings (ACF can hand back objects).
	 *
	 * @return array<string,mixed>
	 */
	public static function fieldRows( string $type, int $id ): array {
		if ( $id <= 0 || ! function_exists( 'get_metadata' ) ) {
			return array();
		}
		$meta = get_metadata( $type, $id );
		return FieldSources::flatten( array_diff_key( is_array( $meta ) ? $meta : array(), array_flip( self::DERIVED_META ) ) );
	}

	/**
	 * Meta rewritten with nobody editing the object: the field stamp and its fingerprint (DynamicFields, on a
	 * render), the loops' walk (Admin\LoopShown) and WordPress' `_edit_lock` (opening the editor).
	 */
	public const DERIVED_META = array( DynamicFields::HASHES_META, DynamicFields::PRINT_META, Status::SHOWN_META, Status::SHOWN_BY_META, PrintedSet::META, '_edit_lock', '_elementor_element_cache', '_elementor_css' );

	/**
	 * The SEO rows the swap may write, and every SEO text the post owns with a name for it.
	 *
	 * @return array{leaves:array<string,mixed>,owned:array<string,string>}
	 */
	public static function seoOf( int $post_id, Status $status ): array {
		$owned = array();
		foreach ( $status->seoRoles( $post_id ) as $hash => $role ) {
			$owner                   = (string) ( $role['owner'] ?? '' );
			$owned[ (string) $hash ] = ( '' === $owner ? 'this plugin\'s own field' : $owner ) . ' (' . (string) ( $role['role'] ?? '' ) . ')';
		}
		return array(
			'leaves' => self::seoLeaves( $post_id ),
			'owned'  => $owned,
		);
	}

	/**
	 * The SEO rows the swap may write — a row whose stored value is the template, and a row that is an array of
	 * several (Slim SEO, Bricks page settings), whose owned sub-keys the writer swaps.
	 *
	 * @return array<string,mixed>
	 */
	public static function seoLeaves( int $post_id ): array {
		$leaves = MetaTemplateTranslator::readingSource(
			static function () use ( $post_id ): array {
				$out = array();
				foreach ( self::seoKeys() as $key ) {
					$value = get_post_meta( $post_id, $key, true );
					if ( ( is_string( $value ) && '' !== $value ) || ( is_array( $value ) && array() !== $value ) ) {
						$out[ $key ] = $value;
					}
				}
				return $out;
			}
		);
		return $leaves;
	}

	/**
	 * Every flat per-post SEO key this engine knows: our own two first, then each descriptor's declared
	 * `metaKeys`.
	 *
	 * @return list<string>
	 */
	public static function seoKeys(): array {
		$keys = array( PostMetabox::SEO_TITLE, PostMetabox::SEO_DESC );
		foreach ( SeoPlugin::all() as $plugin ) {
			foreach ( $plugin->metaKeys as $key ) {
				$keys[] = (string) $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * A product's stored custom attributes, and whether any variation refers to them.
	 *
	 * @return array{meta:array<mixed>,variations:bool}
	 */
	public static function attributesOf( object $post ): array {
		$id = (int) ( $post->ID ?? 0 );
		if ( 'product' !== (string) ( $post->post_type ?? '' ) || $id <= 0 ) {
			return array(
				'meta'       => array(),
				'variations' => false,
			);
		}
		return array(
			'meta'       => self::attributeMeta( $post ),
			'variations' => self::hasVariations( $id ),
		);
	}

	/**
	 * The stored `_product_attributes` blob alone — what the fingerprint asks for, without the
	 * query that answers «has this product variations».
	 *
	 * @return array<mixed>
	 */
	public static function attributeMeta( object $post ): array {
		$id = (int) ( $post->ID ?? 0 );
		if ( 'product' !== (string) ( $post->post_type ?? '' ) || $id <= 0 ) {
			return array();
		}
		$meta = get_post_meta( $id, WooAttributes::META, true );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * The Bricks trees this post stores, meta key => tree.
	 *
	 * @return array<string,array<mixed>>
	 */
	public static function bricksTrees( int $post_id ): array {
		$out = array();
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return $out;
		}
		foreach ( array( BricksDocuments::META_CONTENT, BricksDocuments::META_HEADER, BricksDocuments::META_FOOTER ) as $key ) {
			$tree = get_post_meta( $post_id, $key, true );
			if ( is_array( $tree ) ) {
				$out[ $key ] = $tree;
			}
		}
		return $out;
	}

	/** Raw `_elementor_data` string as stored ('' when absent), for fingerprints and undo snapshots. */
	public static function elementorRaw( int $post_id ): string {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		$raw = get_post_meta( $post_id, ElementorDocuments::META_DATA, true );
		return is_string( $raw ) ? $raw : ( is_array( $raw ) ? (string) wp_json_encode( $raw ) : '' );
	}

	/**
	 * Decoded `_elementor_data` tree for a post, or [] when empty, invalid, or a Kit.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function elementorTree( int $post_id ): array {
		return ElementorDocuments::tree( $post_id );
	}

	/**
	 * What a page shows and does not own, described for the person deciding the swap: a Bricks component
	 * (its text, how many posts place it, what the detector reads it as) or a template (which swaps on its
	 * own as a `p`). Never a reason to refuse, never passed over in silence (L17888).
	 *
	 * @param list<array{kind:string,id:string}> $shared SwapWriter::bricks()['shared']
	 * @return list<array{kind:string,id:string,title:string,texts:list<string>,pages:int,language:string,level:string}>
	 */
	public static function shared( array $shared ): array {
		$out = array();
		foreach ( $shared as $item ) {
			$kind = (string) ( $item['kind'] ?? '' );
			$id   = (string) ( $item['id'] ?? '' );
			$row  = array(
				'kind'     => $kind,
				'id'       => $id,
				'title'    => '',
				'texts'    => array(),
				'pages'    => 0,
				'language' => '',
				'level'    => 'none',
			);
			if ( 'template' === $kind ) {
				$raw_title    = function_exists( 'get_post_field' ) ? get_post_field( 'post_title', (int) $id ) : '';
				$row['title'] = is_scalar( $raw_title ) ? (string) $raw_title : '';
			} elseif ( 'component' === $kind ) {
				$row['texts'] = BricksComponents::stringsOf( $id );
				$row['pages'] = self::placements( $id );
				if ( array() !== $row['texts'] ) {
					$verdict         = ( new Detector() )->detect( $row['texts'] );
					$row['language'] = (string) ( $verdict['language'] ?? '' );
					$row['level']    = (string) ( $verdict['level'] ?? 'none' );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/** How many PUBLISHED posts place this component in one of their Bricks trees. */
	private static function placements( string $cid ): int {
		global $wpdb;
		if ( '' === $cid ) {
			return 0;
		}
		$keys = array( BricksDocuments::META_CONTENT, BricksDocuments::META_HEADER, BricksDocuments::META_FOOTER );
		// phpcs:disable WordPress.DB -- table names and a placeholder list, every value prepared.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT pm.post_id ) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_status = 'publish' AND pm.meta_key IN (%s, %s, %s) AND pm.meta_value LIKE %s",
				...array_merge( $keys, array( '%' . $wpdb->esc_like( '"' . $cid . '"' ) . '%' ) )
			)
		);
		// phpcs:enable WordPress.DB
	}

	/* ------------------------------------------------------------------- terms == */

	/**
	 * A term as stored — `WP_Term::get_instance()`, which is `get_term()` minus its filters and therefore minus
	 * Frontend\TaxonomyTranslator::term().
	 */
	public static function term( int $term_id ): ?\WP_Term {
		if ( $term_id <= 0 || ! class_exists( '\WP_Term' ) ) {
			return null;
		}
		$term = \WP_Term::get_instance( $term_id );
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * What a term owns, the sibling of Status::postHashes(), read from its collectors' stamps (the name's hash,
	 * the description's, one per field): TaxonomyTranslator::stringsFor() persists, and a plan is a read.
	 *
	 * @return list<string>
	 */
	public static function termHashes( \WP_Term $term ): array {
		if ( ! function_exists( 'get_term_meta' ) ) {
			return array();
		}
		$out  = array();
		$name = get_term_meta( $term->term_id, TermRoutesCollector::NAME_HASH_META, true );
		foreach ( array( $name, get_term_meta( $term->term_id, TaxonomyTranslator::DESC_HASH_META, true ) ) as $hash ) {
			if ( is_string( $hash ) && '' !== $hash ) {
				$out[] = $hash;
			}
		}
		foreach ( (array) get_term_meta( $term->term_id, TaxonomyTranslator::STRINGS_META ) as $hash ) {
			if ( is_string( $hash ) && '' !== $hash ) {
				$out[] = $hash;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Has this product any variation at all? Asked of WordPress rather than of WooCommerce so the answer does not
	 * depend on the shop being loaded: a variation is a post, `product_variation`, whose parent is the product.
	 */
	private static function hasVariations( int $post_id ): bool {
		if ( ! function_exists( 'get_children' ) ) {
			return false;
		}
		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'product_variation',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		return is_array( $children ) && array() !== $children;
	}
}
