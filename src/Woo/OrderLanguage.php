<?php
/**
 * The one place `_zl_language` is written on an order, wherever it is born.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Frontend\WooEmails;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\Router;

final class OrderLanguage {

	public const META = WooEmails::META;

	/** The header the block checkout sends its language in. */
	public const HEADER = 'X-Zero-Lingua-Language';

	/** The select's name on the order screen. */
	private const FIELD = 'zl_order_language';

	/** Bulk action prefix; the language code follows. */
	private const BULK = 'zl_order_language_';

	/** Statuses of an order that has not been placed yet. */
	private const DRAFTS = array( 'auto-draft', 'checkout-draft', 'draft' );

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly ?Router $router = null
	) {}

	public function register(): void {
		add_action( 'woocommerce_before_order_object_save', array( $this, 'stampAtBirth' ), 10, 1 );
		if ( is_admin() ) {
			add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'renderField' ), 10, 1 );
			add_action( 'woocommerce_process_shop_order_meta', array( $this, 'saveField' ), 60, 1 );
			foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
				add_filter( 'bulk_actions-' . $screen, array( $this, 'bulkActions' ) );
				add_filter( 'handle_bulk_actions-' . $screen, array( $this, 'handleBulk' ), 10, 3 );
			}
			add_action( 'admin_notices', array( $this, 'bulkNotice' ) );
		} else {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueueHeader' ), 20 );
		}
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allowCorsHeaders' ) );
		add_filter( 'allowed_http_origins', array( $this, 'allowHttpOrigins' ) );
	}

	// ------------------------------------------------------------------ reads ==

	/**
	 * The language an order was placed in, or '' when it names none.
	 *
	 * @param mixed $order an order object or id
	 */
	public static function of( $order ): string {
		$order = self::order( $order );
		if ( null === $order || ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}
		$lang = $order->get_meta( self::META );
		return is_string( $lang ) ? $lang : '';
	}

	/**
	 * The language a stamp taken in THIS request should carry: the request's own, except
	 * in a Store API call, where the page's language arrives in a header (or, failing
	 * that, in the Referer of a page of this site).
	 */
	public function requestLanguage(): string {
		if ( ! self::isStoreApiRequest() ) {
			return $this->context->code();
		}
		$header = isset( $_SERVER['HTTP_X_ZERO_LINGUA_LANGUAGE'] ) ? Registry::sanitizeCode( (string) wp_unslash( $_SERVER['HTTP_X_ZERO_LINGUA_LANGUAGE'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitizeCode() is the sanitizer.
		if ( '' !== $header && $this->registry->isLive( $header ) ) {
			return $header;
		}
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only its path is parsed.
		$from    = $this->router?->languageOfPage( $referer );
		return null !== $from && $this->registry->isLive( $from ) ? $from : $this->context->code();
	}

	// ----------------------------------------------------------------- writes ==

	/**
	 * Put $lang on the order. Refuses a language the site has not enabled.
	 *
	 * @param mixed $order an order object or id
	 */
	public function set( $order, string $lang, bool $save = true ): bool {
		$order = self::order( $order );
		$lang  = Registry::sanitizeCode( $lang );
		if ( null === $order || ! method_exists( $order, 'update_meta_data' ) || ! $this->enabled( $lang ) ) {
			return false;
		}
		if ( self::of( $order ) === $lang ) {
			return true;
		}
		$order->update_meta_data( self::META, $lang );
		if ( $save && method_exists( $order, 'save' ) ) {
			$order->save();
		}
		return true;
	}

	/**
	 * Every order is born with a language. Runs on every order save, so it has to be
	 * cheap and it has to leave old orders alone.
	 *
	 * @param mixed $order
	 */
	public function stampAtBirth( $order ): void {
		if ( ! $order instanceof \WC_Order || '' !== self::of( $order ) ) {
			return;
		}
		$status = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';
		if ( $order->get_id() > 0 && ! in_array( $status, self::DRAFTS, true ) ) {
			return;
		}
		$filtered = Hooks::filter( 'zero_lingua/order_default_language', $this->defaultLanguage(), $order );
		$lang     = Registry::sanitizeCode( is_scalar( $filtered ) ? (string) $filtered : '' );
		$order->update_meta_data( self::META, $this->enabled( $lang ) ? $lang : $this->defaultLanguage() );
	}

	// ------------------------------------------------------------------ admin ==

	/** @param mixed $order */
	public function renderField( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$current = self::of( $order );
		echo '<p class="form-field form-field-wide zl-order-language"><label for="' . esc_attr( self::FIELD ) . '">' . esc_html__( 'Language', 'zero-lingua' ) . '</label>';
		echo '<select id="' . esc_attr( self::FIELD ) . '" name="' . esc_attr( self::FIELD ) . '">';
		if ( '' === $current ) {
			echo '<option value="" selected>' . esc_html__( 'Not set', 'zero-lingua' ) . '</option>';
		}
		foreach ( $this->registry->enabled() as $lang ) {
			$code   = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$native = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $code ),
				selected( $current, $code, false ),
				esc_html( $native )
			);
		}
		echo '</select></p>';
	}

	/**
	 * WooCommerce verified the nonce and the capability before firing this, and saved its
	 * own fields on a fresh instance at priority 40; this runs after, on its own instance.
	 *
	 * @param mixed $order_id
	 */
	public function saveField( $order_id ): void {
		if ( ! isset( $_POST[ self::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked it before this action.
			return;
		}
		$lang = Registry::sanitizeCode( (string) wp_unslash( $_POST[ self::FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $lang ) {
			$this->set( $order_id, $lang );
		}
	}

	/**
	 * @param mixed $actions
	 * @return mixed
	 */
	public function bulkActions( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}
		foreach ( $this->registry->enabled() as $lang ) {
			$code   = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$native = is_scalar( $lang['native_name'] ?? null ) ? (string) $lang['native_name'] : $code;
			/* translators: %s: a language's native name. */
			$actions[ self::BULK . $code ] = sprintf( __( 'Set language: %s', 'zero-lingua' ), esc_html( $native ) );
		}
		return $actions;
	}

	/**
	 * @param mixed $redirect_to
	 * @param mixed $action
	 * @param mixed $ids
	 * @return mixed
	 */
	public function handleBulk( $redirect_to, $action, $ids ) {
		if ( ! is_string( $action ) || ! str_starts_with( $action, self::BULK ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect_to;
		}
		$lang = substr( $action, strlen( self::BULK ) );
		$done = 0;
		foreach ( (array) $ids as $id ) {
			$done += $this->set( is_numeric( $id ) ? (int) $id : 0, $lang ) ? 1 : 0;
		}
		return add_query_arg( 'zl_order_language_set', $done, is_scalar( $redirect_to ) ? (string) $redirect_to : '' );
	}

	public function bulkNotice(): void {
		if ( ! isset( $_GET['zl_order_language_set'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a count to display.
			return;
		}
		$count = absint( $_GET['zl_order_language_set'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			/* translators: %d: number of orders. */
			esc_html( sprintf( _n( 'Language set on %d order.', 'Language set on %d orders.', $count, 'zero-lingua' ), $count ) )
		);
	}

	// ------------------------------------------------------------ block checkout ==

	/**
	 * Every Store API call the page makes carries the page's language. An inline script
	 * on `wp-api-fetch`: it prints only when something enqueued apiFetch (the cart and
	 * checkout blocks do), and it runs before any script that depends on it.
	 */
	public function enqueueHeader(): void {
		if ( ! function_exists( 'WC' ) || ! wp_script_is( 'wp-api-fetch', 'registered' ) ) {
			return;
		}
		wp_add_inline_script( 'wp-api-fetch', self::headerScript( $this->context->code() ), 'after' );
	}

	/** The middleware, as a string: pure so the unit test can read what the page gets. */
	public static function headerScript( string $lang ): string {
		return '(function(){if(!window.wp||!wp.apiFetch){return;}var l=' . wp_json_encode( $lang ) . ';'
			. 'wp.apiFetch.use(function(o,n){var u=String(o.path||o.url||"");'
			. 'if(u.indexOf("wc/store")!==-1){o.headers=Object.assign({},o.headers,{' . wp_json_encode( self::HEADER ) . ':l});}'
			. 'return n(o);});})();';
	}

	/**
	 * @param mixed $headers
	 * @return mixed
	 */
	public function allowCorsHeaders( $headers ) {
		if ( ! is_array( $headers ) ) {
			return $headers;
		}
		if ( ! in_array( self::HEADER, $headers, true ) ) {
			$headers[] = self::HEADER;
		}
		return $headers;
	}

	/**
	 * @param mixed $origins
	 * @return mixed
	 */
	public function allowHttpOrigins( $origins ) {
		if ( ! is_array( $origins ) || ! HostMap::hasAny() ) {
			return $origins;
		}
		foreach ( HostMap::all() as $authority ) {
			if ( '' !== $authority ) {
				$origins[] = 'http://' . $authority;
				$origins[] = 'https://' . $authority;
			}
		}
		return array_values( array_unique( $origins ) );
	}

	// ---------------------------------------------------------------- helpers ==

	private function defaultLanguage(): string {
		$code = $this->registry->default()['code'] ?? '';
		return is_scalar( $code ) ? (string) $code : '';
	}

	private function enabled( string $code ): bool {
		if ( '' === $code ) {
			return false;
		}
		$lang = $this->registry->get( $code );
		return null !== $lang && ! empty( $lang['enabled'] );
	}

	/**
	 * @param mixed $order
	 * @return object|null something with get_meta()/update_meta_data()
	 */
	private static function order( $order ): ?object {
		if ( is_numeric( $order ) && (int) $order > 0 && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $order );
		}
		return is_object( $order ) && method_exists( $order, 'get_meta' ) && method_exists( $order, 'update_meta_data' ) ? $order : null;
	}

	private static function isStoreApiRequest(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only searched.
		// Pretty (`/wp-json/wc/store/…`) and plain (`?rest_route=/wc/store/…`, encoded) alike.
		return str_contains( rawurldecode( $uri ), '/wc/store/' );
	}
}
