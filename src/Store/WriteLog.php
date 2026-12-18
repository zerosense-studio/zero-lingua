<?php
/**
 * Every change a bulk writer makes, written down before it is made (zl_write_log, DB 14), for the WPML
 * importer and the language role swap, which both promise an undo.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

final class WriteLog {

	/** A fresh run id: 12 lowercase hex characters. */
	public static function newRun(): string {
		return substr( bin2hex( random_bytes( 6 ) ), 0, 12 );
	}

	/**
	 * Write one change down. Returns false when the row did not land, and a caller that
	 * gets false must not make the change.
	 *
	 * @param mixed $before JSON-encodable; null = «nothing was here»
	 * @param mixed $after  JSON-encodable; null = «nothing will be here»
	 */
	public function append( string $run, string $step, string $target, string $ref, $before, $after ): bool {
		if ( ! Schema::has( Schema::WRITE_LOG_SINCE ) ) {
			return false; // before DB 14 lands, no write is logged, so none may be made: callers stop on false
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) || '' === $step || '' === $target || '' === $ref ) {
			return false;
		}
		global $wpdb;
		$table = Schema::writeLog();
		return false !== $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (run, step, target, ref, before_value, after_value) VALUES (%s, %s, %s, %s, " . ( null === $before ? 'NULL' : '%s' ) . ', ' . ( null === $after ? 'NULL' : '%s' ) . ')',
				array_values(
					array_filter(
						array( $run, substr( $step, 0, 32 ), substr( $target, 0, 20 ), substr( $ref, 0, 191 ), null === $before ? null : (string) wp_json_encode( $before ), null === $after ? null : (string) wp_json_encode( $after ) ),
						static fn( $value ): bool => null !== $value
					)
				)
			)
		);
	}

	/**
	 * A run's changes, newest first: the order an undo walks.
	 *
	 * @return list<array{id:int,step:string,target:string,ref:string,before:mixed,after:mixed}>
	 */
	public function entries( string $run, int $limit = 500, int $below_id = 0 ): array {
		if ( ! Schema::has( Schema::WRITE_LOG_SINCE ) ) {
			return array();
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			return array();
		}
		global $wpdb;
		$table = Schema::writeLog();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, step, target, ref, before_value, after_value FROM {$table} WHERE run = %s" . ( $below_id > 0 ? ' AND id < %d' : '' ) . ' ORDER BY id DESC LIMIT %d',
				...( $below_id > 0 ? array( $run, $below_id, max( 1, $limit ) ) : array( $run, max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'id'     => (int) $row['id'],
				'step'   => (string) $row['step'],
				'target' => (string) $row['target'],
				'ref'    => (string) $row['ref'],
				'before' => null === $row['before_value'] ? null : json_decode( (string) $row['before_value'], true ),
				'after'  => null === $row['after_value'] ? null : json_decode( (string) $row['after_value'], true ),
			);
		}
		return $out;
	}

	/**
	 * The runs that wrote one particular entry, newest first, in one statement, for a screen listing what a bulk
	 * writer did.
	 *
	 * @return list<array{run:string,ref:string,before:mixed,after:mixed,at:string}>
	 */
	public function runsOf( string $step, string $target, int $limit = 50 ): array {
		if ( '' === $step || '' === $target ) {
			return array();
		}
		global $wpdb;
		$table = Schema::writeLog();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT run, ref, before_value, after_value, created_at FROM {$table} WHERE step = %s AND target = %s ORDER BY id DESC LIMIT %d", $step, $target, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'run'    => (string) ( $row['run'] ?? '' ),
				'ref'    => (string) ( $row['ref'] ?? '' ),
				'before' => null === ( $row['before_value'] ?? null ) ? null : json_decode( (string) $row['before_value'], true ),
				'after'  => null === ( $row['after_value'] ?? null ) ? null : json_decode( (string) $row['after_value'], true ),
				'at'     => (string) ( $row['created_at'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * The refs of a run's entries of one step and target, oldest first, no value read: what the
	 * WPML import's keep deletes — the copies its close set in the Trash (`close`, `trash`).
	 *
	 * @return list<string>
	 */
	public function refs( string $run, string $step, string $target ): array {
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			return array();
		}
		global $wpdb;
		$table = Schema::writeLog();
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ref FROM {$table} WHERE run = %s AND step = %s AND target = %s ORDER BY id", $run, $step, $target ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our table
	}

	/**
	 * Ref => the `after` of a run's NEWEST entry for it among these steps and one target: what the
	 * WPML import wrote last of each row (Import::decideAfter()).
	 *
	 * @param list<string> $steps
	 * @return array<string,mixed>
	 */
	public function lastAfters( string $run, array $steps, string $target ): array {
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) || array() === $steps ) {
			return array();
		}
		global $wpdb;
		$table = Schema::writeLog();
		$in    = MemoryState::placeholders( count( $steps ), '%s', ', ' );
		$out   = array();
		$after = 0;
		do { // a page at a time by id (W-05): a big shop's run holds hundreds of thousands
			$from = $after;
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, ref, after_value FROM {$table} WHERE run = %s AND target = %s AND step IN ({$in}) AND id > %d ORDER BY id LIMIT 1000", $run, $target, ...array_merge( $steps, array( $after ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our table
			foreach ( $rows as $row ) {
				$after                       = (int) $row['id'];
				$out[ (string) $row['ref'] ] = null === $row['after_value'] ? null : json_decode( (string) $row['after_value'], true );
			}
		} while ( 1000 === count( $rows ) && $after > $from );
		return $out;
	}

	/**
	 * How many changes each step of a run made.
	 *
	 * @return array<string,int>
	 */
	public function summary( string $run ): array {
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			return array();
		}
		global $wpdb;
		$table = Schema::writeLog();
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT step, COUNT(*) AS n FROM {$table} WHERE run = %s GROUP BY step", $run ), ARRAY_A ) as $row ) {
			$out[ (string) $row['step'] ] = (int) $row['n'];
		}
		return $out;
	}

	/** Remove one change once it has been undone. */
	public function forgetEntry( int $id ): void {
		global $wpdb;
		$table = Schema::writeLog();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d", $id ) );
	}

	/** Remove a whole run: the confirm of an import, or the end of its undo. */
	public function forgetRun( string $run ): void {
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/', $run ) ) {
			return;
		}
		global $wpdb;
		$table = Schema::writeLog();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE run = %s", $run ) );
	}
}
