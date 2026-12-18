<?php
/**
 * Measures what published pages nobody has opened yet print (`_zl_printed`, L26093), in small
 * WP-cron batches so the console, «shared texts» and wp-admin count menu/header/footer without
 * blocking editor requests or overloading the server. Loops back with Seam\SweepRequest (zero
 * bytes added, seam off) and backs off for a day after MAX_FAILS consecutive misses.
 *
 * @package ZeroLingua\PrintedSweep
 */

declare(strict_types=1);

namespace ZeroLingua\PrintedSweep;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Upgrader;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Seam\SweepRequest;
use ZeroLingua\Translate\PrintedSet;

final class PrintedSweep {

	public const BATCH     = 5;
	public const BUDGET    = 15.0;
	public const TIMEOUT   = 8;
	public const MAX_FAILS = 3;
	public const INTERVAL  = DAY_IN_SECONDS;
	public const SKIP      = 'skip';

	/** @var \Closure(string,int):(bool|string) url, post id => true measured, self::SKIP non-HTML/redirect, false failed */
	private \Closure $fetch;

	/** @var \Closure(int,int):int[] cursor, limit => next unmeasured published post ids */
	private \Closure $ids;

	public function __construct(
		private readonly Registry $registry,
		private readonly Availability $avail,
		private readonly LocalizedUrl $urls,
		?\Closure $fetch = null,
		?\Closure $ids = null
	) {
		$this->fetch = $fetch ?? \Closure::fromCallable( array( self::class, 'fetch' ) );
		$this->ids   = $ids ?? \Closure::fromCallable( array( self::class, 'nextIds' ) );
	}

	/** Whether this site may have unmeasured work to schedule (≥2 languages and due, busy or cron). */
	public static function active( Registry $registry ): bool {
		if ( count( $registry->enabled() ) < 2 ) {
			return false;
		}
		if ( wp_doing_cron() ) {
			return true;
		}
		$state = self::state();
		return $state['busy'] || 0 === $state['at'] || time() - $state['at'] >= self::INTERVAL;
	}

	public function onEvent(): void {
		Lock::run( 'zl_printed_sweep_', fn() => $this->run() );
	}

	/** @param mixed $post */
	public static function onTransition( string $to, string $was, $post ): void {
		if ( 'publish' === $to && 'publish' !== $was ) {
			self::onPublish( $post );
		}
	}

	/** @param mixed $post */
	public static function onPublish( $post ): bool {
		if ( ! $post instanceof \WP_Post || '' !== $post->post_password || 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) || in_array( (int) $post->ID, self::archivePages(), true ) || null !== PrintedSet::of( (int) $post->ID, '', array() ) ) {
			return false;
		}
		self::arm( true );
		return true;
	}

	public static function arm( bool $now = false ): bool {
		if ( false !== wp_next_scheduled( Persisted::PRINTED_SWEEP_RUN ) ) {
			return false;
		}
		$state = self::state();
		if ( $now || $state['busy'] || 0 === $state['at'] || time() - $state['at'] >= self::INTERVAL ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Persisted::PRINTED_SWEEP_RUN );
			return true;
		}
		return false;
	}

	/** One batch of unmeasured published pages; true when none remain. */
	public function run( float $budget = self::BUDGET ): bool {
		if ( ! Upgrader::schemaReady() || count( $this->registry->enabled() ) < 2 ) {
			return false;
		}
		$start = microtime( true );
		$state = self::state();
		if ( ! $state['busy'] ) {
			$state = array( 'busy' => true, 'cursor' => 0, 'measured' => 0, 'failed' => 0, 'streak' => 0, 'at' => $state['at'] );
		}
		$ids = ( $this->ids )( (int) $state['cursor'], self::BATCH );
		if ( array() === $ids ) {
			update_option( Persisted::PRINTED_SWEEP, array( 'busy' => false, 'cursor' => 0, 'at' => time(), 'measured' => $state['measured'], 'failed' => $state['failed'] ), false );
			return true;
		}
		$cut = false;
		foreach ( $ids as $post_id ) {
			if ( microtime( true ) - $start >= $budget ) {
				$cut = true;
				break;
			}
			$state['cursor'] = (int) $post_id;
			$url             = $this->urlFor( (int) $post_id );
			if ( '' === $url ) {
				continue;
			}
			$res = ( $this->fetch )( $url, (int) $post_id );
			if ( true === $res ) {
				++$state['measured'];
				$state['streak'] = 0;
			} elseif ( self::SKIP === $res ) {
				$state['streak'] = 0;
			} else {
				++$state['failed'];
				++$state['streak'];
			}
			update_option( Persisted::PRINTED_SWEEP, $state, false );
			if ( $state['streak'] >= self::MAX_FAILS ) {
				update_option( Persisted::PRINTED_SWEEP, array( 'busy' => false, 'cursor' => 0, 'at' => time(), 'measured' => $state['measured'], 'failed' => $state['failed'], 'stopped' => 'unreachable' ), false );
				return false;
			}
		}
		if ( ! $cut && count( $ids ) < self::BATCH ) {
			update_option( Persisted::PRINTED_SWEEP, array( 'busy' => false, 'cursor' => 0, 'at' => time(), 'measured' => $state['measured'], 'failed' => $state['failed'] ), false );
			return true;
		}
		update_option( Persisted::PRINTED_SWEEP, $state, false );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Persisted::PRINTED_SWEEP_RUN );
		return false;
	}

	/** Canonical public URL for $post_id: default language when it exists there, else first live one. */
	private function urlFor( int $post_id ): string {
		$source = LinkLocalizer::sourcePermalink( $post_id );
		if ( '' === $source ) {
			return '';
		}
		$default      = $this->registry->default();
		$default_code = is_scalar( $default['code'] ?? null ) ? (string) $default['code'] : '';
		if ( '' !== $default_code && $this->avail->serves( $post_id, $default_code ) ) {
			return $this->urls->forPost( $post_id, $default, $source );
		}
		$pub = $this->avail->publicLanguages( $post_id );
		return array() === $pub ? '' : $this->urls->forPost( $post_id, $pub[0], $source );
	}

	/**
	 * Signed loopback that records `_zl_printed` on the target request (zero bytes added, no redirects).
	 *
	 * @return bool|string true measured, self::SKIP redirect/non-HTML, false transport/5xx failure
	 */
	public static function fetch( string $url, int $post_id ): bool|string {
		$id       = bin2hex( random_bytes( 8 ) );
		$response = wp_remote_get(
			add_query_arg( SweepRequest::MEASURE_ARG, $id, $url ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's filter for a loopback.
				'headers'     => array( SweepRequest::HEADER => SweepRequest::header( $id ), 'Cache-Control' => 'no-cache' ),
			)
		);
		return self::judgeResponse( $response, $post_id );
	}

	/**
	 * Classify a loopback response for `fetch()` (pure except clearing stale `_zl_printed` on skip).
	 *
	 * @param mixed $response wp_remote_get() result
	 * @return bool|string
	 */
	public static function judgeResponse( $response, int $post_id ): bool|string {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 300 && $code < 400 ) {
			if ( function_exists( 'delete_post_meta' ) ) {
				delete_post_meta( $post_id, PrintedSet::META );
			}
			return self::SKIP;
		}
		if ( 200 !== $code ) {
			return false;
		}
		$ct_raw = wp_remote_retrieve_header( $response, 'content-type' );
		$ct     = strtolower( is_string( $ct_raw ) ? $ct_raw : implode( ', ', array_filter( $ct_raw, 'is_string' ) ) );
		if ( '' !== $ct && ! str_contains( $ct, 'html' ) ) {
			if ( function_exists( 'delete_post_meta' ) ) {
				delete_post_meta( $post_id, PrintedSet::META );
			}
			return self::SKIP;
		}
		wp_cache_delete( $post_id, 'post_meta' );
		return null !== PrintedSet::of( $post_id, '', array() );
	}

	/** @return int[] published viewable posts past $after without `_zl_printed` */
	public static function nextIds( int $after, int $limit ): array {
		global $wpdb;
		$types = array_values( array_filter( array_diff( array_map( 'strval', array_values( (array) get_post_types( array( 'public' => true ) ) ) ), array( 'attachment' ) ), 'is_post_type_viewable' ) );
		if ( array() === $types ) {
			return array();
		}
		$skip  = self::archivePages();
		$marks = static fn( array $of, string $ph ): string => implode( ', ', array_fill( 0, count( $of ), $ph ) );
		$not   = array() === $skip ? '' : ' AND p.ID NOT IN (' . $marks( $skip, '%d' ) . ')';
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID > %d AND p.post_type IN (" . $marks( $types, '%s' ) . ") AND p.post_status = 'publish' AND p.post_password = ''{$not} AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s ) ORDER BY p.ID ASC LIMIT %d", array_merge( array( $after ), $types, $skip, array( PrintedSet::META, max( 1, $limit ) ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
	}

	/** @return int[] pages WordPress or WooCommerce renders as an archive (never singular, never `_zl_printed`) */
	private static function archivePages(): array {
		$posts_page = get_option( 'page_for_posts' );
		$shop_page  = get_option( 'woocommerce_shop_page_id' );
		return array_values(
			array_filter(
				array(
					is_numeric( $posts_page ) ? (int) $posts_page : 0,
					is_numeric( $shop_page ) ? (int) $shop_page : 0,
				),
				static fn( int $id ): bool => $id > 0
			)
		);
	}

	/** @return array{busy:bool,cursor:int,measured:int,failed:int,streak:int,at:int,stopped?:string} */
	private static function state(): array {
		$row = get_option( Persisted::PRINTED_SWEEP );
		$row = is_array( $row ) ? $row : array();
		return array(
			'busy'     => ! empty( $row['busy'] ),
			'cursor'   => (int) ( $row['cursor'] ?? 0 ),
			'measured' => (int) ( $row['measured'] ?? 0 ),
			'failed'   => (int) ( $row['failed'] ?? 0 ),
			'streak'   => (int) ( $row['streak'] ?? 0 ),
			'at'       => (int) ( $row['at'] ?? 0 ),
		);
	}
}
