<?php
/**
 * An order's links in the order's language when nobody is on a page (wp-admin, cron, gateway callbacks, REST,
 * CLI).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;

final class OrderUrls {

	/** A rebuild is running: the inner call must not rebuild again. */
	private bool $building = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly LanguageSwitch $switch
	) {}

	public function register(): void {
		// Priority 20: after whatever the site added at the default priority, so the URL
		// handed back is the one those filters produced, rebuilt in the order's language.
		add_filter( 'woocommerce_get_checkout_payment_url', array( $this, 'paymentUrl' ), 20, 2 );
		add_filter( 'woocommerce_get_checkout_order_received_url', array( $this, 'receivedUrl' ), 20, 2 );
		add_filter( 'woocommerce_get_cancel_order_url', array( $this, 'cancelUrl' ), 20, 3 );
		add_filter( 'woocommerce_get_cancel_order_url_raw', array( $this, 'cancelUrlRaw' ), 20, 3 );
		add_filter( 'woocommerce_get_view_order_url', array( $this, 'viewUrl' ), 20, 2 );
		add_filter( 'woocommerce_api_request_url', array( $this, 'apiUrl' ), 20, 1 );
	}

	/**
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public function paymentUrl( $url, $order ) {
		// The two shapes WooCommerce builds: `pay_for_order=true&key=` from an email or the
		// admin, `key=` alone from the checkout itself.
		$on_checkout = is_string( $url ) && ! str_contains( $url, 'pay_for_order=' );
		return $this->rebuild( $url, $order, static fn( $o ) => method_exists( $o, 'get_checkout_payment_url' ) ? $o->get_checkout_payment_url( $on_checkout ) : null );
	}

	/**
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public function receivedUrl( $url, $order ) {
		return $this->rebuild( $url, $order, static fn( $o ) => method_exists( $o, 'get_checkout_order_received_url' ) ? $o->get_checkout_order_received_url() : null );
	}

	/**
	 * @param mixed $url
	 * @param mixed $order
	 * @param mixed $redirect
	 * @return mixed
	 */
	public function cancelUrl( $url, $order, $redirect = '' ) {
		$redir = is_scalar( $redirect ) ? (string) $redirect : '';
		return $this->rebuild( $url, $order, static fn( $o ) => method_exists( $o, 'get_cancel_order_url' ) ? $o->get_cancel_order_url( $redir ) : null );
	}

	/**
	 * @param mixed $url
	 * @param mixed $order
	 * @param mixed $redirect
	 * @return mixed
	 */
	public function cancelUrlRaw( $url, $order, $redirect = '' ) {
		$redir = is_scalar( $redirect ) ? (string) $redirect : '';
		return $this->rebuild( $url, $order, static fn( $o ) => method_exists( $o, 'get_cancel_order_url_raw' ) ? $o->get_cancel_order_url_raw( $redir ) : null );
	}

	/**
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public function viewUrl( $url, $order ) {
		return $this->rebuild( $url, $order, static fn( $o ) => method_exists( $o, 'get_view_order_url' ) ? $o->get_view_order_url() : null );
	}

	/**
	 * The language this order's links have to be rebuilt in right now, or null to leave
	 * them as WooCommerce built them.
	 *
	 * @param mixed $order
	 */
	public function languageFor( $order ): ?string {
		if ( $this->building || $this->context->switched() || self::navigating() ) {
			return null;
		}
		$lang = OrderLanguage::of( $order );
		if ( '' === $lang || $lang === $this->context->code() || ! $this->registry->isEnabled( $lang ) ) {
			return null;
		}
		return $lang;
	}

	/**
	 * A gateway callback never carries a language prefix, whatever language the request
	 * or a switch is in.
	 *
	 * @param mixed $url
	 * @return mixed
	 */
	public function apiUrl( $url ) {
		if ( ! is_string( $url ) ) {
			return $url;
		}
		$root = HostMap::canonicalRoot();
		if ( '' === $root ) {
			return $url;
		}
		if ( HostMap::hasAny() && ( HostMap::ownsUrl( $url ) || str_starts_with( $url, HomeUrl::root() ) ) ) {
			$url = HostMap::replaceHost( $url, HostMap::authorityOfUrl( $root ) );
		}
		if ( ! str_starts_with( $url, $root ) ) {
			return $url;
		}
		$rest     = substr( $url, strlen( $root ) );
		$segment  = (string) strtok( $rest, '/?#' );
		$language = '' !== $segment ? $this->registry->byPrefix( $segment ) : null;
		if ( null === $language || ( ! empty( $language['default'] ) && ! $this->registry->defaultPrefixed() ) ) {
			return $url;
		}
		return $root . ltrim( substr( $rest, strlen( $segment ) ), '/' );
	}

	/**
	 * Is a person on a page? False for wp-admin (and admin-ajax), cron, WP-CLI, the REST
	 * API and a gateway callback: requests that have no page whose language could decide.
	 */
	public static function navigating(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check.
		if ( is_admin() || wp_doing_ajax() || ! empty( $_GET['wc-ajax'] ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched.
		return ! isset( $_GET['wc-api'] ) && ! str_contains( $uri, '/wc-api/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only.
	}

	/**
	 * @param mixed                   $url
	 * @param mixed                   $order
	 * @param callable(object):mixed $build WooCommerce's own builder for this URL
	 * @return mixed
	 */
	private function rebuild( $url, $order, callable $build ) {
		if ( ! is_string( $url ) || ! is_object( $order ) ) {
			return $url;
		}
		$lang = $this->languageFor( $order );
		if ( null === $lang || ! $this->switch->to( $lang ) ) {
			return $url;
		}
		$this->building = true;
		try {
			$rebuilt = $build( $order );
		} finally {
			$this->building = false;
			$this->switch->back();
		}
		return is_string( $rebuilt ) && '' !== $rebuilt ? $rebuilt : $url;
	}
}
