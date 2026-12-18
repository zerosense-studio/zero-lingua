<?php
/**
 * The builder of localized front-end URLs: every «home + prefix + path» assembles here.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;

final class LocalizedUrl {

	public function __construct(
		private readonly Registry $registry,
		private readonly Routes $routes,
		private readonly TermRoutes $term_routes,
		private readonly UrlBases $bases
	) {}

	/**
	 * The shared frame: home + prefix + path, with a trailing slash (root = home + prefix + '/').
	 *
	 * @param array<string,mixed> $lang
	 */
	public static function withPrefix( array $lang, string $rel ): string {
		$host = HostMap::hostFor( self::langCode( $lang ) );
		if ( null !== $host ) {
			return HostMap::replaceHost( HomeUrl::root(), $host ) . ( '' !== $rel ? $rel . '/' : '' );
		}
		return HostMap::canonicalRoot() . Registry::prefixOf( $lang ) . ( '' !== $rel ? '/' . $rel . '/' : '/' );
	}

	/**
	 * A post's URL in a language (translated route, re-based source path, or canonical default host).
	 * @param array<string,mixed> $lang
	 */
	public function forPost( int $post_id, array $lang, string $source ): string {
		$code = self::langCode( $lang );
		$host = HostMap::hostFor( $code );
		if ( $this->registry->servesBare( $lang ) ) {
			return $this->onDefaultHost( $source, $code );
		}
		$home     = HomeUrl::root();
		$is_query = str_contains( $source, '?' );
		if ( null !== $host ) {
			$path = $is_query ? null : $this->routes->pathFor( $post_id, $code );
			if ( null !== $path ) {
				return self::withPrefix( $lang, $path );
			}
			if ( str_starts_with( $source, $home ) || HostMap::ownsUrl( $source ) ) {
				return HostMap::replaceHost( $source, $host );
			}
			return $source;
		}
		$prefix = Registry::prefixOf( $lang );
		if ( '' === $prefix ) {
			return $source;
		}
		$canon = HostMap::canonicalRoot( self::langCode( $this->registry->default() ) );
		$path  = $is_query ? null : $this->routes->pathFor( $post_id, $code );
		if ( null !== $path ) {
			return '' !== $path ? self::withPrefix( $lang, $path ) : $canon . $prefix . '/';
		}
		if ( str_starts_with( $source, $home ) ) {
			return $canon . $prefix . '/' . substr( $source, strlen( $home ) );
		}
		if ( HostMap::ownsUrl( $source ) ) {
			$rebased = HostMap::replaceHost( $source, HostMap::authorityOfUrl( $home ) );
			if ( str_starts_with( $rebased, $home ) ) {
				return $canon . $prefix . '/' . substr( $rebased, strlen( $home ) );
			}
		}
		return $source;
	}

	/** Rewrite $url back to the canonical default host when HostMap moved it elsewhere. */
	private function onDefaultHost( string $url, string $default_code ): string {
		if ( ! HostMap::hasAny() ) {
			return $url;
		}
		$code = '' !== $default_code ? $default_code : self::langCode( $this->registry->default() );
		$auth = HostMap::authorityOfUrl( HostMap::canonicalRoot( $code ) );
		if ( '' !== $auth && ( str_starts_with( $url, HomeUrl::root() ) || HostMap::ownsUrl( $url ) ) && HostMap::authorityOfUrl( $url ) !== $auth ) {
			return HostMap::replaceHost( $url, $auth );
		}
		return $url;
	}

	/**
	 * A WooCommerce endpoint (`order-pay/123`) under a page's address in $lang: its slug as
	 * that language spells it, its value kept. $slug is the registered one.
	 *
	 * @param array<string,mixed> $lang
	 */
	public function forEndpoint( string $page_url, array $lang, string $slug, string $value ): string {
		$slug = $this->bases->localizeEndpoint( self::langCode( $lang ), $slug ) ?? $slug;
		$tail = '' !== $value ? $slug . '/' . rawurlencode( $value ) : $slug;
		return rtrim( explode( '?', $page_url, 2 )[0], '/' ) . '/' . $tail . '/';
	}

	/**
	 * Ask the term routes of a whole list of terms at once, before forTerm() builds each
	 * one's URL — TermRoutes::primeMissing() on the very instance forTerm() reads, so a
	 * caller holding only this class (Admin\Hub) primes the right store.
	 *
	 * @param \WP_Term[]                     $terms
	 * @param array<int,array<string,mixed>> $langs
	 */
	public function primeTerms( array $terms, array $langs ): void {
		$ids = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$ids[] = (int) $term->term_id;
			}
		}
		$codes = array();
		foreach ( $langs as $lang ) {
			if ( ! $this->registry->servesBare( $lang ) ) {
				$codes[] = self::langCode( $lang );
			}
		}
		if ( array() !== $ids && array() !== $codes ) {
			$this->term_routes->primeMissing( $ids, $codes );
		}
	}

	/**
	 * A term archive's URL in a language: translated base + translated term path (source chain fallback); bare:
	 * source base + chain.
	 *
	 * @param array<string,mixed> $lang
	 */
	public function forTerm( \WP_Term $term, array $lang ): string {
		$home = HomeUrl::root();
		$base = UrlBases::taxonomyBase( $term->taxonomy );
		$code = self::langCode( $lang );
		if ( $this->registry->servesBare( $lang ) ) {
			return HostMap::canonicalRoot( $code ) . UrlBases::under( $base, TermRoutesCollector::sourceChain( $term ) ) . '/';
		}
		$path = $this->term_routes->pathFor( $term->term_id, $code ) ?? TermRoutesCollector::sourceChain( $term );
		return self::withPrefix( $lang, UrlBases::under( $this->bases->localizeBase( $code, $base, array( UrlBases::FRONT, UrlBases::taxKind( $term->taxonomy ) ) ), $path ) );
	}

	/**
	 * A non-term archive URL (CPT, date, author, search): prefix + EVERY base mapped, since an
	 * archive path is all bases (Router::sourceBase() reverses it). $kinds names the archive
	 * (UrlBases::archiveKind(), AUTHOR, SEARCH, FRONT) so a shared base uses this cell.
	 *
	 * @param array<string,mixed> $lang
	 * @param string[]            $kinds
	 */
	public function forArchive( string $rel, array $lang, array $kinds = array() ): string {
		$rel  = trim( $rel, '/' );
		$code = self::langCode( $lang );
		if ( $this->registry->servesBare( $lang ) ) {
			return HostMap::canonicalRoot( $code ) . ( '' !== $rel ? $rel . '/' : '' );
		}
		return '' !== $rel
			? self::withPrefix( $lang, $this->bases->localizeBase( $code, $rel, $kinds ) )
			: self::withPrefix( $lang, '' );
	}

	/**
	 * A content-tailed path re-framed under a language: exactly ONE leading base is localized (after it, segments
	 * are content).
	 *
	 * @param array<string,mixed> $lang
	 * @param string[]            $kinds the kinds of the leading base, when known
	 */
	public function forContentPath( string $rel, array $lang, array $kinds = array() ): string {
		$rel = trim( $rel, '/' );
		return '' !== $rel
			? self::withPrefix( $lang, $this->bases->localizePath( self::langCode( $lang ), $rel, $kinds ) )
			: self::withPrefix( $lang, '' );
	}

	/** @param array<string,mixed> $lang */
	private static function langCode( array $lang ): string {
		return is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
	}
}
