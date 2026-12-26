<?php
/**
 * The source rows a person removes, and how they are put back. A piece of TranslationMemory (L26303): its own
 * state and its collaborators by constructor; what the pieces share lives in MemoryState.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class Removal {

	public function __construct( private readonly MemoryState $state, private readonly PurgeQueue $purge, private readonly Gates $gates, private readonly Ownership $ownership, private readonly SetAside $setAside ) {}

	/**
	 * Forgets source rows nothing uses.
	 *
	 * @param string[] $hashes $producer: the one producer whose rows these are (CODE; FORM, WsFormTranslator::forgetForeignRows())
	 */
	public function forgetUnusedSources( array $hashes, int $producer = Producer::CODE ): int {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return 0;
		}
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		$ph      = MemoryState::placeholders( count( $hashes ) );

		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE s FROM {$strings} s
				 WHERE s.hash IN ({$ph})
				   AND s.producers = %d
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )
				   AND NOT EXISTS ( SELECT 1 FROM {$map} m WHERE m.hash = s.hash )",
				...array_merge( $hashes, array( $producer ) )
			)
		);
	}

	/**
	 * One batch of the orphan prune (Core\HistoryPrune, L27003), rows after $after by hash: a tombstone
	 * nothing has held for $days (StringMembership::loosen()) that carries nothing goes — no translation,
	 * post, paragraph, term claim, lock, written_in or text set aside; not a field no post collected
	 * (a non-live object's, never re-collected); nothing with history in those days. With $claimed,
	 * a reclaimable global no container claims (L27041). Set-aside texts are read per batch.
	 *
	 * @param array<string,true>|null $claimed hash => true, what live containers claim (Core\HistoryPrune::claimed()); null: no global goes
	 *
	 * @return array{after:string,deleted:int,done:bool}
	 */
	public function forgetOrphans( string $after, int $days, int $limit = 500, ?array $claimed = null ): array {
		global $wpdb;
		$s     = Schema::strings();
		$batch = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT hash FROM {$s} WHERE hash > %s ORDER BY hash LIMIT %d", $after, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( array() === $batch ) {
			return array( 'after' => $after, 'deleted' => 0, 'done' => true );
		}
		$upto  = (string) end( $batch );
		$aside = $this->setAside->asideHashesIn( $after, $upto );
		if ( MemoryState::readFailed() ) {
			return array( 'after' => $after, 'deleted' => 0, 'done' => true ); // whose text is set aside is unknown: nothing goes today
		}
		$aside   = array_merge( $aside, array_filter( $batch, static fn( string $h ): bool => isset( $claimed[ $h ] ) ) );
		$written = Schema::has( Schema::WRITTEN_IN_SINCE ) ? " AND s.written_in = ''" : '';
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE s FROM {$s} s WHERE s.hash > %s AND s.hash <= %s AND s.locked = 0{$written} AND ( s.is_global = 0 AND ( s.producers & " . ( Producer::FIELD | Producer::POST ) . " ) <> " . Producer::FIELD . " AND s.updated_at < NOW() - INTERVAL %d DAY" . ( null === $claimed ? '' : ' OR s.is_global = 1 AND s.producers <> 0 AND ( s.producers | ' . Producer::RECLAIMABLE . ' ) = ' . Producer::RECLAIMABLE . ' AND s.updated_at < NOW() - INTERVAL ' . max( $days, 30 ) . ' DAY' ) . " ) AND s.hash NOT IN (" . implode( ',', array_fill( 0, count( $aside ) + 1, '%s' ) ) . ') AND NOT EXISTS (SELECT 1 FROM ' . Schema::translations() . ' t WHERE t.hash = s.hash) AND NOT EXISTS (SELECT 1 FROM ' . Schema::history() . " h WHERE h.hash = s.hash AND h.created_at > NOW() - INTERVAL {$days} DAY) AND NOT EXISTS (SELECT 1 FROM " . Schema::stringPost() . ' m WHERE m.hash = s.hash) AND NOT EXISTS (SELECT 1 FROM ' . Schema::paragraphRuns() . ' r WHERE r.run = s.hash) AND NOT EXISTS (SELECT 1 FROM ' . Schema::termClaims() . ' c WHERE c.hash = s.hash)', $after, $upto, $days, '', ...array_values( $aside ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		return array( 'after' => $upto, 'deleted' => $deleted, 'done' => count( $batch ) < $limit );
	}

	/* ------------------------------------------- the source rows a person removes == */

	/**
	 * Tombstones that carry work (a translation or set-aside text), hash => when last written, newest first, for
	 * `/source-rows/tombstones`.
	 *
	 * @return array<string,string> hash => the last time its work was written, newest first
	 */
	public function tombstonesWithWork( string $also = '' ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		$out     = array();
		foreach ( (array) $wpdb->get_results( "SELECT t.hash, MAX( t.updated_at ) FROM {$trans} t JOIN {$strings} s ON s.hash = t.hash WHERE s.is_global = 0 AND NOT EXISTS ( SELECT 1 FROM {$map} sp WHERE sp.hash = s.hash ){$also} GROUP BY t.hash", ARRAY_N ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table names, and a predicate built of table names
			$out[ (string) $row[0] ] = (string) $row[1];
		}
		$wpdb->flush(); // the result set is copied above; do not keep a second one
		$aside = array();
		foreach ( $this->setAside->setAsideAll() as $entry ) {
			$hash           = is_scalar( $entry['hash'] ?? null ) ? (string) $entry['hash'] : '';
			$at             = is_scalar( $entry['at'] ?? null ) ? (string) $entry['at'] : '';
			$aside[ $hash ] = max( $aside[ $hash ] ?? '', $at );
		}
		foreach ( array() === $aside ? array() : $this->ownership->tombstoneHashes( array_keys( $aside ) ) as $hash ) {
			$out[ $hash ] = max( $out[ $hash ] ?? '', $aside[ $hash ] );
		}
		arsort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Unsorted tombstone hashes that carry work (translations or set-aside copies): used by
	 * count-only paths so they skip `MAX(updated_at)` aggregation and sorting.
	 *
	 * @return string[]
	 */
	public function tombstoneHashesWithWork( string $also = '' ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		$seen    = array();
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT t.hash FROM {$trans} t JOIN {$strings} s ON s.hash = t.hash WHERE s.is_global = 0 AND NOT EXISTS ( SELECT 1 FROM {$map} sp WHERE sp.hash = s.hash ){$also}" ) as $hash ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table names, and a predicate built of table names
			$seen[ (string) $hash ] = true;
		}
		$wpdb->flush();
		$aside = array();
		foreach ( $this->setAside->setAsideAll() as $entry ) {
			$hash = is_scalar( $entry['hash'] ?? null ) ? (string) $entry['hash'] : '';
			if ( '' !== $hash && ! isset( $seen[ $hash ] ) ) {
				$aside[ $hash ] = true;
			}
		}
		foreach ( array() === $aside ? array() : $this->ownership->tombstoneHashes( array_map( 'strval', array_keys( $aside ) ) ) as $hash ) {
			$seen[ $hash ] = true;
		}
		return array_map( 'strval', array_keys( $seen ) );
	}

	/**
	 * A source row whole (row, every translation, every set-aside text), raw, so a removal's undo puts it back
	 * byte for byte.
	 *
	 * @param string[] $hashes
	 * @return array<string,array{source:array<string,?string>,translations:array<int,array<string,?string>>,aside:array<int,array{option_name:string,option_value:string}>}> hash => …, only the hashes that have a source row
	 */
	public function sourceRowsFor( array $hashes, bool $for_update = false ): array {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), static fn( string $h ): bool => 1 === preg_match( '/^[a-f0-9]{32}$/', $h ) ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$in      = MemoryState::placeholders( count( $hashes ) );
		$lock    = $for_update ? ' FOR UPDATE' : '';
		$out     = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$strings} WHERE hash IN ({$in}){$lock}", ...$hashes ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			$out[ (string) $row['hash'] ] = array(
				'source'       => $row,
				'translations' => array(),
				'aside'        => array(),
			);
		}
		if ( array() === $out ) {
			return array();
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$trans} WHERE hash IN ({$in}) ORDER BY hash, lang, context{$lock}", ...$hashes ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			if ( isset( $out[ (string) $row['hash'] ] ) ) {
				$out[ (string) $row['hash'] ]['translations'][] = $row;
			}
		}
		foreach ( array_keys( $out ) as $hash ) {
			$like = $wpdb->esc_like( Persisted::SET_ASIDE . $hash . '_' ) . '%';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC{$lock}", $like ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$out[ $hash ]['aside'][] = array(
					'option_name'  => (string) $row['option_name'],
					'option_value' => (string) $row['option_value'],
				);
			}
		}
		return $out;
	}

	/**
	 * WHICH OF THESE HASHES A POST HOLDS, read NOW — drafts included, because membership is what authorization
	 * reads and a draft is somebody's content.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function heldByPosts( array $hashes, bool $for_update = false ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$map  = Schema::stringPost();
		$in   = MemoryState::placeholders( count( $hashes ) );
		$lock = $for_update ? ' FOR UPDATE' : '';
		return array_values( array_unique( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT hash FROM {$map} WHERE hash IN ({$in}){$lock}", ...$hashes ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
	}

	/**
	 * Of $hashes, the source rows only a visitor wrote (Producer::VISITOR and nothing else):
	 * what may go with the comment or review it came from.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function visitorOnly( array $hashes ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$in = MemoryState::placeholders( count( $hashes ) );
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT hash FROM ' . Schema::strings() . " WHERE producers = %d AND hash IN ({$in})", ...array_merge( array( Producer::VISITOR ), $hashes ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
	}

	/**
	 * THE SOURCE ROWS GO — each with every translation and every set-aside text of its key.
	 *
	 * @param string[] $hashes
	 * @return int|null the source rows deleted; null when a statement failed (the caller rolls back)
	 */
	public function forgetSourceRows( array $hashes ): ?int {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return 0;
		}
		global $wpdb;
		$in = MemoryState::placeholders( count( $hashes ) );
		$this->forgetCachedRows( $hashes );
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::translations() . " WHERE hash IN ({$in})", ...$hashes ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			return null;
		}
		foreach ( $hashes as $hash ) {
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Persisted::SET_ASIDE . $hash . '_' ) . '%' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				return null;
			}
		}
		$gone = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::strings() . " WHERE hash IN ({$in})", ...$hashes ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
		if ( false === $gone ) {
			return null;
		}
		foreach ( $hashes as $hash ) {
			unset( $this->state->global_memo[ $hash ], $this->state->owners_memo[ $hash ], $this->state->source_rows[ $hash ] );
			$this->purge->markDirty( $hash );
		}
		return (int) $gone;
	}

	/**
	 * The undo of a removal: sourceRowsFor()'s rows go back as they were, with INSERT IGNORE,
	 * so a row registered again or a translation written since stays (counted in `kept`).
	 *
	 * @param array<string,array{source:array<string,?string>,translations:array<int,array<string,?string>>,aside:array<int,array{option_name:string,option_value:string}>}> $rows sourceRowsFor()'s answer
	 * @return array{rows:int,sources:int,translations:int,aside:int,kept:int,failed:bool} `rows`: the rows something came back to
	 */
	public function restoreSourceRows( array $rows ): array {
		global $wpdb;
		$out = array(
			'rows'         => 0,
			'sources'      => 0,
			'translations' => 0,
			'aside'        => 0,
			'kept'         => 0,
			'failed'       => false,
		);
		$insert = static function ( string $table, array $row ) use ( $wpdb ): ?int {
			$cols = array();
			$vals = array();
			$args = array();
			foreach ( $row as $col => $value ) {
				if ( 1 !== preg_match( '/^[a-z_]+$/', (string) $col ) ) {
					continue;
				}
				$cols[] = '`' . $col . '`';
				if ( null === $value ) {
					$vals[] = 'NULL';
					continue;
				}
				$vals[] = '%s';
				$args[] = (string) $value;
			}
			$sql = "INSERT IGNORE INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')';
			$res = $wpdb->query( array() === $args ? $sql : $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			return false === $res ? null : (int) $res;
		};
		$hashes  = array();
		$slotted = false;
		foreach ( $rows as $hash => $row ) {
			$hashes[] = (string) $hash;
			$before   = $out['sources'] + $out['translations'] + $out['aside'];
			$n        = $insert( Schema::strings(), (array) $row['source'] );
			if ( null === $n ) {
				$out['failed'] = true;
				continue;
			}
			$out['sources'] += $n;
			foreach ( (array) $row['translations'] as $tr ) {
				$n = $insert( Schema::translations(), (array) $tr );
				if ( null === $n ) {
					$out['failed'] = true;
					continue;
				}
				$out['translations'] += $n;
				$out['kept']         += 1 - $n;
				$slotted              = $slotted || '' !== (string) ( $tr['context'] ?? '' );
			}
			foreach ( (array) $row['aside'] as $aside ) {
				$n = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", (string) $aside['option_name'], (string) $aside['option_value'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( false === $n ) {
					$out['failed'] = true;
					continue;
				}
				$out['aside'] += (int) $n;
			}
			if ( $out['sources'] + $out['translations'] + $out['aside'] > $before ) {
				++$out['rows'];
			}
		}
		// A cached MISS is a cached answer too: a reader that asked while the row was gone
		// stored «nothing here» under the same key the restored translation answers to.
		$this->forgetCachedRows( $hashes );
		if ( $slotted ) {
			$this->gates->forgetSlotted();
		} else {
			$this->gates->forgetMedia();
		}
		foreach ( $hashes as $hash ) {
			unset( $this->state->global_memo[ $hash ], $this->state->owners_memo[ $hash ] );
			$this->purge->markDirty( $hash );
		}
		return $out;
	}

	/**
	 * Every cached answer about these hashes' translations, in every language and slot — hits and misses alike.
	 *
	 * @param string[] $hashes
	 */
	private function forgetCachedRows( array $hashes ): void {
		if ( array() === $hashes ) {
			return;
		}
		global $wpdb;
		$in   = MemoryState::placeholders( count( $hashes ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT hash, lang, context FROM ' . Schema::translations() . " WHERE hash IN ({$in})", ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
		$slot = false;
		foreach ( $rows as $row ) {
			$context = (string) ( $row['context'] ?? '' );
			$key     = (string) $row['lang'] . '|' . (string) $row['hash'] . ( '' === $context ? '' : '|' . $context );
			unset( $this->state->cache[ $key ] );
			MemoryState::forget( $key );
			$slot = $slot || '' !== $context;
		}
		if ( $slot ) {
			$this->gates->forgetSlotted();
		} elseif ( array() !== array_intersect( $hashes, array_keys( $this->gates->mediaHashes() ) ) ) {
			$this->gates->forgetMedia();
		}
	}
}
