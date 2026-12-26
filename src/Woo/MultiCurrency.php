<?php
/**
 * WooCommerce multi-currency seam: bridges request language to `zero_lingua/woo_currency_for_language`,
 * `zl_lang_currencies`, and currency plugins (WOOCS, CURCY, WCML, Aelia). Front-end & Store API only.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\PageCallLanguage;
use ZeroLingua\Routing\Router;

final class MultiCurrency {

	public const OPTION = Persisted::LANG_CURRENCIES;

	/** Plugin currency filters bridged to the resolved language currency. */
	public const ADAPTER_FILTERS = array(
		'wcml_client_currency',
		'wc_aelia_cs_selected_currency',
	);

	private static ?int $loaded_blog = null;

	/** @var array<string,string> lang code => 3-letter ISO 4217 currency */
	private static array $map = array();

	private bool $resolving = false;
	private bool $warned    = false;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly ?Router $router = null
	) {}

	public static function active( ?bool $woo_active = null ): bool {
		$woo = $woo_active ?? ( class_exists( 'WooCommerce', false ) || function_exists( 'WC' ) );
		if ( ! $woo ) {
			return false;
		}
		return self::canSwitchCurrency();
	}

	/**
	 * Currency switching runs ONLY when a conversion plugin or `zero_lingua/woo_currency_for_language`
	 * filter is active, never changing `woocommerce_currency` over unconverted store prices.
	 */
	public static function canSwitchCurrency(): bool {
		return self::hasSupportedPlugin()
			|| Hooks::has( 'zero_lingua/woo_currency_for_language' );
	}

	public static function hasSupportedPlugin(): bool {
		return isset( $GLOBALS['WOOCS'] )
			|| class_exists( 'WOOCS', false )
			|| defined( 'WOOCS_VERSION' )
			|| class_exists( 'WOOMULTI_CURRENCY_Data', false )
			|| class_exists( 'WOOMULTI_CURRENCY_F_Data', false )
			|| defined( 'WOOMULTI_CURRENCY_VERSION' )
			|| defined( 'WOOMULTI_CURRENCY_F_VERSION' )
			|| class_exists( 'woocommerce_wpml', false )
			|| defined( 'WCML_VERSION' )
			|| class_exists( 'WC_Aelia_CurrencySwitcher', false );
	}

	public function register(): void {
		add_filter( 'woocommerce_currency', array( $this, 'filterCurrency' ), 20 );
		foreach ( self::ADAPTER_FILTERS as $filter ) {
			add_filter( $filter, array( $this, 'filterAdapterCurrency' ), 20 );
		}
		add_action( 'wp_loaded', array( $this, 'syncSwitchers' ), 1 );
		add_action( 'wp', array( $this, 'syncSwitchers' ), 5 );
		add_action( 'rest_api_init', array( $this, 'syncSwitchers' ), 5 );
		if ( function_exists( 'did_action' ) && did_action( 'wp_loaded' ) > 0 ) {
			$this->syncSwitchers();
		}
	}

	/**
	 * Filter `woocommerce_currency` ONLY when a custom `zero_lingua/woo_currency_for_language`
	 * integration is active; currency plugins own `woocommerce_currency` with their converted prices.
	 */
	public function filterCurrency( mixed $currency ): mixed {
		if ( self::hasSupportedPlugin() && ! Hooks::has( 'zero_lingua/woo_currency_for_language' ) ) {
			return $currency;
		}
		$resolved = $this->filterAdapterCurrency( $currency );
		if ( $resolved !== $currency && ! $this->warned && ! self::hasSupportedPlugin() ) {
			$this->warned = true;
			_doing_it_wrong( __METHOD__, esc_html__( 'When changing currency with zero_lingua/woo_currency_for_language, your integration must also convert prices.', 'zero-lingua' ), '1.0.0' );
		}
		return $resolved;
	}

	/** Filter third-party multi-currency plugin hooks (WCML, Aelia) on front-end / Store API reads. */
	public function filterAdapterCurrency( mixed $currency ): mixed {
		if ( $this->resolving || ! $this->canApply() || ! self::canSwitchCurrency() ) {
			return $currency;
		}
		$resolved = $this->resolvedCurrency( is_string( $currency ) ? $currency : '' );
		if ( '' !== $resolved ) {
			return $resolved;
		}
		if ( is_string( $currency ) && ! Hooks::has( 'zero_lingua/woo_currency_for_language' ) && in_array( self::sanitizeCurrency( $currency ), self::currencyMap(), true ) ) {
			$raw_base = get_option( 'woocommerce_currency', '' );
			$base     = self::sanitizeCurrency( is_scalar( $raw_base ) ? (string) $raw_base : '' );
			return '' !== $base ? $base : $currency;
		}
		return $currency;
	}

	/** Sync WOOCS and CURCY switcher state on front-end, AJAX/wc-ajax, or Store API requests. */
	public function syncSwitchers(): void {
		if ( ! $this->canApply() || ( ! Hooks::has( 'zero_lingua/woo_currency_for_language' ) && array() === self::currencyMap() ) ) {
			return;
		}
		$this->syncWoocsObject();
		$this->syncCurcyObject();
	}

	private function ownsCurrency( string $currency ): bool {
		$code = self::sanitizeCurrency( $currency );
		return '' !== $code && ( Hooks::has( 'zero_lingua/woo_currency_for_language' ) || in_array( $code, self::currencyMap(), true ) );
	}

	private function syncWoocsObject(): void {
		$woocs = $GLOBALS['WOOCS'] ?? null;
		if ( ! is_object( $woocs ) ) {
			return;
		}
		/** @var \stdClass $woocs */
		$current  = isset( $woocs->current_currency ) && is_string( $woocs->current_currency ) ? $woocs->current_currency : '';
		$resolved = $this->resolvedCurrency( $current );
		if ( '' === $resolved ) {
			if ( $this->ownsCurrency( $current ) && isset( $woocs->default_currency ) && $current !== (string) $woocs->default_currency ) {
				$default = (string) $woocs->default_currency;
				if ( '' !== $default ) {
					if ( method_exists( $woocs, 'set_currency' ) ) {
						$woocs->set_currency( $default );
					} else {
						$woocs->current_currency = $default;
					}
				}
			}
			return;
		}
		if ( $resolved === $current ) {
			return;
		}
		if ( method_exists( $woocs, 'get_currencies' ) ) {
			$currencies = $woocs->get_currencies();
			if ( is_array( $currencies ) && ! isset( $currencies[ $resolved ] ) ) {
				return;
			}
		}
		if ( method_exists( $woocs, 'set_currency' ) ) {
			$woocs->set_currency( $resolved );
		} else {
			$woocs->current_currency = $resolved;
		}
	}

	private function syncCurcyObject(): void {
		foreach ( array( 'WOOMULTI_CURRENCY_Data', 'WOOMULTI_CURRENCY_F_Data' ) as $cls ) {
			$getter = array( $cls, 'get_ins' );
			if ( ! class_exists( $cls ) || ! is_callable( $getter ) ) {
				continue;
			}
			$ins = $getter();
			if ( ! is_object( $ins ) || ! method_exists( $ins, 'set_current_currency' ) ) {
				continue;
			}
			$current  = method_exists( $ins, 'get_current_currency' ) ? (string) $ins->get_current_currency() : '';
			$resolved = $this->resolvedCurrency( $current );
			$list     = method_exists( $ins, 'get_list_currencies' ) ? $ins->get_list_currencies() : array();
			if ( '' === $resolved ) {
				$default = method_exists( $ins, 'get_default_currency' ) ? (string) $ins->get_default_currency() : '';
				if ( $this->ownsCurrency( $current ) && '' !== $default && $default !== $current && ( ! is_array( $list ) || array() === $list || isset( $list[ $default ] ) ) ) {
					$ins->set_current_currency( $default, false );
				}
			} elseif ( $resolved !== $current && is_array( $list ) && isset( $list[ $resolved ] ) ) {
				$ins->set_current_currency( $resolved, false );
			}
			break;
		}
	}

	/**
	 * Resolved ISO 4217 currency for the active request language, or '' when none is configured
	 * or when running in admin / cron / CLI / non-Store REST.
	 */
	public function resolvedCurrency( string $current_currency = '' ): string {
		if ( $this->resolving || ! $this->canApply() || ! self::canSwitchCurrency() ) {
			return '';
		}
		return $this->currencyForLanguage( $this->requestLanguage(), $current_currency );
	}

	/** Resolve the currency configured or filtered for $lang (`''` when none overrides $fallback). */
	public function currencyForLanguage( string $lang, string $fallback = '' ): string {
		if ( '' === $lang || $this->resolving ) {
			return '';
		}
		$mapped          = self::currencyMap()[ $lang ] ?? '';
		$seed            = '' !== $mapped ? $mapped : '';
		$this->resolving = true;
		try {
			$filtered = Hooks::filter( 'zero_lingua/woo_currency_for_language', $seed, $lang, $fallback );
		} finally {
			$this->resolving = false;
		}
		return is_string( $filtered ) ? self::sanitizeCurrency( $filtered ) : '';
	}

	/** Active language for this front-end or Store API request. */
	public function requestLanguage(): string {
		if ( self::isStoreApiRequest() ) {
			$asked = $this->router?->languageAsked();
			if ( null !== $asked ) {
				return $asked;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized via Registry::sanitizeCode() and checked against live languages.
			$header = isset( $_SERVER['HTTP_X_ZERO_LINGUA_LANGUAGE'] ) ? Registry::sanitizeCode( (string) $_SERVER['HTTP_X_ZERO_LINGUA_LANGUAGE'] ) : '';
			if ( '' !== $header && $this->registry->isLive( $header ) ) {
				return $header;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and validated inside Router::languageOfPage().
			$referer = (string) ( $_SERVER['HTTP_REFERER'] ?? '' );
			$from    = $this->router?->languageOfPage( $referer );
			if ( null !== $from && $this->registry->isLive( $from ) ) {
				return $from;
			}
		}
		if ( $this->context->switched() || $this->context->pageCall() ) {
			return $this->context->code();
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and validated inside Router::languageOf().
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$from = '' !== $uri ? $this->router?->languageOf( $uri ) : null;
		$code = null !== $from ? $from : $this->context->code();
		$def_code = $this->registry->default()['code'] ?? '';
		return $this->registry->isLive( $code ) ? $code : ( is_scalar( $def_code ) ? (string) $def_code : '' );
	}

	/**
	 * Guard: front-end renders, front-end page calls, and Store API / headless catalog reads ONLY.
	 * Never mutates currencies in wp-admin, HPOS order screens, `wc/v3` REST, cron, or WP-CLI.
	 */
	public function canApply(): bool {
		if ( $this->context->adminSide() ) {
			return false;
		}
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( self::isAnyRestRequest() ) {
			return self::isStoreApiRequest() || true === $this->router?->readsHeadless();
		}
		return true;
	}

	/**
	 * Autoloaded `zl_lang_currencies` map (`lang => ISO 4217 code`), 0 SQL when empty.
	 *
	 * @return array<string,string>
	 */
	public static function currencyMap(): array {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( self::$loaded_blog === $blog ) {
			return self::$map;
		}
		if ( function_exists( 'add_action' ) ) {
			foreach ( array( 'update_option_' . self::OPTION, 'add_option_' . self::OPTION, 'delete_option_' . self::OPTION, 'switch_blog' ) as $hook ) {
				add_action( $hook, array( self::class, 'forget' ), 10, 0 );
			}
		}
		self::$loaded_blog = $blog;
		self::$map         = array();
		$all               = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
		if ( ! is_array( $all ) || ! array_key_exists( self::OPTION, $all ) ) {
			return self::$map;
		}
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : $all[ self::OPTION ];
		return self::$map = self::sanitizeMap( $raw );
	}

	/**
	 * Persist sanitized `lang => CURRENCY` map (autoloaded), or delete the row when empty.
	 *
	 * @param array<mixed> $currencies
	 */
	public static function save( array $currencies ): void {
		$clean = self::sanitizeMap( $currencies );
		self::forget();
		if ( array() === $clean ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $clean, true );
	}

	/** @return array<string,string> */
	private static function sanitizeMap( mixed $raw ): array {
		$clean = array();
		foreach ( is_array( $raw ) ? $raw : array() as $lang => $currency ) {
			$code = is_string( $lang ) ? Registry::sanitizeCode( $lang ) : '';
			$cur  = is_scalar( $currency ) ? self::sanitizeCurrency( (string) $currency ) : '';
			if ( '' !== $code && '' !== $cur ) {
				$clean[ $code ] = $cur;
			}
		}
		return $clean;
	}

	public static function forget(): void {
		self::$loaded_blog = null;
		self::$map         = array();
	}

	public static function sanitizeCurrency( string $code ): string {
		$upper = strtoupper( trim( $code ) );
		return 1 === preg_match( '/^[A-Z]{3}$/', $upper ) ? $upper : '';
	}

	private static function isStoreApiRequest(): bool {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read-only substring check.
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		if ( '' === $uri || ( ! str_contains( $uri, 'wc/store' ) && ! stripos( $uri, 'wc%2fstore' ) ) ) {
			return false;
		}
		return str_contains( rawurldecode( $uri ), '/wc/store/' );
	}

	private static function isAnyRestRequest(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route test.
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['rest_route'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed only.
		$uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$prefix = function_exists( 'rest_get_url_prefix' ) ? trim( (string) rest_get_url_prefix(), '/' ) : 'wp-json';
		if ( '' === $uri || ( '' !== $prefix && ! str_contains( $uri, $prefix ) ) ) {
			return false;
		}
		$path = HomeUrl::relativeTo( (string) wp_parse_url( $uri, PHP_URL_PATH ), HomeUrl::path() );
		if ( '' === $path ) {
			return false;
		}
		$segs = explode( '/', $path, 2 );
		return null !== PageCallLanguage::restRoute( $path )
			|| ( isset( $segs[1] ) && null !== PageCallLanguage::restRoute( $segs[1] ) );
	}
}
