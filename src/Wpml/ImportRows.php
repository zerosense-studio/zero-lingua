<?php
/**
 * The rows the close writes down and puts back by hand: posts, terms and their meta, options and String
 * Translation's strings, as they are stored (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\WriteLog;

final class ImportRows {

	/** What the import's id aliases are recorded under. */
	public const ALIAS_ORIGIN = 'wpml';

	/**
	 * The rows of $sql a page at a time, by its integer column $key (W-05: a shop's whole meta table
	 * did not fit in 512M). $sql ends in its WHERE, selects $key, and $args fill its placeholders.
	 *
	 * @param list<mixed> $args
	 * @return \Generator<int,array<int,array<string,string|null>>,mixed,void>
	 */
	public static function pages( string $sql, array $args, string $key, int $size = 1000 ): \Generator {
		global $wpdb;
		$col   = substr( (string) strrchr( '.' . $key, '.' ), 1 );
		$after = 0;
		do {
			/** @var array<int,array<string,string|null>> $rows */
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "{$sql} AND {$key} > %d ORDER BY {$key} LIMIT %d", ...array_merge( $args, array( $after, $size ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- built by our callers
			$last = end( $rows );
			$next = is_array( $last ) && is_numeric( $last[ $col ] ?? null ) ? (int) $last[ $col ] : 0;
			if ( array() !== $rows ) {
				yield $rows;
			}
			$more  = count( $rows ) === $size && $next > $after;
			$after = $next;
		} while ( $more );
	}

	/**
	 * pages(), row by row.
	 *
	 * @param list<mixed> $args
	 * @return \Generator<int,array<string,string|null>,mixed,void>
	 */
	public static function rows( string $sql, array $args, string $key, int $size = 1000 ): \Generator {
		foreach ( self::pages( $sql, $args, $key, $size ) as $page ) {
			yield from $page;
		}
	}

	/**
	 * The term copies the import made aliases of, still in their taxonomies: the ones to set apart
	 * (term_taxonomy id => [term id, taxonomy]), and the ones a post other than these copies holds,
	 * as `taxonomy:term id` — a relationship to a post deleted long ago holds nothing — or an order
	 * line names: an attribute's slug (`pa_color` => `vermell`), which WooCommerce looks up in the
	 * taxonomy to print the line (WC_Order_Item::get_formatted_meta_data()).
	 *
	 * A menu copy with its original's shape is set apart too: its labels are in the memory, and only
	 * its own items hold it (Marco, 05-11). Third, those menus: copy term id => original term id.
	 *
	 * @param list<int> $copies the post copies the close trashes
	 * @return array{0:array<int,array{0:int,1:string}>,1:list<string>,2:array<int,int>}
	 */
	public static function termCopies( array $copies ): array {
		global $wpdb;
		$park     = array();
		$in_use   = array();
		$menus    = array();
		$named    = array();
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $itemmeta ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( self::rows( "SELECT meta_id, meta_key, meta_value FROM {$itemmeta} WHERE ( meta_key LIKE %s OR meta_key LIKE %s )", array( $wpdb->esc_like( 'pa_' ) . '%', $wpdb->esc_like( 'attribute_pa_' ) . '%' ), 'meta_id' ) as $line ) {
				$named[ preg_replace( '/^attribute_/', '', (string) $line['meta_key'] ) . "\0" . (string) $line['meta_value'] ] = true;
			}
		}
		foreach ( ( new IdAliases() )->termCopies( self::ALIAS_ORIGIN, Import::TERM_PARK, $copies ) as $row ) {
			$taxonomy = is_scalar( $row['taxonomy'] ?? null ) ? (string) $row['taxonomy'] : '';
			if ( 'translation_priority' === $taxonomy ) {
				continue; // WPML's own: nothing registers it once WPML is off, so nothing lists its copies
			}
			$used         = is_numeric( $row['used'] ?? null ) ? (int) $row['used'] : 0;
			$tt_id        = is_numeric( $row['term_taxonomy_id'] ?? null ) ? (int) $row['term_taxonomy_id'] : 0;
			$term_id      = is_numeric( $row['term_id'] ?? null ) ? (int) $row['term_id'] : 0;
			$canonical_id = is_numeric( $row['canonical_id'] ?? null ) ? (int) $row['canonical_id'] : 0;
			$slug         = is_scalar( $row['slug'] ?? null ) ? (string) $row['slug'] : '';
			if ( 'nav_menu' === $taxonomy && $used && self::menuShaped( $tt_id, $canonical_id ) ) {
				$menus[ $term_id ] = $canonical_id;
				$used              = 0;
			}
			if ( $used || isset( $named[ $taxonomy . "\0" . $slug ] ) ) {
				$in_use[] = $taxonomy . ':' . $term_id;
			} else {
				$park[ $tt_id ] = array( $term_id, $taxonomy );
			}
		}
		return array( $park, $in_use, $menus );
	}

	/**
	 * Whether a menu copy has as many published items as its original: Plan::menus() paired its
	 * labels by position then. One that differs is another menu, left to a person.
	 */
	private static function menuShaped( int $copy, int $original ): bool {
		global $wpdb;
		$counts = (array) $wpdb->get_col( $wpdb->prepare( "SELECT COUNT(p.ID) FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID = r.object_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish' WHERE tt.term_taxonomy_id = %d OR ( tt.term_id = %d AND tt.taxonomy = 'nav_menu' ) GROUP BY tt.term_taxonomy_id", $copy, $original ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 2 === count( $counts ) && (int) $counts[0] === (int) $counts[1];
	}

	/**
	 * A theme location that names a menu copy the close sets apart names its original: WPML saved
	 * the default language's menu there and read the copy per language (pre_update_theme_mods_*,
	 * theme_mod_nav_menu_locations), so only a copy written there another way is moved. On the
	 * option's row, written down first; the undo puts the row back (option_row).
	 *
	 * @param array<int,int> $menus copy term id => original term id (termCopies())
	 * @return int|string how many locations moved, or the error when the log refused
	 */
	public static function menuLocations( WriteLog $log, string $run, array $menus ): int|string {
		global $wpdb;
		$moved = 0;
		foreach ( array() === $menus ? array() : (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'theme\\_mods\\_%'" ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row = self::optionRow( (string) $name );
			if ( null === $row ) {
				continue;
			}
			$mods = maybe_unserialize( (string) Rows::bytes( $row['value'] ) );
			if ( ! is_array( $mods ) || ! is_array( $mods['nav_menu_locations'] ?? null ) ) {
				continue;
			}
			$locs = $mods['nav_menu_locations'];
			$n    = 0;
			foreach ( $locs as $location => $menu ) {
				$menu_id = is_numeric( $menu ) ? (int) $menu : 0;
				if ( isset( $menus[ $menu_id ] ) ) {
					$locs[ $location ] = $menus[ $menu_id ];
					++$n;
				}
			}
			if ( 0 === $n ) {
				continue;
			}
			$mods['nav_menu_locations'] = $locs;
			$ser                        = maybe_serialize( $mods );
			$after                      = array( 'value' => Rows::carry( (string) $ser ), 'autoload' => $row['autoload'] );
			if ( ! $log->append( $run, 'close', 'option_row', (string) $name, $row, $after ) ) {
				return 'The write log refused a theme\'s menu locations; the menu copies were left in their taxonomy.';
			}
			self::putOptionRow( (string) $name, $after );
			$moved += $n;
		}
		return $moved;
	}

	/**
	 * Each post that is not a copy and holds a term copy (a product WPML has only in English, on the
	 * English «Barcelona»), moved onto the copy's original before the close sets it apart (Marco,
	 * 05-11), written down first: post => [term_order, already on the original]. Not an attribute's
	 * (`pa_*`: variations and order lines name it by slug), nor a menu's: each language keeps its own.
	 *
	 * @param list<int> $copies the post copies the close trashes
	 * @return int|string how many relationships moved, or the error when the log refused
	 */
	public static function moveTermCopies( WriteLog $log, string $run, array $copies ): int|string {
		global $wpdb;
		$moved  = 0;
		$not_in = array() === $copies ? '0' : implode( ',', array_map( 'intval', $copies ) );
		foreach ( ( new IdAliases() )->termCopies( self::ALIAS_ORIGIN, Import::TERM_PARK, $copies ) as $row ) {
			$taxonomy = is_scalar( $row['taxonomy'] ?? null ) ? (string) $row['taxonomy'] : '';
			$used     = is_numeric( $row['used'] ?? null ) ? (int) $row['used'] : 0;
			if ( ! $used || in_array( $taxonomy, array( 'translation_priority', 'nav_menu' ), true ) || str_starts_with( $taxonomy, 'pa_' ) ) {
				continue;
			}
			$copy         = is_numeric( $row['term_taxonomy_id'] ?? null ) ? (int) $row['term_taxonomy_id'] : 0;
			$canonical_id = is_numeric( $row['canonical_id'] ?? null ) ? (int) $row['canonical_id'] : 0;
			$original     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $canonical_id, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$posts    = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.object_id, r.term_order, EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} o WHERE o.object_id = r.object_id AND o.term_taxonomy_id = %d ) AS had FROM {$wpdb->term_relationships} r JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE r.term_taxonomy_id = %d AND r.object_id NOT IN ({$not_in})", $original, $copy ), ARRAY_A ) as $held ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints.
				$posts[ (int) $held['object_id'] ] = array( (int) $held['term_order'], (bool) (int) $held['had'] );
			}
			if ( 0 === $original || array() === $posts ) {
				continue; // its original is gone: it stays, named in terms_in_use
			}
			if ( ! $log->append( $run, 'close', 'term_move', (string) $copy, array( 'original' => $original, 'taxonomy' => $taxonomy, 'posts' => $posts ), $original ) ) {
				return 'The write log refused a term copy\'s posts; they were left on it.';
			}
			foreach ( $posts as $post_id => [ , $had ] ) {
				$where = array( 'object_id' => $post_id, 'term_taxonomy_id' => $copy );
				$had ? $wpdb->delete( $wpdb->term_relationships, $where ) : $wpdb->update( $wpdb->term_relationships, array( 'term_taxonomy_id' => $original ), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_cache_delete( $post_id, $taxonomy . '_relationships' );
			}
			taxonomy_exists( $taxonomy ) && wp_update_term_count_now( array( $copy, $original ), $taxonomy );
			$moved += count( $posts );
		}
		return $moved;
	}

	/**
	 * The undo of one moveTermCopies() entry: each post back on the copy, with its order, and off the
	 * original unless it was on it before; a post deleted since gets nothing back.
	 *
	 * @param array{original:int,taxonomy:string,posts:array<int|string,array{0:int,1:bool}>} $before
	 */
	public static function termMoveBack( int $copy, array $before ): void {
		global $wpdb;
		$original = (int) $before['original'];
		foreach ( $before['posts'] as $post_id => [ $order, $had ] ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) SELECT ID, %d, %d FROM {$wpdb->posts} WHERE ID = %d", $copy, (int) $order, (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $had ) {
				$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => (int) $post_id, 'term_taxonomy_id' => $original ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		if ( taxonomy_exists( (string) $before['taxonomy'] ) ) {
			wp_update_term_count_now( array( $copy, $original ), (string) $before['taxonomy'] );
		}
	}

	/**
	 * The terms of these posts: term_taxonomy id => its term, taxonomy and count.
	 *
	 * @param list<int> $post_ids
	 * @return array<int,array{term_id:int,taxonomy:string,count:int}>
	 */
	public static function termsOf( array $post_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			foreach ( (array) $wpdb->get_results( "SELECT DISTINCT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, tt.count FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id IN ({$in})", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
				$out[ (int) $row['term_taxonomy_id'] ] = array(
					'term_id'  => (int) $row['term_id'],
					'taxonomy' => (string) $row['taxonomy'],
					'count'    => (int) $row['count'],
				);
			}
		}
		return $out;
	}

	/**
	 * The stored count of these terms: term_taxonomy id => count.
	 *
	 * @param list<int> $tt_ids
	 * @return array<int,int>
	 */
	public static function termCounts( array $tt_ids ): array {
		return array_map( static fn( array $row ): int => $row['count'], self::termRows( $tt_ids ) );
	}

	/**
	 * These terms' term, taxonomy and stored count, as the table holds them: term_taxonomy id => row.
	 *
	 * @param list<int> $tt_ids
	 * @return array<int,array{term_id:int,taxonomy:string,count:int}>
	 */
	public static function termRows( array $tt_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $tt_ids, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			foreach ( (array) $wpdb->get_results( "SELECT term_taxonomy_id, term_id, taxonomy, count FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$in})", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
				$out[ (int) $row['term_taxonomy_id'] ] = array(
					'term_id'  => (int) $row['term_id'],
					'taxonomy' => (string) $row['taxonomy'],
					'count'    => (int) $row['count'],
				);
			}
		}
		return $out;
	}

	/**
	 * Every meta row of these terms, as Rows::snapshot() carries a post's: term id => rows.
	 *
	 * @param list<int> $term_ids
	 * @return array<int,list<array{0:int,1:string,2:mixed}>>
	 */
	public static function termMetaRows( array $term_ids ): array {
		global $wpdb;
		$out = array();
		foreach ( $term_ids as $id ) {
			$out[ (int) $id ] = array();
		}
		foreach ( array_chunk( $term_ids, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			foreach ( (array) $wpdb->get_results( "SELECT meta_id, term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id IN ({$in}) ORDER BY meta_id", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
				$out[ (int) $row['term_id'] ][] = array( (int) $row['meta_id'], (string) $row['meta_key'], Rows::carry( null === $row['meta_value'] ? null : (string) $row['meta_value'] ) );
			}
		}
		return $out;
	}

	/**
	 * Posts as stored, five reads for a chunk: id => row, id => meta rows, id => comment id =>
	 * status, and id => this plugin's own rows of the post — its routes (language, slug, path)
	 * and the strings it owns (hashes), which the close forgets as our trash listeners did.
	 *
	 * @param list<int> $ids
	 * @return array{0:array<int,array<string,mixed>>,1:array<int,list<array{meta_id:mixed,meta_key:mixed,meta_value:mixed}>>,2:array<int,array<int,string>>,3:array<int,array{routes:list<array{0:string,1:string,2:string}>,strings:list<string>}>}
	 */
	public static function postRows( array $ids ): array {
		global $wpdb;
		$in       = implode( ',', array_map( 'intval', $ids ) );
		$rows     = array();
		$meta     = array();
		$comments = array();
		$ours     = array();
		if ( '' === $in ) {
			return array( $rows, $meta, $comments, $ours );
		}
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID IN ({$in})", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			if ( is_array( $row ) ) {
				$post_row = array();
				foreach ( $row as $k => $v ) {
					$post_row[ (string) $k ] = $v;
				}
				$rows[ is_numeric( $post_row['ID'] ?? null ) ? (int) $post_row['ID'] : 0 ] = $post_row;
			}
		}
		foreach ( (array) $wpdb->get_results( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) ORDER BY meta_id", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			if ( is_array( $row ) ) {
				$pid            = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
				$meta[ $pid ][] = array(
					'meta_id'    => $row['meta_id'] ?? 0,
					'meta_key'   => $row['meta_key'] ?? '',
					'meta_value' => $row['meta_value'] ?? null,
				);
			}
		}
		foreach ( (array) $wpdb->get_results( "SELECT comment_ID, comment_post_ID, comment_approved FROM {$wpdb->comments} WHERE comment_post_ID IN ({$in}) ORDER BY comment_ID", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
			$comments[ (int) $row['comment_post_ID'] ][ (int) $row['comment_ID'] ] = (string) $row['comment_approved'];
		}
		foreach ( ( new Routes() )->rowsOfPosts( $ids ) as $row ) {
			$pid                      = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			$ours[ $pid ]           ??= array( 'routes' => array(), 'strings' => array() );
			$ours[ $pid ]['routes'][] = array(
				is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '',
				is_scalar( $row['slug'] ?? null ) ? (string) $row['slug'] : '',
				is_scalar( $row['full_path'] ?? null ) ? (string) $row['full_path'] : '',
			);
		}
		foreach ( ( new StringMembership() )->rowsOfPosts( $ids ) as $row ) {
			$pid                       = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			$ours[ $pid ]            ??= array( 'routes' => array(), 'strings' => array() );
			$ours[ $pid ]['strings'][] = is_scalar( $row['hash'] ?? null ) ? (string) $row['hash'] : '';
		}
		return array( $rows, $meta, $comments, $ours );
	}

	/**
	 * The trash, written on a post's rows (Rows::trashWrites()).
	 *
	 * @param array{post:array<string,string>,meta:list<array{0:string,1:string}>,comments:bool} $writes
	 * @param list<int|string>                                                                  $comment_ids
	 */
	public static function trashRows( int $id, array $writes, array $comment_ids = array() ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, $writes['post'], array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $writes['meta'] as [ $key, $value ] ) {
			$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		}
		if ( $writes['comments'] ) {
			$wpdb->update( $wpdb->comments, array( 'comment_approved' => 'post-trashed' ), array( 'comment_post_ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_comment_cache( array_map( 'intval', $comment_ids ) );
		}
		clean_post_cache( $id );
	}

	/**
	 * An option as it is stored — its bytes and its autoload — or null when there is none.
	 *
	 * @return array{value:mixed,autoload:string}|null
	 */
	public static function optionRow( string $name ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
		return is_array( $row ) ? array( 'value' => Rows::carry( (string) $row['option_value'] ), 'autoload' => (string) $row['autoload'] ) : null;
	}

	/**
	 * String Translation's rows of one admin-text option, as stored: its strings (the context's,
	 * or, for WooCommerce's gateways, the one gateway's — names beginning with $name_prefix) and
	 * every translation of them. Null without String Translation, or with no such string.
	 *
	 * @return array{strings:list<array<string,mixed>>,translations:list<array<string,mixed>>}|null
	 */
	public static function stringRows( string $context, string $name_prefix ): ?array {
		global $wpdb;
		$strings = $wpdb->prefix . 'icl_strings';
		$st      = $wpdb->prefix . 'icl_string_translations';
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $st ) ) ) {
			return null;
		}
		$rows = '' === $name_prefix
			? (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$strings} WHERE context = %s ORDER BY id", $context ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$strings} WHERE context = %s AND name LIKE %s ORDER BY id", $context, $wpdb->esc_like( $name_prefix ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( array() === $rows ) {
			return null;
		}
		$ids          = implode( ',', array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		$translations = (array) $wpdb->get_results( "SELECT * FROM {$st} WHERE string_id IN ({$ids}) ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ints.
		$carry        = static fn( array $r ): array => array_map( static fn( $v ) => Rows::carry( null === $v ? null : (string) $v ), $r );
		return array(
			'strings'      => array_map( $carry, $rows ),
			'translations' => array_map( $carry, $translations ),
		);
	}

	/**
	 * String Translation's rows put back as stringRows() wrote them down: each string and each translation row by
	 * its id, every column; a translation of those strings that was not there, deleted.
	 *
	 * @param array{strings?:list<array<string,mixed>>,translations?:list<array<string,mixed>>} $before
	 */
	public static function putStringRows( array $before ): void {
		global $wpdb;
		$tables = array(
			'strings'      => $wpdb->prefix . 'icl_strings',
			'translations' => $wpdb->prefix . 'icl_string_translations',
		);
		$uncarry = static fn( array $r ): array => array_map( array( Rows::class, 'bytes' ), $r );
		$ids     = array();
		foreach ( (array) ( $before['strings'] ?? array() ) as $row ) {
			$row   = $uncarry( (array) $row );
			$ids[] = (int) $row['id'];
			$wpdb->replace( $tables['strings'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( array() === $ids ) {
			return;
		}
		$keep = array();
		foreach ( (array) ( $before['translations'] ?? array() ) as $row ) {
			$row    = $uncarry( (array) $row );
			$keep[] = (int) $row['id'];
			$wpdb->replace( $tables['translations'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->query( "DELETE FROM {$tables['translations']} WHERE string_id IN (" . implode( ',', $ids ) . ')' . ( array() === $keep ? '' : ' AND id NOT IN (' . implode( ',', $keep ) . ')' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints.
	}

	/**
	 * An option put back as it was stored, or removed when there was none — on its row, so no `update_option_*`
	 * listener (WPML's String Translation, for one) answers it.
	 *
	 * @param array{value:mixed,autoload:string}|null $row optionRow()
	 */
	public static function putOptionRow( string $name, ?array $row ): void {
		global $wpdb;
		if ( null === $row ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$value = (string) Rows::bytes( $row['value'] );
			$have  = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			null === $have
				? $wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => $row['autoload'] ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				: $wpdb->update( $wpdb->options, array( 'option_value' => $value, 'autoload' => $row['autoload'] ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Rebuild the routes of every post and term of the kinds whose bases changed.
	 *
	 * @param list<string> $kinds
	 * @return array{0:int,1:int} posts, terms
	 */
	public static function rebuildKinds( array $kinds, ?callable $rebuild_post, ?callable $rebuild_term ): array {
		$types      = array();
		$taxonomies = array();
		foreach ( $kinds as $kind ) {
			$group = UrlBases::groupOf( $kind );
			if ( 'post' === $group || 'archive' === $group ) {
				$types[ UrlBases::nameOf( $kind ) ] = true;
			} elseif ( 'tax' === $group ) {
				$taxonomies[ UrlBases::nameOf( $kind ) ] = true;
			}
		}
		$posts = array();
		if ( array() !== $types && null !== $rebuild_post ) {
			$posts = get_posts(
				array(
					'post_type'        => array_keys( $types ),
					'post_status'      => 'any', // RoutesCollector::onSave() keeps the statuses it routes.
					'numberposts'      => -1,
					'fields'           => 'ids',
					'suppress_filters' => true,
				)
			);
			foreach ( $posts as $id ) {
				$rebuild_post( (int) $id );
			}
		}
		$terms = array();
		if ( array() !== $taxonomies && null !== $rebuild_term ) {
			$terms = get_terms(
				array(
					'taxonomy'   => array_keys( $taxonomies ),
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $id ) {
				$rebuild_term( (int) $id );
			}
		}
		return array( count( $posts ), is_array( $terms ) ? count( $terms ) : 0 );
	}

	/** @return list<int> the posts whose address carries this term's slug, its descendants' posts included */
	public static function postsCarrying( int $term_id ): array {
		$term = get_term( $term_id );
		$tax  = $term instanceof \WP_Term ? get_taxonomy( $term->taxonomy ) : false;
		$on   = $tax ? array_filter( (array) $tax->object_type, static fn( $type ): bool => is_string( $type ) && in_array( $tax->name, RoutesCollector::namedTaxonomies( $type ), true ) ) : array();
		if ( ! $tax || array() === $on ) {
			return array();
		}
		$children = get_term_children( $term_id, $tax->name );
		$ids      = get_objects_in_term( array_merge( array( $term_id ), is_array( $children ) ? $children : array() ), $tax->name );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}
}
