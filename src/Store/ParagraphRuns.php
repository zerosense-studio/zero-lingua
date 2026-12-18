<?php
/**
 * Which paragraph each old piece belongs to, materialized: the table half of Translate\ParagraphPieces
 * (DB_VERSION 13). Only stores and reads; the derivation stays in ParagraphPieces.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class ParagraphRuns {

	/** The schema that has the table. */
	public const DB_VERSION = 13;

	/** Rows per INSERT. */
	private const CHUNK = 500;

	/** May the table be asked instead of the trees? Filled by a pass, on a schema that has it. */
	public static function authoritative(): bool {
		return self::dbVersion() >= self::DB_VERSION && (bool) get_option( Persisted::PARAGRAPH_RUNS, false );
	}

	/** A pass walked every post and wrote each one's rows: the table answers from now on. */
	public static function markFilled(): void {
		if ( self::dbVersion() >= self::DB_VERSION ) {
			update_option( Persisted::PARAGRAPH_RUNS, 1, true );
		}
	}

	private static function dbVersion(): int {
		$v = get_option( Persisted::DB_VERSION, 0 );
		return is_numeric( $v ) ? (int) $v : 0;
	}

	/**
	 * A post's rows, REPLACED: delete-then-insert, as membership is (StringMembership:: replacePost()). A post
	 * whose tree composes nothing is left with no rows.
	 *
	 * @param array<int,array{run:string,paragraph:string}> $rows
	 */
	public function replacePost( int $post_id, array $rows ): void {
		global $wpdb;
		if ( $post_id <= 0 || self::dbVersion() < self::DB_VERSION ) {
			return;
		}
		$table = Schema::paragraphRuns();
		$pairs = array();
		foreach ( $rows as $row ) {
			$run       = (string) $row['run'];
			$paragraph = (string) $row['paragraph'];
			if ( 32 === strlen( $run ) && 32 === strlen( $paragraph ) ) {
				$pairs[ $run . $paragraph ] = array( $run, $paragraph );
			}
		}
		$stored = array();
		$runs   = array();
		foreach ( $this->rowsOf( $post_id ) as $row ) {
			$stored[] = $row['run'] . $row['paragraph'];
			$runs[]   = (string) $row['run'];
		}
		// A read that failed answers no rows, which is no proof there are none: written.
		if ( '' === (string) ( $wpdb->last_error ?? '' ) && StringMembership::sameSet( $stored, array_keys( $pairs ) ) ) {
			return;
		}
		StringMembership::loosen( array_diff( $runs, array_column( $pairs, 0 ) ) ); // a piece no paragraph keeps ages from now
		$wpdb->delete( $table, array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table's own maintenance write
		foreach ( array_chunk( array_values( $pairs ), self::CHUNK ) as $chunk ) {
			$values = array();
			$args   = array();
			foreach ( $chunk as $pair ) {
				$values[] = '(%s, %s, %d)';
				$args[]   = $pair[0];
				$args[]   = $pair[1];
				$args[]   = $post_id;
			}
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (run, paragraph, post_id) VALUES " . implode( ', ', $values ), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- the VALUES list is built of placeholders above
		}
	}

	/** The post is gone for good (not trashed): its rows go with it. */
	public function forgetPost( int $post_id ): void {
		global $wpdb;
		if ( $post_id <= 0 || self::dbVersion() < self::DB_VERSION ) {
			return;
		}
		StringMembership::loosen( array_column( $this->rowsOf( $post_id ), 'run' ) );
		$wpdb->delete( Schema::paragraphRuns(), array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the table's own maintenance write
	}

	/**
	 * Which posts hold a paragraph that has one of these runs: run => post ids. One indexed
	 * probe per chunk.
	 *
	 * @param string[] $runs
	 * @return array<string,array<int,int>>
	 */
	public function postsHolding( array $runs ): array {
		global $wpdb;
		$runs = array_values( array_unique( array_filter( array_map( 'strval', $runs ), static fn( string $h ): bool => 32 === strlen( $h ) ) ) );
		$out  = array();
		foreach ( array_chunk( $runs, self::CHUNK ) as $chunk ) {
			$in = MemoryState::placeholders( count( $chunk ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT run, post_id FROM ' . Schema::paragraphRuns() . " WHERE run IN ({$in})", ...$chunk ), ARRAY_N ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
				$out[ (string) $row[0] ][] = (int) $row[1];
			}
		}
		return $out;
	}

	/**
	 * A post's rows as stored — what a check compares against the tree.
	 *
	 * @return array<int,array{run:string,paragraph:string}>
	 */
	public function rowsOf( int $post_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT run, paragraph FROM ' . Schema::paragraphRuns() . ' WHERE post_id = %d ORDER BY run, paragraph', $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- a table name
		return array_map( static fn( array $r ): array => array( 'run' => (string) $r['run'], 'paragraph' => (string) $r['paragraph'] ), $rows );
	}

	/**
	 * THE ANTI-JOIN the list of tombstones folds into its own query: a SQL predicate over a
	 * strings alias that is true when no paragraph has that row as a run. Only meaningful
	 * while authoritative() — the caller asks that first.
	 */
	public static function notAPieceSql( string $alias ): string {
		return ' AND NOT EXISTS ( SELECT 1 FROM ' . Schema::paragraphRuns() . " zlpr WHERE zlpr.run = {$alias}.hash )";
	}
}
