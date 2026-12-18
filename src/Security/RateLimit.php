<?php
/**
 * Per-user rate limit for expensive REST routes: `ai` spends money, `write` spends the database (purges,
 * term-route rebuilds).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Security;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;

final class RateLimit {

	/** Rolling window length, in seconds. */
	private const WINDOW = 300;

	/** Max requests per window, per user, per bucket. */
	private const CEILINGS = array(
		'ai'       => 60,
		'write'    => 600,
		'mcp'      => 300,
		'settings' => 30, // update_settings: an agent tuning the style, never a loop (L27841)
	);

	/** Fallback for an unknown bucket name. */
	private const CEILING = 60;

	/** Remote MCP OAuth IP rate-limit windows (mirrors McpRemote\OAuthStore::RATE_WINDOWS for daily sweep). */
	private const OAUTH_WINDOWS = array(
		'reg'  => 3600,
		'tok'  => 300,
		'rev'  => 300,
		'cimd' => 300,
	);

	/**
	 * ONE REQUEST, ONE COUNT: the verdict each bucket and user got in this request.
	 *
	 * check() sits in REST permission callbacks, and core calls a route's permission
	 * callbacks a SECOND time when it builds the response's `Allow` header
	 * (rest_send_allow_header). Counting both would halve every ceiling, so the
	 * second ask in a request gets the first answer and writes nothing.
	 *
	 * @var array<string,true|\WP_Error>
	 */
	private static array $verdicts = array();

	/** Forget this request's verdicts (all, or one bucket; a new request starts without them; tests). */
	public static function forget( ?string $bucket = null ): void {
		self::$verdicts = null === $bucket
			? array()
			: array_filter( self::$verdicts, static fn( string $key ): bool => ! str_starts_with( $key, $bucket . '_' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Count one request in $bucket for the current user and decide whether it is allowed. Safe to call from a REST
	 * permission_callback: a returned WP_Error is emitted by WP with its error_data['status'] as the HTTP code.
	 *
	 * @param string $bucket Logical limiter name (lets surfaces share/separate budgets).
	 * @return true|\WP_Error True when under the ceiling; a 429 WP_Error otherwise.
	 */
	public static function check( string $bucket = 'ai' ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return new \WP_Error( 'zl_rate_no_user', __( 'Authentication required.', 'zero-lingua' ), array( 'status' => 401 ) );
		}

		$raw_window  = Hooks::filter( 'zero_lingua/rate_window', self::WINDOW, $bucket );
		$raw_ceiling = Hooks::filter( 'zero_lingua/rate_ceiling', self::CEILINGS[ $bucket ] ?? self::CEILING, $bucket );
		$window      = max( 1, is_scalar( $raw_window ) ? (int) $raw_window : 0 );
		$ceiling     = is_scalar( $raw_ceiling ) ? (int) $raw_ceiling : 0;
		if ( $ceiling <= 0 ) {
			return true; // Limiter disabled by filter.
		}

		// Fixed window: the slot is in the key, so it resets with no sliding TTL. Asked once
		// per bucket and user per request: the second ask (the `Allow` header) can come after
		// a slow AI call has crossed a window boundary.
		$asked = "{$bucket}_{$user}";
		if ( isset( self::$verdicts[ $asked ] ) ) {
			return self::$verdicts[ $asked ];
		}
		$slot = (int) floor( time() / $window );
		$key  = Persisted::RATE_LIMIT . "{$bucket}_{$user}_{$slot}";

		global $wpdb;
		// Atomic increment straight on the options table: a get/set transient pair
		// is a read-then-write race — N parallel requests would all read the same
		// count and the whole burst would advance it by ~1, defeating the ceiling.
		// autoload 'no' keeps the row out of alloptions.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
				 ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				$key
			)
		);
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key )
		);
		// EVERY EARLIER WINDOW OF THIS USER'S BUCKET GOES (not just the previous
		// slot), so each user keeps at most one row per bucket. Only their own: the
		// window length is filterable and may differ per user, so another user's
		// «earlier» slot on this user's scale could be their live counter.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_name, '_', -1 ) AS UNSIGNED ) < %d",
				$wpdb->esc_like( Persisted::RATE_LIMIT . "{$bucket}_{$user}_" ) . '%',
				$slot
			)
		);

		if ( $count > $ceiling ) {
			return self::$verdicts[ $asked ] = new \WP_Error(
				'zl_rate_limited',
				'ai' === $bucket
					? sprintf(
						/* translators: 1: request ceiling, 2: window length in seconds. */
						__( 'AI translation rate limit reached (%1$d requests per %2$d seconds). Please wait a moment and try again.', 'zero-lingua' ),
						$ceiling,
						$window
					)
					: sprintf(
						/* translators: 1: request ceiling, 2: window length in seconds. */
						__( 'Rate limit reached (%1$d requests per %2$d seconds). Please wait a moment and try again.', 'zero-lingua' ),
						$ceiling,
						$window
					),
				array( 'status' => 429, 'retry_after' => $window - ( time() % $window ) )
			);
		}

		return self::$verdicts[ $asked ] = true;
	}

	/** Sweep expired `zl_rl_*` counters (user buckets and OAuth IP buckets) on `delete_expired_transients`. */
	public static function sweep( ?int $now = null ): int {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( null === $wpdb ) {
			return 0;
		}
		$now     = $now ?? time();
		$buckets = array();
		foreach ( array_keys( self::CEILINGS ) as $bucket ) {
			$raw_window         = Hooks::filter( 'zero_lingua/rate_window', self::WINDOW, $bucket );
			$buckets[ $bucket ] = max( 1, is_scalar( $raw_window ) ? (int) $raw_window : 0 );
		}
		foreach ( self::OAUTH_WINDOWS as $bucket => $window ) {
			$buckets[ 'mo_' . $bucket ] = $window;
		}
		/** @var literal-string $options */
		$options = $wpdb->options;
		$deleted = 0;
		foreach ( $buckets as $prefix => $window ) {
			$slot = (int) floor( $now / $window );
			$sql  = $wpdb->prepare(
				"DELETE FROM {$options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_name, '_', -1 ) AS UNSIGNED ) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->esc_like( Persisted::RATE_LIMIT . $prefix . '_' ) . '%',
				$slot
			);
			$rows     = is_string( $sql ) ? $wpdb->query( $sql ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$deleted += max( 0, (int) $rows );
		}
		return $deleted;
	}
}
