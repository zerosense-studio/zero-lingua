<?php
/**
 * Puts back the language the Router took out of a canonical (and `og:url`): an SEO plugin
 * builds non-singular canonicals from the rewritten request, so `/de/mietpark/` would
 * declare `/mietpark/`, a 301. Repairs only a path that is this document's source address
 * (isSourceAddress(), PLAN-DEUDA D19), keeping query and fragment; a SEOPress tag is repaired in place.
 * Self-selecting: a singular, home or default-language canonical is left as it was.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\Router;

final class CanonicalLocalizer {

	public function __construct(
		private readonly Context $context,
		private readonly Registry $registry
	) {}

	public function register(): void {
		// The active descriptor carries its own canonical filters, so exactly ONE
		// plugin's list is ever hooked — the same single-branch rule the rest of
		// this directory follows, for the same reason: a site where two were live
		// would have two answers to a question that must have one.
		$plugin = SeoPlugin::active();
		if ( null === $plugin || array() === $plugin->canonicalFilters ) {
			// No SEO plugin: core's rel_canonical only fires on singular, where the
			// permalink filters already answer correctly. Nothing to repair, so nothing
			// is hooked — an empty branch is a promise not to surprise anyone.
			return;
		}
		foreach ( $plugin->canonicalFilters as $filter ) {
			// Priority 100: after the plugin's own user-facing overrides have had their
			// say. We are correcting a URL, not choosing one, and a manual canonical the
			// site owner typed must reach us so we can decline to touch it — its path
			// will not be the rewritten path.
			add_filter( $filter, array( $this, 'relocalize' ), 100 );
		}
	}

	/** A rendered `<link>` / `<meta>` tag whose URL attribute (href or content) is what the plugin's filter is really about. */
	private const TAG_URL = '/^(\s*<(?:link|meta)\b[^>]*?\b(?:href|content)=(["\']))([^"\']*)(\2[^>]*>\s*)$/is';

	/**
	 * @param string|mixed $url A URL — or, from SEOPress, the whole rendered tag.
	 * @return string|mixed
	 */
	public function relocalize( $url ) {
		if ( ! is_string( $url ) || '' === $url || $this->context->isUnprefixedDefault() ) {
			return $url;
		}
		if ( str_contains( $url, '<' ) && preg_match( self::TAG_URL, $url, $m ) ) {
			// The attribute value is HTML-escaped by the plugin (SEOPress:
			// htmlspecialchars( urldecode( … ) )); repair the URL it encodes and put it
			// back the same way, so a `&` in a query survives as `&amp;` exactly as
			// the plugin would have written it.
			$repaired = $this->relocalizeUrl( html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' ) );
			return $m[1] . htmlspecialchars( $repaired, ENT_QUOTES, 'UTF-8' ) . $m[4];
		}
		return $this->relocalizeUrl( $url );
	}

	private function relocalizeUrl( string $url ): string {
		if ( '' === $url ) {
			return $url;
		}
		$code = $this->context->code();
		$rel  = Router::arrivedAsSourcePath( $code );
		if ( null === $rel ) {
			return $url;
		}
		$rewritten = Router::rewrittenPath();
		$canonical = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( null === $rewritten || '' === $canonical || ! $this->isSourceAddress( $canonical, $rewritten ) ) {
			return $url; // Built from a permalink, or from an override. Not our damage.
		}
		$host = HostMap::hostFor( $code );
		if ( null !== $host ) {
			return HostMap::rootFor( $host ) . ltrim( $rel, '/' ) . self::extras( $url );
		}
		$prefix = Registry::prefixOf( $this->context->current() );
		if ( '' === $prefix ) {
			return $url;
		}
		return HostMap::canonicalRoot() . $prefix . '/' . ltrim( $rel, '/' ) . self::extras( $url );
	}

	/**
	 * Is `$path` this document's address in the source language? Either the rewritten path, or (PLAN-DEUDA D19,
	 * prefixed default) that path under the default's prefix, as Yoast's indexable stores it.
	 */
	private function isSourceAddress( string $path, string $rewritten ): bool {
		$path      = rawurldecode( $path );
		$rewritten = rawurldecode( $rewritten );
		if ( $path === $rewritten ) {
			return true;
		}
		// servesBare() is the product's one question about the default language's URL
		// shape; ask it rather than re-spelling `! defaultPrefixed()`.
		$default = $this->registry->default();
		if ( $this->registry->servesBare( $default ) ) {
			return false;
		}
		$prefix = Registry::prefixOf( $default );
		return '' !== $prefix && $path === '/' . $prefix . '/' . ltrim( $rewritten, '/' );
	}

	/**
	 * The query and fragment of a URL, as written. Kept verbatim and re-attached
	 * because the SEO plugin's decision about them was never the broken part, and
	 * re-deriving them turns `?s=foo` into `?s=foo/`.
	 */
	private static function extras( string $url ): string {
		$query    = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$fragment = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
		return ( '' !== $query ? '?' . $query : '' ) . ( '' !== $fragment ? '#' . $fragment : '' );
	}
}
