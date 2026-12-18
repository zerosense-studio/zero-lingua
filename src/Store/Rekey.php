<?php
/**
 * The identity re-key, the unfit drafts, the re-key after a change of address and the collision rule (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Hooks;

final class Rekey {

	/** Review states by rank: what «higher» means in the collision policy. */
	private const REVIEW_RANK = array(
		TranslationMemory::REVIEW_DRAFT    => 1,
		TranslationMemory::REVIEW_AUTO     => 2,
		TranslationMemory::REVIEW_APPROVED => 3,
	);

	private ?PurgeQueue $purge;

	public function __construct( private readonly MemoryState $state, private readonly Gates $gates, private readonly Ownership $ownership, private readonly SetAside $setAside, private readonly TranslationHistory $history, ?PurgeQueue $purge = null ) {
		$this->purge = $purge;
	}

	private function purge(): PurgeQueue {
		return $this->purge ??= new PurgeQueue( $this->state );
	}

	/* ------------------------------------------------ the identity re-key == */

	/**
	 * Source rows that MAY carry an inline tag, above $after in hash order — the candidates of the identity re-key
	 * (Translate\IdentityRekey).
	 *
	 * @return array<int,array{hash:string,source_text:string}>
	 */
	public function rekeyCandidates( string $after, int $limit ): array {
		global $wpdb;
		$table = Schema::strings();
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT hash, source_text FROM {$table} WHERE hash > %s AND source_text LIKE %s ORDER BY hash ASC LIMIT %d", $after, '%<%', max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
	}

	/**
	 * WHICH OF $keys HOLDS EXACTLY THESE BYTES, other than $hash — or null.
	 *
	 * @param string[] $keys
	 */
	public function identicalSourceAmong( string $hash, string $source_text, array $keys ): ?string {
		global $wpdb;
		$keys = array_values( array_diff( array_unique( array_map( 'strval', $keys ) ), array( $hash ) ) );
		if ( array() === $keys ) {
			return null;
		}
		$in = MemoryState::placeholders( count( $keys ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hash, source_text FROM ' . Schema::strings() . " WHERE hash IN ({$in})", ...$keys ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- the IN list is built of %s above
			if ( is_array( $row ) && in_array( (string) $row['hash'], $keys, true ) && (string) $row['source_text'] === $source_text ) {
				return (string) $row['hash'];
			}
		}
		return null;
	}

	/**
	 * The candidates WRITTEN SINCE a moment (the database's clock), above $after in hash order — the rollback
	 * probe's read (Translate\IdentityRekey::probe).
	 *
	 * @return array<int,array{hash:string,source_text:string}>
	 */
	public function rekeyCandidatesSince( string $since, string $after, int $limit ): array {
		global $wpdb;
		$table = Schema::strings();
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT hash, source_text FROM {$table} WHERE hash > %s AND updated_at >= %s AND source_text LIKE %s ORDER BY hash ASC LIMIT %d", $after, '' === $since ? '1000-01-01 00:00:00' : $since, '%<%', max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			ARRAY_A
		);
	}

	/**
	 * Moves a source row and its translations from $old to $new (the key rule changed, the text did not; L14678)
	 * (L14899, L15139).
	 *
	 * @param array<string,true>|null $stored
	 * @return array{moved:int,merged:int,set_aside:int,failed:string}
	 */
	public function rekey( string $old, string $new, ?array $stored = null ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$out     = array(
			'moved'     => 0,
			'merged'    => 0,
			'set_aside' => 0,
			'failed'    => '',
		);
		if ( $old === $new ) {
			return $out;
		}
		if ( ! Schema::has( Schema::WRITTEN_IN_SINCE ) ) { // SELECT + INSERT name written_in (DB 19): wait for the DDL
			$out['failed'] = 'the schema is behind its code (written_in)';
			return $out;
		}
		$source = $wpdb->get_row( $wpdb->prepare( "SELECT source_text, is_global, producers, updated_at, locked, written_in FROM {$strings} WHERE hash = %s", $old ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $source ) ) {
			// A READ THAT FAILED IS NOT «ALREADY MOVED»: said, so the move is not counted done.
			if ( '' !== (string) $wpdb->last_error ) {
				$out['failed'] = 'the source row could not be read: ' . (string) $wpdb->last_error;
			}
			return $out; // already moved
		}
		$wrote = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$strings} (hash, source_text, is_global, producers, updated_at, locked, written_in) VALUES (%s, %s, %d, %d, %s, %d, %s)
				 ON DUPLICATE KEY UPDATE
					is_global = GREATEST(is_global, VALUES(is_global)),
					producers = producers | VALUES(producers),
					updated_at = LEAST(updated_at, VALUES(updated_at)),
					locked = GREATEST(locked, VALUES(locked)),
					written_in = IF(written_in = '', VALUES(written_in), written_in)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$new,
				(string) $source['source_text'],
				(int) $source['is_global'],
				(int) $source['producers'],
				(string) $source['updated_at'],
				(int) $source['locked'],
				(string) ( $source['written_in'] ?? '' )
			)
		);
		if ( false === $wrote ) {
			// No source row at $new means a translation moved there would be an orphan.
			$out['failed'] = 'the source row could not be written under the new key';
			return $out;
		}

		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang, context, text, origin, review, ai_model, updated_by, updated_at, locked, mark_order FROM {$trans} WHERE hash IN (%s, %s)", $old, $new ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error ) {
			// THE READ OF THE TRANSLATIONS FAILED — on a DB_VERSION 9 table, the `mark_order`
			// column is not there — and an empty answer read as «nothing to move» let the
			// memberships go and left every translation under the old key (the adversarial
			// review of the 0.7.3 → 0.8.0 upgrade). The move fails, and is rolled back.
			$out['failed'] = 'the translations could not be read: ' . (string) $wpdb->last_error;
			return $out;
		}
		$by = array();
		foreach ( $rows as $row ) {
			$by[ (string) $row['lang'] . "\0" . (string) $row['context'] ][ $row['hash'] === $old ? 'old' : 'new' ] = $row;
		}
		foreach ( $by as $pair ) {
			if ( ! isset( $pair['old'] ) ) {
				continue;
			}
			$a = $pair['old'];
			if ( ! isset( $pair['new'] ) ) {
				$wrote = $wpdb->query( $wpdb->prepare( "UPDATE {$trans} SET hash = %s WHERE hash = %s AND lang = %s AND context = %s", $new, $old, $a['lang'], $a['context'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				if ( 1 !== $wrote ) {
					// false: an error (a row appeared at the new key since the read — the
					// primary key refused). 0: the row read a moment ago is not there to move.
					$out['failed'] = sprintf( 'the %s translation did not move (%s)', (string) $a['lang'], false === $wrote ? 'the update failed: ' . (string) $wpdb->last_error : 'no row was updated' );
					break;
				}
				++$out['moved'];
				continue;
			}
			$b      = $pair['new'];
			$fold   = self::collide( $a, $b );
			$keep   = $fold['keep'];
			$review = $fold['review'];
			// SET ASIDE BEFORE anything is written over or deleted, and VERIFIED: a losing
			// text whose copy is not stored is not deleted — the move fails, is rolled
			// back, and the ledger retries it. The caller normally stored the copies for
			// the whole chunk already ($stored); a direct call stores this one itself.
			if ( $fold['aside'] ) {
				$entry = SetAside::setAsideEntry( (array) $fold['lose'], $old, $new, self::str( $keep, 'text' ) );
				$here  = null === $stored ? $this->setAside->storeSetAside( array( $entry ) ) : $stored;
				if ( ! isset( $here[ $entry['name'] ] ) ) {
					$out['failed'] = sprintf( 'the losing %s text could not be set aside first, so it was not deleted', (string) $a['lang'] );
					break;
				}
				++$out['set_aside'];
			}
			// NULL stays NULL: `ai_model` and `updated_by` are nullable, and the fold reads
			// a model only when there is one.
			$model = null === $keep['ai_model'] ? 'NULL' : '%s';
			$by_id = null === $keep['updated_by'] ? 'NULL' : '%d';
			// The kept text keeps the order it was written with (PLAN-DEUDA D60): the column belongs
			// to the text, not to the key.
			$marks = null === ( $keep['mark_order'] ?? null ) ? 'NULL' : '%s';
			$args  = array( self::str( $keep, 'text' ), self::str( $keep, 'origin' ), $review );
			if ( null !== $keep['ai_model'] ) {
				$args[] = self::str( $keep, 'ai_model' );
			}
			if ( null !== $keep['updated_by'] ) {
				$args[] = self::num( $keep, 'updated_by' );
			}
			array_push( $args, self::str( $keep, 'updated_at' ), $fold['locked'] );
			if ( null !== ( $keep['mark_order'] ?? null ) ) {
				$args[] = self::str( $keep, 'mark_order' );
			}
			array_push( $args, $new, (string) $b['lang'], (string) $b['context'] );
			// An UPDATE that changes nothing reports 0 rows (the survivor already holds these
			// bytes), so only an error refuses here.
			$wrote = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$trans} SET text = %s, origin = %s, review = %s, ai_model = {$model}, updated_by = {$by_id}, updated_at = %s, locked = %d, mark_order = {$marks} WHERE hash = %s AND lang = %s AND context = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
					...$args
				)
			);
			if ( false !== $wrote ) {
				$wrote = $wpdb->query( $wpdb->prepare( "DELETE FROM {$trans} WHERE hash = %s AND lang = %s AND context = %s", $old, $a['lang'], $a['context'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}
			if ( false === $wrote ) {
				$out['failed'] = sprintf( 'the %s translations did not merge (%s)', (string) $a['lang'], (string) $wpdb->last_error );
				break;
			}
			++$out['merged'];
		}
		$this->history->move( $old, $new ); // the history follows the key (a failed move rolls it back with the rest)

		// NOTHING CACHED IS FORGOTTEN HERE. The caller runs this inside a transaction, and a
		// cache told before the COMMIT can be written back by a render on another
		// connection that read the rows as they were — see forgetMoved(), which the caller
		// asks once the transaction has ended.
		return $out;
	}

	/**
	 * Forgets what the caches hold for keys that just moved, after the re-key's transaction (committed or not):
	 * both tiers, slot gate, site-wide and owners memos.
	 *
	 * @param string[] $hashes
	 */
	public function forgetMoved( array $hashes ): void {
		global $wpdb;
		$hashes = MemoryState::cleanStrings( $hashes );
		if ( array() === $hashes ) {
			return;
		}
		$table        = Schema::translations();
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$rows         = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT hash, lang, context FROM {$table} WHERE hash IN ({$placeholders})", ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$slots        = false;
		foreach ( $rows as $row ) {
			$context = (string) ( $row['context'] ?? '' );
			// EVERY KEY OF THE MOVE, in each language and slot a row now has under any of them.
			// After a move the old key holds no row to be read off, and its entries are what the
			// serve path cached while it asked there (underOldKey()): left, the old row's answer
			// would outlive the collision policy that just decided the survivor.
			foreach ( $hashes as $hash ) {
				$key = (string) $row['lang'] . '|' . $hash . ( '' === $context ? '' : '|' . $context );
				unset( $this->state->cache[ $key ], $this->state->orders[ $key ] );
				MemoryState::forget( $key );
			}
			$slots = $slots || '' !== $context;
		}
		if ( $slots ) {
			$this->gates->forgetSlotted();
		}
		foreach ( $hashes as $hash ) {
			unset( $this->state->global_memo[ $hash ] );
		}
		$this->state->raw = array();
		$this->ownership->forgetOwners( $hashes );
	}

	/**
	 * EVERY PAGE IS STALE: the purge seam with no post ids, which its listeners read as a
	 * site-wide change (Frontend\CachePurge::purgeAll). For the identity re-key's one
	 * purge (IdentityRekey::purgeIfOwed) — fired where it is called, not at shutdown.
	 */
	public function purgeEverything(): void {
		\ZeroLingua\Search\FulltextIndex::onPurgeEverything();
		Hooks::action( 'zero_lingua/translation_purge', array(), array() );
	}

	/* ------------------------------ the translations that no longer fit their markup == */

	/**
	 * Candidates for Translate\MarkupSetAside: approved translations with text whose source carries a tag, written
	 * before `$before`, above the cursor. PHP decides which no longer fit (InlineHtml::withSourceTags).
	 *
	 * @param array{0:string,1:string,2:string} $after (hash, lang, context) of the last row read; empty strings from the start
	 * @return array<int,array<string,mixed>> translation rows, each with its `source_text`
	 */
	public function unfitCandidates( array $after, string $before, int $limit ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.hash, t.lang, t.context, t.text, t.origin, t.review, t.ai_model, t.updated_by, t.updated_at, t.locked, t.mark_order, s.source_text
				 FROM {$trans} t INNER JOIN {$strings} s ON s.hash = t.hash
				 WHERE ( t.hash > %s OR ( t.hash = %s AND ( t.lang > %s OR ( t.lang = %s AND t.context > %s ) ) ) )
				   AND " . MemoryState::approvedSql( 't.review' ) . ' AND ' . MemoryState::hasTextSql( 't.text' ) . "
				   AND t.updated_at < %s AND s.source_text LIKE %s AND t.context NOT LIKE %s AND t.context NOT LIKE %s
				 ORDER BY t.hash ASC, t.lang ASC, t.context ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(string) $after[0],
				(string) $after[0],
				(string) $after[1],
				(string) $after[1],
				(string) $after[2],
				$before,
				'%<%',
				MemoryState::GETTEXT_PREFIX . '%', // a corrected gettext text is no paragraph with a source's markup
				TranslationMemory::LINK_PREFIX . '%', // a link's destination is a URL, not markup to fit
				max( 1, $limit )
			),
			ARRAY_A
		);
	}

	/**
	 * Puts one translation that no longer fits its source's markup to draft, only if still approved and unchanged
	 * since read. Text, lock, provenance and `updated_at` stay.
	 *
	 * @param array<string,mixed> $row an unfitCandidates() row
	 */
	public function draftUnfit( array $row ): bool {
		global $wpdb;
		$trans      = Schema::translations();
		$hash       = self::str( $row, 'hash' );
		$lang       = self::str( $row, 'lang' );
		$context    = self::str( $row, 'context' );
		$updated_at = self::str( $row, 'updated_at' );
		$done       = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$trans} SET review = %s, updated_at = updated_at WHERE hash = %s AND lang = %s AND context = %s AND updated_at = %s AND " . MemoryState::approvedSql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				TranslationMemory::REVIEW_DRAFT,
				$hash,
				$lang,
				$context,
				$updated_at
			)
		);
		$key = $lang . '|' . $hash . ( '' === $context ? '' : '|' . $context );
		unset( $this->state->cache[ $key ], $this->state->orders[ $key ] );
		MemoryState::forget( $key );
		$this->state->status_primed  = array();
		$this->state->status_scanned = array();
		if ( 1 === $done ) {
			$this->purge()->markDirty( $hash );
		}
		return 1 === $done;
	}

	/** The re-keyed $old source row goes — the last step of a move, once its translations and memberships are at $new. */
	public function forgetRekeyed( string $old ): bool {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$map     = Schema::stringPost();
		return (bool) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE s FROM {$strings} s
				 WHERE s.hash = %s
				   AND NOT EXISTS ( SELECT 1 FROM {$trans} t WHERE t.hash = s.hash )
				   AND NOT EXISTS ( SELECT 1 FROM {$map} m WHERE m.hash = s.hash )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$old
			)
		);
	}

	/* ---------------------------- the re-key after a change of address (Translate\HomeRekey) == */

	/**
	 * Source rows whose text carries any of $needles, above $after in hash order — the candidates of the re-key
	 * after a search-replace (Translate\HomeRekey).
	 *
	 * @param string[] $needles
	 * @return array<int,array{hash:string,source_text:string}>
	 */
	public function rowsCarrying( array $needles, string $after, int $limit ): array {
		global $wpdb;
		$needles = array_values( array_unique( array_filter( array_map( 'strval', $needles ), static fn( string $n ): bool => '' !== $n ) ) );
		if ( array() === $needles ) {
			return array();
		}
		$table = Schema::strings();
		$likes = implode( ' OR ', array_fill( 0, count( $needles ), 'source_text LIKE %s' ) );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the re-key's own scan, read once
			$wpdb->prepare( "SELECT hash, source_text FROM {$table} WHERE hash > %s AND ({$likes}) ORDER BY hash ASC LIMIT %d", $after, ...array_merge( array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles ), array( max( 1, $limit ) ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- one %s per needle
			ARRAY_A
		);
	}

	/**
	 * How many rows a change from $from to $to has to look at: source rows that carry either, and translations
	 * that still carry $from.
	 *
	 * @return array{rows:int,translations:int}
	 */
	public function countCarrying( string $from, string $to ): array {
		global $wpdb;
		$strings = Schema::strings();
		$trans   = Schema::translations();
		$like    = static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%';
		return array(
			'rows'         => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$strings} WHERE source_text LIKE %s OR source_text LIKE %s", $like( $from ), $like( '' === $to ? $from : $to ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			'translations' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$trans} WHERE text LIKE %s", $like( $from ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		);
	}

	/**
	 * $text with every $from made $to — or null when nothing is to change: no $from in it,
	 * or $to contains $from and the text already says $to (a second pass would replace inside
	 * what the first one wrote: `example.com` → `www.example.com` twice is `www.www.`) — or
	 * the replace would leave no text, which the store does not hold (`wp search-replace
	 * <old> ''` over a translation that said only <old>; audit 03-10).
	 */
	public static function replaced( string $text, string $from, string $to ): ?string {
		if ( '' === $from || $from === $to || ! str_contains( $text, $from ) ) {
			return null;
		}
		if ( '' !== $to && str_contains( $to, $from ) && str_contains( $text, $to ) ) {
			return null;
		}
		$out = str_replace( $from, $to, $text );
		return TranslationMemory::isTranslatedText( $out ) ? $out : null;
	}

	/**
	 * Rewrites $from to $to in every translation, one chunk above the cursor (what `wp search-replace` would;
	 * Translate\HomeRekey). Only rows still holding the text read; state, lock, provenance and `updated_at` stay.
	 *
	 * @param array{0?:string,1?:string,2?:string} $after (hash, lang, context) of the last row read; empty strings from the start
	 * @return array{read:int,written:int,after:array{0:string,1:string,2:string}}
	 */
	public function replaceInTranslations( string $from, string $to, array $after, int $limit ): array {
		global $wpdb;
		$trans = Schema::translations();
		$after = array_pad( array_map( 'strval', array_values( $after ) ), 3, '' );
		$out   = array(
			'read'    => 0,
			'written' => 0,
			'after'   => array( $after[0], $after[1], $after[2] ),
		);
		if ( '' === $from || $from === $to ) {
			return $out;
		}
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the re-key's own scan, read once
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name
				"SELECT hash, lang, context, text FROM {$trans}
				 WHERE ( hash > %s OR ( hash = %s AND ( lang > %s OR ( lang = %s AND context > %s ) ) ) )
				   AND text LIKE %s
				 ORDER BY hash ASC, lang ASC, context ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$after[0],
				$after[0],
				$after[1],
				$after[1],
				$after[2],
				'%' . $wpdb->esc_like( $from ) . '%',
				max( 1, $limit )
			),
			ARRAY_A
		);
		$out['read'] = count( $rows );
		if ( array() !== $rows ) {
			$last         = $rows[ count( $rows ) - 1 ];
			$out['after'] = array( (string) $last['hash'], (string) $last['lang'], (string) $last['context'] );
		}
		$out['written'] = $this->rewriteTranslations( $rows, $from, $to );
		return $out;
	}

	/**
	 * THE TRANSLATIONS OF THESE KEYS that still say $from, made to say $to — the same rewrite
	 * as replaceInTranslations(), for the keys a caller already knows: the pass's last step
	 * after a change of the site's address, where a translation follows ITS OWN SOURCE
	 * (Translate\HomeRekey::settle()) — rewritten when its source row no longer says $from, or
	 * moves onto a key that says $to, and left where the content still says $from. One read.
	 *
	 * @param string[] $hashes
	 * @return int how many were rewritten
	 */
	public function replaceInTranslationsOf( array $hashes, string $from, string $to ): int {
		global $wpdb;
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ), static fn( string $h ): bool => '' !== $h ) ) );
		if ( array() === $hashes || '' === $from || $from === $to ) {
			return 0;
		}
		$trans = Schema::translations();
		$in    = MemoryState::placeholders( count( $hashes ) );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the re-key's own read, once per chunk
			$wpdb->prepare( "SELECT hash, lang, context, text FROM {$trans} WHERE hash IN ({$in}) AND text LIKE %s", ...array_merge( $hashes, array( '%' . $wpdb->esc_like( $from ) . '%' ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per hash
			ARRAY_A
		);
		return $this->rewriteTranslations( $rows, $from, $to );
	}

	/**
	 * A text asked for under two keys gets its translations under both (Translate\HomeRekey): each old-key
	 * translation is copied to the new key where that has none, address rewritten, everything else as it was.
	 *
	 * @param array<string,string> $map old key => new key
	 * @return int how many translations were written
	 */
	public function copyTranslations( array $map, string $from, string $to ): int {
		global $wpdb;
		$map = array_filter( $map, static fn( string $new, int|string $old ): bool => '' !== $new && (string) $old !== $new, ARRAY_FILTER_USE_BOTH );
		if ( array() === $map ) {
			return 0;
		}
		$trans  = Schema::translations();
		$hashes = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $map ) ), array_values( $map ) ) ) );
		$in     = MemoryState::placeholders( count( $hashes ) );
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang, context, text, origin, review, ai_model, updated_by, updated_at, locked, mark_order FROM {$trans} WHERE hash IN ({$in})", ...$hashes ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- one %s per hash
		$at     = array(); // hash => lang\0context => row
		foreach ( $rows as $row ) {
			$at[ (string) $row['hash'] ][ (string) $row['lang'] . "\0" . (string) $row['context'] ] = $row;
		}
		$written = 0;
		$touched = array();
		foreach ( $map as $old => $new ) {
			foreach ( $at[ (string) $old ] ?? array() as $slot => $row ) {
				if ( isset( $at[ $new ][ $slot ] ) ) {
					continue; // the new key's own translation stands
				}
				$values = array(
					$new,
					(string) $row['lang'],
					(string) $row['context'],
					self::replaced( (string) $row['text'], $from, $to ) ?? (string) $row['text'],
					(string) $row['origin'],
					(string) $row['review'],
					$row['ai_model'],
					$row['updated_by'],
					(string) $row['updated_at'],
					(string) (int) $row['locked'],
					$row['mark_order'],
				);
				$slots = array();
				$args  = array();
				foreach ( $values as $value ) {
					if ( null === $value ) {
						$slots[] = 'NULL';
						continue;
					}
					$slots[] = '%s';
					$args[]  = (string) $value;
				}
				$done = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$trans} (hash, lang, context, text, origin, review, ai_model, updated_by, updated_at, locked, mark_order) VALUES (" . implode( ', ', $slots ) . ')', ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- NULL where the row holds NULL, a %s for every other value
				if ( 1 === $done ) {
					++$written;
					$touched[]          = $new;
					$at[ $new ][ $slot ] = $row; // a second old key of the same new one does not copy over it
				}
			}
		}
		if ( array() !== $touched ) {
			$this->forgetMoved( $touched );
		}
		return $written;
	}

	/**
	 * Each of these translation rows rewritten from $from to $to, only if it still holds the text read a moment
	 * ago; its review state, lock, provenance and `updated_at` stay — a changed address is nobody's edit.
	 *
	 * @param array<int,array{hash:string,lang:string,context:string,text:string}> $rows
	 * @return int how many were rewritten
	 */
	private function rewriteTranslations( array $rows, string $from, string $to ): int {
		global $wpdb;
		$trans   = Schema::translations();
		$written = 0;
		$touched = array();
		foreach ( $rows as $row ) {
			$next = self::replaced( (string) $row['text'], $from, $to );
			if ( null === $next ) {
				continue;
			}
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$trans} SET text = %s, updated_at = updated_at WHERE hash = %s AND lang = %s AND context = %s AND text = %s", $next, (string) $row['hash'], (string) $row['lang'], (string) $row['context'], (string) $row['text'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( 1 === $done ) {
				++$written;
				$touched[] = (string) $row['hash'];
			}
		}
		if ( array() !== $touched ) {
			$this->forgetMoved( $touched ); // every language and slot of those keys, in both tiers
		}
		return $written;
	}

	/**
	 * The collision policy as one pure answer, for rekey() and imports (IO\TranslationIo). Agreement is identity,
	 * not bytes (Hasher::sameIdentity(): clamped translations carry their own source's attributes) (L15139).
	 *
	 * @param array<string,mixed> $a the row at the old key — or the EARLIER unit of a file
	 * @param array<string,mixed> $b the row at the new key — or the LATER unit of a file
	 * @return array{keep:array<string,mixed>,lose:?array<string,mixed>,review:string,locked:int,agree:bool,aside:bool}
	 */
	public static function collide( array $a, array $b ): array {
		$locked = ( ! empty( $a['locked'] ) || ! empty( $b['locked'] ) ) ? 1 : 0;
		if ( \ZeroLingua\Translate\Hasher::sameIdentity( self::str( $a, 'text' ), self::str( $b, 'text' ) ) ) {
			$keep = self::higherReview( $a, $b );
			return array(
				'keep'   => $keep,
				'lose'   => null,
				'review' => self::str( $keep, 'review' ),
				'locked' => $locked,
				'agree'  => true,
				'aside'  => false,
			);
		}
		$keep = self::collisionWinner( $a, $b );
		$lose = $keep === $a ? $b : $a;
		return array(
			'keep'   => $keep,
			'lose'   => $lose,
			'review' => self::str( $keep, 'review' ),
			'locked' => $locked,
			'agree'  => false,
			'aside'  => self::keepsLoser( $lose ),
		);
	}

	/**
	 * Is a losing text worth keeping? YES unless a model wrote it and nobody approved it.
	 *
	 * @param array<string,mixed> $row
	 */
	public static function keepsLoser( array $row ): bool {
		return TranslationMemory::ORIGIN_AI !== self::str( $row, 'origin' ) || TranslationMemory::isApprovedState( self::str( $row, 'review' ) );
	}

	/**
	 * @param array<string,mixed> $a the row at the old key
	 * @param array<string,mixed> $b the row at the new key
	 * @return array<string,mixed>
	 */
	private static function higherReview( array $a, array $b ): array {
		return ( self::REVIEW_RANK[ self::str( $a, 'review' ) ] ?? 0 ) > ( self::REVIEW_RANK[ self::str( $b, 'review' ) ] ?? 0 ) ? $a : $b;
	}

	/**
	 * The collision policy's order (L15139): serve > lock > person (human/import over AI)
	 * > later human edit > higher review state > later write > tie ($b).
	 *
	 * @param array<string,mixed> $a the row at the old key
	 * @param array<string,mixed> $b the row at the new key
	 * @return array<string,mixed>
	 */
	public static function collisionWinner( array $a, array $b ): array {
		$a_review = self::str( $a, 'review' );
		$b_review = self::str( $b, 'review' );
		$a_serves = TranslationMemory::isApprovedState( $a_review );
		if ( TranslationMemory::isApprovedState( $b_review ) !== $a_serves ) {
			return $a_serves ? $a : $b;
		}
		$a_locked = self::num( $a, 'locked' );
		$b_locked = self::num( $b, 'locked' );
		if ( $a_locked !== $b_locked ) {
			return 0 !== $a_locked ? $a : $b;
		}
		$a_origin  = self::str( $a, 'origin' );
		$b_origin  = self::str( $b, 'origin' );
		$a_machine = TranslationMemory::ORIGIN_AI === $a_origin;
		$b_machine = TranslationMemory::ORIGIN_AI === $b_origin;
		if ( $a_machine !== $b_machine ) {
			return $a_machine ? $b : $a;
		}
		$a_at    = self::str( $a, 'updated_at' );
		$b_at    = self::str( $b, 'updated_at' );
		$a_later = $a_at > $b_at;
		$b_later = $b_at > $a_at;
		if ( TranslationMemory::ORIGIN_HUMAN === $a_origin && $a_later ) {
			return $a;
		}
		if ( TranslationMemory::ORIGIN_HUMAN === $b_origin && $b_later ) {
			return $b;
		}
		$ra = self::REVIEW_RANK[ $a_review ] ?? 0;
		$rb = self::REVIEW_RANK[ $b_review ] ?? 0;
		if ( $ra !== $rb ) {
			return $ra > $rb ? $a : $b;
		}
		if ( $a_later || $b_later ) {
			return $a_later ? $a : $b;
		}
		return $b;
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		$v = $row[ $key ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/** @param array<string,mixed> $row */
	private static function num( array $row, string $key ): int {
		$v = $row[ $key ] ?? 0;
		return is_bool( $v ) ? (int) $v : ( is_numeric( $v ) ? (int) $v : 0 );
	}
}
