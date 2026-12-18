<?php
/**
 * The terms' claim (`_zl_name_hash`, `_zl_desc_hash`, `_zl_term_string`), materialized at the write of the
 * stamps, so the Strings pool reads an anti-join and never derives it from the unindexed `meta_value`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Routing\TermRoutesCollector;

final class TermClaims {

	/**
	 * THE THREE STAMP KEYS, in one place.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array(
			TermRoutesCollector::NAME_HASH_META,
			TaxonomyTranslator::DESC_HASH_META,
			TaxonomyTranslator::STRINGS_META,
		);
	}

	/**
	 * Listen on every write that can change a term's claim. `delete_term` is a belt: a term
	 * row deleted without its meta would otherwise leave claims for a term that is not there.
	 */
	public function register(): void {
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'onStampWrite' ), 10, 3 );
		}
		add_action( 'delete_term', array( $this, 'onDeleteTerm' ) );
	}

	/**
	 * A term-meta row was added, changed or removed: if it is one of ours, make the
	 * table say what the meta table says about that (term, key).
	 *
	 * @param int|int[] $meta_id  ignored — the pair is re-derived, never trusted.
	 * @param int       $term_id
	 * @param string    $meta_key
	 */
	public function onStampWrite( $meta_id, $term_id, $meta_key = '' ): void {
		$meta_key = (string) $meta_key;
		if ( ! in_array( $meta_key, self::keys(), true ) ) {
			return;
		}
		$this->resync( (int) $term_id, $meta_key );
	}

	/**
	 * A term went: every claim it held goes with it.
	 *
	 * @param mixed $term_id
	 */
	public function onDeleteTerm( $term_id ): void {
		global $wpdb;
		if ( ! Schema::has( Schema::TERM_CLAIMS_SINCE ) ) {
			return; // no table yet — see resync()
		}
		$wpdb->delete( Schema::termClaims(), array( 'term_id' => is_numeric( $term_id ) ? (int) $term_id : 0 ), array( '%d' ) );
	}

	/** One (term, stamp key) pair, made to match the meta table. */
	private function resync( int $term_id, string $meta_key ): void {
		global $wpdb;
		// NO TABLE YET (Schema::has(): the upgrade's first request is still creating it). Nothing
		// is lost by skipping: the table's own rung (`zl_term_claims_v1`) builds it whole from the
		// term meta after the schema is stamped, and until it has run nothing reads it
		// (StringMembership::claimJoin() derives the claim instead).
		if ( $term_id <= 0 || ! Schema::has( Schema::TERM_CLAIMS_SINCE ) ) {
			return;
		}
		$table = Schema::termClaims();
		$wpdb->delete( $table, array( 'term_id' => $term_id, 'meta_key' => $meta_key ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.DirectDatabaseQuery -- indexed (term_id, meta_key) column on custom zl_term_claims table.
		// Straight off the meta table, not through get_term_meta(): the meta cache
		// for this term may or may not have been primed with the write that brought
		// us here, depending on which of the three hooks fired and whether anything
		// else on the request had read the term. The table is the one answer that
		// cannot be a cached older one.
		$values = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$term_id,
				$meta_key
			)
		);
		foreach ( array_unique( array_map( 'strval', $values ) ) as $hash ) {
			// A stamp is an md5 hex digest or it is not a stamp. The column is
			// CHAR(32), so anything else would be stored truncated and would claim a
			// hash nobody has — silently taking a real string out of the pool.
			if ( 32 !== strlen( $hash ) ) {
				continue;
			}
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (hash, term_id, meta_key) VALUES (%s, %d, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$hash,
					$term_id,
					$meta_key
				)
			);
		}
	}

	/**
	 * Build the whole table from the stamps that exist (the DB_VERSION 12 migration, and the repair verb).
	 *
	 * @return int rows the table now holds
	 */
	public function rebuildAll(): int {
		global $wpdb;
		$table = Schema::termClaims();
		$keys  = self::keys();
		$in    = MemoryState::placeholders( count( $keys ), '%s', ', ' );
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (hash, term_id, meta_key)
				 SELECT tm.meta_value, tm.term_id, tm.meta_key
				 FROM {$wpdb->termmeta} tm
				 WHERE tm.meta_key IN ( {$in} ) AND CHAR_LENGTH( tm.meta_value ) = 32", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$keys
			)
		);
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
