<?php
/**
 * The post behind a URL as the site serves it: strip home + prefix, ask the route table, else
 * url_to_postid() on the SOURCE path with bases reversed (UrlBases::sourceBase()), since with
 * `/%postname%/` a translated path would match an unrelated attachment.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Routes;

final class PostBehindUrl {

	public function __construct(
		private readonly Registry $registry,
		private readonly Routes $routes,
		private readonly UrlBases $bases
	) {}

	/**
	 * @param string $url  Absolute, or relative to this site (`/de/mietpark/`).
	 * @param string $lang The language the URL is written in, when the caller
	 *                     already knows it (the panel does: it asked for the links
	 *                     of a page in $lang). '' = read the prefix off the URL.
	 * @return int 0 when the URL is not one of ours, or names no post.
	 */
	public function behind( string $url, string $lang = '' ): int {
		$url = trim( $url );
		if ( '' === $url ) {
			return 0;
		}
		// A URL without a host is ours by construction; one WITH a host is ours only
		// when HomeUrl::owns() says so (host, port, the install's directory). The raw
		// home, never home_url(): on a translated request that carries the language
		// prefix, and the prefix is exactly what this method exists to reason about.
		$home     = HomeUrl::root();
		$had_host = '' !== (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $had_host ) {
			$url = rtrim( $home, '/' ) . '/' . ltrim( $url, '/' );
		} elseif ( ! HomeUrl::owns( $url ) ) {
			return 0;
		}
		$path      = HomeUrl::relativeTo( (string) wp_parse_url( $url, PHP_URL_PATH ), HomeUrl::path() );
		$home_auth = HostMap::authorityOfUrl( $home );
		$raw_url   = $had_host && HostMap::authorityOfUrl( $url ) !== $home_auth
			? HostMap::replaceHost( $url, $home_auth )
			: $url;

		if ( '' === $lang ) {
			$host_code = $had_host ? HostMap::codeForUrl( $url ) : null;
			$host_row  = null !== $host_code ? $this->registry->get( $host_code ) : null;
			if ( $host_row && ! empty( $host_row['enabled'] ) && empty( $host_row['default'] ) ) {
				$lang = is_scalar( $host_row['code'] ?? null ) ? (string) $host_row['code'] : '';
				$rest = $path;
			} else {
				// Read the prefix off the URL, judged as the Router judges a request:
				// an enabled language, canonical casing. No prefix = a source URL.
				$segments = explode( '/', $path );
				$row      = $this->registry->byPrefix( $segments[0] );
				if ( ! $row || empty( $row['enabled'] ) || $segments[0] !== Registry::prefixOf( $row ) ) {
					return $this->urlToPostId( $raw_url );
				}
				$lang = is_scalar( $row['code'] ?? null ) ? (string) $row['code'] : '';
				$rest = trim( substr( $path, strlen( $segments[0] ) ), '/' );
			}
		} elseif ( null !== HostMap::hostFor( $lang ) ) {
			$default_code = $this->registry->default()['code'] ?? '';
			if ( ( $had_host && HostMap::codeForUrl( $url ) !== $lang ) || ( is_scalar( $default_code ) ? (string) $default_code : '' ) === $lang ) {
				return $this->urlToPostId( $raw_url );
			}
			$rest = $path;
		} else {
			$prefix = '';
			foreach ( $this->registry->enabled() as $l ) {
				if ( ( is_scalar( $l['code'] ?? null ) ? (string) $l['code'] : '' ) === $lang ) {
					$prefix = Registry::prefixOf( $l );
					break;
				}
			}
			if ( '' === $prefix || ( $path !== $prefix && ! str_starts_with( $path, $prefix . '/' ) ) ) {
				return $this->urlToPostId( $raw_url ); // source-language or off-prefix URL
			}
			$rest = trim( substr( $path, strlen( $prefix ) ), '/' );
		}
		// The post a visitor gets there (Router::firstViewable()); else the lowest, a draft.
		// Empty path skips the route table: static front pages store `''`, which would shadow `/?page_id=N`.
		$ids = '' !== $rest ? ( $this->routes->resolveRanked( $lang, array( $rest ) )[0] ?? array() ) : array();
		if ( array() !== $ids ) {
			// One post on the path is the answer as it stands; only twins are judged, so a
			// page of links costs no post read per link.
			return 1 === count( $ids ) ? (int) $ids[0] : ( Router::firstViewable( $ids ) ?? (int) $ids[0] );
		}
		// url_to_postid() compares against home_url('/'), so it gets the RAW source
		// URL (independent of whether HomeUrl is armed) and the SOURCE path, bases
		// reversed (see the class note).
		$source = '' !== $rest ? $this->bases->sourceBase( $lang, $rest ) : '';
		$query  = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$target = '' !== $source ? $home . $source . '/' : $home;
		return $this->urlToPostId( '' !== $query ? $target . '?' . $query : $target );
	}

	private function urlToPostId( string $url ): int {
		HomeUrl::suspend();
		try {
			return (int) url_to_postid( $url );
		} finally {
			HomeUrl::resume();
		}
	}
}
