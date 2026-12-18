<?php
/**
 * When a post-meta read may be answered with a translation (L3520): `get_post_metadata` reaches every reader,
 * and also every writer that saves what it read.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Lang\Context;

final class MetaReadGate {

	/**
	 * "Post-meta reads must answer with the STORED source right now." Static because a collector must be able to
	 * raise it without holding any object.
	 */
	private static bool $reading_source = false;

	/** Is the plugin currently reading source values (so no filter may answer)? */
	public static function readingSourceNow(): bool {
		return self::$reading_source;
	}

	/**
	 * Run $read with post-meta reads pinned to the stored source.
	 *
	 * @template T
	 * @param callable():T $read
	 * @return T
	 */
	public static function readingSource( callable $read ) {
		if ( self::$reading_source ) {
			return $read();
		}
		self::$reading_source = true;
		try {
			return $read();
		} finally {
			self::$reading_source = false;
		}
	}

	/**
	 * A real, public, front-end page view, nothing that could be a write: a translation returned during a save is
	 * written over the source or collected as a source (L21706).
	 */
	public static function isFrontendRead( ?Context $context = null ): bool {
		$page_call = null !== $context && $context->pageCall() && 0 === get_current_user_id();
		if ( is_admin() && ! ( $page_call && wp_doing_ajax() ) ) {
			return false; // wp-admin; a page's call only through admin-ajax.php
		}
		if ( ! $page_call ) {
			if ( wp_doing_ajax() ) {
				return false;
			}
			if ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() ) {
				return false;
			}
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return false;
			}
		}
		if ( wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return false;
		}
		return ! doing_action( 'save_post' );
	}
}
