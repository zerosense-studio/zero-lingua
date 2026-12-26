<?php
/**
 * URL → language + post resolution («first path segment = language»; the WordPress adapter of a contract meant
 * to port to the edge).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\Schema;
use ZeroLingua\Store\TermRoutes;

final class Router {

	/** WP sub-routes allowed as a tail behind a translated slug. */
	private const SUBROUTE_TAIL = '#^(page/\d+|comment-page-\d+|feed(/[a-z0-9-]+)?|embed|\d+)/?$#i';

	/**
	 * A tail that is a rewrite endpoint registered on this site (WooCommerce's `order-pay/123`,
	 * any `add_rewrite_endpoint()`), read from WordPress' own list so renamed endpoints count.
	 * `$places` also requires the EP_* mask it was registered at (see frontEndpointTail()).
	 */
	private static function isEndpointTail( string $tail, int $places = 0 ): bool {
		global $wp_rewrite;
		$endpoints = is_object( $wp_rewrite ) && isset( $wp_rewrite->endpoints ) && is_array( $wp_rewrite->endpoints ) ? $wp_rewrite->endpoints : array();
		$first     = explode( '/', trim( $tail, '/' ) )[0];
		foreach ( $endpoints as $endpoint ) {
			if ( is_array( $endpoint ) && isset( $endpoint[1] ) && '' !== $first && (string) $endpoint[1] === $first
				&& ( 0 === $places || 0 !== ( (int) ( $endpoint[0] ?? 0 ) & $places ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The tail handed to WordPress for an endpoint behind a translated slug, or null. */
	private function endpointTail( string $code, string $tail ): ?string {
		$segments   = explode( '/', trim( $tail, '/' ) );
		$registered = $this->bases->endpointSlug( $code, $segments[0] );
		if ( null !== $registered ) {
			$segments[0] = $registered;
			return implode( '/', $segments );
		}
		return self::isEndpointTail( $tail ) ? $tail : null;
	}

	/** The tail for an endpoint behind the static FRONT page (the whole path after the prefix), or null. */
	private function frontEndpointTail( string $code, string $rest ): ?string {
		$front_id = get_option( 'page_on_front' );
		if ( 'page' !== get_option( 'show_on_front' ) || ! is_numeric( $front_id ) || (int) $front_id <= 0 ) {
			return null;
		}
		$tail = $this->endpointTail( $code, $rest );
		return null !== $tail && self::isEndpointTail( $tail, EP_ROOT ) ? $tail : null;
	}

	/** The browser's original request URI (pre-rewrite), for canonical comparison. */
	private ?string $requested_uri = null;

	/**
	 * The URI this request ARRIVED with, kept only while REQUEST_URI wears the rewrite. Apart
	 * from $requested_uri, which is null when the REST/live guard withholds the context: the
	 * restore follows the REWRITE, not the context.
	 */
	private ?string $original_uri = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly Routes $routes,
		private readonly TermRoutes $term_routes,
		private readonly UrlBases $bases
	) {}

	/**
	 * What this request literally asked for, minus the prefix, never what it resolved to (a privacy boundary, see
	 * resolve()). Static: Availability::guard() reads it later from another object. Written once, by apply().
	 *
	 * @var array{code:string,path:string}|null
	 */
	private static ?array $arrived_as = null;

	/**
	 * The source-shaped path WordPress was handed to PARSE, or null. Published because
	 * REQUEST_URI is restored after parsing, and CanonicalLocalizer and Sitemap::isRequested()
	 * need the rewrite. Path only.
	 */
	private static ?string $rewritten_path = null;

	/**
	 * `$wp->request` as the parser wrote it (source-shaped), or null. restoreRequestUri() hands
	 * it back too, so readers wanting the source shape ask sourceRequest(). Taken from the
	 * parser, so it cannot disagree with what WordPress saw.
	 */
	private static ?string $parsed_request = null;

	/**
	 * The prefix-stripped path this request arrived with, only if routed under $code's prefix.
	 * Unresolved, so an unpublished language's redirect answers alike for real slugs and nonsense.
	 * The language is an argument, not the context, which a later switch may have moved.
	 */
	public static function arrivedAsSourcePath( string $code ): ?string {
		if ( null === self::$arrived_as || $code !== self::$arrived_as['code'] ) {
			return null;
		}
		return self::$arrived_as['path'];
	}

	/** See $rewritten_path. */
	public static function rewrittenPath(): ?string {
		return self::$rewritten_path;
	}

	/**
	 * The path WordPress PARSED this request as (home-relative, unslashed). The one way to ask:
	 * Seo\Head's archive hreflang and the switcher feed it to LocalizedUrl::forArchive(), so one
	 * listing has one URL.
	 */
	public static function sourceRequest(): string {
		if ( null !== self::$parsed_request ) {
			return self::$parsed_request;
		}
		global $wp;
		return is_object( $wp ) && isset( $wp->request ) && is_scalar( $wp->request ) ? trim( (string) $wp->request, '/' ) : '';
	}

	public function register(): void {
		// THE LANGUAGE IS KNOWN BEFORE WORDPRESS LOADS ITS TRANSLATIONS — see
		// primeLanguage(). Everything below it hangs off later hooks.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read before wp_magic_quotes(); only parsed for its language prefix.
		$req_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
		$this->primeLanguage( $req_uri );
		add_filter( 'do_parse_request', array( $this, 'detect' ), 1, 1 );
		// The rewrite is for WordPress' parser and nobody else — see restoreRequestUri().
		// PHP_INT_MIN so every other `parse_request` listener (core's rest_api_loaded at
		// 10, and whatever the site added) already sees the URL the visitor asked for.
		add_action( 'parse_request', array( $this, 'restoreRequestUri' ), PHP_INT_MIN );
		add_filter( 'locale', array( $this, 'locale' ) );
		// …and again behind core's locale switcher (priority 10), but only while OUR switch
		// is in force: zero_lingua_switch_language() cannot always mirror into core (no pack),
		// so get_locale() would report an outer core switch.
		add_filter( 'locale', array( $this, 'switchedLocale' ), 20 );
		add_filter( 'determine_locale', array( $this, 'switchedLocale' ), 20 );
		add_filter( 'redirect_canonical', array( $this, 'suppressCanonical' ), 10, 2 );
	}

	/**
	 * Break the canonical-redirect loop without killing canonicalization: suppress core's redirect when its target
	 * is the path the visitor asked for, or the REWRITTEN path (up to its slash).
	 *
	 * @param string|false $redirect_url
	 * @param string|null  $requested_url The URL redirect_canonical() built (is_ssl() + HTTP_HOST + REQUEST_URI).
	 * @return string|false
	 */
	public function suppressCanonical( $redirect_url, $requested_url = null ) {
		if ( $this->context->isUnprefixedDefault() || ! is_string( $redirect_url ) || null === $this->requested_uri ) {
			return $redirect_url;
		}
		$lang_host = HostMap::hostFor( $this->context->code() );
		$target    = (string) wp_parse_url( $redirect_url, PHP_URL_PATH );
		$origin    = (string) wp_parse_url( $this->requested_uri, PHP_URL_PATH );
		if ( $target === $origin ) {
			return null === $lang_host && self::movesToHome( $redirect_url, $requested_url ) ? self::withPath( $redirect_url, $origin ) : false;
		}
		// The rewrite in WordPress' spelling of the trailing slash: a proposal equal to the
		// rewrite up to its slash is the visitor's own path (loop if asked, else redirect
		// there, never to the rewrite). Except the front page's forced slash: core slashes
		// it whatever the structure, so the visitor's spelling is kept as user_trailingslashit()
		// says for 'paged'.
		if ( null !== self::$rewritten_path && rtrim( $target, '/' ) === rtrim( self::$rewritten_path, '/' ) ) {
			// A URL with no path at all is the root, and the root is spelt `/`.
			$slash = '' === $target || str_ends_with( $target, '/' );
			if ( $slash && ! str_ends_with( $origin, '/' ) && '' !== trim( HomeUrl::relativeTo( $target, HomeUrl::path() ), '/' )
				&& ! str_ends_with( user_trailingslashit( $origin, 'paged' ), '/' ) ) {
				$slash = false;
			}
			$spelt = rtrim( $origin, '/' ) . ( $slash ? '/' : '' );
			if ( $spelt !== $origin ) {
				$rebuilt = self::withPath( $redirect_url, $spelt );
				return null !== $lang_host ? HostMap::replaceHost( $rebuilt, $lang_host ) : $rebuilt;
			}
			return null === $lang_host && self::movesToHome( $redirect_url, $requested_url ) ? self::withPath( $redirect_url, $origin ) : false;
		}

		// ONE canonicalization is redirected: the site ROOT. Core collapses the front page's
		// slug to `/` without prefix, so `/es/home/` must go to `/es/`. Nothing else: a target
		// with another prefix is deliberate. The prefix is the one the visitor used (already
		// canonical).
		$home_path = HomeUrl::path();
		if ( '' !== trim( HomeUrl::relativeTo( $target, $home_path ), '/' ) ) {
			if ( null !== $lang_host && HostMap::authorityOfUrl( $redirect_url ) === HostMap::authorityOfUrl( HomeUrl::root() ) ) {
				return HostMap::replaceHost( $redirect_url, $lang_host );
			}
			return $redirect_url;
		}
		if ( null !== $lang_host ) {
			$localized = LocalizedUrl::withPrefix( $this->context->current(), '' );
		} else {
			$prefix = explode( '/', trim( HomeUrl::relativeTo( $origin, $home_path ), '/' ) )[0] ?? '';
			if ( '' === $prefix ) {
				return $redirect_url;
			}
			$localized = HostMap::canonicalRoot() . $prefix . '/';
		}
		return self::withQuery( $localized, $redirect_url );
	}

	private static function withQuery( string $target, string $uri ): string {
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		return '' !== $query ? $target . '?' . $query : $target;
	}

	/**
	 * Does WordPress' proposal move this request onto home's host? The request host comes from the URL
	 * redirect_canonical() built; the destination must be home's own host (HomeUrl::root()).
	 *
	 * @param string|null|mixed $requested_url
	 */
	private static function movesToHome( string $redirect_url, $requested_url ): bool {
		if ( ! is_string( $requested_url ) ) {
			return false;
		}
		$to   = strtolower( (string) wp_parse_url( $redirect_url, PHP_URL_HOST ) );
		$from = strtolower( (string) wp_parse_url( $requested_url, PHP_URL_HOST ) );
		return '' !== $from && $from !== $to && strtolower( (string) wp_parse_url( HomeUrl::root(), PHP_URL_HOST ) ) === $to;
	}

	/** $url with its path replaced by $path: scheme, host, port and query as they were. */
	private static function withPath( string $url, string $path ): string {
		$parts = (array) wp_parse_url( $url );
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . ':' : '' ) . '//' . ( $parts['host'] ?? '' )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. $path
			. ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * The do_parse_request filter: resolve the verdict, perform it, pass $do through untouched.
	 *
	 * @param bool $do
	 * @return bool
	 */
	public function detect( $do ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- raw REQUEST_URI is parsed and matched against registered languages/routes.
		$req_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
		$this->apply( $this->resolve( $req_uri, true ) );
		return $do;
	}

	/**
	 * Tell the Context this request's language at `plugins_loaded`, before WordPress loads any translation or
	 * builds `$wp_locale` (the `locale` filter at detect() is too late), as WPML and Polylang do.
	 */
	public function primeLanguage( string $uri ): void {
		$code = $this->languageOf( $uri );
		if ( null !== $code ) {
			$this->context->set( $code );
		}
	}

	/**
	 * The language a URI addresses by prefix, judged as resolve() does (enabled, not the bare
	 * default's prefix, canonical casing, never non-live over REST), or null. Pure.
	 */
	public function languageOf( string $uri ): ?string {
		return $this->languageAt( $uri );
	}

	/**
	 * THE LANGUAGE OF THE PAGE A REFERER NAMES — the one rule for every call that takes its
	 * language from the page that made it (PageCallLanguage, Woo\OrderLanguage,
	 * WsFormRedirect, CommentRedirect): a page of this site (HomeUrl::owns()), not wp-admin, not a builder's
	 * editing screen (?etch=magic, ?bricks=run), read by languageOf(). Null otherwise.
	 */
	public function languageOfPage( string $referer ): ?string {
		if ( '' === $referer || ! HomeUrl::owns( $referer ) || self::editingScreen( $referer ) ) {
			return null;
		}
		return $this->languageAt( $referer );
	}

	/**
	 * THE LANGUAGE A HEADLESS READ ASKS FOR with `?lang=` (L26927): readsHeadless(), naming a live
	 * language (the default included). Null otherwise: `lang` is not there.
	 */
	public function languageAsked(): ?string {
		parse_str( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY ), $args ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed; the code is compared with the live ones.
		$code = is_string( $args['lang'] ?? null ) ? Registry::sanitizeCode( $args['lang'] ) : '';
		return '' !== $code && $this->registry->isLive( $code ) && $this->readsHeadless() ? $code : null;
	}

	/**
	 * A visitor's read of `wp/v2/<base>[/<id>]` or of Woo's catalog, `wc/store/v1/products[/…]` (never
	 * the cart): GET or HEAD, never `context=edit` (nor a JSON body, which may carry it), a method
	 * override or a call from wp-admin or a builder's canvas. Under a language's prefix too.
	 */
	public function readsHeadless(): bool {
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed.
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $args );
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with two words.
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || isset( $args['_method'] ) || isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) || 'edit' === ( $args['context'] ?? null ) || str_contains( strtolower( (string) ( $_SERVER['CONTENT_TYPE'] ?? '' ) ), 'json' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared only.
			return false;
		}
		$path  = explode( '/', HomeUrl::relativeTo( (string) wp_parse_url( $uri, PHP_URL_PATH ), HomeUrl::path() ), 2 );
		$route = PageCallLanguage::restRoute( null !== $this->registry->byPrefix( $path[0] ) ? (string) ( $path[1] ?? '' ) : implode( '/', $path ) );
		$from  = (string) ( $_SERVER['HTTP_REFERER'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only parsed and compared.
		return null !== $route && 1 === preg_match( '#^(wp/v2/[a-z0-9_-]+(/\d+)?|wc/store/v1/products(/.*)?)$#', $route ) && ! ( '' !== $from && HomeUrl::owns( $from ) && self::editingScreen( $from ) );
	}

	/** wp-admin, or a builder's editing screen on the front (?etch=magic, ?bricks=run): what an editor saves from. */
	private static function editingScreen( string $url ): bool {
		$path = HomeUrl::relativeTo( trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ), HomeUrl::path() );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return in_array( 'wp-admin', array_slice( explode( '/', $path ), 0, 2 ), true ) || 'magic' === ( $args['etch'] ?? null ) || 'run' === ( $args['bricks'] ?? null );
	}

	/** @return array<string,mixed>|null Enabled language mapped to $uri's host (or HTTP_HOST when path-only). */
	private function hostLang( string $uri, string $path ): ?array {
		if ( ! HostMap::hasAny() ) {
			return null;
		}
		$first = strtolower( explode( '/', $path )[0] ?? '' );
		if ( in_array( $first, array( 'wp-admin', 'wp-login.php', 'wp-cron.php', 'xmlrpc.php' ), true ) ) {
			return null;
		}
		$rest_route = self::restRouteOf( $uri, $path );
		if ( null !== $rest_route ) {
			$from      = (string) ( $_SERVER['HTTP_REFERER'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed and compared only.
			$is_bricks = 'bricks/v1' === $rest_route || str_starts_with( $rest_route, 'bricks/v1/' );
			if ( ! $is_bricks || ( '' !== $from && HomeUrl::owns( $from ) && self::editingScreen( $from ) ) ) {
				return null;
			}
		}
		$has_host = '' !== (string) wp_parse_url( $uri, PHP_URL_HOST );
		$code     = HostMap::codeForHost( $has_host ? HostMap::authorityOfUrl( $uri ) : HostMap::requestAuthority() );
		$lang     = null !== $code ? $this->registry->get( $code ) : null;
		return $lang && ! empty( $lang['enabled'] ) ? $lang : null;
	}

	/** languageOf()'s body. */
	private function languageAt( string $uri ): ?string {
		$path      = HomeUrl::relativeTo( (string) wp_parse_url( $uri, PHP_URL_PATH ), HomeUrl::path() );
		$host_lang = $this->hostLang( $uri, $path );
		if ( null !== $host_lang && empty( $host_lang['default'] ) ) {
			$code = self::langCode( $host_lang );
			return null !== self::restRouteOf( $uri, $path ) && ! $this->registry->isLive( $code ) ? null : $code;
		}
		if ( '' !== $path ) {
			$segments = explode( '/', $path );
			$lang     = $this->registry->byPrefix( $segments[0] );
			if ( $lang && ! empty( $lang['default'] ) && ! $this->registry->defaultPrefixed() ) {
				return null;
			}
			if ( $lang && ! empty( $lang['enabled'] ) ) {
				if ( $segments[0] !== Registry::prefixOf( $lang ) ) {
					return null;
				}
				array_shift( $segments );
				$code = self::langCode( $lang );
				return null !== self::restRouteOf( $uri, implode( '/', $segments ) ) && ! $this->registry->isLive( $code ) ? null : $code;
			}
		}
		if ( null !== $host_lang ) {
			$host_code = self::langCode( $host_lang );
			if ( null !== HostMap::defaultHostMove( $host_code ) ) {
				return $host_code;
			}
		}
		return null;
	}

	/**
	 * Resolve one request URI to a verdict, performing NOTHING (no redirect, exit, Context or
	 * $_SERVER write); the HTTP method and ?rest_route are read as inputs. Unit-testable, so the
	 * $arrived_as privacy rule is pinned.
	 */
	public function resolve( string $uri, bool $front_request = false ): RouteResolution {
		// The install subdirectory, read from the `home` OPTION and never through
		// home_url(): a home_url() carrying a language (WPML, Polylang, a leftover shim,
		// or our own HomeUrl filter) would make relativeTo() eat the language segment and
		// bareDefault() 301 the request to itself forever. See HomeUrl::path().
		$home_path = HomeUrl::path();
		$raw_path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$had_slash = str_ends_with( $raw_path, '/' );
		$path      = HomeUrl::relativeTo( $raw_path, $home_path );
		$host_lang = $this->hostLang( $uri, $path );
		$lang      = null;
		$rest      = '';

		if ( null !== $host_lang && '' !== $path ) {
			$segments = explode( '/', $path );
			$cand     = $this->registry->byPrefix( $segments[0] );
			$tail     = implode( '/', array_slice( $segments, 1 ) );
			if ( $cand && ! empty( $cand['enabled'] ) && Registry::prefixOf( $cand ) === $segments[0] && ! self::isRestRequest( $tail ) ) {
				$file_tail = '' !== $tail && str_contains( basename( $tail ), '.' ) && ! self::dottedPermalinks();
				$cand_code = self::langCode( $cand );
				$host_code = self::langCode( $host_lang );
				if ( $cand_code === $host_code ) {
					$mapped = HostMap::hostFor( $host_code );
					if ( null !== $mapped ) {
						$slash  = ! $file_tail || $had_slash ? '/' : '';
						$target = HostMap::rootFor( $mapped ) . ( '' !== $tail ? $tail . $slash : '' );
						return RouteResolution::redirect( self::withQuery( $target, $uri ), 'canonical-language-host', self::redirectStatus() );
					}
				} elseif ( empty( $host_lang['default'] ) && $cand_code !== $host_code && ( ! empty( $cand['live'] ) || ( ! empty( $cand['default'] ) && ( $this->registry->defaultPrefixed() || null !== HostMap::hostFor( $cand_code ) ) ) ) ) {
					$target = LocalizedUrl::withPrefix( $cand, $tail );
					if ( $file_tail && ! $had_slash ) {
						$target = rtrim( $target, '/' );
					}
					return RouteResolution::redirect( self::withQuery( $target, $uri ), 'canonical-language-host', self::redirectStatus() );
				}
			}
		}

		if ( null !== $host_lang && empty( $host_lang['default'] ) ) {
			$lang = $host_lang;
			$rest = $path;
		} elseif ( '' !== $path ) {
			$segments = explode( '/', $path );
			$cand     = $this->registry->byPrefix( $segments[0] );
			if ( $cand && ! empty( $cand['default'] ) && ! $this->registry->defaultPrefixed() && null === HostMap::hostFor( self::langCode( $cand ) ) ) {
				return RouteResolution::none(); // default prefix refused while the default serves at the root
			}
			if ( $cand && ! empty( $cand['enabled'] ) ) {
				$canonical_prefix = Registry::prefixOf( $cand );
				if ( $segments[0] !== $canonical_prefix ) {
					$segments[0] = $canonical_prefix;
					$target      = HostMap::canonicalRoot() . implode( '/', $segments );
					return RouteResolution::redirect( self::withQuery( $target, $uri ), 'canonical-prefix-casing', self::redirectStatus() );
				}
				array_shift( $segments );
				$lang = $cand;
				$rest = implode( '/', $segments );
				if ( ! self::isRestRequest( $rest ) ) {
					$mapped = HostMap::hostFor( self::langCode( $cand ) );
					if ( null !== $mapped ) {
						$base   = HostMap::rootFor( $mapped );
						$target = '' === $rest ? $base : $base . $rest . ( $had_slash ? '/' : '' );
						return RouteResolution::redirect( self::withQuery( $target, $uri ), 'canonical-language-host', self::redirectStatus() );
					}
				}
			}
		}

		if ( null === $lang ) {
			if ( null !== $host_lang && null !== HostMap::defaultHostMove( self::langCode( $host_lang ) ) ) {
				$lang = $host_lang;
				$rest = $path;
			} else {
				return $this->bareDefault( $uri, $path );
			}
		}
		$code = self::langCode( $lang );

		// Live gate, REST half: a non-live language must not become the REST context (the
		// path is still rewritten). ⚠️ DELIBERATELY REDUNDANT with guardRest(), on a security
		// boundary — DO NOT DELETE even though mutation testing shows no change: the guards
		// hang off different hooks. Pinned by assert.sh and AvailabilityRestGateTest; see
		// docs/SECURITY-AUDIT-2.md.
		$set_context = ! self::isRestRequest( $rest ) || $this->registry->isLive( $code );

		// Prefer a translated route, else the same path. The exact path and every leading
		// prefix the sub-path fallback may try, in ONE read (Routes::resolveRanked()), with
		// the language's route preload riding along; only prefixes Schema::holdsPath() fits
		// (bounds deep hostile URLs). A REST path (/es/wp-json/…) is looked up in no table:
		// core's ^wp-json rule answers it.
		$lookup      = '' !== $rest && ! self::isRestPath( $rest, rest_get_url_prefix() )
			// Visitors to an offline language need WordPress to test the typed path in the source.
			// Resolving a hidden slug first would let its existence change the redirect.
			&& ( ! $front_request || ! $set_context || $this->registry->isLive( $code ) || Authz::translator() );
		$source_rest = $rest;
		$segs        = explode( '/', $rest );
		// A last segment with a dot is no route nor retired slug (sanitize_title() has no
		// dots), so probes like /es/.env skip the exact lookup; prefixes are still asked.
		// Except where permalinks end in a suffix (dottedPermalinks()).
		$dotted = str_contains( (string) end( $segs ), '.' ) && ! self::dottedPermalinks();
		$candidates  = array();
		$prefix      = '';
		foreach ( $segs as $i => $seg ) {
			$prefix  = 0 === $i ? $seg : $prefix . '/' . $seg;
			$trimmed = trim( $prefix, '/' );
			if ( ! Schema::holdsPath( $trimmed ) ) {
				break;
			}
			// The TRIMMED prefix, which is what the store asks anyway: a run of empty
			// segments (`//…`) never lengthens it, so each is at most a column's width.
			$candidates[ count( $segs ) - 1 - $i ] = $trimmed;
		}
		if ( $dotted ) {
			unset( $candidates[0] );
		}
		ksort( $candidates ); // the exact path first, as the walk below reads them
		$ranked = $lookup ? $this->routes->resolveRanked( $code, $candidates, $set_context ) : array();
		$tail   = '';

		// Drafts are indexed but must never RESOLVE: the rewrite would collapse to "/" and
		// serve the home with 200 (an existence oracle for embargoed slugs). The post's status
		// decides, never the current user (routing must stay cacheable). firstViewable()
		// skips unpublished posts; shared paths are primed in one statement.
		self::primeShared( array( $ranked[0] ?? array() ) );
		$post_id = self::firstViewable( $ranked[0] ?? array() );

		// Sub-path fallback: the longest leading prefix that resolves, keeping the rest as a
		// tail ONLY when it is a WordPress sub-route (page/2, feed, embed, comment page), so
		// a deep unrelated path is never mapped onto a shallow page.
		if ( ! $post_id && $lookup && str_contains( $rest, '/' ) ) {
			$shorter = $ranked;
			unset( $shorter[0] );
			self::primeShared( $shorter );
			for ( $take = count( $segs ) - 1; $take >= 1; $take-- ) {
				$pid = self::firstViewable( $ranked[ count( $segs ) - $take ] ?? array() );
				if ( ! $pid ) {
					continue;
				}
				$candidate_tail = implode( '/', array_slice( $segs, $take ) );
				$accepted       = preg_match( self::SUBROUTE_TAIL, $candidate_tail ) ? $candidate_tail : $this->endpointTail( $code, $candidate_tail );
				if ( null !== $accepted ) {
					$post_id = $pid;
					$tail    = $accepted;
				}
				break;
			}
		}

		// Term archives: /<prefix>/<base>/<translated-term-path>/ — reverse-map the (possibly
		// localized) base, resolve the translated term path, rewrite to the source term URL. Before
		// the post found above, in WordPress' order (taxonomy rules come first, extra_rules_top): a
		// base-less category and a page on one path answer with the category (DECISIONS L26687).
		$term_rewrite = $lookup ? $this->resolveTermPath( $code, $rest ) : null;
		if ( null !== $term_rewrite ) {
			$post_id     = null;
			$source_rest = $term_rewrite;
		} elseif ( ! $post_id && $lookup ) {
			// A RETIRED translated slug — the address a post answered at before its
			// slug changed — is a 301 to the post's current address. Only after
			// zl_routes AND the term routes have missed, so a live route always wins;
			// and before the generic fallback below, which is a guess where this is a
			// fact.
			$retired = $dotted ? null : ( $this->retiredTarget( $lang, $rest ) ?? $this->retiredTermTarget( $lang, $rest ) );
			if ( null !== $retired ) {
				return RouteResolution::redirect( self::withQuery( $retired, $uri ), 'retired-slug', self::redirectStatus() );
			}
			// Generic base reverse-map for archives: sourceBase() walks EVERY base, undoing
			// LinkLocalizer::localizeArchive; content-tailed paths match forwards in
			// resolveTermPath(). First, an endpoint behind the static front page (EP_ROOT
			// only), translated back as endpointTail() does.
			$source_rest = $this->frontEndpointTail( $code, $rest ) ?? $this->bases->sourceBase( $code, $rest );
		}

		if ( $post_id ) {
			$p = HomeUrl::relativeTo( (string) wp_parse_url( LinkLocalizer::sourcePermalink( $post_id ), PHP_URL_PATH ), $home_path );
			// Belt to the publicly-viewable braces above: a post with no pretty
			// permalink (?p=N) contributes an EMPTY path, and rewriting to it would
			// serve the home page with a 200. Leave the requested path so WordPress
			// 404s it.
			if ( '' !== $p ) {
				$source_rest = '' !== $tail ? $p . '/' . $tail : $p;
			}
		}

		// The arrival fact for Availability::guard(): `$rest`, what the visitor TYPED, never
		// `$source_rest` (privacy: an offline language must answer alike for real slugs and
		// nonsense; RouterResolveTest pins the split). The code travels with it so a
		// programmatic switch cannot reuse it. Trailing slash kept: one-hop redirect.
		$arrived_as = array(
			'code' => $code,
			'path' => '' === $rest ? '' : $rest . ( $had_slash ? '/' : '' ),
		);

		$query         = wp_parse_url( $uri, PHP_URL_QUERY );
		$keep_no_slash = null !== $host_lang && ! $had_slash && $dotted;
		return RouteResolution::routed(
			$set_context ? $code : null,
			$set_context ? $uri : null,
			$arrived_as,
			self::rewritePath( $home_path, $source_rest, ! $keep_no_slash ) . ( $query ? '?' . $query : '' )
		);
	}

	/**
	 * Perform a verdict: the only method here that touches the world — the single redirect
	 * site, the Context, the pre-rewrite URI for suppressCanonical(), the arrival fact, and the
	 * REQUEST_URI rewrite (remembering the URI it replaced and the rewritten path).
	 */
	public function apply( RouteResolution $r ): void {
		if ( null !== $r->redirect ) {
			wp_safe_redirect( $r->redirect['target'], $r->redirect['status'] );
			exit;
		}
		if ( null !== $r->context_code ) {
			$this->context->set( $r->context_code );
			$this->requested_uri = $r->requested_uri;   // remember the original (pre-rewrite) URL
		}
		if ( null !== $r->arrived_as ) {
			self::$arrived_as = $r->arrived_as;
		}
		if ( null !== $r->rewrite_uri ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saved verbatim to restore REQUEST_URI in restoreRequestUri().
			$this->original_uri     = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
			self::$rewritten_path   = (string) wp_parse_url( $r->rewrite_uri, PHP_URL_PATH );
			$_SERVER['REQUEST_URI'] = $r->rewrite_uri;
		}
	}

	/**
	 * Hand REQUEST_URI back to the visitor's URL at `parse_request`, once the parser is done: left rewritten, page
	 * caches, pagination, Etch's {url.full}, login redirects and redirect plugins would see the source path.
	 *
	 * @param \WP|mixed $wp The WP instance the action passes by reference.
	 */
	public function restoreRequestUri( $wp = null ): void {
		if ( null === $this->original_uri ) {
			return;
		}
		$arrived                = $this->original_uri;
		$_SERVER['REQUEST_URI'] = $arrived;
		$this->original_uri     = null;
		$this->restoreParsedRequest( $wp, $arrived );
	}

	/**
	 * Hand `$wp->request` back to the visitor's path too (core never reads it after writing it; plugins mean «the
	 * URL asked for»).
	 *
	 * @param \WP|mixed $wp      The WP instance the action passes by reference.
	 * @param string    $arrived The URI this request arrived with.
	 */
	private function restoreParsedRequest( $wp, string $arrived ): void {
		if ( ! is_object( $wp ) || ! property_exists( $wp, 'request' ) || null === self::$rewritten_path ) {
			return;
		}
		$home_path = HomeUrl::path();
		$parsed    = (string) $wp->request;
		if ( $parsed !== HomeUrl::relativeTo( self::$rewritten_path, $home_path ) ) {
			return;
		}
		self::$parsed_request = $parsed;
		$wp->request          = HomeUrl::relativeTo( (string) wp_parse_url( $arrived, PHP_URL_PATH ), $home_path );
	}

	/** Prefixed-default mode: the bare (unprefixed) front-end URL's verdict — a 301 to its /<default-prefix>/ twin, or none. */
	private function bareDefault( string $uri, string $path ): RouteResolution {
		if ( ! $this->registry->defaultPrefixed() || null !== HostMap::hostFor( self::langCode( $this->registry->default() ) ) ) {
			return RouteResolution::none();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing test; only the key's presence matters.
		if ( isset( $_GET['rest_route'] ) ) {
			return RouteResolution::none(); // REST addressed through the bare root; API clients don't follow redirects.
		}
		// A request that stays bare WHATEVER the prefix — the REST API, a file, a POST —
		// is let go before any language is asked to claim it: bareClaimant() reads the
		// routes of every live target language.
		$method      = strtoupper( sanitize_key( wp_unslash( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' ) ) );
		$rest_prefix = rest_get_url_prefix();
		if ( self::bareExempt( $path, $method, $rest_prefix ) ) {
			return RouteResolution::none();
		}
		// WHICH prefix: the default's, unless another language demonstrably owns the
		// path — see bareClaimant().
		$trailing = str_ends_with( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$query    = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$claimant = $this->bareClaimant( $path );
		if ( null !== $claimant && null !== HostMap::hostFor( self::langCode( $claimant ) ) ) {
			$target = LocalizedUrl::withPrefix( $claimant, $path );
			if ( '' !== $path && ! $trailing ) {
				$target = rtrim( $target, '/' );
			}
			return RouteResolution::redirect(
				'' !== $query ? $target . '?' . $query : $target,
				'bare-translated-path'
			);
		}
		$rel = self::bareDefaultTarget(
			$path,
			$trailing,
			$query,
			$method,
			Registry::prefixOf( $claimant ?? $this->registry->default() ),
			$rest_prefix
		);
		if ( null === $rel ) {
			return RouteResolution::none();
		}
		return RouteResolution::redirect(
			HostMap::canonicalRoot() . ltrim( $rel, '/' ),
			null === $claimant ? 'bare-default-prefixed' : 'bare-translated-path'
		);
	}

	/**
	 * The language a BARE path demonstrably belongs to, or null for the default's prefix. A language claims it
	 * when it maps it to a DIFFERENT source form (so nothing that resolves today is taken away).
	 *
	 * @return array<string,mixed>|null the language row, or null for the default's
	 */
	private function bareClaimant( string $path ): ?array {
		if ( '' === $path ) {
			return null; // the bare root is the default language's front page.
		}
		$found = null;
		foreach ( $this->registry->enabled() as $lang ) {
			$code = self::langCode( $lang );
			if ( ! empty( $lang['default'] ) || ! $this->registry->isLive( $code ) ) {
				continue;
			}
			if ( ! $this->claimsBarePath( $code, $path ) ) {
				continue;
			}
			if ( null !== $found ) {
				return null; // two owners is not an answer.
			}
			$found = $lang;
		}
		return $found;
	}

	/**
	 * Does $code map $path to a different source form? Asked in resolve()'s order, so the
	 * bare form is judged by the machinery that serves it. No sub-route tails: nothing proves
	 * the language here.
	 */
	private function claimsBarePath( string $code, string $path ): bool {
		$post_id = self::firstViewable( $this->routes->resolveRanked( $code, array( $path ) )[0] ?? array() );
		if ( null !== $post_id ) {
			$source = HomeUrl::relativeTo(
				(string) wp_parse_url( LinkLocalizer::sourcePermalink( $post_id ), PHP_URL_PATH ),
				HomeUrl::path()
			);
			if ( '' !== $source && $source !== $path ) {
				return true;
			}
		}
		// A term archive under this language's localized taxonomy base.
		$term_path = $this->resolveTermPath( $code, $path );
		if ( null !== $term_path && $term_path !== $path ) {
			return true;
		}
		// A post-type / author / search archive under this language's localized
		// base — the CPT archive whose base is translated per language, which
		// lives in no route table.
		return $this->bases->sourceBase( $code, $path ) !== $path;
	}

	/**
	 * The bare→prefixed redirect target for prefixed-default mode, or null to stay bare. Exempt: the REST path, a
	 * dotted last segment (a file), non-GET/HEAD. The original trailing slash is kept (one hop). Pure.
	 *
	 * @param string $path           home-stripped request path ('' = site root)
	 * @param bool   $trailing_slash whether the requested path ended in '/'
	 * @param string $query          raw query string ('' if none)
	 * @param string $method         HTTP request method, uppercase
	 * @param string $prefix         the default language's canonical prefix
	 * @param string $rest_prefix    the site's REST url prefix (`wp-json`)
	 */
	private static function bareDefaultTarget( string $path, bool $trailing_slash, string $query, string $method, string $prefix, string $rest_prefix ): ?string {
		if ( '' === $prefix || self::bareExempt( $path, $method, $rest_prefix ) ) {
			return null;
		}
		$target = '/' . $prefix . ( '' === $path ? '/' : '/' . $path . ( $trailing_slash ? '/' : '' ) );
		return '' !== $query ? $target . '?' . $query : $target;
	}

	/**
	 * bareDefaultTarget()'s exemptions that do not depend on the prefix — non-GET/HEAD,
	 * the REST API, `.well-known` and a dotted last segment — asked on their own so
	 * bareDefault() can let such a request go before bareClaimant() reads any route.
	 * Pure.
	 */
	private static function bareExempt( string $path, string $method, string $rest_prefix ): bool {
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return true;
		}
		if ( self::isRestPath( $path, $rest_prefix ) ) {
			return true;
		}
		$segments = explode( '/', $path );
		return '.well-known' === $segments[0] || str_contains( (string) end( $segments ), '.' );
	}

	/**
	 * Status of a redirect that ANSWERS a request (mis-cased prefix, retired slug): 301 for
	 * GET/HEAD, 308 otherwise, so a posted form keeps its method and body.
	 */
	private static function redirectStatus(): int {
		$method = strtoupper( sanitize_key( wp_unslash( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' ) ) );
		return 'GET' === $method || 'HEAD' === $method ? 301 : 308;
	}

	/** Assemble the rewritten REQUEST_URI path from the resolved source path. Pure. */
	private static function rewritePath( string $home_path, string $source_rest, bool $trailing_slash = true ): string {
		$base = '' !== $home_path ? '/' . $home_path : '';
		$new  = $base . '/' . $source_rest;
		if ( '' !== $source_rest ) {
			$new = rtrim( $new, '/' ) . ( $trailing_slash ? '/' : '' );
		}
		// Collapse any repeated slashes and force a single leading slash, so a path
		// tail like `//foo` can't rebuild into a protocol-relative-looking URI that
		// downstream canonical logic might mishandle.
		return '/' . ltrim( (string) preg_replace( '#/+#', '/', $new ), '/' );
	}

	/** @var array<string,array<int,array{0:string,1:string}>> per-instance localizedTaxonomyBases() memo. */
	private array $tax_bases_memo = array();

	/** REST route addressed by $uri itself (lowercase, unslashed), '' for unnamed REST_REQUEST, or null. */
	private static function restRouteOf( string $uri, string $path ): ?string {
		if ( str_contains( $uri, 'rest_route' ) ) {
			parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $args );
			if ( isset( $args['rest_route'] ) ) {
				return is_string( $args['rest_route'] ) ? strtolower( trim( $args['rest_route'], '/' ) ) : '';
			}
		}
		$has_host = ( str_starts_with( $uri, '//' ) || ! str_starts_with( $uri, '/' ) ) && '' !== (string) wp_parse_url( $uri, PHP_URL_HOST );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only routing test.
		if ( ! $has_host && isset( $_GET['rest_route'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only routing test.
			return is_string( $_GET['rest_route'] ) ? strtolower( trim( $_GET['rest_route'], '/' ) ) : '';
		}
		$prefix = trim( rest_get_url_prefix(), '/' );
		if ( '' !== $prefix && ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ) {
			return strtolower( trim( substr( $path, strlen( $prefix ) ), '/' ) );
		}
		return ! $has_host && defined( 'REST_REQUEST' ) && REST_REQUEST ? '' : null;
	}

	/**
	 * Whether the path BEHIND the language prefix addresses the REST API.
	 * $rest_prefix is the site's REST url prefix (`wp-json` by default). Pure.
	 */
	private static function isRestPath( string $rest, string $rest_prefix ): bool {
		$rest        = trim( $rest, '/' );
		$rest_prefix = trim( $rest_prefix, '/' );
		if ( '' === $rest_prefix ) {
			return false;
		}
		return $rest === $rest_prefix || str_starts_with( $rest, $rest_prefix . '/' );
	}

	/**
	 * Is this request headed for the REST API? detect() runs before REST_REQUEST and the
	 * `rest_route` var exist, so the path test is the load-bearing one; the constant and raw
	 * ?rest_route= cover later runs or a bypassed prefix.
	 */
	private static function isRestRequest( string $rest ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing test; nothing is written and no input is trusted beyond "is this key present".
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['rest_route'] ) ) {
			return true;
		}
		return self::isRestPath( $rest, rest_get_url_prefix() );
	}

	/**
	 * The lowest-id post on a path that may be served to an anonymous visitor, or null.
	 *
	 * @param int[] $ids lowest first, as Routes::resolveRanked() hands them
	 */
	public static function firstViewable( array $ids ): ?int {
		foreach ( $ids as $id ) {
			if ( self::isPubliclyViewable( (int) $id ) ) {
				return (int) $id;
			}
		}
		return null;
	}

	/**
	 * The ids that SHARE a path somewhere in a ranked answer, to read in one statement before they are judged one
	 * by one (firstViewable(), the taxonomy base check).
	 *
	 * @param array<int,int[]> $ranked
	 * @return int[]
	 */
	private static function sharedIds( array $ranked ): array {
		$shared = array();
		foreach ( $ranked as $ids ) {
			if ( count( $ids ) > 1 ) {
				$shared += array_fill_keys( $ids, true );
			}
		}
		return array_keys( $shared );
	}

	/**
	 * Read the posts that share a path in this part of a ranked answer, in one statement
	 * (sharedIds()); a part where every path is one post's reads nothing.
	 *
	 * @param array<int,int[]> $ranked
	 */
	private static function primeShared( array $ranked ): void {
		$shared = self::sharedIds( $ranked );
		if ( array() !== $shared && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $shared, false, false );
		}
	}

	/**
	 * Whether a resolved route's post may be served to an anonymous visitor.
	 * Core resolves attachments (`inherit`) through their parent, so an attachment
	 * hanging off a draft is correctly rejected too.
	 */
	private static function isPubliclyViewable( int $post_id ): bool {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post && is_post_publicly_viewable( $post );
	}

	/**
	 * Whether a route can END in a dotted segment: a permalink structure with a literal suffix
	 * (/%postname%.html), whose routes RoutesCollector::fullPathFor() rebuilds suffix and all.
	 * Read from memory only, and only for a dotted last segment.
	 */
	private static function dottedPermalinks(): bool {
		global $wp_rewrite;
		$raw_perm = get_option( 'permalink_structure' );
		$structs  = array( is_scalar( $raw_perm ) ? (string) $raw_perm : '' );
		$extra   = is_object( $wp_rewrite ) && isset( $wp_rewrite->extra_permastructs ) && is_array( $wp_rewrite->extra_permastructs ) ? $wp_rewrite->extra_permastructs : array();
		foreach ( $extra as $permastruct ) {
			$structs[] = is_array( $permastruct ) ? (string) ( $permastruct['struct'] ?? '' ) : (string) $permastruct;
		}
		foreach ( $structs as $struct ) {
			$segs = explode( '/', trim( $struct, '/' ) );
			if ( str_contains( (string) end( $segs ), '.' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where a RETIRED translated slug sends its visitor (absolute current URL), or null.
	 *
	 * @param array<string,mixed> $lang the registry row the prefix matched
	 */
	private function retiredTarget( array $lang, string $rest ): ?string {
		if ( ! empty( $lang['default'] ) ) {
			return null;
		}
		$code = self::langCode( $lang );
		if ( ! $this->registry->isLive( $code ) ) {
			return null;
		}
		$post_id = $this->routes->lookupOld( $code, $rest );
		if ( ! $post_id || ! self::isPubliclyViewable( $post_id ) ) {
			return null;
		}
		$current = $this->routes->pathFor( $post_id, $code );
		if ( null === $current || $current === trim( $rest, '/' ) ) {
			return null;
		}
		return LocalizedUrl::withPrefix( $lang, $current );
	}

	/**
	 * retiredTarget() for a TERM archive (L24987): /<prefix>/<localized base>/<retired path>/
	 * sends its visitor to the term's current address, under the same refusals — the source
	 * language, a language that is not live, a term whose taxonomy is not viewable, no live
	 * route or the one asked. Only the term of the taxonomy whose base the request carries.
	 *
	 * @param array<string,mixed> $lang the registry row the prefix matched
	 */
	private function retiredTermTarget( array $lang, string $rest ): ?string {
		$code = self::langCode( $lang );
		if ( ! empty( $lang['default'] ) || ! $this->registry->isLive( $code ) ) {
			return null;
		}
		$segments = explode( '/', trim( $rest, '/' ) );
		foreach ( $this->localizedTaxonomyBases( $code ) as list( $base, $localized ) ) {
			$base_segs = '' !== $localized ? explode( '/', $localized ) : array();
			if ( array_slice( $segments, 0, count( $base_segs ) ) !== $base_segs ) {
				continue;
			}
			$path = implode( '/', array_slice( $segments, count( $base_segs ) ) );
			foreach ( '' === $path ? array() : $this->term_routes->lookupOld( $code, $path ) as $term_id ) {
				$term = get_term( $term_id );
				if ( ! $term instanceof \WP_Term || UrlBases::taxonomyBase( $term->taxonomy ) !== $base ) {
					continue;
				}
				$current = is_taxonomy_viewable( $term->taxonomy ) ? $this->term_routes->pathFor( $term_id, $code ) : null;
				return null === $current || $current === $path ? null : LocalizedUrl::withPrefix( $lang, UrlBases::under( $localized, $current ) );
			}
			return null;
		}
		return null;
	}

	/**
	 * Resolve a localized TERM-archive path to its source path, or null: match a localized
	 * taxonomy base FORWARDS against the path as it arrived (a term slugged `category` is never
	 * mistaken for a base), then look the term path up, peeling a sub-route tail if needed.
	 */
	private function resolveTermPath( string $lang, string $rest ): ?string {
		$segments = explode( '/', $rest );

		foreach ( $this->localizedTaxonomyBases( $lang ) as $pair ) {
			list( $base, $localized ) = $pair;
			$base_segs                = '' !== $localized ? explode( '/', $localized ) : array();
			if ( array_slice( $segments, 0, count( $base_segs ) ) !== $base_segs ) {
				continue;
			}
			$rest_segs = array_values( array_slice( $segments, count( $base_segs ) ) );
			if ( empty( $rest_segs ) ) {
				return null; // bare /<base>/ is the archive root, not a term
			}
			// Every candidate whose tail is a sub-route, longest first, asked in ONE read
			// (TermRoutes::resolveRanked()) and walked in that order.
			$cands = array();
			for ( $take = count( $rest_segs ); $take >= 1; $take-- ) {
				$cand_tail = implode( '/', array_slice( $rest_segs, $take ) );
				if ( '' !== $cand_tail && ! preg_match( self::SUBROUTE_TAIL, $cand_tail ) ) {
					continue;
				}
				$cands[] = array( implode( '/', array_slice( $rest_segs, 0, $take ) ), $cand_tail );
			}
			$ranked = array() !== $cands ? $this->term_routes->resolveRanked( $lang, array_column( $cands, 0 ) ) : array();
			$shared = self::sharedIds( $ranked );
			if ( array() !== $shared && function_exists( '_prime_term_caches' ) ) {
				_prime_term_caches( $shared, false );
			}
			foreach ( $cands as $i => list( , $cand_tail ) ) {
				foreach ( $ranked[ $i ] ?? array() as $term_id ) {
					$term = get_term( $term_id );
					// The row must belong to a term of THE taxonomy this base owns —
					// otherwise a tag path could resolve under the category base. And
					// the terms on one path are all asked, lowest id first: a category
					// and a tag with the same translated slug share it, and the one this
					// base owns answers whichever id is lower.
					if ( ! $term instanceof \WP_Term || UrlBases::taxonomyBase( $term->taxonomy ) !== $base ) {
						continue;
					}
					$src_path = UrlBases::under( $base, TermRoutesCollector::sourceChain( $term ) );
					return '' !== $cand_tail ? $src_path . '/' . $cand_tail : $src_path;
				}
			}
			return null; // base matched, no translated term → generic fallback
		}
		return null;
	}

	/**
	 * Every public taxonomy's base as (source, localized) pairs, longest LOCALIZED first (so a
	 * nested base is not shadowed; a base-less one, '', last). Pairs, not a map: two bases may translate alike.
	 *
	 * @return array<int,array{0:string,1:string}> [ source base, localized base ]
	 */
	private function localizedTaxonomyBases( string $lang ): array {
		$taxes = array_keys( get_taxonomies( array( 'public' => true ) ) );
		$key   = $lang . '|' . implode( ',', $taxes );
		if ( isset( $this->tax_bases_memo[ $key ] ) ) {
			return $this->tax_bases_memo[ $key ];
		}
		$seen = array();
		$out  = array();
		foreach ( $taxes as $slug ) {
			$base = UrlBases::taxonomyBase( $slug );
			if ( isset( $seen[ $base ] ) ) {
				continue;
			}
			$seen[ $base ] = true;
			$out[]         = array( $base, $this->bases->localizeBase( $lang, $base, array( UrlBases::FRONT, UrlBases::taxKind( (string) $slug ) ) ) );
		}
		usort( $out, static fn( array $a, array $b ): int => strlen( $b[1] ) <=> strlen( $a[1] ) );
		return $this->tax_bases_memo[ $key ] = $out;
	}

	/**
	 * Suspension: the one way to ask WordPress its OWN locale back. Our answers force the page's
	 * locale over core's switcher, right for the visitor, wrong for the editor's panel
	 * (Admin\PanelLocale). Counted, so nested reads cannot un-suspend the outer; parks ours only.
	 */
	private static int $locale_suspended = 0;

	public static function suspendLocale(): void {
		++self::$locale_suspended;
	}

	public static function resumeLocale(): void {
		if ( self::$locale_suspended > 0 ) {
			--self::$locale_suspended;
		}
	}

	/**
	 * @param string $locale
	 * @return string
	 */
	public function locale( $locale ) {
		if ( self::$locale_suspended || ! $this->context->translating() ) {
			return $locale;
		}
		$cur = $this->context->current()['locale'] ?? null;
		return is_scalar( $cur ) ? (string) $cur : $locale;
	}

	/**
	 * The same answer, re-asserted behind core's switcher while an explicit zero_lingua_switch_language() is in
	 * force (see register()). Not gated on translating(): switching to the SOURCE is legitimate.
	 *
	 * @param string $locale
	 * @return string
	 */
	public function switchedLocale( $locale ) {
		if ( self::$locale_suspended || ! $this->context->switched() ) {
			return $locale;
		}
		$cur = $this->context->current()['locale'] ?? null;
		return is_scalar( $cur ) ? (string) $cur : $locale;
	}

	/** @param array<string,mixed> $lang */
	private static function langCode( array $lang ): string {
		return is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
	}
}
