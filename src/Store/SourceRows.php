<?php
/**
 * The source rows (`zl_strings`): the upsert, its machine verdict and seal, and the source lock (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Translate\Extractor;

final class SourceRows {

	/** @var (\Closure(string):?string)|null skeleton => the language this request served it in (Resolver::servedAs()) */
	public ?\Closure $servedAs = null;

	public function __construct( private readonly MemoryState $state, private readonly PurgeQueue $purge ) {}

	/**
	 * Insert or refresh a source string; false when the DB write fails.
	 * $global is a one-way latch (GREATEST()): no post-scoped collector can clear site-wide provenance.
	 * $producer (Store\Producer bit) is OR'd, never cleared; an unattributed row is never deleted.
	 * Also seals `machine`/`machine_rule` (Extractor::verdict()) in the same statement as `source_text`,
	 * so they never disagree (L15388). `locked` is a human decision and stays out of this column list.
	 */
	public function upsertSource( string $hash, string $source, bool $global = false, int $producer = 0 ): bool {
		global $wpdb;
		$table = Schema::strings();
		if ( ! Schema::has( Schema::MACHINE_SINCE ) ) {
			// A SCHEMA STAMPED BEFORE THE SEAL (Schema::has(): the upgrade's first request is
			// still bringing the tables up to date). The row is written without naming the two
			// columns, so it lands UNSEALED — `machine_rule` 0 once dbDelta adds it — and the
			// seal pass (`zl_machine_sealed_v1`, and the wp-admin filter on its way in) seals it
			// like every row that was there before. Naming them failed the write and lost it.
			$ok = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (hash, source_text, is_global, producers) VALUES (%s, %s, %d, %d)
					 ON DUPLICATE KEY UPDATE
						source_text = VALUES(source_text),
						is_global = GREATEST(is_global, VALUES(is_global)),
					updated_at = IF(VALUES(is_global) = 1, NOW(), updated_at),
						producers = producers | VALUES(producers)",
					$hash,
					$source,
					$global ? 1 : 0,
					$producer
				)
			);
			if ( false !== $ok ) {
				unset( $this->state->global_memo[ $hash ] );
				$this->noteSourceRow( $hash, $source, $global, $producer );
			}
			return false !== $ok;
		}
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (hash, source_text, is_global, producers, machine, machine_rule) VALUES (%s, %s, %d, %d, %d, %d)
				 ON DUPLICATE KEY UPDATE
					source_text = VALUES(source_text),
					is_global = GREATEST(is_global, VALUES(is_global)),
					updated_at = IF(VALUES(is_global) = 1, NOW(), updated_at),
					producers = producers | VALUES(producers),
					machine = VALUES(machine),
					machine_rule = VALUES(machine_rule)",
				$hash,
				$source,
				$global ? 1 : 0,
				$producer,
				MemoryState::judge( $source ),
				Extractor::MACHINE_RULE
			)
		);
		if ( false !== $ok ) {
			unset( $this->state->global_memo[ $hash ] );
			$this->noteSourceRow( $hash, $source, $global, $producer, array( 'machine' => MemoryState::judge( $source ), 'machine_rule' => Extractor::MACHINE_RULE ) );
		}
		// A NEW row (1: inserted) holding what this request served as a translation (L26873).
		$lang = 1 === $ok && null !== $this->servedAs ? ( $this->servedAs )( $source ) : null;
		if ( null !== $lang ) {
			SavedBack::note( $hash, $lang, 0, '', $source );
		}
		return false !== $ok;
	}

	/**
	 * THE SOURCE ROWS OF A LIST, read once, so a collector that upserts on every look can see it has nothing to
	 * write (sourceRowHolds()).
	 *
	 * @param string[] $hashes
	 * @return string[] the hashes this call read — what unprimeSourceRows() gives back
	 */
	public function primeSourceRows( array $hashes ): array {
		$hashes = array_values( array_diff( array_unique( array_filter( array_map( 'strval', $hashes ) ) ), array_keys( $this->state->source_rows ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		global $wpdb;
		$columns = 'hash, source_text, is_global, producers' . ( Schema::has( Schema::MACHINE_SINCE ) ? ', machine, machine_rule' : '' );
		$read    = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$in   = MemoryState::placeholders( count( $chunk ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM " . Schema::strings() . " WHERE hash IN ({$in})", ...$chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			if ( ! is_array( $rows ) ) {
				continue; // a failed read proves nothing: those rows stay unknown, and are written
			}
			foreach ( $chunk as $hash ) {
				$this->state->source_rows[ $hash ] = false;
				$read[]                     = $hash;
			}
			foreach ( $rows as $row ) {
				$known = array(
					'source_text' => (string) $row['source_text'],
					'is_global'   => (int) $row['is_global'],
					'producers'   => (int) $row['producers'],
				);
				if ( array_key_exists( 'machine', $row ) ) {
					$known['machine']      = (int) $row['machine'];
					$known['machine_rule'] = (int) $row['machine_rule'];
				}
				$this->state->source_rows[ (string) $row['hash'] ] = $known;
			}
		}
		return $read;
	}

	/**
	 * Forget what primeSourceRows() read, the ROWS untouched — for a caller that primes one
	 * post at a time and must not keep every post's texts in memory while it walks a site
	 * (Translate\Collector::onSave(), under a re-collect drain). Not forgetSourceRows(),
	 * which deletes them.
	 *
	 * @param string[] $hashes
	 */
	public function unprimeSourceRows( array $hashes ): void {
		foreach ( $hashes as $hash ) {
			unset( $this->state->source_rows[ (string) $hash ] );
		}
	}

	/** Read a source text already loaded by primeSourceRows(), or null when absent/unprimed. */
	public function primedSource( string $hash ): ?string {
		$row = $this->state->source_rows[ $hash ] ?? null;
		return is_array( $row ) ? $row['source_text'] : null;
	}

	/** Would upsertSource() with these arguments change nothing? */
	public function sourceRowHolds( string $hash, string $source, bool $global, int $producer ): bool {
		$row = $this->state->source_rows[ $hash ] ?? false;
		if ( ! is_array( $row ) ) {
			return false;
		}
		if ( $row['source_text'] !== $source || $row['is_global'] < ( $global ? 1 : 0 ) || ( $row['producers'] & $producer ) !== $producer ) {
			return false;
		}
		if ( ! Schema::has( Schema::MACHINE_SINCE ) ) {
			return true;
		}
		return isset( $row['machine'], $row['machine_rule'] ) && MemoryState::judge( $source ) === $row['machine'] && Extractor::MACHINE_RULE === $row['machine_rule'];
	}

	/**
	 * After an upsert: what the row holds AT LEAST (is_global and producers only grow).
	 *
	 * @param array{machine?:int,machine_rule?:int} $machine
	 */
	private function noteSourceRow( string $hash, string $source, bool $global, int $producer, array $machine = array() ): void {
		$was                        = $this->state->source_rows[ $hash ] ?? false;
		$this->state->source_rows[ $hash ] = array(
			'source_text' => $source,
			'is_global'   => max( is_array( $was ) ? $was['is_global'] : 0, $global ? 1 : 0 ),
			'producers'   => ( is_array( $was ) ? $was['producers'] : 0 ) | $producer,
		) + $machine;
	}

	/**
	 * One chunk of rows whose verdict is missing or sealed under an older rule (Core\Upgrader sweep). Walks in
	 * primary key order from a cursor, so the sweep resumes without bookkeeping.
	 *
	 * @return array<string,string> hash => source_text, in hash order
	 */
	public function unsealedChunk( string $after = '', int $limit = 500 ): array {
		global $wpdb;
		// No seal columns yet (Schema::has(): the upgrade's first request is still adding
		// them): nothing to seal until they exist, and asking would be an error.
		if ( ! Schema::has( Schema::MACHINE_SINCE ) ) {
			return array();
		}
		$table = Schema::strings();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT hash, source_text FROM {$table}
				 WHERE hash > %s AND machine_rule <> %d
				 ORDER BY hash ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$after,
				Extractor::MACHINE_RULE,
				max( 1, $limit )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * Seal the verdict on rows the sweep has judged: one statement per chunk, the three values folded into a CASE
	 * so a mixed chunk is still one round trip.
	 *
	 * @param array<string,int> $verdicts hash => Extractor::verdict() (OWED, MACHINE, FIGURE)
	 * @return int rows sealed (the size of the set, not the rows MySQL says changed)
	 */
	public function sealMachine( array $verdicts ): int {
		global $wpdb;
		if ( empty( $verdicts ) || ! Schema::has( Schema::MACHINE_SINCE ) ) {
			return 0;
		}
		$table = Schema::strings();
		$by    = array(
			Extractor::MACHINE => array(),
			Extractor::FIGURE  => array(),
		);
		$all   = array();
		foreach ( $verdicts as $hash => $verdict ) {
			$hash  = (string) $hash;
			$all[] = $hash;
			if ( isset( $by[ (int) $verdict ] ) ) {
				$by[ (int) $verdict ][] = $hash;
			}
		}
		$in   = MemoryState::placeholders( count( $all ), '%s', ', ' );
		$when = '';
		foreach ( $by as $verdict => $hashes ) {
			if ( array() !== $hashes ) {
				$when .= ' WHEN hash IN ( ' . MemoryState::placeholders( count( $hashes ), '%s', ', ' ) . " ) THEN {$verdict}";
			}
		}
		$case = '' === $when ? '0' : "CASE{$when} ELSE 0 END";
		$args = array_merge( array( Extractor::MACHINE_RULE ), $by[ Extractor::MACHINE ], $by[ Extractor::FIGURE ], $all );
		$ok   = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$table} SET machine_rule = %d, machine = {$case} WHERE hash IN ( {$in} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				...$args
			)
		);
		return false === $ok ? 0 : count( $all );
	}

	/**
	 * Seal every unsealed row, one chunk at a time (the backfill and any re-seal).
	 *
	 * @return int rows sealed
	 */
	public function sealUnsealed( int $limit = 500 ): int {
		$limit  = max( 1, $limit );
		$after  = '';
		$sealed = 0;
		while ( true ) {
			$chunk = $this->unsealedChunk( $after, $limit );
			if ( empty( $chunk ) ) {
				return $sealed;
			}
			$verdicts = array();
			foreach ( $chunk as $hash => $source ) {
				$verdicts[ $hash ] = MemoryState::judge( $source );
			}
			$done = $this->sealMachine( $verdicts );
			if ( $done <= 0 ) {
				return $sealed; // the write did not land; the next request retries.
			}
			$sealed += $done;
			$after   = (string) array_key_last( $chunk );
		}
	}

	/**
	 * Lock (or unlock) source rows against machine translation. One decision per text, not per language: a key
	 * untranslatable in one language is in all.
	 *
	 * @param string[] $hashes
	 * @return int Rows whose lock state actually changed.
	 */
	public function setLocked( array $hashes, bool $locked ): int {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return 0;
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$affected     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET locked = %d WHERE hash IN ({$placeholders}) AND locked <> %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				...array_merge( array( $locked ? 1 : 0 ), $hashes, array( $locked ? 1 : 0 ) )
			)
		);
		if ( false === $affected ) {
			return 0;
		}
		if ( $affected > 0 ) {
			$this->forgetServed( $hashes );
		}
		return (int) $affected;
	}

	/**
	 * Drop the serving cache for these hashes, in every language that has a row, so a lock
	 * takes effect on the next request. A language with no row already answers null (source).
	 *
	 * @param string[] $hashes
	 */
	private function forgetServed( array $hashes ): void {
		global $wpdb;
		$this->state->link_memo = array(); // a lock moves what a paragraph's links serve too
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		// EVERY context, not just the default one.
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT DISTINCT hash, lang, context FROM {$table} WHERE hash IN ({$placeholders})", ...$hashes ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$context = (string) ( $row['context'] ?? '' );
			$key     = (string) $row['lang'] . '|' . (string) $row['hash'] . ( '' === $context ? '' : '|' . $context );
			unset( $this->state->cache[ $key ] );
			MemoryState::forget( $key );
		}
		foreach ( $hashes as $hash ) {
			// The page-cache signal: a locked string changes what the PAGE renders,
			// exactly as approving one does, so it rides the same shutdown purge.
			$this->purge->markDirty( $hash );
		}
	}

	/**
	 * Which of these hashes are locked for this language: the one reader, in bulk (AiTranslator::translateMap).
	 *
	 * @param string[] $hashes
	 * @return string[] The locked subset, in no particular order.
	 */
	public function lockedAmong( array $hashes, string $lang ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		return array_map(
			'strval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT hash FROM {$table} WHERE locked = 1 AND hash IN ({$placeholders})", ...$hashes ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
	}

	/**
	 * Which of these hashes are not yet site-global with this producer's bit.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function unstamped( array $hashes, int $producer ): array {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( empty( $hashes ) ) {
			return array();
		}
		global $wpdb;
		$table        = Schema::strings();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT hash FROM {$table} WHERE is_global = 1 AND ( producers & %d ) > 0 AND hash IN ({$placeholders})", ...array_merge( array( $producer ), $hashes ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		$done = array();
		foreach ( $rows as $row ) {
			$done[ (string) $row['hash'] ] = true;
		}
		return array_values( array_filter( $hashes, static fn( string $hash ): bool => ! isset( $done[ $hash ] ) ) );
	}

	/** Is this one source row locked against machine translation in this language? */
	public function isLocked( string $hash, string $lang ): bool {
		return ! empty( $this->lockedAmong( array( $hash ), $lang ) );
	}

	/**
	 * Which language these sources are written in ('' = the default): only rows that exist, as
	 * setLocked(). Nothing served changes; the AI's source language and the owed count read it (L27077).
	 *
	 * @param string[] $hashes
	 */
	public function setWrittenIn( array $hashes, string $code ): int {
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes || ! Schema::has( Schema::WRITTEN_IN_SINCE ) ) {
			return 0;
		}
		global $wpdb;
		$table = Schema::strings();
		$in    = MemoryState::placeholders( count( $hashes ) );
		$moved = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET written_in = %s WHERE hash IN ({$in})", ...array_merge( array( $code ), $hashes ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		if ( '' !== $code ) {
			PostAbsent::setFlag( PostAbsent::TEXT_WRITTEN, true );
		}
		if ( $moved > 0 ) {
			foreach ( $hashes as $hash ) {
				$this->purge->markDirty( $hash );
			}
		}
		return $moved;
	}

	/**
	 * The language each source is written in when it is not $default: its own `written_in`, else ($owners) the
	 * `_zl_written_in` every post holding it agrees on.
	 *
	 * @param string[] $hashes
	 * @return array<string,string> hash => language code
	 */
	public function writtenAmong( array $hashes, string $default, bool $owners = true ): array {
		$flags  = PostAbsent::flags();
		$own    = 0 !== ( $flags & PostAbsent::TEXT_WRITTEN ) && Schema::has( Schema::WRITTEN_IN_SINCE );
		$owners = $owners && 0 !== ( $flags & PostAbsent::WRITTEN );
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes || ! ( $own || $owners ) ) {
			return array();
		}
		global $wpdb;
		$table = Schema::strings();
		$map   = Schema::stringPost();
		$col   = $own ? 's.written_in' : "''";
		$in    = MemoryState::placeholders( count( $hashes ) );
		$post  = ! $owners ? 'NULL' : $wpdb->prepare( "SELECT IF( COUNT(*) = COUNT( m.meta_value ) AND MIN( m.meta_value ) = MAX( m.meta_value ), MIN( m.meta_value ), NULL ) FROM {$map} sp LEFT JOIN {$wpdb->postmeta} m ON m.post_id = sp.post_id AND m.meta_key = %s WHERE sp.hash = s.hash", ContentLanguages::WRITTEN_META ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.hash, {$col} AS own, ( {$post} ) AS post FROM {$table} s WHERE s.hash IN ({$in})", ...$hashes ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
			$code = '' !== (string) $row['own'] ? (string) $row['own'] : (string) $row['post'];
			if ( '' !== $code && $code !== $default ) {
				$out[ (string) $row['hash'] ] = $code;
			}
		}
		return $out;
	}

	/**
	 * Has anything been collected yet? LIMIT 1, not COUNT. Decides whether changing the source
	 * language is still safe: content hashes are keyed to the language the documents are written in.
	 */
	public function hasSources(): bool {
		global $wpdb;
		$table = Schema::strings();
		return null !== $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
	}

	/**
	 * All registered source strings (for the admin strings list).
	 *
	 * @return array<int,array{hash:string,source_text:string,is_global:string,producers:string,locked:string}>
	 */
	public function allStrings(): array {
		global $wpdb;
		$table = Schema::strings();
		// is_global, producers and locked ride along: they live only in this table, and losing
		// is_global turns every menu label, term name and identity string into a tombstone.
		return (array) $wpdb->get_results( "SELECT hash, source_text, is_global, producers, locked FROM {$table} ORDER BY updated_at DESC, hash", ARRAY_A );
	}

	/**
	 * The coarse sieve of «where else» (Translate\Consistency): source rows with inline structure containing a
	 * word. A LIKE scan: asked once per saved composed run, never on a render.
	 *
	 * @return array<string,string> hash => source_text
	 */
	public function inlineSourcesContaining( string $word, int $limit ): array {
		$word = trim( $word );
		if ( '' === $word || $limit <= 0 ) {
			return array();
		}
		global $wpdb;
		$table = Schema::strings();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT hash, source_text FROM {$table} WHERE source_text LIKE %s AND source_text LIKE %s LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'%' . $wpdb->esc_like( $word ) . '%',
				'%<%',
				$limit
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['hash'] ] = (string) $row['source_text'];
		}
		return $out;
	}

	/**
	 * Per-key post count and sample value for custom post-meta fields.
	 * Pass $keys for a targeted lookup (current post's fields); omit to scan non-private keys for Settings.
	 *
	 * @param string[] $keys
	 * @return array<string,array{posts:int,sample:string}>
	 */
	public function postMetaFieldStats( array $keys = array() ): array {
		global $wpdb;
		if ( array() !== $keys ) {
			$keys = MemoryState::cleanStrings( $keys );
			if ( array() === $keys ) {
				return array();
			}
			$ph   = MemoryState::placeholders( count( $keys ), '%s', ', ' );
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_key, COUNT(DISTINCT pm.post_id) AS posts, MIN(LEFT(pm.meta_value, 80)) AS sample
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key IN ({$ph})
					   AND pm.meta_value <> ''
					   AND p.post_status IN ('publish', 'draft', 'private', 'pending', 'future')
					 GROUP BY pm.meta_key",
					...$keys
				), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
		} else {
			$rows = (array) $wpdb->get_results(
				"SELECT pm.meta_key, COUNT(DISTINCT pm.post_id) AS posts, MIN(LEFT(pm.meta_value, 80)) AS sample
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key NOT LIKE '\\_%'
				   AND pm.meta_value <> ''
				   AND pm.meta_value NOT LIKE 'a:%'
				   AND pm.meta_value NOT LIKE 'O:%'
				   AND p.post_status IN ('publish', 'draft', 'private', 'pending', 'future')
				 GROUP BY pm.meta_key
				 ORDER BY posts DESC, pm.meta_key ASC
				 LIMIT 200",
				ARRAY_A
			);
		}
		$out = array();
		foreach ( $rows as $r ) {
			$k = (string) ( $r['meta_key'] ?? '' );
			if ( '' !== $k ) {
				$out[ $k ] = array(
					'posts'  => (int) ( $r['posts'] ?? 0 ),
					'sample' => trim( wp_strip_all_tags( (string) ( $r['sample'] ?? '' ) ) ),
				);
			}
		}
		return $out;
	}

	/** Is there a source row under this hash? The re-key's last question of a move: «is the old row gone?». */
	public function sourceExists( string $hash ): bool {
		global $wpdb;
		$strings = Schema::strings();
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$strings} WHERE hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
}
