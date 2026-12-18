<?php
/**
 * Copies of products that WPML lost track of (DECISIONS L26503; Paellas 17924, the English copy of
 * 17921, published as a product of its own): written on the same second as another group's
 * original and named like that group's copy in a language. The plan makes each an alias of that
 * original (its order lines move like every copy's), the close points its addresses at the
 * original in the copy's language and moves every product copy's reviews (L26523), and the undo
 * puts both back.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\WriteLog;

final class ProductMerge {

	/** What the close recounts on the original, as stored (put()). */
	private const RATING_META = array( '_wc_average_rating', '_wc_rating_count', '_wc_review_count' );

	/**
	 * The products to merge (product id => original, language, title, its variations' originals,
	 * order lines, reviews, stock), each sharing a SKU or a price with them (W-10), and the ones a person must merge, with the reason.
	 *
	 * @return array{merge:array<int,array<string,mixed>>,by_hand:list<array<string,mixed>>}
	 */
	public static function find(): array {
		global $wpdb;
		$t    = $wpdb->prefix . 'icl_translations';
		$rows = (array) $wpdb->get_results(
			"SELECT s.element_id AS id, sp.post_title AS title, o.element_id AS original, c.element_id AS copy, c.language_code AS lang
			 FROM {$t} s
			 JOIN {$wpdb->posts} sp ON sp.ID = s.element_id AND sp.post_status = 'publish'
			 JOIN {$t} c ON c.element_type = s.element_type AND c.trid <> s.trid AND c.source_language_code <> ''
			 JOIN {$wpdb->posts} cp ON cp.ID = c.element_id AND ( cp.post_name = sp.post_name OR cp.post_title = sp.post_title )
			 JOIN {$t} o ON o.trid = c.trid AND ( o.source_language_code IS NULL OR o.source_language_code = '' )
			 JOIN {$wpdb->posts} op ON op.ID = o.element_id AND op.post_date = sp.post_date AND op.post_status = 'publish'
			 WHERE s.element_type = 'post_product' AND ( s.source_language_code IS NULL OR s.source_language_code = '' )
			   AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} a JOIN {$wpdb->postmeta} b ON b.meta_key = a.meta_key AND b.meta_value = a.meta_value AND b.post_id IN ( op.ID, cp.ID )
			     WHERE a.post_id = sp.ID AND a.meta_key IN ( '_sku', '_price' ) AND a.meta_value <> '' )",
			ARRAY_A
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names.
		[ $merge, $by_hand ] = self::pick( $rows );
		$items               = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$items               = array() !== $merge && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $items ) ) ? $items : '';
		foreach ( $merge as $id => $m ) {
			[ $variations, $why ] = self::kind( $id ) !== self::kind( $m['original'] )
				? array( array(), 'it is not the same kind of product as its original (simple, variable…)' )
				: self::pairVariations( self::attributes( $id ), self::attributes( $m['copy'] ), self::variationOriginals( $m['copy'] ) );
			if ( null !== $why ) {
				$by_hand[] = array( 'id' => $id, 'title' => $m['title'], 'original' => $m['original'], 'lang' => $m['lang'], 'why' => $why );
				unset( $merge[ $id ] );
				continue;
			}
			$stock         = get_post_meta( $id, '_stock', true );
			$merge[ $id ] += array(
				'variations' => $variations,
				// Its own lines and its WPML copies' (they are aliases of it, so of the original now).
				'orders'     => '' === $items ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$items} WHERE meta_key = '_product_id' AND meta_value IN ( SELECT element_id FROM {$t} WHERE element_type = 'post_product' AND trid = ( SELECT trid FROM {$t} WHERE element_type = 'post_product' AND element_id = %d ) )", $id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names.
				'reviews'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ),
				'stock'      => 'yes' === get_post_meta( $id, '_manage_stock', true ) ? ( is_scalar( $stock ) ? (string) $stock : '' ) : null,
			);
		}
		return array( 'merge' => $merge, 'by_hand' => $by_hand );
	}

	/**
	 * One original and language per product, from the candidate rows. A product named like copies
	 * of two originals, or two products named like one copy, are a person's to tell apart. Pure.
	 *
	 * @param list<array<string,mixed>> $rows id, title, original, copy, lang
	 * @return array{0:array<int,array{title:string,original:int,copy:int,lang:string}>,1:list<array<string,mixed>>}
	 */
	public static function pick( array $rows ): array {
		$by     = array();
		$claims = array();
		foreach ( $rows as $row ) {
			$id                   = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			$original             = is_numeric( $row['original'] ?? null ) ? (int) $row['original'] : 0;
			$copy                 = is_numeric( $row['copy'] ?? null ) ? (int) $row['copy'] : 0;
			$title                = is_scalar( $row['title'] ?? null ) ? (string) $row['title'] : '';
			$lang                 = is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '';
			$key                  = $original . '|' . $lang;
			$by[ $id ][ $key ]    = array( 'title' => $title, 'original' => $original, 'copy' => $copy, 'lang' => $lang );
			$claims[ $key ][ $id ] = true;
		}
		$merge  = array();
		$hand   = array();
		foreach ( $by as $id => $found ) {
			$one = reset( $found );
			if ( count( $found ) > 1 ) {
				$hand[] = array( 'id' => $id, 'title' => $one['title'], 'original' => 0, 'lang' => '', 'why' => 'it is named like copies of ' . implode( ', ', array_keys( $found ) ) );
			} elseif ( count( $claims[ key( $found ) ] ) > 1 ) {
				$hand[] = array( 'id' => $id, 'title' => $one['title'], 'original' => $one['original'], 'lang' => $one['lang'], 'why' => 'another product is named like the same copy' );
			} else {
				$merge[ $id ] = $one;
			}
		}
		return array( $merge, $hand );
	}

	/**
	 * The aliases the plan records: each product and its variations => [original, type, language]. Pure.
	 *
	 * @param array<int,array<string,mixed>> $merge find()['merge']
	 * @return array<int,array{0:int,1:string,2:string}>
	 */
	public static function aliases( array $merge ): array {
		$out = array();
		foreach ( $merge as $id => $m ) {
			$orig       = is_numeric( $m['original'] ?? null ) ? (int) $m['original'] : 0;
			$lang       = is_scalar( $m['lang'] ?? null ) ? (string) $m['lang'] : '';
			$out[ $id ] = array( $orig, 'product', $lang );
			$variations = is_array( $m['variations'] ?? null ) ? $m['variations'] : array();
			foreach ( $variations as $variation => $original ) {
				$out[ (int) $variation ] = array( is_numeric( $original ) ? (int) $original : 0, 'product_variation', $lang );
			}
		}
		return $out;
	}

	/**
	 * Each variation of the product to the original of its twin in the copy (the same attributes),
	 * or the reason it cannot be told. Pure.
	 *
	 * @param array<int,array<string,string>> $mine      variation id => attribute => value
	 * @param array<int,array<string,string>> $copy      the copy's, the same way
	 * @param array<int,int>                  $originals the copy's variation id => its original
	 * @return array{0:array<int,int>,1:?string}
	 */
	public static function pairVariations( array $mine, array $copy, array $originals ): array {
		$twins = array();
		foreach ( $copy as $id => $attributes ) {
			ksort( $attributes );
			$twins[ serialize( $attributes ) ][] = $id; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a key
		}
		$out = array();
		foreach ( $mine as $id => $attributes ) {
			ksort( $attributes );
			$twin = $twins[ serialize( $attributes ) ] ?? array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a key
			if ( 1 !== count( $twin ) || ! isset( $originals[ $twin[0] ] ) ) {
				return array( array(), sprintf( 'its variation %d has no single twin in the copy', $id ) );
			}
			$out[ $id ] = $originals[ $twin[0] ];
		}
		return array( $out, null );
	}

	/**
	 * At the close, before the copies go to the Trash: each product's addresses retired onto the original — the
	 * default language's onto the product itself, an alias that AliasRedirect sends on in the copy's language.
	 *
	 * @param array<int,array<string,mixed>> $merge Plan::merged()
	 * @return array<string,int>|string the counts, or the error when the log refused
	 */
	public static function close( WriteLog $log, string $run, array $merge ): array|string {
		$counts  = array( 'products_merged' => 0, 'addresses_retired' => 0 );
		$routes  = new Routes();
		$def_code = ( new Registry() )->default()['code'] ?? '';
		$default  = is_scalar( $def_code ) ? (string) $def_code : ''; // the API is not loaded while WPML routes the site
		foreach ( $merge as $id => $m ) {
			$original = is_numeric( $m['original'] ?? null ) ? (int) $m['original'] : 0;
			$retire   = array( array( $default, HomeUrl::relativeTo( (string) wp_parse_url( LinkLocalizer::sourcePermalink( (int) $id ), PHP_URL_PATH ), HomeUrl::path() ), (int) $id ) );
			foreach ( $routes->rowsOfPosts( array( (int) $id ) ) as $row ) {
				$r_lang   = is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '';
				$r_path   = is_scalar( $row['full_path'] ?? null ) ? (string) $row['full_path'] : '';
				$retire[] = array( $r_lang, $r_path, $original );
			}
			foreach ( $retire as [ $lang, $path, $to ] ) {
				if ( '' === $path || '' === $lang ) {
					continue;
				}
				if ( ! $log->append( $run, 'close', 'route_retired', $lang . '|' . $to . '|' . $path, null, array( $lang, $to, $path ) ) ) { // the path whole: the ref stops at 191 (W-07)
					return 'The write log refused an address of a product to merge; nothing was trashed.';
				}
				$routes->retire( $lang, $path, $to );
				++$counts['addresses_retired'];
			}
			++$counts['products_merged'];
		}
		return $counts;
	}

	/**
	 * The reviews the close moves (L26523): every comment on a product copy it trashes, merged or
	 * linked by WPML, as copy => [its original, comment ids]. A copy already in the Trash keeps its own.
	 *
	 * @param array<int,array{canonical:int,type:string}> $posts Plan::aliasMap()['post']
	 * @return array<int,array{0:int,1:list<int>}>
	 */
	public static function reviewsOf( array $posts ): array {
		global $wpdb;
		$to  = array_filter( $posts, static fn( array $info ): bool => 'product' === $info['type'] );
		$out = array();
		foreach ( array() === $to ? array() : (array) $wpdb->get_results( "SELECT c.comment_ID, c.comment_post_ID FROM {$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID AND p.post_status <> 'trash' WHERE c.comment_post_ID IN (" . implode( ',', array_map( 'intval', array_keys( $to ) ) ) . ') ORDER BY c.comment_ID', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			$id              = (int) $row['comment_post_ID'];
			$out[ $id ][0]   = (int) $to[ $id ]['canonical'];
			$out[ $id ][1][] = (int) $row['comment_ID'];
		}
		return $out;
	}

	/**
	 * What the plan says the close moves: original => its copies' reviews.
	 *
	 * @param array<int,array{canonical:int,type:string}> $posts Plan::aliasMap()['post']
	 * @return array<int,int>
	 */
	public static function reviewCounts( array $posts ): array {
		$out = array();
		foreach ( self::reviewsOf( $posts ) as [ $original, $reviews ] ) {
			$out[ $original ] = ( $out[ $original ] ?? 0 ) + count( $reviews );
		}
		return $out;
	}

	/**
	 * At the close, before the copies go to the Trash: their reviews (reviewsOf()) to the
	 * original, recounted there. Logged first, one entry per copy.
	 *
	 * @param array<int,array{canonical:int,type:string}> $posts Plan::aliasMap()['post']
	 * @return int|string the reviews moved, or the error when the log refused
	 */
	public static function reviews( WriteLog $log, string $run, array $posts ): int|string {
		global $wpdb;
		$moved = 0;
		foreach ( self::reviewsOf( $posts ) as $id => [ $original, $reviews ] ) {
			if ( ! $log->append( $run, 'close', 'reviews', (string) $id, array( 'ids' => $reviews, 'original' => $original, 'counts' => self::ratings( $original ) ), null ) ) {
				return 'The write log refused the reviews of a product copy; nothing was trashed.';
			}
			$wpdb->query( "UPDATE {$wpdb->comments} SET comment_post_ID = {$original} WHERE comment_ID IN (" . implode( ',', $reviews ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			clean_comment_cache( $reviews );
			self::put( $original, self::counted( $original ) );
			$moved += count( $reviews );
		}
		return $moved;
	}

	/**
	 * The undo of close()'s `reviews` entry: the reviews still on the original back on the
	 * product, and the original's counts as they were stored.
	 *
	 * @param array{ids:list<int>,original:int,counts:array<string,mixed>} $before
	 */
	public static function reviewsBack( int $id, array $before ): void {
		global $wpdb;
		$ids = array_map( 'intval', (array) $before['ids'] );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->comments} SET comment_post_ID = %d WHERE comment_post_ID = %d AND comment_ID IN (" . implode( ',', $ids ) . ')', $id, (int) $before['original'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
		clean_comment_cache( $ids );
		$raw_counts = $before['counts'];
		$meta       = array();
		if ( is_array( $raw_counts['meta'] ?? null ) ) {
			foreach ( $raw_counts['meta'] as $k => $v ) {
				$meta[ (string) $k ] = is_scalar( $v ) ? (string) $v : null;
			}
		}
		$lookup = null;
		if ( is_array( $raw_counts['lookup'] ?? null ) ) {
			$lookup = array();
			foreach ( $raw_counts['lookup'] as $k => $v ) {
				$lookup[ (string) $k ] = $v;
			}
		}
		self::put(
			(int) $before['original'],
			array(
				'count'  => is_numeric( $raw_counts['count'] ?? null ) ? (int) $raw_counts['count'] : 0,
				'meta'   => $meta,
				'lookup' => $lookup,
			)
		);
	}

	/** @return array{count:int,meta:array<string,?string>,lookup:?array<string,mixed>} a product's review counts, as stored */
	private static function ratings( int $id ): array {
		global $wpdb;
		$meta = array();
		foreach ( self::RATING_META as $key ) {
			$value        = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, $key ) );
			$meta[ $key ] = null === $value ? null : (string) $value;
		}
		$table = (string) ( $wpdb->wc_product_meta_lookup ?? '' );
		return array(
			'count'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_count FROM {$wpdb->posts} WHERE ID = %d", $id ) ),
			'meta'   => $meta,
			'lookup' => '' === $table ? null : $wpdb->get_row( $wpdb->prepare( "SELECT average_rating, rating_count FROM {$table} WHERE product_id = %d", $id ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * The counts as WooCommerce computes them, without saving the product (that would stamp its
	 * `post_modified`, which the undo could not tell from a person's edit).
	 *
	 * @return array{count:int,meta:array<string,?string>,lookup:?array<string,mixed>}
	 */
	private static function counted( int $id ): array {
		global $wpdb;
		$now   = self::ratings( $id );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1'", $id ) );
		$out   = array( 'count' => $count, 'meta' => $now['meta'], 'lookup' => $now['lookup'] );
		$product = function_exists( 'wc_get_product' ) && class_exists( '\WC_Comments' ) ? wc_get_product( $id ) : null;
		if ( is_object( $product ) ) {
			$ratings = (array) \WC_Comments::get_rating_counts_for_product( $product );
			$product->set_rating_counts( $ratings ); // the average divides by the product's count (WC_Comments::clear_transients())
			$average     = (string) \WC_Comments::get_average_rating_for_product( $product );
			$out['meta'] = array(
				'_wc_average_rating' => $average,
				'_wc_rating_count'   => maybe_serialize( $ratings ),
				'_wc_review_count'   => (string) \WC_Comments::get_review_count_for_product( $product ),
			);
			if ( null !== $out['lookup'] ) {
				$out['lookup'] = array( 'average_rating' => $average, 'rating_count' => array_sum( $ratings ) );
			}
		}
		return $out;
	}

	/** @param array{count:int,meta:array<string,?string>,lookup:?array<string,mixed>} $counts written on their rows */
	private static function put( int $id, array $counts ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'comment_count' => (int) $counts['count'] ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $counts['meta'] as $key => $value ) {
			$meta_id = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $id, $key ) );
			if ( null === $value ) {
				null !== $meta_id && $wpdb->delete( $wpdb->postmeta, array( 'meta_id' => (int) $meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( null === $meta_id ) {
				$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			} else {
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $value ), array( 'meta_id' => (int) $meta_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			}
		}
		$table = (string) ( $wpdb->wc_product_meta_lookup ?? '' );
		if ( '' !== $table && is_array( $counts['lookup'] ?? null ) ) {
			$wpdb->update( $table, $counts['lookup'], array( 'product_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		clean_post_cache( $id );
	}

	/** The product's type (`simple`, `variable`…), from its row: '' when it has none. */
	private static function kind( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT t.slug FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'product_type' JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE r.object_id = %d LIMIT 1", $id ) );
	}

	/** @return array<int,array<string,string>> a product's live variations => their attributes */
	private static function attributes( int $id ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status NOT IN ('trash','auto-draft')", $id ) ) as $variation ) {
			$out[ (int) $variation ] = array();
		}
		if ( array() === $out ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE 'attribute\\_%' AND post_id IN (" . implode( ',', array_keys( $out ) ) . ')', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			$out[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		return $out;
	}

	/** @return array<int,int> the variations of a copy => the original of each one's WPML group */
	private static function variationOriginals( int $copy ): array {
		global $wpdb;
		$t = $wpdb->prefix . 'icl_translations';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.element_id AS copy, o.element_id AS original FROM {$wpdb->posts} p JOIN {$t} c ON c.element_id = p.ID AND c.element_type = 'post_product_variation' JOIN {$t} o ON o.trid = c.trid AND ( o.source_language_code IS NULL OR o.source_language_code = '' ) WHERE p.post_parent = %d AND p.post_type = 'product_variation'", $copy ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names.
		return array_map( 'intval', array_column( $rows, 'original', 'copy' ) );
	}
}
