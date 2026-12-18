<?php
/**
 * Keeping an import deletes the copies its close set apart (Trash, Import::TERM_PARK), on their rows and
 * without hooks: wp_delete_post() one by one would fire every plugin's hooks per copy.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Core\CronFallback;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Store\ParagraphRuns;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TermClaims;
use ZeroLingua\Store\Verdicts;
use ZeroLingua\Store\WriteLog;

final class Confirm {

	/** Seconds a cron round deletes for. */
	private const CRON_BUDGET = 20.0;

	/** Copies per statement round. */
	private const BATCH = 50;

	/** Whether WooCommerce's attribute lookup table is there, asked once (deletePost()). */
	private static ?bool $attributes = null;

	/** The event, and an administrator's page when cron is silent. */
	public static function register(): void {
		add_action(
			Persisted::WPML_DELETE_RUN,
			static function (): void {
				self::run( self::CRON_BUDGET );
			},
			10,
			0
		);
		add_action(
			'admin_init',
			static function (): void {
				$do   = CronFallback::admin( Persisted::WPML_DELETE_RUN );
				$last = CronFallback::RUN === $do ? null : get_option( Persisted::WPML_IMPORT );
				$kept = CronFallback::RUN === $do || ( is_array( $last ) && ! empty( $last['kept'] ) );
				if ( '' !== $do && $kept && array() !== self::left() ) {
					CronFallback::RUN === $do ? self::run( CronFallback::BUDGET ) : self::arm();
				}
			}
		);
	}

	/**
	 * What a keep of $run deletes: the copies its close trashed that are still in the Trash, and
	 * the term copies still set apart. For the confirmation and for queue().
	 *
	 * @return array{posts:list<int>,terms:list<int>}
	 */
	public static function copies( string $run ): array {
		global $wpdb;
		$ids   = array_map( 'intval', ( new WriteLog() )->refs( $run, 'close', 'trash' ) );
		$posts = array() === $ids ? array() : array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' AND ID IN (" . implode( ',', $ids ) . ')' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
		$terms = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", Import::TERM_PARK ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array( 'posts' => $posts, 'terms' => $terms );
	}

	/**
	 * How long an undo of $run brings every copy back: WordPress empties the Trash EMPTY_TRASH_DAYS after a copy
	 * went in (wp_scheduled_delete()).
	 *
	 * @return array{total:int,gone:int,out:int,until:int}
	 */
	public static function due( string $run, int $closed = 0 ): array {
		global $wpdb;
		$ids = implode( ',', array_map( 'intval', ( new WriteLog() )->refs( $run, 'close', 'trash' ) ) );
		if ( '' === $ids ) {
			return array( 'total' => 0, 'gone' => 0, 'out' => 0, 'until' => 0 );
		}
		$status = array_column( (array) $wpdb->get_results( "SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN ({$ids})", ARRAY_A ), 'post_status', 'ID' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
		$first  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(CAST(m.meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status = 'trash' WHERE m.meta_key = %s AND m.post_id IN ({$ids})", Rows::TRASH_TIME ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
		$first  = $first > 0 ? $first : $closed;
		$total  = substr_count( $ids, ',' ) + 1;
		return array( 'total' => $total, 'gone' => $total - count( $status ), 'out' => count( array_diff( $status, array( 'trash' ) ) ), 'until' => $first > 0 ? $first + EMPTY_TRASH_DAYS * DAY_IN_SECONDS : 0 );
	}

	/**
	 * Keep $run: what it deletes is written down, then its log is forgotten and the deletion is
	 * armed. How many copies it will delete; 0 for a run with no undo log.
	 */
	public static function queue( string $run ): int {
		$log = new WriteLog();
		if ( array() === $log->entries( $run, 1 ) ) {
			return 0;
		}
		$copies = self::copies( $run );
		$left   = self::left();
		$next   = array_filter(
			array(
				'posts' => array_values( array_unique( array_merge( $left['posts'] ?? array(), $copies['posts'] ) ) ),
				'terms' => array_values( array_unique( array_merge( $left['terms'] ?? array(), $copies['terms'] ) ) ),
			)
		);
		if ( array() !== $next ) {
			update_option( Persisted::WPML_DELETE, $next, false ); // never autoloaded: tens of thousands of ids (W-13)
			self::arm();
		}
		if ( array() !== $copies['posts'] ) {
			// Ours to delete now: WordPress' own emptying of the Trash (wp_scheduled_delete(), thirty days on)
			// would run wp_delete_post() and every hook on a copy whose round never came — the importer no longer built.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN (" . implode( ',', $copies['posts'] ) . ')', Rows::TRASH_TIME ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
		}
		$log->forgetRun( $run );
		return count( $copies['posts'] ) + count( $copies['terms'] );
	}

	/**
	 * What is left to delete: its own row, not autoloaded (W-13), read only where an action asks.
	 *
	 * @return array{posts?:list<int>,terms?:list<int>}
	 */
	public static function left(): array {
		$left = get_option( Persisted::WPML_DELETE );
		return is_array( $left ) ? array_filter( array_intersect_key( $left, array( 'posts' => 1, 'terms' => 1 ) ) ) : array();
	}

	/** Delete for up to $budget seconds; true when nothing is left. */
	public static function run( float $budget ): bool {
		$start = microtime( true );
		$left  = self::left();
		if ( array() === $left ) {
			delete_option( Persisted::WPML_DELETE );
			wp_clear_scheduled_hook( Persisted::WPML_DELETE_RUN );
			WpmlCompat::left(); // nothing left to delete: the importer stops being built
			return true;
		}
		while ( array() !== $left && microtime( true ) - $start < $budget ) {
			$kind = isset( $left['posts'] ) ? 'posts' : 'terms';
			foreach ( array_splice( $left[ $kind ], 0, self::BATCH ) as $id ) {
				'posts' === $kind ? self::deletePost( (int) $id ) : self::deleteTerm( (int) $id );
			}
			$left = array_filter( $left );
		}
		array() === $left ? delete_option( Persisted::WPML_DELETE ) : update_option( Persisted::WPML_DELETE, $left, false );
		array() === $left ? wp_clear_scheduled_hook( Persisted::WPML_DELETE_RUN ) : self::arm();
		if ( array() === $left ) {
			WpmlCompat::left();
		}
		return array() === $left;
	}

	private static function arm(): void {
		if ( false === wp_next_scheduled( Persisted::WPML_DELETE_RUN ) ) {
			wp_schedule_single_event( time(), Persisted::WPML_DELETE_RUN );
		}
	}

	/** A copy, on its rows, while it is still in the Trash (wp_delete_post() without its hooks). */
	private static function deletePost( int $id ): void {
		global $wpdb;
		/** @var object{ID:int|string,post_status:string,post_parent:int|string,post_type:string}|null $post */
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_object( $post ) || 'trash' !== $post->post_status ) {
			return; // emptied from the Trash since, or taken out of it by a person: not the close's any more
		}
		$revisions = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$comments  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d", $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Its own children and its attachments up one level, as wp_delete_post() moves them.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_parent = %d WHERE post_parent = %d AND post_type IN (%s, 'attachment')", (int) $post->post_parent, $id, (string) $post->post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( array() !== $comments ) {
			$in = implode( ',', $comments );
			$wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
			$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
			clean_comment_cache( $comments );
		}
		// …and a product's rows in WooCommerce's lookups, which its own delete hook takes.
		$lookup = (string) ( $wpdb->wc_product_meta_lookup ?? '' );
		if ( '' !== $lookup ) {
			$wpdb->delete( $lookup, array( 'product_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$attributes = $wpdb->prefix . 'wc_product_attributes_lookup';
			self::$attributes ??= (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attributes ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( self::$attributes ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$attributes} WHERE product_id = %d OR product_or_parent_id = %d", $id, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}
		}
		self::deleteRows( array_merge( array( $post ), $revisions, self::menuItems( 'post_type', $id ) ) );
		// What our own tables hold of a post, as our delete hooks would take it — never the addresses it
		// retired (RoutesCollector::onDelete()): the copy's id stays an alias, and its 301s with it.
		( new Verdicts() )->forget( PostAbsent::POST, $id );
		( new ParagraphRuns() )->forgetPost( $id );
		( new StringMembership() )->forget( $id );
	}

	/**
	 * The menu items that point at a copy, as wp_get_associated_nav_menu_items() finds them (WPML's menus of the
	 * copies). Not their menu's count: one left high only costs a query, one counted low hides the menu.
	 *
	 * @return list<object>
	 */
	private static function menuItems( string $type, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.* FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_menu_item_type' JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = '_menu_item_object_id' WHERE p.post_type = 'nav_menu_item' AND t.meta_value = %s AND o.meta_value = %s", $type, (string) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Posts on their rows, and then their cache, as wp_delete_post() forgets it: a menu read in between would cache an id that is gone.
	 *
	 * @param list<object> $rows
	 */
	private static function deleteRows( array $rows ): void {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', array_column( $rows, 'ID' ) ) );
		if ( '' !== $in ) {
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
			$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
			foreach ( $rows as $row ) {
				$post = $row instanceof \WP_Post ? $row : new \WP_Post( $row );
				if ( 0 === (int) $post->ID && isset( $row->ID ) && is_numeric( $row->ID ) ) {
					$post->ID = (int) $row->ID;
				}
				clean_post_cache( $post );
			}
		}
	}

	/** A term copy, while it is still set apart: a menu copy's own items, its taxonomy row, and its term and the menu items to it when nothing else names it. */
	private static function deleteTerm( int $tt_id ): void {
		global $wpdb;
		$term = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d AND taxonomy = %s", $tt_id, Import::TERM_PARK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $term <= 0 ) {
			return;
		}
		self::deleteRows( (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.* FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID WHERE r.term_taxonomy_id = %d AND p.post_type = 'nav_menu_item'", $tt_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_id = %d", $term ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->termmeta, array( 'term_id' => $term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->terms, array( 'term_id' => $term ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::deleteRows( self::menuItems( 'taxonomy', $term ) ); // only now: while a row names the term, an item may mean that one
			( new Verdicts() )->forget( PostAbsent::TERM, $term );
			( new TermClaims() )->onDeleteTerm( $term );
		}
		wp_cache_delete( $term, 'terms' );
		wp_cache_delete( $term, 'term_meta' );
	}
}
