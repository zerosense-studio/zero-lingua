<?php
/**
 * The language of Bricks' AJAX calls: the URL the page hands the browser (`bricksData.restApiUrl`).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;

final class RestUrl {

	/** Bricks' REST namespace, as Api::API_NAMESPACE spells it. */
	public const NAMESPACE_BRICKS = 'bricks/v1';

	public function __construct( private readonly Context $context ) {}

	public function register(): void {
		// THE FLOOR (Bricks\Documents::MIN_VERSION): under it the lane is off, and
		// a REST URL localized for an AJAX road nothing else translates would
		// send Bricks' own calls down a prefix for no gain.
		if ( ! Documents::active() ) {
			return;
		}
		add_filter( 'rest_url', array( $this, 'localize' ), 10, 4 );
	}

	/**
	 * @param mixed $url     What core built.
	 * @param mixed $path    The route path get_rest_url() was asked for.
	 * @param mixed $blog_id The blog argument, null for this site.
	 * @param mixed $scheme  'rest' | 'json' | …
	 * @return mixed
	 */
	public function localize( $url, $path = '', $blog_id = null, $scheme = 'rest' ) {
		if ( ! is_string( $url ) || ! is_string( $path ) || ! self::isBricks( $path ) ) {
			return $url;
		}
		// Another site's API is not ours to translate — HomeUrl's multisite rule.
		if ( null !== $blog_id && ( is_numeric( $blog_id ) ? (int) $blog_id : 0 ) !== get_current_blog_id() ) {
			return $url;
		}
		if ( ! $this->context->translating() ) {
			$default_host = ! $this->context->adminSide() ? HostMap::defaultHostMove( $this->context->code() ) : null;
			return null !== $default_host && ( str_starts_with( $url, HomeUrl::root() ) || HostMap::ownsUrl( $url ) )
				? HostMap::replaceHost( $url, $default_host )
				: $url;
		}
		$host = HostMap::hostFor( $this->context->code() );
		if ( null !== $host ) {
			return ( str_starts_with( $url, HomeUrl::root() ) || HostMap::ownsUrl( $url ) )
				? HostMap::replaceHost( $url, $host )
				: $url;
		}
		$structure = get_option( 'permalink_structure' );
		if ( ! is_scalar( $structure ) || '' === (string) $structure ) {
			return $url; // ?rest_route= carries no language; the Router says so too
		}
		$root = HomeUrl::root();
		if ( HostMap::hasAny() && ( str_starts_with( $url, $root ) || HostMap::ownsUrl( $url ) ) ) {
			$root = HostMap::canonicalRoot();
			$url  = HostMap::replaceHost( $url, HostMap::authorityOfUrl( $root ) );
		}
		return self::prefixed( $url, $root, Registry::prefixOf( $this->context->current() ) );
	}

	/** Is this route path inside Bricks' namespace? */
	public static function isBricks( string $path ): bool {
		return str_starts_with( ltrim( $path, '/' ), self::NAMESPACE_BRICKS );
	}

	/**
	 * Insert the language prefix right after the site root — the pure half, so a
	 * unit test can hold it. A URL outside this root (another host, another
	 * site) and one already prefixed are returned as they came.
	 */
	public static function prefixed( string $url, string $root, string $prefix ): string {
		$root   = rtrim( $root, '/' ) . '/';
		$prefix = trim( $prefix, '/' );
		if ( '' === $prefix || ! str_starts_with( $url, $root ) ) {
			return $url;
		}
		$rest = substr( $url, strlen( $root ) );
		if ( str_starts_with( $rest, $prefix . '/' ) ) {
			return $url;
		}
		return $root . $prefix . '/' . $rest;
	}
}
