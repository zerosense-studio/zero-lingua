<?php
/**
 * The detector's automatic mode: whether it is on, and how it is seeded. It does only the role swap, with an
 * AI draft, at high confidence and with a key; off by default, with a one-time offer (L21988).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Core\Persisted;

final class AutoMode {

	/** The DB_VERSION that brought the verdicts table: a site below it existed before the detector. */
	public const SINCE_DB = 16;

	/** Whether this process has asked to check the row again at its end (figureMoved()). */
	private static bool $at_end = false;

	public static function on(): bool {
		$val = get_option( Persisted::DETECT_AUTO, 0 );
		return is_scalar( $val ) && 1 === (int) $val;
	}

	public static function set( bool $on ): void {
		update_option( Persisted::DETECT_AUTO, $on ? 1 : 0, true );
	}

	/**
	 * The mode's first value for an install below SINCE_DB: off, plus the notice's one-time
	 * offer. Both rows are created and autoloaded — the notice reads them on every admin
	 * screen and the judge wherever a verdict is stored; an absent option costs a query.
	 */
	public static function seed( int $prev_db ): void {
		if ( $prev_db >= self::SINCE_DB ) {
			return;
		}
		add_option( Persisted::DETECT_AUTO, 0, '', true );
		add_option( Persisted::DETECT_NOTICE, array( 'offer' => 1 ), '', true );
	}

	/**
	 * The notice's state: the offer, the figures of the last scan, what was dismissed.
	 *
	 * @return array<string,mixed>
	 */
	public static function notice(): array {
		$state = get_option( Persisted::DETECT_NOTICE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * A scan finished: store its figure in the notice's autoloaded row, fresh, counted for
	 * $default ('' when unknown). Only on a site that has the notice at all.
	 */
	public static function scanned( int $found, string $default = '' ): void {
		$state = self::notice();
		if ( array() === $state ) {
			return;
		}
		$state['found']   = max( 0, $found );
		$state['scanned'] = time();
		self::fresh( $state, $default );
	}

	/**
	 * The figure recounted by the notice (Admin\DetectAutoNotice::withLiveFigure()) for this
	 * default language: cached in the row, fresh until figureMoved(). Not a scan, so
	 * `scanned` keeps the scan's time.
	 */
	public static function counted( int $found, string $default ): void {
		$state = self::notice();
		if ( array() === $state ) {
			return;
		}
		$state['found'] = max( 0, $found );
		self::fresh( $state, $default );
	}

	/**
	 * Something the figure counts was written (a verdict, a dismissal, a «written in» mark): the notice recounts
	 * on the next wp-admin page that shows it. One write per burst; the row is autoloaded.
	 */
	public static function figureMoved(): void {
		$state = self::notice();
		if ( ! isset( $state['found'] ) ) {
			return;
		}
		if ( ! self::$at_end && ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) ) {
			self::$at_end = true;
			add_action( 'shutdown', static fn() => self::flagAgainAtEnd() );
		}
		if ( ! empty( $state['stale'] ) ) {
			return;
		}
		$state['stale'] = 1;
		update_option( Persisted::DETECT_NOTICE, $state, true );
	}

	/**
	 * `shutdown` of a CLI or cron process that moved the figure: read the row from the database and flag it stale
	 * again if a count cleared it meanwhile (at worst one extra count).
	 */
	private static function flagAgainAtEnd(): void {
		global $wpdb;
		$state = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Persisted::DETECT_NOTICE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the database's row, past this process's copy
		if ( ! is_array( $state ) || ! isset( $state['found'] ) || ! empty( $state['stale'] ) ) {
			return;
		}
		wp_cache_delete( 'alloptions', 'options' );
		$state['stale'] = 1;
		update_option( Persisted::DETECT_NOTICE, $state, true );
	}

	/**
	 * Store a figure that was just counted: owed nothing, and for which default.
	 *
	 * @param array<string,mixed> $state
	 */
	private static function fresh( array $state, string $default ): void {
		unset( $state['stale'], $state['default'] );
		if ( '' !== $default ) {
			$state['default'] = $default;
		}
		update_option( Persisted::DETECT_NOTICE, $state, true );
	}
}
