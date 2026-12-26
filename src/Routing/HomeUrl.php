<?php
/**
 * Where "home" is, twice: localizeHome() is the OUTWARD answer (the served language's front
 * door, so builders' links stay inside `/de/`); root()/identity()/path() are the INWARD,
 * language-free answers the plugin reasons with. Outward is ARMED only from
 * `template_redirect` (routing would loop), FRONT DOOR only (resources are the permalink
 * filters'), and suspendable with LinkLocalizer. Trailing slash under a language: WPML parity.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;

final class HomeUrl {

	/**
	 * Nesting depth of "our own filter is parked" — a counter rather than a bool
	 * because root() may legitimately be called from inside a sourcePermalink()
	 * window, and a bool would un-park the filter halfway through it.
	 */
	private static int $parked = 0;

	/** @var array<string,string> cached root(), root => authority (a|...), and blog => raw|path (p|...). */
	private static array $roots = array();

	/**
	 * Has this request finished ROUTING and started RENDERING? Instance state, not static: it is the whole safety
	 * contract of this class, and a contract deserves to be as testable as any other branch.
	 */
	private bool $armed = false;

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		// The arming point. Priority 100 puts us BEHIND core's redirect_canonical
		// and wp_old_slug_redirect (10), rest_output_link_header and
		// wp_shortlink_header (11), and our own Sitemap::maybeRender (1) — all of
		// which compare or strip home paths and must see the bare one — while still
		// landing before the first byte of the template. The number is load-bearing.
		add_action( 'template_redirect', array( $this, 'arm' ), 100 );
		// Filter priority 100 for the mirror-image reason: we append the language to
		// whatever the site's OTHER home_url filters settled on (SSL forcing, domain
		// mapping) rather than making them append to us.
		add_filter( 'home_url', array( $this, 'localizeHome' ), 100, 4 );
		// The one core builder that cannot survive a localized home on a SUBDIRECTORY
		// install — see unduplicateInstallDir().
		add_filter( 'get_pagenum_link', array( $this, 'unduplicateInstallDir' ) );
		add_filter( 'allowed_redirect_hosts', array( HostMap::class, 'allowRedirectHosts' ) );
		add_action( 'update_option_home', array( self::class, 'forget' ) );
	}

	public function arm(): void {
		// robots.txt is no page in a language, yet core runs `template_redirect` before
		// do_robots() and its lines are built from home_url(). Guarded here because `$armed`
		// is the «a page is rendering» contract. An explicit language switch still wins.
		if ( is_robots() ) {
			return;
		}
		$this->armed = true;
	}

	/**
	 * The site's front door, in the language being served.
	 *
	 * @param string|mixed $url     What core (and any earlier filter) built.
	 * @param string|mixed $path    Path relative to home; '' or '/' is the front door.
	 * @param string|null  $scheme  'http' | 'https' | 'relative' | 'rest' | null.
	 * @param int|null     $blog_id The ARGUMENT get_home_url() was called with — see below.
	 * @return string|mixed
	 */
	public function localizeHome( $url, $path = '', $scheme = null, $blog_id = null ) {
		if ( self::$parked > 0 || ! is_string( $url ) ) {
			return $url;
		}
		// Core appends nothing for a non-string path (`if ( $path && is_string( $path ) )`),
		// so a non-string path IS the front door as far as the returned URL is concerned.
		$path = is_string( $path ) ? $path : '';
		if ( '' !== $path && '/' !== $path ) {
			return $url; // a resource, not the front door — see rule 2 in the class docblock
		}
		// get_rest_url()'s plain-permalink branch asks for an EMPTY path; without this
		// the site's REST root would vary by language. The scheme tells that call apart
		// from a link.
		if ( 'rest' === $scheme ) {
			return $url;
		}
		// Routing, or a surface that never renders a page (admin, REST, cron, CLI) —
		// unless a caller explicitly switched language (e.g. a transactional email
		// composed in wp-admin).
		if ( ! $this->armed && ! $this->context->switched() ) {
			return $url;
		}
		// MULTISITE. `home_url()` inside switch_to_blog() reaches this filter with
		// $blog_id === null (core passes the ARGUMENT it was given, not the blog it
		// resolved), so both an explicit foreign id and a switched blog are refused:
		// another site's front door is not ours to translate.
		if ( null !== $blog_id && (int) $blog_id !== get_current_blog_id() ) {
			return $url;
		}
		if ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			return $url;
		}
		// The same predicate LinkLocalizer's filters read, so links and home always
		// agree on which URL space they are written into.
		if ( ! $this->context->localizingLinks() ) {
			return $url;
		}
		$lang = $this->context->current();
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		$host = HostMap::hostFor( $code );
		if ( null !== $host ) {
			if ( 'relative' === $scheme ) {
				$dir = self::path();
				return '' === $dir ? '/' : '/' . $dir . '/';
			}
			return rtrim( HostMap::replaceHost( $url, $host ), '/' ) . '/';
		}
		$prefix = Registry::prefixOf( $lang );
		if ( '' === $prefix ) {
			return $url;
		}
		// Idempotence, mirroring the link filters: Plugin::boot() can run twice in
		// one process (the dormancy check does) and register this filter twice. It
		// also fails safe on an install that really lives in a directory named `de`.
		if ( 'relative' !== $scheme && HostMap::hasAny() ) {
			$url = HostMap::replaceHost( $url, HostMap::authorityOfUrl( HostMap::canonicalRoot() ) );
		}
		$bare = rtrim( $url, '/' );
		if ( str_ends_with( $bare, '/' . $prefix ) ) {
			return $url;
		}
		// Appending to what core built — rather than rebuilding from the option —
		// is what carries every scheme through untouched, 'relative' included:
		// home_url('', 'relative') is '' on a root install and '/de/' after us.
		return $bare . '/' . $prefix . '/';
	}

	/**
	 * Undo the install directory core's pagination duplicates on a subdirectory install (get_pagenum_link() strips
	 * a localized home off a rewritten REQUEST_URI and gets `/wp/de/wp/blog/page/2/`).
	 *
	 * @param string|mixed $url
	 * @return string|mixed
	 */
	public function unduplicateInstallDir( $url ) {
		$dir = self::path();
		if ( '' === $dir || ! is_string( $url ) || ! $this->context->localizingLinks() ) {
			return $url;
		}
		$lang = $this->context->current();
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		if ( null !== HostMap::hostFor( $code ) ) {
			return $url;
		}
		$prefix = Registry::prefixOf( $lang );
		$root   = self::root();
		if ( '' === $prefix || ! str_starts_with( $url, $root . $prefix . '/' ) ) {
			return $url;
		}
		$tail = substr( $url, strlen( $root . $prefix . '/' ) );
		if ( ! str_starts_with( $tail, $dir . '/' ) ) {
			return $url;
		}
		return $root . $prefix . '/' . substr( $tail, strlen( $dir ) + 1 );
	}

	/** Park our own filter for the duration of a "give me the raw home" read. */
	public static function suspend(): void {
		++self::$parked;
	}

	/** Un-park it. Never below zero: an unbalanced resume() must not arm the filter mid-read. */
	public static function resume(): void {
		self::$parked = self::$parked > 0 ? self::$parked - 1 : 0;
	}

	/**
	 * The site's own root, with a trailing slash and no language. Asks core with only OUR
	 * filter parked (not get_option('home')), so it matches the home core's permalinks
	 * start with, third-party filters included.
	 */
	public static function root(): string {
		// Asked once per blog and scheme, not once per link: a translated page asks for
		// its root for every URL it builds. Blog and is_ssl() are the two inputs that
		// legitimately change inside one request; a new `home` option empties the memo.
		$key = get_current_blog_id() . ( is_ssl() ? ':https' : ':http' );
		if ( ! isset( self::$roots[ $key ] ) ) {
			self::suspend();
			self::$roots[ $key ] = home_url( '/' );
			self::resume();
		}
		return self::$roots[ $key ];
	}

	/**
	 * Is $url a page of THIS install — the same host and port as root(), under its home path?
	 * THE one test for a URL a request brings with it (a Referer): PageCallLanguage,
	 * Woo\OrderLanguage, WsFormRedirect and CommentRedirect read a language from one only when it passes.
	 */
	public static function owns( string $url ): bool {
		$parts = wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		$auth      = HostMap::authorityOfUrl( $url );
		$root      = self::root();
		$root_auth = self::$roots[ 'a|' . $root ] ??= ( '' === (string) wp_parse_url( $root, PHP_URL_HOST ) ? '' : HostMap::authorityOfUrl( $root ) );
		if ( '' === $auth || ( ( '' === $root_auth || $root_auth !== $auth ) && null === HostMap::codeForHost( $auth ) ) ) {
			return false;
		}
		$path = trim( (string) ( $parts['path'] ?? '' ), '/' );
		$home = self::path();
		return '' === $home || $path === $home || str_starts_with( $path, $home . '/' );
	}

	/**
	 * Forget every root() asked so far — the `home` option moved (a search-replace
	 * in a long WP-CLI process, a staging push), or a test changed its stub.
	 */
	public static function forget(): void {
		self::$roots = array();
		HostMap::forget();
		ListingPage::forget();
	}

	/**
	 * The same, unslashed: this install's stable IDENTITY, byte for byte home_url() without
	 * our filter. The licence fingerprint uses it and a mismatch is a DURABLE invalidation,
	 * so it must not vary by language nor by an SSL plugin's scheme rewrite.
	 */
	public static function identity(): string {
		self::suspend();
		$home = home_url();
		self::resume();
		return $home;
	}

	/**
	 * The install subdirectory ('' at root), from the `home` OPTION, never home_url(): any
	 * plugin putting a language in home_url() would make the Router take `de` for the install
	 * dir and loop. The option honours WP_HOME and is autoloaded.
	 */
	public static function path(): string {
		$raw  = get_option( 'home' );
		$home = is_scalar( $raw ) ? (string) $raw : '';
		return self::$roots[ 'p|' . $home ] ??= ( '' === $home ? '' : trim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' ) );
	}

	/**
	 * Strip the install's home-directory prefix from a request path, boundary-aware (`wp`
	 * must not eat `wpfoo`). Pure: callers pass HomeUrl::path().
	 */
	public static function relativeTo( string $path, string $home_path ): string {
		$path = trim( $path, '/' );
		if ( '' === $home_path || ( $path !== $home_path && ! str_starts_with( $path, $home_path . '/' ) ) ) {
			return $path;
		}
		return trim( substr( $path, strlen( $home_path ) ), '/' );
	}
}
