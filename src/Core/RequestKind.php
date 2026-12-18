<?php
/**
 * What kind of request this is, as far as `plugins_loaded` can tell — the question the boot
 * asks before building what only some requests use.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class RequestKind {

	/**
	 * A visitor reading a page: a GET or HEAD that is not wp-admin, admin-ajax, WP-Cron, WP-CLI or REST,
	 * so what only saves, schedules or answers an API can stay unbuilt. The REST prefix is read as it
	 * stands now: a caller that skips something here must still build it at `rest_api_init`.
	 */
	public static function frontRead(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only.
		if ( is_admin() || wp_doing_ajax() || ! empty( $_GET['wc-ajax'] ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared, never printed.
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- presence only.
			return false;
		}
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- searched, never printed.
		return ! str_contains( $uri, '/' . rest_get_url_prefix() . '/' );
	}
}
