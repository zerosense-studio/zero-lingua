<?php
/**
 * Deferred automatic role-swap queue, edit-lock helpers, route computation, and builder cache invalidation.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Elementor\Documents as ElementorDocuments;

final class RoleSwapDeferred {

	/** WordPress' own window for «somebody has this post open» (wp_check_post_lock()). */
	public const LOCK_WINDOW = 150;

	/** Nobody is waiting on this process: a WP-cron run or WP-CLI. */
	public static function unattended(): bool {
		return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Swap the remembered candidates until the cron budget is spent.
	 *
	 * @param (\Closure(string,int,string):bool)|null                 $due
	 * @param (\Closure(string,int):void)|null                        $rejudge
	 * @param \Closure(string,int,string):(?array<string,mixed>)      $swap_now
	 */
	public static function runDeferred( ?\Closure $due, ?\Closure $rejudge, \Closure $swap_now ): void {
		$left = self::deferred( true );
		if ( array() === $left || ! Lock::take( 'zl_role_swap_' ) ) {
			return;
		}
		$start = microtime( true );
		$spent = false;
		try {
			foreach ( $left as $key => $entry ) {
				[ $kind, $id_str ] = explode( ':', $key, 2 );
				$id                = (int) $id_str;
				if ( null === $due || ! $due( $kind, $id, $entry['fingerprint'] ) ) {
					self::forget( $key );
					continue;
				}
				if ( SwapPlan::KIND_POST === $kind && self::editing( $id ) > 0 ) {
					continue;
				}
				self::forget( $key );
				try {
					$done = $swap_now( $kind, $id, $entry['lang'] );
					if ( null !== $done && ! empty( $done['ok'] ) && null !== $rejudge ) {
						$rejudge( $kind, $id );
					}
				} catch ( \Throwable $e ) {
					error_log( '[ZeroLingua] Automatic role swap: ' . $key . ' was skipped: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a skipped swap is a defect somebody has to see.
				}
				if ( ( microtime( true ) - $start ) >= RoleSwap::CRON_BUDGET ) {
					$spent = true;
					break;
				}
			}
		} finally {
			Lock::release( 'zl_role_swap_' );
		}
		if ( array() !== self::deferred( true ) && false === wp_next_scheduled( Persisted::DETECT_AUTO_RUN ) ) {
			wp_schedule_single_event( time() + ( $spent ? 0 : self::LOCK_WINDOW ), Persisted::DETECT_AUTO_RUN );
		}
	}

	/** Remember a candidate for cron, replacing one for the same object, and arm the runner. */
	public static function remember( string $kind, int $id, string $lang, string $fingerprint ): void {
		if ( $id <= 0 || ( SwapPlan::KIND_POST !== $kind && SwapPlan::KIND_TERM !== $kind ) ) {
			return;
		}
		Lock::around(
			'zl_swap_queue_',
			static function () use ( $kind, $id, $lang, $fingerprint ): void {
				$left                      = self::deferred( true );
				$left[ $kind . ':' . $id ] = array(
					'lang'        => $lang,
					'fingerprint' => $fingerprint,
				);
				update_option( Persisted::DETECT_AUTO_PENDING, $left, false );
			}
		);
		if ( false === wp_next_scheduled( Persisted::DETECT_AUTO_RUN ) ) {
			wp_schedule_single_event( time(), Persisted::DETECT_AUTO_RUN );
		}
	}

	/** Arm the runner for candidates that wait with no event. */
	public static function rearm(): void {
		if ( false !== wp_next_scheduled( Persisted::DETECT_AUTO_RUN ) || WpmlCompat::wpmlActive() || array() === self::deferred() ) {
			return;
		}
		wp_schedule_single_event( time(), Persisted::DETECT_AUTO_RUN );
	}

	/** Take one candidate off the list, read past this process's copy. */
	public static function forget( string $key ): void {
		Lock::around(
			'zl_swap_queue_',
			static function () use ( $key ): void {
				$left = self::deferred( true );
				unset( $left[ $key ] );
				array() === $left ? delete_option( Persisted::DETECT_AUTO_PENDING ) : update_option( Persisted::DETECT_AUTO_PENDING, $left, false );
			}
		);
	}

	/**
	 * @return array<string,array{lang:string,fingerprint:string}> "kind:id" => the candidate
	 */
	public static function deferred( bool $now = false ): array {
		if ( $now ) {
			wp_cache_delete( Persisted::DETECT_AUTO_PENDING, 'options' );
			$absent = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $absent ) && isset( $absent[ Persisted::DETECT_AUTO_PENDING ] ) ) {
				unset( $absent[ Persisted::DETECT_AUTO_PENDING ] );
				wp_cache_set( 'notoptions', $absent, 'options' );
			}
		}
		$left = get_option( Persisted::DETECT_AUTO_PENDING, array() );
		$out  = array();
		foreach ( is_array( $left ) ? $left : array() as $key => $entry ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[pt]:\d+$/', $key ) && is_array( $entry ) ) {
				$out[ $key ] = array(
					'lang'        => is_string( $entry['lang'] ?? null ) ? $entry['lang'] : '',
					'fingerprint' => is_string( $entry['fingerprint'] ?? null ) ? $entry['fingerprint'] : '',
				);
			}
		}
		return $out;
	}

	/** Who has post $id open in an editor right now (0: nobody). */
	public static function editing( int $id ): int {
		$lock   = get_post_meta( $id, '_edit_lock', true );
		$last   = get_post_meta( $id, '_edit_last', true );
		$window = apply_filters( 'wp_check_post_lock_window', self::LOCK_WINDOW );
		return self::lockHolder(
			is_string( $lock ) ? $lock : '',
			is_numeric( $last ) ? (int) $last : 0,
			get_current_user_id(),
			time(),
			is_numeric( $window ) ? (int) $window : self::LOCK_WINDOW
		);
	}

	/** Who holds the post's edit lock, as wp_check_post_lock() decides it (0 for nobody). Pure. */
	public static function lockHolder( string $lock, int $last, int $me, int $now, int $window ): int {
		$parts = explode( ':', $lock );
		$time  = (int) $parts[0];
		$user  = isset( $parts[1] ) ? (int) $parts[1] : $last;
		return ( $time > 0 && $time > $now - $window && $user > 0 && $user !== $me ) ? $user : 0;
	}

	/** What a builder regenerates when it saves, run again after a swap wrote its document. */
	public static function builderSaved( string $kind, int $id ): void {
		if ( SwapPlan::KIND_POST !== $kind || $id <= 0 ) {
			return;
		}
		if ( ( defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin', false ) ) && ElementorDocuments::active() && ElementorDocuments::has( $id ) ) {
			delete_post_meta( $id, '_elementor_element_cache' );
		}
		if ( ! BricksDocuments::active() || ! BricksDocuments::has( $id ) ) {
			return;
		}
		if ( BricksDocuments::off( 'bricks-css' ) || ! method_exists( '\Bricks\Assets_Files', 'generate_post_css_file' )
			|| ! method_exists( '\Bricks\Templates', 'get_template_type' )
			|| ! method_exists( '\Bricks\Database', 'get_data' ) ) {
			return;
		}
		$area = (string) \Bricks\Templates::get_template_type( $id );
		\Bricks\Assets_Files::generate_post_css_file( $id, $area, \Bricks\Database::get_data( $id, $area ) );
	}

	/**
	 * Where the post answers after the swap (a published address is never changed). Pure.
	 *
	 * @param mixed $overrides the stored `_zl_slug_overrides`
	 * @return array{post_name:string,overrides:?array<string,string>,current:mixed}
	 */
	public static function routes( object $post, string $from, mixed $overrides, string $new_title ): array {
		$name   = isset( $post->post_name ) && is_string( $post->post_name ) ? $post->post_name : '';
		$out    = array(
			'post_name' => $name,
			'overrides' => null,
			'current'   => $overrides,
		);
		$status = isset( $post->post_status ) && is_string( $post->post_status ) ? $post->post_status : '';
		$date   = isset( $post->post_date_gmt ) && is_string( $post->post_date_gmt ) ? $post->post_date_gmt : '';
		$pid    = isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0;
		$ever   = in_array( $status, array( 'publish', 'private', 'future' ), true )
			|| ( '' !== $date && '0000-00-00 00:00:00' !== $date )
			|| ( function_exists( 'get_post_meta' ) && array() !== (array) get_post_meta( $pid, '_wp_old_slug' ) );
		if ( $ever ) {
			/** @var array<string,string> $current */
			$current = array();
			if ( is_array( $overrides ) ) {
				foreach ( $overrides as $k => $v ) {
					if ( is_string( $k ) && is_string( $v ) ) {
						$current[ $k ] = $v;
					}
				}
			}
			if ( '' !== $name && '' === ( $current[ $from ] ?? '' ) ) {
				$current[ $from ] = $name;
				$out['overrides'] = $current;
			}
			return $out;
		}
		$title = isset( $post->post_title ) && is_string( $post->post_title ) ? $post->post_title : '';
		$moved = '' !== $name && $new_title !== $title && function_exists( 'sanitize_title' );
		$slug  = $moved ? sanitize_title( $new_title ) : '';
		if ( '' !== $slug ) {
			$out['post_name'] = $slug;
		}
		return $out;
	}

	/** The source value's leading and trailing whitespace around the written one. */
	public static function withOuterWhitespace( string $source, string $written ): string {
		$lead  = substr( $source, 0, strlen( $source ) - strlen( ltrim( $source ) ) );
		$trail = substr( $source, strlen( rtrim( $source ) ) );
		return $lead . trim( $written ) . $trail;
	}
}
