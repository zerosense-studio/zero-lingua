<?php
/**
 * The panel speaks the user's language, not the served page's, which Router::primeLanguage() sets at
 * `plugins_loaded` (tests/frontend-locale-check.php).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Lang\LanguageSwitch;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\PageCallLanguage;
use ZeroLingua\Routing\Router;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PanelLocale {

	/** The panel's REST namespace — every route the panel and the MCP surface answer on. */
	private const NS = 'zero-lingua/v1';

	/**
	 * The REST half. A route's callback runs BETWEEN two filters rather than inside
	 * a closure, so the block is opened and closed by the pair; `rest_post_dispatch`
	 * is the belt, for a callback that threw and never reached the second one.
	 */
	public static function register(): void {
		// …and a call to our namespace is the user's from the start: a switch re-registers only
		// core's post types, so a plugin's («Productos») would stay in the site's language. Decided
		// at plugins_loaded; the block stays for what is known late (an Application Password's user: decide()).
		if ( self::asksUs( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only its path is parsed.
			add_filter( 'determine_locale', array( self::class, 'decide' ) );
		}
		add_filter( 'rest_request_before_callbacks', array( self::class, 'beforeCallback' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'afterCallback' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'belt' ), 10, 1 );
		// And WordPress' own toolbar, so it speaks the user's language like our chip beside it.
		// wp_admin_bar_render() runs in wp_footer, after the page printed, so nothing of the page
		// is inside the block. Front end only: wp-admin already uses get_user_locale().
		add_action( 'admin_bar_menu', array( self::class, 'enterToolbar' ), PHP_INT_MIN );
		add_action( 'wp_after_admin_bar_render', array( self::class, 'leaveToolbar' ) );
	}

	/** Whether the toolbar bracket is open, so its two halves cannot come apart. */
	private static bool $in_toolbar = false;

	public static function enterToolbar(): void {
		if ( is_admin() || self::$in_toolbar ) {
			return;
		}
		self::$in_toolbar = true;
		self::enter();
	}

	public static function leaveToolbar(): void {
		if ( ! self::$in_toolbar ) {
			return;
		}
		self::$in_toolbar = false;
		self::leave();
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function beforeCallback( $response, $handler, $request ) {
		if ( self::ours( $request ) ) {
			self::enter();
		}
		return $response;
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function afterCallback( $response, $handler, $request ) {
		if ( self::ours( $request ) ) {
			self::leave();
		}
		return $response;
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	public static function belt( $result ) {
		self::closeAll();
		return $result;
	}

	/** @param mixed $request */
	private static function ours( $request ): bool {
		if ( ! $request instanceof \WP_REST_Request ) {
			return false;
		}
		return str_starts_with( ltrim( (string) $request->get_route(), '/' ), self::NS );
	}

	/** A REST call to our namespace, by its address — under a language prefix too (`/es/wp-json/…`). */
	private static function asksUs( string $uri ): bool {
		$path  = HomeUrl::relativeTo( (string) wp_parse_url( $uri, PHP_URL_PATH ), HomeUrl::path() );
		$route = PageCallLanguage::restRoute( $path ) ?? PageCallLanguage::restRoute( substr( (string) strstr( $path, '/' ), 1 ) );
		return null !== $route && str_starts_with( $route, self::NS );
	}

	/** Whether decide() is deciding: the user it asks about may ask for the locale again. */
	private static bool $deciding = false;

	/** decide()'s first answer: what WordPress loaded. */
	private static ?string $decided = null;

	/**
	 * `determine_locale` on a call to our namespace: the user's language (target()). One answer per request, the
	 * first: a later different one makes core refuse the block's switch.
	 *
	 * @param mixed $locale
	 * @return mixed
	 */
	public static function decide( $locale ) {
		if ( null !== self::$decided || self::$deciding ) {
			return self::$decided ?? $locale;
		}
		self::$deciding = true;
		try {
			return self::$decided = get_current_user_id() ? self::target() : ( is_scalar( $locale ) ? (string) $locale : '' );
		} finally {
			self::$deciding = false;
		}
	}

	/** Depth of open blocks, so a nested one cannot close its parent's switch. */
	private static int $depth = 0;

	/**
	 * Whether the switch at each depth was real, so only real ones are restored.
	 *
	 * @var array<int,bool>
	 */
	private static array $switched = array();

	/**
	 * Run $fn with WordPress speaking the current user's language, then put the
	 * request back exactly as it was.
	 *
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public static function speak( callable $fn ) {
		self::enter();
		try {
			return $fn();
		} finally {
			self::leave();
		}
	}

	/** The half of speak() the REST hooks need, because a request's callback runs between two filters rather than inside one closure. */
	public static function enter(): void {
		// Measurement 3: the target is NOT get_user_locale(), which for a profile on
		// «site default» answers the PAGE's language. So: the user's own setting when
		// they made one, and otherwise the SITE's language, read with the page's
		// switch stepped out of the way.
		$target = self::target();

		// Measurement 4: switch before parking, or core refuses and the .mo files stay in the
		// page's language. The engine must not follow this switch (LanguageSwitch follows content
		// switches): this one is the editor's furniture, not a language change.
		LanguageSwitch::suspendFollow();
		self::$switched[ self::$depth ] = switch_to_locale( $target );
		LanguageSwitch::resumeFollow();
		++self::$depth;
		Router::suspendLocale();
	}

	/** The user's language: their own setting, else the site's (measurement 3). */
	private static function target(): string {
		$uid    = get_current_user_id();
		$raw    = $uid ? get_user_meta( $uid, 'locale', true ) : '';
		$chosen = is_scalar( $raw ) ? (string) $raw : '';
		return '' !== $chosen ? $chosen : self::siteLocale();
	}

	/**
	 * The site's language, as WordPress answers with nothing switched. The page's switch writes
	 * `$GLOBALS['locale']`, which get_locale() returns first, so it is lifted for one call and put
	 * back, keeping core's whole precedence instead of re-deciding it here.
	 */
	private static function siteLocale(): string {
		$had  = array_key_exists( 'locale', $GLOBALS );
		$page = $had ? $GLOBALS['locale'] : null;
		unset( $GLOBALS['locale'] );
		Router::suspendLocale();
		$site = get_locale();
		Router::resumeLocale();
		if ( $had ) {
			$GLOBALS['locale'] = $page;
		} else {
			unset( $GLOBALS['locale'] );
		}
		return $site;
	}

	public static function leave(): void {
		if ( self::$depth < 1 ) {
			return;
		}
		Router::resumeLocale();
		--self::$depth;
		if ( ! empty( self::$switched[ self::$depth ] ) ) {
			LanguageSwitch::suspendFollow();
			restore_previous_locale();
			LanguageSwitch::resumeFollow();
		}
		unset( self::$switched[ self::$depth ] );
	}

	/**
	 * panel.js's own words in the block's language. wp_set_script_translations() reads the JSON when the script
	 * prints in the footer, in the page's locale, so panel.js would speak the page's language.
	 */
	public static function scriptTranslations( string $handle, string $domain, string $dir ): bool {
		$json = load_script_textdomain( $handle, $domain, $dir );
		if ( ! is_string( $json ) || '' === $json ) {
			return false;
		}
		return wp_add_inline_script(
			$handle,
			'( function( domain, translations ) { var localeData = translations.locale_data[ domain ] || translations.locale_data.messages; localeData[""].domain = domain; wp.i18n.setLocaleData( localeData, domain ); } )( ' . wp_json_encode( $domain ) . ', ' . $json . ' );',
			'before'
		);
	}

	/** Close every open block. For the REST belt: a callback that threw left one open. */
	public static function closeAll(): void {
		while ( self::$depth > 0 ) {
			self::leave();
		}
	}
}
