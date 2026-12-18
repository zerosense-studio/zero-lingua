<?php
/**
 * WPML dry-run reference scanner: order lines, id-holding meta columns, structured meta, Elementor templates and options.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

final class PlanReferences {

	/**
	 * Every stored reference to a copy that would outlive the copy.
	 *
	 * @param Source                             $wpml
	 * @param array<string,array<int,int>>       $aliases
	 * @param array<string,array<int,string>>    $alias_types
	 * @param array{order:array<string,string>,post:array<string,string>} $id_columns out-param
	 * @return array<string,mixed>
	 */
	public static function scan( Source $wpml, array $aliases, array $alias_types, array &$id_columns ): array {
		global $wpdb;
		$posts = $aliases['post'] ?? array();
		$terms = $aliases['term'] ?? array();
		$out   = array();

		// Order lines. The table is WooCommerce's with or without HPOS.
		$items = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $items ) ) ) {
			$lines = array( 'lines' => 0, 'to_copies' => 0, 'by_language' => array(), 'by_key' => array() );
			$langs = self::copyLanguages( $wpml, 'post' );
			foreach ( ImportRows::rows( "SELECT meta_id, meta_key, meta_value FROM {$items} WHERE meta_key IN ('_product_id','_variation_id') AND meta_value <> '0'", array(), 'meta_id' ) as $row ) {
				$key = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';
				$id  = is_numeric( $row['meta_value'] ?? null ) ? (int) $row['meta_value'] : 0;
				if ( '_product_id' === $key ) {
					++$lines['lines'];
				}
				if ( isset( $posts[ $id ] ) ) {
					$lines['by_key'][ $key ] = ( $lines['by_key'][ $key ] ?? 0 ) + 1;
					if ( '_product_id' === $key ) {
						++$lines['to_copies'];
						$lang                          = $langs[ $id ] ?? '?';
						$lines['by_language'][ $lang ] = ( $lines['by_language'][ $lang ] ?? 0 ) + 1;
					}
				}
			}
			$out['order_lines'] = $lines;
		}

		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_meta ) ) ) {
			$out['order_meta'] = self::idColumns( "SELECT id, meta_key, meta_value FROM {$orders_meta} WHERE meta_value REGEXP %s", 'id', array(), $aliases, $alias_types );
		}
		$out['post_meta'] = self::idColumns( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_value REGEXP %s", 'meta_id', $posts, $aliases, $alias_types );
		$order_meta       = is_array( $out['order_meta'] ?? null ) ? $out['order_meta'] : array();
		$id_columns       = array(
			'order' => array_map( static fn( array $c ): string => $c['kind'], $order_meta ),
			'post'  => array_map( static fn( array $c ): string => $c['kind'], $out['post_meta'] ),
		);

		$structured = array();
		foreach ( ImportRows::rows( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_product_image_gallery','_children','_upsell_ids','_crosssell_ids','_bricks_page_content_2','_bricks_page_header_2','_bricks_page_footer_2','_bricks_template_settings')", array(), 'meta_id', 200 ) as $row ) {
			$pid = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			if ( isset( $posts[ $pid ] ) ) {
				continue;
			}
			$mkey = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';
			$mval = is_string( $row['meta_value'] ?? null ) ? $row['meta_value'] : '';
			foreach ( self::idsIn( maybe_unserialize( $mval ) ) as $id ) {
				$kind = isset( $posts[ $id ] ) ? 'post:' . ( $alias_types['post'][ $id ] ?? '' ) : ( isset( $terms[ $id ] ) ? 'term:' . ( $alias_types['term'][ $id ] ?? '' ) : '' );
				if ( '' !== $kind ) {
					$structured[ $mkey ][ $kind ] = ( $structured[ $mkey ][ $kind ] ?? 0 ) + 1;
				}
			}
		}
		foreach ( ImportRows::rows( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_data' AND meta_value LIKE %s", array( '%template%' ), 'meta_id', 50 ) as $row ) {
			$pid = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			if ( isset( $posts[ $pid ] ) ) {
				continue;
			}
			$mval = is_string( $row['meta_value'] ?? null ) ? $row['meta_value'] : '';
			$tree = json_decode( $mval, true );
			if ( ! is_array( $tree ) ) {
				continue;
			}
			foreach ( self::repointElementorTree( $tree, $posts )['ids'] as $id ) {
				if ( isset( $posts[ $id ] ) ) {
					$kind                                   = 'post:' . ( $alias_types['post'][ $id ] ?? '' );
					$structured['_elementor_data'][ $kind ] = ( $structured['_elementor_data'][ $kind ] ?? 0 ) + 1;
				}
			}
		}
		$out['structured_meta'] = $structured;

		$options = array();
		foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'theme_mods_%' OR option_name LIKE '%page_id' OR option_name IN ('page_on_front','page_for_posts','wp_page_for_privacy_policy')", ARRAY_A ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$oval = is_string( $row['option_value'] ?? null ) ? $row['option_value'] : '';
			$hits = 0;
			foreach ( self::idsIn( maybe_unserialize( $oval ) ) as $id ) {
				$hits += ( isset( $posts[ $id ] ) || isset( $terms[ $id ] ) ) ? 1 : 0;
			}
			if ( $hits > 0 ) {
				$oname             = is_string( $row['option_name'] ?? null ) ? $row['option_name'] : '';
				$options[ $oname ] = $hits;
			}
		}
		$out['options'] = $options;
		return $out;
	}

	/**
	 * Meta keys whose numeric values are ids, and how many of those point at a copy: read a page at a
	 * time, each page's values looked up among the posts and terms (W-05: no list of every id).
	 *
	 * @param array<int,int>                  $skip_posts
	 * @param array<string,array<int,int>>    $aliases
	 * @param array<string,array<int,string>> $alias_types
	 * @return array<string,array{values:int,kind:string,to_copies:array<string,int>}>
	 */
	private static function idColumns( string $sql, string $key_col, array $skip_posts, array $aliases, array $alias_types ): array {
		global $wpdb;
		/** @var array<string,array{values:int,post:int,term:int,copy_post:array<string,int>,copy_term:array<string,int>}> $keys */
		$keys = array();
		foreach ( ImportRows::pages( $sql, array( '^[0-9]+$' ), $key_col ) as $page ) {
			$in       = implode( ',', array_unique( array_map( static fn( mixed $v ): int => is_numeric( $v ) ? (int) $v : 0, array_column( $page, 'meta_value' ) ) ) );
			$post_ids = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$in})" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints
			$term_ids = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT term_id FROM {$wpdb->terms} WHERE term_id IN ({$in})" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints
			foreach ( $page as $row ) {
				if ( isset( $row['post_id'] ) && is_numeric( $row['post_id'] ) && isset( $skip_posts[ (int) $row['post_id'] ] ) ) {
					continue;
				}
				$key = is_string( $row['meta_key'] ?? null ) ? $row['meta_key'] : '';
				$id  = is_numeric( $row['meta_value'] ?? null ) ? (int) $row['meta_value'] : 0;
				$keys[ $key ] ??= array( 'values' => 0, 'post' => 0, 'term' => 0, 'copy_post' => array(), 'copy_term' => array() );
				++$keys[ $key ]['values'];
				if ( isset( $post_ids[ $id ] ) ) {
					++$keys[ $key ]['post'];
					if ( isset( $aliases['post'][ $id ] ) ) {
						$type                               = $alias_types['post'][ $id ] ?? '';
						$keys[ $key ]['copy_post'][ $type ] = ( $keys[ $key ]['copy_post'][ $type ] ?? 0 ) + 1;
					}
				}
				if ( isset( $term_ids[ $id ] ) ) {
					++$keys[ $key ]['term'];
					if ( isset( $aliases['term'][ $id ] ) ) {
						$type                               = $alias_types['term'][ $id ] ?? '';
						$keys[ $key ]['copy_term'][ $type ] = ( $keys[ $key ]['copy_term'][ $type ] ?? 0 ) + 1;
					}
				}
			}
		}
		$out = array();
		foreach ( $keys as $key => $k ) {
			if ( $k['post'] >= 0.95 * $k['values'] && array_sum( $k['copy_post'] ) >= 3 ) {
				$out[ $key ] = array( 'values' => $k['values'], 'kind' => 'post', 'to_copies' => $k['copy_post'] );
			}
			if ( $k['term'] >= 0.95 * $k['values'] && array_sum( $k['copy_term'] ) >= 3 ) {
				$out[ $key ] = array( 'values' => $k['values'], 'kind' => 'term', 'to_copies' => $k['copy_term'] );
			}
		}
		return $out;
	}

	/**
	 * Is $key NAMED for an id (`_upsell_ids`, `_product_id`, `templateId`, a SEO plugin's primary term)? Only those
	 * are rewritten: a number that only matches an id (an invoice, a stock, a price) stays as it is (W-01).
	 */
	public static function idKey( int|string $key ): bool {
		return 1 === preg_match( '/(^|_)ids?$|[a-z]Ids?$|_primary_/', (string) $key );
	}

	/**
	 * Integers that look like ids anywhere in a value: a bare number, a comma list, or
	 * any integer under an id-shaped key in an array.
	 *
	 * @param mixed $value
	 * @return list<int>
	 */
	public static function idsIn( mixed $value, string $key = '' ): array {
		if ( is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^\d{2,}$/', $value ) ) ) {
			return ( '' === $key || 1 === preg_match( '/(^|_)ids?$|Ids?$|^post__in$|^include$|^exclude$|^\d+$/i', $key ) ) ? array( (int) $value ) : array();
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d{2,}(,\d{2,})+$/', $value ) ) {
			return array_map( 'intval', explode( ',', $value ) );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			foreach ( self::idsIn( $v, is_int( $k ) ? ( '' === $key ? '' : $key ) : (string) $k ) as $id ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Detect and repoint internal template references (`templateID`, `template_id`, and
	 * `[elementor-template id="..."]`) in an Elementor JSON tree. Pure.
	 *
	 * @param array<int|string,mixed> $tree
	 * @param array<int,int>          $posts copy post id => canonical post id
	 * @return array{tree:array<int|string,mixed>,ids:list<int>,changed:int}
	 */
	public static function repointElementorTree( array $tree, array $posts ): array {
		$ids     = array();
		$changed = 0;
		$walk    = static function ( array $node, bool $in_settings ) use ( &$walk, $posts, &$ids, &$changed ): array {
			foreach ( $node as $k => $v ) {
				if ( ( 'templateID' === $k || 'template_id' === $k ) && ( is_int( $v ) || ( is_string( $v ) && 1 === preg_match( '/^\d+$/', $v ) ) ) ) {
					$id = (int) $v;
					if ( $id > 0 ) {
						$ids[] = $id;
						if ( isset( $posts[ $id ] ) && $posts[ $id ] !== $id ) {
							$node[ $k ] = is_int( $v ) ? $posts[ $id ] : (string) $posts[ $id ];
							++$changed;
						}
					}
				} elseif ( $in_settings && is_string( $v ) && str_contains( $v, 'elementor-template' ) ) {
					$node[ $k ] = (string) preg_replace_callback(
						'/(\[elementor-template\b[^\]]*\bid\s*=\s*["\']?)(\d+)(["\']?)/i',
						static function ( array $m ) use ( $posts, &$ids, &$changed ): string {
							$id    = (int) $m[2];
							$ids[] = $id;
							if ( isset( $posts[ $id ] ) && $posts[ $id ] !== $id ) {
								++$changed;
								return $m[1] . $posts[ $id ] . $m[3];
							}
							return $m[0];
						},
						$v
					);
				} elseif ( is_array( $v ) ) {
					$node[ $k ] = $walk( $v, $in_settings || 'settings' === $k );
				}
			}
			return $node;
		};
		return array( 'tree' => $walk( $tree, false ), 'ids' => $ids, 'changed' => $changed );
	}

	/** @return array<int,string> copy id => its WPML language */
	private static function copyLanguages( Source $wpml, string $kind ): array {
		$out = array();
		foreach ( $wpml->groups( 'post' === $kind ? 'post_' : 'tax_' ) as $groups ) {
			foreach ( $groups as $group ) {
				foreach ( $group['copies'] as $member ) {
					$out[ $member['id'] ] = $member['lang'];
				}
			}
		}
		return $out;
	}
}
