<?php
/**
 * SEO head output: `<html lang/dir>` and hreflang alternates (+ x-default) for every URL shape WordPress
 * serves as a page, enumerated on purpose (tests/seo-shapes-check.php).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\PostAbsent;

final class Head {

	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly LocalizedUrl $urls,
		private readonly ?Availability $availability = null
	) {}

	public function register(): void {
		add_filter( 'language_attributes', array( $this, 'langAttributes' ) );
		add_action( 'wp_head', array( $this, 'hreflang' ), 1 );
	}

	/**
	 * @param string $output
	 * @return string
	 */
	public function langAttributes( $output ) {
		// Default language → WordPress' own attributes are already correct; leave
		// them (and anything other filters added) untouched.
		if ( $this->context->isDefault() ) {
			return $output;
		}
		// The language's hreflang code (Registry::hreflang()): `es`, `es-MX` for a variant.
		$current = $this->context->current();
		$tag     = $this->registry->hreflang( $current );
		if ( '' === $tag ) {
			return $output;
		}

		// Rewrite lang / dir in place — preserving any OTHER attributes earlier
		// filters (AMP, schema plugins) appended — instead of replacing the whole
		// string and dropping them.
		$output = $this->setAttr( $output, 'lang', $tag );
		$output = $this->setAttr( $output, 'dir', ! empty( $current['rtl'] ) ? 'rtl' : 'ltr' );
		return $output;
	}

	/** Replace an existing name="…" attribute in an attribute string, or append it. */
	private function setAttr( string $attrs, string $name, string $value ): string {
		$pair    = $name . '="' . esc_attr( $value ) . '"';
		$pattern = '/(?<![-:\w])' . preg_quote( $name, '/' ) . '=(["\']).*?\1/i';
		if ( preg_match( $pattern, $attrs ) ) {
			return (string) preg_replace( $pattern, $pair, $attrs, 1 );
		}
		return '' === trim( $attrs ) ? $pair : trim( $attrs ) . ' ' . $pair;
	}

	public function hreflang(): void {
		// A listing a PAGE stands behind (Routing\ListingPage), asked once: the noindex
		// question below asks that page as it asks a post on screen, and the branch further
		// down names its address.
		$listing = ListingPage::onScreen();
		// A page that tells search engines not to index it announces no alternates: a
		// cluster for a page that asks to stay out names URLs no engine should keep, and the
		// sitemap already leaves the page out (Seo\Indexable — the predicate both ask).
		if ( Indexable::screenNoindex( SeoPlugin::active(), null !== $listing ? $listing['id'] : 0 ) ) {
			return;
		}
		if ( is_singular() ) {
			$this->postHreflang( get_queried_object_id() );
			return;
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$this->termHreflang( $term );
			}
			return;
		}
		// A listing a page stands behind (blog index on a static page, Woo's shop): its
		// address is the page's route, so the post branch, plus the listing's page number.
		if ( null !== $listing ) {
			$this->postHreflang( $listing['id'], $listing['tail'] );
			return;
		}
		// Every other listing WordPress serves at a URL of its own: a post type
		// archive, the blog index at the site root, a date or an author archive. A
		// search results page is deliberately not here — it is noindex on every SEO
		// plugin and an alternate for it advertises nothing.
		if ( is_post_type_archive() || is_home() || is_date() || is_author() ) {
			$this->archiveHreflang();
		}
	}

	/**
	 * @param string $tail what a listing's page number adds behind the page's address
	 *                     (`page/2`), '' for a post — see Routing\ListingPage
	 */
	private function postHreflang( int $post_id, string $tail = '' ): void {
		$permalink = LinkLocalizer::sourcePermalink( $post_id );
		if ( ! $permalink ) {
			return;
		}

		// Only advertise live languages — an offline language's URLs 302, and an
		// alternate that redirects is worse than none — and only those the post exists in.
		foreach ( $this->alternateLanguages( $post_id, PostAbsent::POST ) as $lang ) {
			$this->alternate( $lang, ListingPage::withTail( $this->localize( $permalink, $lang, $post_id ), $tail ) );
		}

		$x_default = $this->xDefaultFor( $post_id, PostAbsent::POST );
		if ( $x_default ) {
			printf(
				'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
				esc_url( ListingPage::withTail( $this->localize( $permalink, $x_default, $post_id ), $tail ) )
			);
		}
	}

	/** Alternates for a term archive: translated base + translated term path. */
	private function termHreflang( \WP_Term $term ): void {
		// Offline language → its archive URLs redirect, don't advertise; nor a language
		// the term does not exist in.
		foreach ( $this->alternateLanguages( (int) $term->term_id, PostAbsent::TERM ) as $lang ) {
			$this->alternate( $lang, $this->urls->forTerm( $term, $lang ) );
		}

		$x_default = $this->xDefaultFor( (int) $term->term_id, PostAbsent::TERM );
		if ( $x_default ) {
			// forTerm() applies the same bare-vs-prefixed test to x-default that the
			// loop above gets for every alternate — one decision, one place.
			printf(
				'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
				esc_url( $this->urls->forTerm( $term, $x_default ) )
			);
		}
	}

	/**
	 * Alternates for a non-term archive via LocalizedUrl::forArchive(), the builder the
	 * switcher and LinkLocalizer use, so the three never disagree. Built from
	 * Router::sourceRequest(), not the archive link (already localized) nor `$wp->request`.
	 */
	private function archiveHreflang(): void {
		$rel   = Router::sourceRequest();
		$kinds = UrlBases::kindsOfQuery();
		foreach ( $this->registry->live() as $lang ) { // an offline language's archive URLs redirect
			$this->alternate( $lang, $this->urls->forArchive( $rel, $lang, $kinds ) );
		}

		$x_default = $this->registry->xDefaultLang();
		if ( $x_default ) {
			printf(
				'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
				esc_url( $this->urls->forArchive( $rel, $x_default, $kinds ) )
			);
		}
	}

	/**
	 * The languages an object's alternates are printed for: enabled, live and the object exists there. Without an
	 * Availability (a caller that built this class by hand) every live language.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function alternateLanguages( int $id, string $kind ): array {
		return null !== $this->availability ? $this->availability->publicLanguages( $id, $kind ) : $this->registry->live();
	}

	/**
	 * x-default for an object: Availability::xDefaultFor(), the rule the sitemap prints too.
	 *
	 * @return array<string,mixed>|null
	 */
	private function xDefaultFor( int $id, string $kind ): ?array {
		return null !== $this->availability ? $this->availability->xDefaultFor( $id, $kind ) : $this->registry->xDefaultLang();
	}

	/**
	 * One language's alternate: one link per code it is announced under — two for the
	 * variant that keeps the short catch-all (`es-ES` and `es`, the same URL).
	 *
	 * @param array<string,mixed> $lang
	 */
	private function alternate( array $lang, string $url ): void {
		foreach ( $this->registry->hreflangTags( $lang ) as $tag ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $tag ), esc_url( $url ) );
		}
	}

	/**
	 * Build the URL of a post in a given language. forPost() owns the whole
	 * decision — bare source permalink for a root-serving default, translated
	 * slug + prefix (or a source-path re-base) for everything else — so hreflang
	 * and x-default can never point through the bare→prefixed 301.
	 *
	 * @param array<string,mixed> $lang
	 */
	private function localize( string $url, array $lang, int $post_id ): string {
		return $this->urls->forPost( $post_id, $lang, $url );
	}
}
