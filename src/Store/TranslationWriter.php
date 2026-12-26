<?php
/**
 * The writes of a translation: set, delete, approve and the translation lock; the cache purge they owe is
 * PurgeQueue's (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Translate\InlineHtml;
use ZeroLingua\Translate\MarkupSetAside;

final class TranslationWriter {

	public function __construct( private readonly MemoryState $state, private readonly PurgeQueue $purge, private readonly Gates $gates, private readonly TranslationHistory $history ) {}

	/**
	 * Write a translation. False when the DB write fails, null when the row did not allow it under
	 * $when (both falsy; the AI tells them apart, `moved_hashes`). The condition is in the statement:
	 * WRITE_ALWAYS, WRITE_IF_ABSENT (a carry), WRITE_IF_UNLOCKED (a file import), WRITE_IF_SAME (only
	 * over the row read, $expected; null = as absent: the AI and the WPML import, L25352).
	 * $own_edges: a composed piece, served with its own edge spaces (InlineHtml::OWN_EDGES).
	 *
	 * @param array<string,mixed>|null $expected
	 */
	public function setTranslation(
		string $hash,
		string $lang,
		string $text,
		string $origin = TranslationMemory::ORIGIN_HUMAN,
		string $review = TranslationMemory::REVIEW_DRAFT,
		?string $ai_model = null,
		?string $slot = null,
		string $when = TranslationMemory::WRITE_ALWAYS,
		?array $expected = null,
		bool $own_edges = false
	): ?bool {
		// '' for an ordinary translation, `slot:<path>` for an override: the reader's function.
		$ok = $this->writeTranslation( $hash, $lang, Gates::slotContext( $slot ), $text, $origin, $review, $ai_model, $when, $expected, $own_edges );
		// The purge only when what is served can move: this row serves, or it replaced one that may
		// have (unknown under ALWAYS/UNLOCKED). An AI draft over nothing purges nothing.
		$before = match ( $when ) {
			TranslationMemory::WRITE_IF_ABSENT => false,
			TranslationMemory::WRITE_IF_SAME   => null !== $expected && TranslationMemory::isApprovedState( self::str( $expected, 'review' ) ),
			default                            => true,
		};
		$this->purge->markDirty( $hash, true === $ok && ( $before || TranslationMemory::isApprovedState( $review ) ) );
		return $ok;
	}

	/**
	 * Write a row under a context that stands alone (standsAlone(): `gt:`, `grp:`), in any language,
	 * the default included; anything else is refused, so `''` and `slot:` keep their one writer.
	 * No purge is armed for a correction or group: Translate\TextCorrections purges the whole page
	 * cache once per request. A visitor row (written from cron) is marked like any translation.
	 */
	public function setOwnTranslation(
		string $hash,
		string $lang,
		string $context,
		string $text,
		string $origin = TranslationMemory::ORIGIN_HUMAN,
		string $review = TranslationMemory::REVIEW_APPROVED,
		?string $ai_model = null
	): bool {
		if ( '' === $hash || '' === $lang || ! TranslationMemory::standsAlone( $context ) ) {
			return false;
		}
		$ok = true === $this->writeTranslation( $hash, $lang, $context, $text, $origin, $review, $ai_model );
		if ( $ok && TranslationMemory::VISITOR_CONTEXT === $context ) {
			$this->purge->markDirty( $hash );
		}
		return $ok;
	}

	/**
	 * The translation a changed text carries from the text it replaced (Translate\PreviousText),
	 * under PREVIOUS_CONTEXT: served, behind any row of its own, with the state it had (keepPrevious() reads
	 * it; counts and approval pin `''` and never see it). Purges as setTranslation().
	 */
	public function setPrevious( string $hash, string $lang, string $text, string $origin, ?string $ai_model, string $review = TranslationMemory::REVIEW_AUTO ): bool {
		$ok = true === $this->writeTranslation( $hash, $lang, TranslationMemory::PREVIOUS_CONTEXT, $text, $origin, $review, $ai_model );
		// Served under the default key, which writeTranslation() does not name.
		unset( $this->state->cache[ $lang . '|' . $hash ] );
		MemoryState::forget( $lang . '|' . $hash );
		$this->purge->markDirty( $hash );
		return $ok;
	}

	/**
	 * «Still fits» (a person's, PanelSaveRoutes): the previous text's row becomes the text's own, only
	 * while it has none, with its origin and model. $review is what the person may write; an unread
	 * machine text stays unread (`auto`). Only when $text, the one the guards judged, is that row's text.
	 * The written origin and state, or null when nothing was written.
	 *
	 * @return array{origin:string,review:string}|null
	 */
	public function keepPrevious( string $hash, string $lang, string $review, string $text ): ?array {
		global $wpdb;
		$prev = $wpdb->get_row( $wpdb->prepare( 'SELECT text, origin, review, ai_model FROM ' . Schema::translations() . ' WHERE hash = %s AND lang = %s AND context = %s', $hash, $lang, TranslationMemory::PREVIOUS_CONTEXT ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $prev ) || $text !== (string) $prev['text'] ) {
			return null;
		}
		if ( TranslationMemory::REVIEW_APPROVED === $review && TranslationMemory::REVIEW_AUTO === $prev['review'] && TranslationMemory::ORIGIN_HUMAN !== $prev['origin'] ) {
			$review = TranslationMemory::REVIEW_AUTO;
		}
		$ok = $this->writeTranslation( $hash, $lang, '', (string) $prev['text'], (string) $prev['origin'], $review, $prev['ai_model'], TranslationMemory::WRITE_IF_ABSENT, null, false, TranslationHistory::KEPT );
		return true === $ok ? array( 'origin' => (string) $prev['origin'], 'review' => $review ) : null;
	}

	/**
	 * THE ONE WRITER the doors share: the row, its mark order, and the caches of its key. $kind names
	 * the history entry when the origin does not (TranslationHistory::kindOf()).
	 *
	 * @param array<string,mixed>|null $expected
	 */
	private function writeTranslation( string $hash, string $lang, string $context, string $text, string $origin, string $review, ?string $ai_model, string $when = TranslationMemory::WRITE_ALWAYS, ?array $expected = null, bool $own_edges = false, string $kind = '' ): ?bool {
		// AN EMPTY TEXT IS NOT A TRANSLATION (hasTextSql), and the store will not hold one,
		// whoever writes: every serving read would skip it and every counter would read it
		// as untranslated, so a row of '' is only ever a write that went wrong. Removing a
		// translation is deleteTranslation()'s; the bar's explicit `clear` goes there.
		if ( ! TranslationMemory::isTranslatedText( $text ) ) {
			return false;
		}
		global $wpdb;
		$table   = Schema::translations();
		$user_id = get_current_user_id();
		// Which source tag each of its tags is, when out of order (PLAN-DEUDA D60, InlineHtml::markOrder),
		// asked in the one writer every path shares, against the source stored now. NULL is
		// «in order»; a text with no tag pays no query. A composed piece's edges ride it (OWN_EDGES).
		$order = $own_edges ? InlineHtml::OWN_EDGES : null;
		if ( str_contains( $text, '<' ) ) {
			$cached = $this->state->source_rows[ $hash ] ?? null;
			$stored = is_array( $cached )
				? $cached['source_text']
				: $wpdb->get_var( $wpdb->prepare( 'SELECT source_text FROM ' . Schema::strings() . ' WHERE hash = %s', $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$order  = is_string( $stored ) ? InlineHtml::markOrder( $stored, $text ) : null;
		}
		// A SCHEMA STAMPED BEFORE `mark_order` (Schema::has(): the upgrade's first request is
		// still bringing the tables up to date). A text whose tags keep the source's order
		// needs no column and is written without it; one that MOVES them is refused rather
		// than stored as «in order», which would dress its words in the wrong tags — the
		// caller reports the save as failed, as it would any failed write.
		$ordered = Schema::has( Schema::MARK_ORDER_SINCE );
		if ( ! $ordered && null !== $order ) {
			return false;
		}
		$column = $ordered ? ', mark_order' : '';
		$value  = $ordered ? ( null === $order ? ', NULL' : ', %s' ) : '';
		$set    = array( 'text', 'origin', 'review', 'ai_model', 'updated_by' );
		if ( $ordered ) {
			$set[] = 'mark_order';
		}
		// A locked row keeps every column: each assignment asks the row's own `locked`, which
		// none of them changes.
		$assign = static fn( string $col, string $to ): string => TranslationMemory::WRITE_IF_UNLOCKED === $when ? "{$col} = IF(locked = 1, {$col}, {$to})" : "{$col} = {$to}";
		$update = implode( ', ', array_map( static fn( string $col ): string => $assign( $col, "VALUES({$col})" ), $set ) ) . ', ' . $assign( 'updated_at', 'CURRENT_TIMESTAMP' );
		$absent = TranslationMemory::WRITE_IF_ABSENT === $when || ( TranslationMemory::WRITE_IF_SAME === $when && null === $expected );
		$verb   = $absent ? 'INSERT IGNORE' : 'INSERT';
		$tail   = $absent ? '' : " ON DUPLICATE KEY UPDATE {$update}";
		$ai_model  = null !== $ai_model && '' !== $ai_model ? $ai_model : null;
		$model_sql = null === $ai_model ? 'NULL' : '%s';
		$val_args  = array_merge( array( $text, $origin, $review ), null === $ai_model ? array() : array( $ai_model ), array( $user_id ), null === $order ? array() : array( $order ) );
		// SAME, over a row: an UPDATE of its own (an ODKU would compare against the text it has
		// just rewritten), and BINARY, because the `_ci` collation calls «hola» and «Hola» equal.
		if ( TranslationMemory::WRITE_IF_SAME === $when && null !== $expected ) {
			[ $cond_sql, $cond_args ] = self::expectedClause( $expected );
			$ok                       = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET text = %s, origin = %s, review = %s, ai_model = {$model_sql}, updated_by = %d" . ( $ordered ? ', mark_order = ' . ( null === $order ? 'NULL' : '%s' ) : '' ) . ", updated_at = CURRENT_TIMESTAMP WHERE hash = %s AND lang = %s AND context = %s{$cond_sql}", ...array_merge( $val_args, array( $hash, $lang, $context ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		} else {
			$ok = $wpdb->query( $wpdb->prepare( "{$verb} INTO {$table} (hash, lang, context, text, origin, review, ai_model, updated_by{$column}) VALUES (%s, %s, %s, %s, %s, %s, {$model_sql}, %d{$value}){$tail}", ...array_merge( array( $hash, $lang, $context ), $val_args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		}
		// Rows affected: 1 inserted (or updated by SAME), 2 updated, 0 the condition kept the row as it was.
		if ( TranslationMemory::WRITE_ALWAYS !== $when && false !== $ok && (int) $ok < 1 ) {
			return null;
		}
		if ( false !== $ok && (int) $ok > 0 ) {
			$this->history->record( $hash, $lang, $context, '' === $kind ? TranslationHistory::kindOf( $origin, $ai_model ) : $kind, $review );
		}
		// The EXACT key this row answers under, which is the key the reader built.
		$key = $lang . '|' . $hash . ( '' === $context ? '' : '|' . $context );
		unset( $this->state->cache[ $key ], $this->state->raw[ $lang . '|' . $hash ] );
		MemoryState::forget( $key );
		if ( str_starts_with( $context, TranslationMemory::SLOT_PREFIX ) ) {
			// The gate has to learn this hash, or every slot reader keeps taking the
			// «not slotted» short circuit and the override is stored but never served —
			// a save that reports success and changes nothing on the page.
			$this->gates->forgetSlotted();
		} elseif ( '' === $context && 1 === preg_match( '#^https?://#i', trim( $text ) ) ) {
			$this->gates->forgetMedia();
		}
		return false !== $ok;
	}

	/**
	 * SQL predicate + args pinning a conditional UPDATE/DELETE to the exact row snapshot read earlier.
	 *
	 * @param array<string,mixed> $expected
	 * @return array{0:string,1:list<int|string>}
	 */
	private static function expectedClause( array $expected ): array {
		$sql  = ' AND BINARY text = %s AND origin = %s AND review = %s AND locked = %d AND updated_at = %s';
		$args = array(
			self::str( $expected, 'text' ),
			self::str( $expected, 'origin' ),
			self::str( $expected, 'review' ),
			(int) (bool) ( $expected['locked'] ?? false ),
			self::str( $expected, 'updated_at' ),
		);
		$model = isset( $expected['ai_model'] ) && is_scalar( $expected['ai_model'] ) ? (string) $expected['ai_model'] : '';
		if ( '' === $model ) {
			$sql .= " AND (ai_model IS NULL OR ai_model = '')";
		} else {
			$sql   .= ' AND ai_model = %s';
			$args[] = $model;
		}
		return array( $sql, $args );
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		$v = $row[ $key ] ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * ALL OR NOTHING: $fn's writes in one transaction, rolled back when it answers false (L25352: an
	 * AI paragraph, a role swap's unit). Without a transaction (the engine refused one), as written.
	 */
	public function atomically( \Closure $fn ): bool {
		global $wpdb;
		$open = false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok   = true === $fn();
		if ( $open ) {
			$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		return $ok;
	}

	/**
	 * Remove one standing-alone row (setOwnTranslation()'s twin). Refuses any other context,
	 * so it can never be the door that deletes a shared translation or a slot override.
	 * Returns whether a row went.
	 */
	public function deleteOwnTranslation( string $hash, string $lang, string $context ): bool {
		if ( '' === $hash || '' === $lang || ! TranslationMemory::standsAlone( $context ) ) {
			return false;
		}
		global $wpdb;
		$deleted = $wpdb->delete(
			Schema::translations(),
			array( 'hash' => $hash, 'lang' => $lang, 'context' => $context ),
			array( '%s', '%s', '%s' )
		);
		if ( $deleted ) {
			$this->history->record( $hash, $lang, $context, TranslationHistory::CLEAR );
			$key = $lang . '|' . $hash . '|' . $context;
			unset( $this->state->cache[ $key ] );
			MemoryState::forget( $key );
			if ( TranslationMemory::VISITOR_CONTEXT === $context ) {
				$this->purge->markDirty( $hash );
			}
		}
		return (bool) $deleted;
	}


	/**
	 * Remove one language's translation of one string; the source row and other languages stay.
	 * When `$expected` is given, deletes conditionally only if the row still matches (atomic undo).
	 *
	 * @param array<string,mixed>|null $expected
	 */
	public function deleteTranslation( string $hash, string $lang, ?string $slot = null, ?array $expected = null ): bool {
		global $wpdb;
		$context = Gates::slotContext( $slot );
		$table   = Schema::translations();
		if ( null !== $expected ) {
			[ $cond_sql, $cond_args ] = self::expectedClause( $expected );
			$deleted                  = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hash = %s AND lang = %s AND context = %s{$cond_sql}", ...array_merge( array( $hash, $lang, $context ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		} else {
			$deleted = $wpdb->delete(
				$table,
				array( 'hash' => $hash, 'lang' => $lang, 'context' => $context ),
				array( '%s', '%s', '%s' )
			);
		}
		if ( '' === $context && $deleted ) {
			// Removing the translation serves the original: the previous text's row goes with it.
			$wpdb->delete( Schema::translations(), array( 'hash' => $hash, 'lang' => $lang, 'context' => TranslationMemory::PREVIOUS_CONTEXT ), array( '%s', '%s', '%s' ) );
		}
		if ( $deleted ) {
			$this->history->record( $hash, $lang, $context, TranslationHistory::CLEAR );
			$key = $lang . '|' . $hash . ( '' === $context ? '' : '|' . $context );
			unset( $this->state->cache[ $key ] );
			MemoryState::forget( $key );
			if ( '' !== $context ) {
				$this->gates->forgetSlotted();
			} elseif ( isset( $this->gates->mediaHashes()[ $hash ] ) ) {
				$this->gates->forgetMedia();
			}
			$this->purge->markDirty( $hash );
		}
		return (bool) $deleted;
	}

	/**
	 * Promote a set of hashes to approved: stamps the reviewer and busts the serving cache. What the page could not
	 * serve stays a draft: approved, it would still show the original (L28258).
	 *
	 * @param string[] $hashes
	 */
	public function approve( array $hashes, string $lang, ?string $slot = null, ?string $text = null, ?string $before = null ): int {
		return $this->setReview( array_diff( $hashes, $this->unservable( $hashes, $lang, $slot ) ), $lang, true, $slot, $text, $before );
	}

	/**
	 * The hashes whose waiting translation has links or marks its source lacks: the page would show the original.
	 *
	 * @param string[] $hashes
	 * @return string[]
	 */
	public function unservable( array $hashes, string $lang, ?string $slot = null ): array {
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_filter( $hashes ) ) ), 500 ) as $chunk ) {
			global $wpdb;
			$sql  = 'SELECT t.hash, t.text, t.mark_order, s.source_text FROM ' . Schema::translations() . ' t JOIN ' . Schema::strings() . ' s ON s.hash = t.hash WHERE t.hash IN (' . MemoryState::placeholders( count( $chunk ) ) . ") AND t.lang = %s AND t.context = %s AND t.review <> 'approved' AND ( s.source_text LIKE %s OR t.text LIKE %s )";
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( $chunk, array( $lang, Gates::slotContext( $slot ), '%<%', '%<%' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $row ) {
				if ( '' !== (string) ( $row['text'] ?? '' ) && ! MarkupSetAside::serves( (string) $row['source_text'], (string) $row['text'], isset( $row['mark_order'] ) ? (string) $row['mark_order'] : null ) ) {
					$out[] = (string) $row['hash'];
				}
			}
		}
		return $out;
	}

	/**
	 * Demote approved/auto rows back to draft («undo approval»), busting the serving cache.
	 *
	 * @param string[] $hashes
	 */
	public function unapprove( array $hashes, string $lang, ?string $slot = null, ?string $text = null ): int {
		return $this->setReview( $hashes, $lang, false, $slot, $text );
	}

	/**
	 * Shared review transition for approve() and unapprove(): stamps user/time, records history and purges cache.
	 *
	 * @param string[] $hashes
	 */
	private function setReview( array $hashes, string $lang, bool $approved, ?string $slot = null, ?string $text = null, ?string $before = null ): int {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return 0;
		}
		global $wpdb;
		$table        = Schema::translations();
		// Which row: the slot's own, never the shared default.
		$context      = Gates::slotContext( $slot );
		$placeholders = MemoryState::placeholders( count( $hashes ) );
		$target       = $approved ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
		$args         = array_merge( array( $target, get_current_user_id() ), $hashes, array( $lang, $context ) );
		$bound        = '';
		if ( null !== $text ) {
			$bound  = ' AND MD5(text) = %s';
			$args[] = md5( $text );
		}
		if ( null !== $before ) {
			$bound .= ' AND updated_at <= %s';
			$args[] = $before;
		}
		$gate    = $approved ? "review <> 'approved'" : "review IN ('approved', 'auto')";
		$where   = "hash IN ({$placeholders}) AND lang = %s AND context = %s AND {$gate} AND " . MemoryState::hasTextSql() . $bound;
		$this->history->recordApprovals( $where, array_slice( $args, 2 ), $approved ? TranslationHistory::APPROVE : TranslationHistory::UNAPPROVE, $target );
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET review = %s, updated_by = %d, updated_at = CURRENT_TIMESTAMP WHERE {$where}", ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $changed > 0 ) {
			$suffix = ( '' === $context ? '' : '|' . $context );
			foreach ( $hashes as $hash ) {
				unset( $this->state->cache[ $lang . '|' . $hash . $suffix ] );
				MemoryState::forget( $lang . '|' . $hash . $suffix );
				$this->purge->markDirty( $hash );
			}
		}
		return $changed;
	}

	/**
	 * «Do not re-translate this one»: the per-row translation lock (L3209), against the force re-translate verbs,
	 * refused out loud. Keyed by (hash, lang, context) (L15034, L26373).
	 */
	public function setTranslationLocked( string $hash, string $lang, bool $locked, ?string $slot = null, bool $record = true ): bool {
		global $wpdb;
		$table   = Schema::translations();
		$context = Gates::slotContext( $slot );
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET locked = %d WHERE hash = %s AND lang = %s AND context = %s AND locked <> %d", $locked ? 1 : 0, $hash, $lang, $context, $locked ? 1 : 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// «NO AI» BEFORE ANY TRANSLATION (Marco 28-11): with no row to mark, the mark is a row of its own
		// with an empty text — not a translation to any reader (MemoryState::hasTextSql(), D62/D67): it
		// counts as «to translate», serves nothing, and every AI verb skips it (lockedTranslationHashes()).
		// Unmarked again with still no text, the row goes: an empty unlocked row would mean nothing.
		if ( $locked && 0 === (int) $changed ) {
			$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (hash, lang, context, text, origin, review, updated_by, locked) VALUES (%s, %s, %s, '', %s, %s, %d, 1)", $hash, $lang, $context, TranslationMemory::ORIGIN_HUMAN, TranslationMemory::REVIEW_DRAFT, get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( ! $locked && (int) $changed > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hash = %s AND lang = %s AND context = %s AND text = '' AND locked = 0", $hash, $lang, $context ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( (int) $changed > 0 ) {
			$key = $lang . '|' . $hash . '|' . $context;
			unset( $this->state->cache[ $key ] );
			MemoryState::forget( $key );
		}
		if ( $record && (int) $changed > 0 ) {
			$this->history->record( $hash, $lang, $context, $locked ? TranslationHistory::LOCK : TranslationHistory::UNLOCK );
		}
		return false !== $changed;
	}
}
