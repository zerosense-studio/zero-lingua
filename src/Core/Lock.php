<?php
/**
 * One way to hold an install-wide lock.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

/**
 * A MySQL advisory lock (GET_LOCK) named for this install (LockName), or when the server cannot give one, a
 * wp_options row inserted with INSERT IGNORE.
 */
final class Lock {

	/** @var array<string,string> stem => how it is held ('mysql' | 'row'), in this process */
	private static array $held = array();

	/** Take $stem's lock, waiting up to $wait seconds for GET_LOCK. */
	public static function take( string $stem, int $wait = 0, int $stale = HOUR_IN_SECONDS ): bool {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return true; // no database yet: nothing is shared, nothing to keep out
		}
		if ( array() === self::$held || self::locksNest() ) {
			/** @var literal-string $lock_sql */
			$lock_sql = 'SELECT GET_LOCK(%s, ' . max( 0, $wait ) . ')';
			$got      = $wpdb->get_var( $wpdb->prepare( $lock_sql, LockName::of( $stem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- an int
			if ( null !== $got ) {
				if ( '1' !== (string) $got ) {
					return false;
				}
				self::$held[ $stem ] = 'mysql';
				return true;
			}
		}
		/** @var literal-string $options */
		$options = $wpdb->options;
		$row     = self::row( $stem );
		$at      = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$options} WHERE option_name = %s", $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null !== $at && time() - (int) $at > $stale ) {
			// A holder that died: taken over by whoever deletes the value it saw.
			$del = $wpdb->prepare( "DELETE FROM {$options} WHERE option_name = %s AND option_value = %s", $row, (string) $at ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( is_string( $del ) ) {
				$wpdb->query( $del ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		$ins = $wpdb->prepare( "INSERT IGNORE INTO {$options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $row, (string) time() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok  = is_string( $ins ) ? $wpdb->query( $ins ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== (int) $ok ) {
			return false;
		}
		self::$held[ $stem ] = 'row';
		return true;
	}

	public static function release( string $stem ): void {
		global $wpdb;
		$how = is_object( $wpdb ) ? self::$held[ $stem ] ?? null : null;
		unset( self::$held[ $stem ] );
		if ( 'mysql' === $how ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', LockName::of( $stem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} elseif ( 'row' === $how ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::row( $stem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * $work under $stem's lock, released in `finally`; false when the lock was not had and
	 * $work did not run. What $work returns is dropped.
	 *
	 * @param callable():mixed $work
	 */
	public static function run( string $stem, callable $work, int $wait = 0, int $stale = HOUR_IN_SECONDS ): bool {
		if ( ! self::take( $stem, $wait, $stale ) ) {
			return false;
		}
		try {
			$work();
		} finally {
			self::release( $stem );
		}
		return true;
	}

	/**
	 * A short read-modify-write of a shared row under $stem's lock, waiting up to 5 s for it — and past that
	 * WITHOUT it: the edit that might race is kept over one surely dropped.
	 *
	 * @param callable():void $edit
	 */
	public static function around( string $stem, callable $edit ): void {
		if ( ! self::run( $stem, $edit, 5, MINUTE_IN_SECONDS ) ) {
			$edit();
		}
	}

	/**
	 * Is $stem's lock still ours (W-09)? GET_LOCK dies with its connection, and wpdb reconnects without a
	 * word: a lock lost that way is taken again while nobody else has it; false once somebody does.
	 */
	public static function holds( string $stem ): bool {
		global $wpdb;
		if ( 'mysql' !== ( self::$held[ $stem ] ?? null ) ) {
			return isset( self::$held[ $stem ] );
		}
		$name = LockName::of( $stem );
		if ( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $name ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			|| '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}
		unset( self::$held[ $stem ] );
		return false;
	}

	/** Does nobody hold $stem's lock? Asked of MySQL, or of the row where MySQL cannot say (young = held). */
	public static function isFree( string $stem, int $stale = HOUR_IN_SECONDS ): bool {
		global $wpdb;
		$free = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', LockName::of( $stem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null !== $free ) {
			return '1' === (string) $free;
		}
		$at = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::row( $stem ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null === $at ? '' === (string) ( $wpdb->last_error ?? '' ) : time() - (int) $at > $stale; // unread is not free
	}

	/** Can this connection hold a second named lock without dropping the first? MySQL 5.7.5+, MariaDB 10.0.2+. */
	public static function locksNest(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'db_version' ) || ! method_exists( $wpdb, 'db_server_info' ) ) {
			return true; // not wpdb (a test's double): nothing to tell
		}
		$version = (string) $wpdb->db_version();
		return str_contains( strtolower( (string) $wpdb->db_server_info() ), 'mariadb' )
			? version_compare( $version, '10.0.2', '>=' )
			: version_compare( $version, '5.7.5', '>=' );
	}

	/** The fallback row's option name. */
	private static function row( string $stem ): string {
		return Persisted::LOCK_ROW . md5( LockName::of( $stem ) );
	}
}
