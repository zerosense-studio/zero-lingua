<?php
/**
 * A translation's history (zl_history, DB 18): one row per change of a row of zl_translations, keyed by that
 * row (hash, lang, context).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class TranslationHistory {

	/** What a change was (`kind`). A write takes its kind from the origin it leaves (kindOf()). */
	public const AI     = 'ai';
	public const AGENT  = 'agent'; // a write through the MCP twin (MODEL_MCP)
	public const MANUAL = 'manual';
	public const IMPORT = 'import';
	public const APPROVE   = 'approve';
	public const UNAPPROVE = 'unapprove';
	public const LOCK   = 'lock';
	public const UNLOCK = 'unlock';
	public const CLEAR  = 'clear';
	public const KEPT   = 'kept'; // «still fits»: the previous text's translation, kept as the text's own

	/** The most entries one read hands back. */
	public const PAGE = 50;

	/** The kind of a write that leaves this origin and model. */
	public static function kindOf( string $origin, ?string $model ): string {
		if ( TranslationMemory::ORIGIN_AI === $origin ) {
			return TranslationMemory::MODEL_MCP === $model ? self::AGENT : self::AI;
		}
		return TranslationMemory::ORIGIN_IMPORT === $origin ? self::IMPORT : self::MANUAL;
	}

	/** Write one change down, by the current user; $review is the state the write left ('' for none). */
	public function record( string $hash, string $lang, string $context, string $kind, string $review = '' ): void {
		if ( ! Schema::has( Schema::HISTORY_SINCE ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Schema::history() . ' (hash, lang, context, kind, review, user_id) VALUES (%s, %s, %s, %s, %s, %d)', $hash, $lang, $context, $kind, $review, get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Write down an approval of every row $where selects in zl_translations, in one statement and
	 * BEFORE the UPDATE that promotes them (TranslationWriter::approve()), with the same predicate.
	 *
	 * @param list<string|int> $args the placeholders of $where
	 */
	public function recordApprovals( string $where, array $args, string $kind = self::APPROVE, string $review = TranslationMemory::REVIEW_APPROVED ): void {
		if ( ! Schema::has( Schema::HISTORY_SINCE ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Schema::history() . " (hash, lang, context, kind, review, user_id) SELECT hash, lang, context, %s, %s, %d FROM " . Schema::translations() . " WHERE {$where}", $kind, $review, get_current_user_id(), ...$args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** A source re-keyed from $old to $new (Rekey::rekey()): its history follows its translations. */
	public function move( string $old, string $new ): void {
		if ( ! Schema::has( Schema::HISTORY_SINCE ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::history() . ' SET hash = %s WHERE hash = %s', $new, $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** The source language changed code (LanguageRename): its rows' history follows, but $keep's context. */
	public function renameLang( string $old, string $new, string $keep ): void {
		if ( Schema::has( Schema::HISTORY_SINCE ) ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::history() . ' SET lang = %s WHERE lang = %s AND context <> %s', $new, $old, $keep ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * One batch of the prune (Core\HistoryPrune, after Upgrader::schemaReady()), ids after $after: of
	 * the rows older than $days, those beyond the $keep newest of their row and those of a hash with no
	 * source and no translation left go. done = the batch reached the young rows or the table's end.
	 *
	 * @return array{after:int,deleted:int,done:bool}
	 */
	public function prune( int $after, int $keep, int $days, int $limit = 500 ): array {
		global $wpdb;
		$h    = Schema::history();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, hash, lang, context, created_at < NOW() - INTERVAL %d DAY AS old FROM {$h} WHERE id > %d ORDER BY id LIMIT %d", $days, $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$old  = array();
		foreach ( $rows as $row ) {
			if ( ! $row['old'] ) {
				break; // ids grow with created_at: the rest is young too
			}
			$old[] = $row;
		}
		if ( array() === $old ) {
			return array( 'after' => $after, 'deleted' => 0, 'done' => true );
		}
		$hashes = array_values( array_unique( array_column( $old, 'hash' ) ) );
		$in     = MemoryState::placeholders( count( $hashes ) );
		$floor  = array(); // row key => the id of its $keep-th newest entry; older ones go
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, lang, context FROM {$h} WHERE hash IN ({$in}) GROUP BY hash, lang, context HAVING COUNT(*) > %d", ...array_merge( $hashes, array( $keep ) ) ), ARRAY_A ) as $k ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
			$floor[ $k['hash'] . "\0" . $k['lang'] . "\0" . $k['context'] ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$h} WHERE hash = %s AND lang = %s AND context = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $k['hash'], $k['lang'], $k['context'], $keep - 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		$crowd = array(); // id => its own key: past the $keep newest, while it still has that key
		$rest  = array(); // the others go only if their hash has no source and no translation left
		foreach ( $old as $row ) {
			if ( (int) $row['id'] < ( $floor[ $row['hash'] . "\0" . $row['lang'] . "\0" . $row['context'] ] ?? 0 ) ) {
				$crowd[ (int) $row['id'] ] = array( $row['hash'], $row['lang'], $row['context'] );
			} else {
				$rest[] = (int) $row['id'];
			}
		}
		// Each DELETE checks its reason again in the same statement: a re-key may move a hash meanwhile.
		$deleted = array() === $crowd ? 0 : (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$h} WHERE id IN (" . implode( ',', array_keys( $crowd ) ) . ') AND (hash, lang, context) IN (' . MemoryState::placeholders( count( $crowd ), '(%s, %s, %s)' ) . ')', ...array_merge( ...array_values( $crowd ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery
		if ( array() !== $rest ) {
			$deleted += (int) $wpdb->query( "DELETE FROM {$h} WHERE id IN (" . implode( ',', $rest ) . ') AND NOT EXISTS (SELECT 1 FROM ' . Schema::strings() . " s WHERE s.hash = {$h}.hash) AND NOT EXISTS (SELECT 1 FROM " . Schema::translations() . " t WHERE t.hash = {$h}.hash)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- ints
		}
		return array( 'after' => (int) end( $old )['id'], 'deleted' => $deleted, 'done' => count( $old ) < $limit );
	}

	/**
	 * One row's history, newest first, at most PAGE entries; `by` is a user id (0 = nobody),
	 * named at the REST edge as the meta rows are (RestApi\Writers).
	 *
	 * @return list<array{kind:string,review:string,by:int,at:string}>
	 */
	public function of( string $hash, string $lang, string $context ): array {
		if ( ! Schema::has( Schema::HISTORY_SINCE ) ) {
			return array();
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, review, user_id, UNIX_TIMESTAMP(created_at) AS at FROM ' . Schema::history() . ' WHERE hash = %s AND lang = %s AND context = %s ORDER BY id DESC LIMIT %d', $hash, $lang, $context, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map(
			static fn( array $row ): array => array(
				'kind'   => (string) $row['kind'],
				'review' => (string) $row['review'],
				'by'     => (int) $row['user_id'],
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) $row['at'] ),   // UTC, so the panel says the viewer's own hour
			),
			$rows
		);
	}
}
