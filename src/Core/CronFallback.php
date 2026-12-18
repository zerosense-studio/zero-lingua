<?php
/**
 * The admin runners' one rule: background work runs on WP-cron and WP-CLI, and a wp-admin page takes it only
 * when cron has gone silent (Recollector, AiQueue, Detect\Scan).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class CronFallback {

	/** Seconds a continuation may be overdue before cron counts as silent: WordPress' own «missed» (Site Health). */
	public const CRON_GRACE = 5 * MINUTE_IN_SECONDS;

	/** …where WP-cron's spawn is off for a system cron, which may run once a quarter of an hour: Site Health's hour. */
	public const SYSTEM_CRON_GRACE = HOUR_IN_SECONDS;

	/** Seconds an admin page spends on the work when cron is silent; asked between steps, so a step that began finishes. */
	public const BUDGET = 2.0;

	/** admin(): take BUDGET seconds of the work. */
	public const RUN = 'run';

	/** admin(): the continuation is gone; arm it again for cron. */
	public const ARM = 'arm';

	/**
	 * Whether this request is an admin page somebody is looking at, the only one in which a runner may take its
	 * fallback. Not admin-ajax, the editor's meta-box save round trip, admin-post.php, nor async-upload.php.
	 */
	public static function onAdminPage(): bool {
		$file = (string) ( $GLOBALS['pagenow'] ?? '' );
		return ! wp_doing_ajax() && ! isset( $_GET['meta-box-loader'] ) && 'admin-post.php' !== $file && 'async-upload.php' !== $file; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which request this is, nothing acted on
	}

	/**
	 * What this request does for the runner whose continuation is $event: RUN, ARM, or '' —
	 * nothing, because cron has it or this is not an administrator's admin page.
	 */
	public static function admin( string $event ): string {
		if ( ! self::onAdminPage() || ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		$next = wp_next_scheduled( $event );
		if ( false === $next ) {
			return self::ARM;
		}
		return self::silent( $next ) ? self::RUN : '';
	}

	/** Has cron left a continuation due at $next (false: none armed) past its grace? */
	public static function silent( int|false $next ): bool {
		if ( false === $next ) {
			return false;
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return time() - $next > self::SYSTEM_CRON_GRACE;
		}
		if ( time() - $next <= self::CRON_GRACE ) {
			return false;
		}
		$raw_spawn = get_transient( 'doing_cron' );
		$spawn     = is_numeric( $raw_spawn ) ? (float) $raw_spawn : 0.0;
		return $spawn > $next && $spawn < (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- PHP's own float, cast: when this request began
	}
}
