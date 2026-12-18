<?php
/**
 * A page's own call speaks the page's language: an unprefixed REST or admin-ajax request
 * with no `X-Zero-Lingua-Language` header takes the language of its Referer (Router::languageOf())
 * when that is this site's, not wp-admin or a builder canvas, and live. Moves only the Context
 * (and the locale) and arms like a page (RenderAdapter::armPageCall()); `bricks/v1` and our
 * own namespace are OWN_ROAD. Sends «Vary: Referer, X-Zero-Lingua-Language» where it chose.
 * A headless read's `?lang=` (Router::languageAsked()) wins over both, and builds RestLang.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Bricks\RestUrl;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;

final class PageCallLanguage {

	/** The namespaces that keep their own road — see the class note. */
	private const OWN_ROAD = array( RestUrl::NAMESPACE_BRICKS, 'zero-lingua/v1' );

	/**
	 * @param \Closure():void|null $arm  RenderAdapter::armPageCall(): the per-block swap, and the loop announced.
	 * @param \Closure():void|null $vary Sends «Vary: Referer»; the header() call by default.
	 * @param \Closure(string):void|null $asked Builds RestLang\RestLanguage for the language `?lang=` asked.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Router $router,
		private readonly ?\Closure $arm = null,
		private readonly ?\Closure $vary = null,
		private readonly ?\Closure $asked = null
	) {}

	/**
	 * Decided at once, from Plugin::boot() at `plugins_loaded` — the moment the Router
	 * reads a prefix (Router::primeLanguage()), and for the same reason: WordPress loads
	 * its translations right after, in the locale this answers.
	 *
	 * Both values are read RAW: at `plugins_loaded` WordPress has not slashed $_SERVER yet
	 * (wp_magic_quotes() runs after it), and only a path is taken from either.
	 */
	public function register(): void {
		$uri     = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read before wp_magic_quotes(); only its path is parsed.
		$referer = (string) ( $_SERVER['HTTP_REFERER'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- as above; only its host, port and path are compared.
		// A headless read under a live language's prefix is armed like the page it names (the Router set the language).
		if ( null !== $this->arm && null !== $this->target( $this->router->languageOf( $uri ) ) && $this->router->readsHeadless() ) {
			( $this->arm )();
		}
		if ( ! $this->asksThePage( $uri ) ) {
			return;
		}
		if ( null !== $this->vary ) {
			( $this->vary )();
		} elseif ( self::isAjaxOrWcAjax() ) {
			self::sendVary( null );
		} else {
			// After the Store API's own CORS headers (10), whose «Vary: Origin» REPLACES any
			// Vary sent before it (WP_REST_Server::send_header()). Measured in the lab, 13-10.
			add_filter( 'rest_pre_serve_request', array( self::class, 'sendVary' ), 11 );
		}
		$named = (string) ( $_SERVER['HTTP_X_ZERO_LINGUA_LANGUAGE'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with the live codes only.
		$asked = $this->router->languageAsked();
		if ( null !== $asked && null !== $this->asked ) {
			( $this->asked )( $asked );
		}
		$code = null !== $asked ? $this->target( $asked ) : ( '' !== $named ? $this->target( Registry::sanitizeCode( $named ) ) : $this->target( $this->router->languageOfPage( $referer ) ) );
		if ( null === $code ) {
			return;
		}
		$this->context->setForPage( $code );
		add_filter( 'determine_locale', array( $this->router, 'locale' ) );
		if ( null !== $this->arm ) {
			( $this->arm )();
		}
	}

	/**
	 * Is this a call whose language the page that made it decides? An unprefixed REST or
	 * admin-ajax request, outside OWN_ROAD — on a site where some page is in a live
	 * language other than the default.
	 */
	private function asksThePage( string $uri ): bool {
		if ( ! $this->hasLiveTarget() ) {
			return false;
		}
		$path = HomeUrl::relativeTo( (string) wp_parse_url( $uri, PHP_URL_PATH ), HomeUrl::path() );
		if ( null !== $this->registry->byPrefix( explode( '/', $path )[0] ) ) {
			return false; // it names a language: the Router's, whatever it answers
		}
		if ( self::isAjaxOrWcAjax() ) {
			return true;
		}
		$route = self::restRoute( $path );
		if ( null === $route ) {
			return false;
		}
		foreach ( self::OWN_ROAD as $namespace ) {
			if ( $route === $namespace || str_starts_with( $route, $namespace . '/' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * $code when it is a live language other than the default, or null for the default —
	 * the header's, or the page's behind the Referer (Router::languageOfPage()).
	 */
	private function target( ?string $code ): ?string {
		$default = $this->registry->default()['code'] ?? '';
		if ( null === $code || ! $this->registry->isLive( $code ) || $code === ( is_scalar( $default ) ? (string) $default : '' ) ) {
			return null;
		}
		return $code;
	}

	/**
	 * @param mixed $served
	 * @return mixed
	 */
	public static function sendVary( $served ) {
		if ( ! headers_sent() ) {
			header( 'Vary: Referer, X-Zero-Lingua-Language', false );
		}
		return $served;
	}

	/** Some language other than the default is live: else no Referer can change an answer. */
	private function hasLiveTarget(): bool {
		foreach ( $this->registry->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			if ( empty( $lang['default'] ) && $this->registry->isLive( $code ) ) {
				return true;
			}
		}
		return false;
	}

	private static function isAjaxOrWcAjax(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check for Woo's front-end endpoint.
		return wp_doing_ajax() || ! empty( $_GET['wc-ajax'] );
	}

	/**
	 * The REST route this request asks for, lowercase and unslashed (core matches routes
	 * without case), or null when it is no REST request: the `rest_route` query argument
	 * first, as WP::parse_request() reads it, else the path under the REST prefix. PanelLocale asks it too.
	 */
	public static function restRoute( string $path ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- which route, read to decide; nothing is written.
		if ( isset( $_GET['rest_route'] ) ) {
			return is_string( $_GET['rest_route'] ) ? strtolower( trim( $_GET['rest_route'], '/' ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- as above.
		}
		$prefix = trim( rest_get_url_prefix(), '/' );
		return '' !== $prefix && ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ? strtolower( trim( substr( $path, strlen( $prefix ) ), '/' ) ) : null;
	}
}
