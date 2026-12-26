<?php
/**
 * CONTENT THE OWNER KEEPS IN THE ORIGINAL (Settings → content, L28294): a post type or a taxonomy nobody translates, as
 * WPML's «not translatable». Every language shows and lists it, new entries included; search engines get the original
 * alone (no hreflang, one sitemap address, the original's canonical), and nobody owes it a translation.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\PostAbsent;

final class OriginalOnly {

	/** Under subject(): reading a term translates its name, and that asks subject() again. */
	private static bool $asking = false;

	public function __construct(
		private readonly Context $context,
		private readonly Availability $availability
	) {}

	/** Is this post or term of a kind kept in the original? */
	public static function covers( string $kind, int $id ): bool {
		$list = SiteOptions::originalOnly();
		if ( array() === $list || $id <= 0 ) {
			return false;
		}
		if ( PostAbsent::TERM === $kind ) {
			$term = get_term( $id );
			return $term instanceof \WP_Term && in_array( 'tax:' . $term->taxonomy, $list, true );
		}
		return in_array( 'post:' . get_post_type( $id ), $list, true );
	}

	/** @return array{0:string,1:int}|null the page on screen, kind and id, when it is itself kept in the original: the post, or the term's archive */
	public static function subject(): ?array {
		if ( self::$asking || array() === SiteOptions::originalOnly() || ! did_action( 'wp' ) ) {
			return null;
		}
		self::$asking = true;
		$kind         = is_category() || is_tag() || is_tax() ? PostAbsent::TERM : PostAbsent::POST;
		$id           = PostAbsent::TERM === $kind || is_singular() ? (int) get_queried_object_id() : 0;
		$kept         = self::covers( $kind, $id );
		self::$asking = false;
		return $kept ? array( $kind, $id ) : null;
	}

	/** @return list<string> the public post types whose titles a page that lists them owes */
	public static function owedTitleTypes(): array {
		return array_values( array_filter( get_post_types( array( 'public' => true ) ), static fn( string $type ): bool => ! in_array( 'post:' . $type, SiteOptions::originalOnly(), true ) ) );
	}

	/** @return list<string> the taxonomies kept in the original: no page owes their terms */
	public static function taxonomies(): array {
		return array_values( array_map( static fn( string $key ): string => substr( $key, 4 ), array_filter( SiteOptions::originalOnly(), static fn( string $key ): bool => str_starts_with( $key, 'tax:' ) ) ) );
	}

	/** A post id's clause for the statements that count what is owed: posts of those types owe nothing. */
	public static function postClause( string $id ): string {
		global $wpdb;
		$types = array_map( static fn( string $key ): string => substr( $key, 5 ), array_filter( SiteOptions::originalOnly(), static fn( string $key ): bool => str_starts_with( $key, 'post:' ) ) );
		return array() === $types ? '' : (string) $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} zl_o WHERE zl_o.ID = {$id} AND zl_o.post_type IN ( " . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) )', ...array_values( $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Its canonical in every other language. Built only where the owner keeps something in the original (Core\Plugin). */
	public function register( ?SeoPlugin $plugin ): void {
		foreach ( array_merge( array( 'get_canonical_url' ), $plugin?->canonicalFilters ?? array() ) as $filter ) {
			add_filter( $filter, array( $this, 'canonical' ), 110 ); // after CanonicalLocalizer
		}
		add_action( 'wp_head', array( $this, 'termCanonical' ), 1 );
	}

	/**
	 * This page's address in the language on screen becomes the original's; a canonical the owner typed is neither.
	 *
	 * @param mixed $url a URL, or the whole tag (SEOPress)
	 * @return mixed
	 */
	public function canonical( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}
		$swap = $this->addresses();
		if ( null === $swap ) {
			return $url;
		}
		return (string) preg_replace( '~' . preg_quote( untrailingslashit( $swap[0] ), '~' ) . '(?=/?(?:$|["\'?\#]|/?page/|/?\d+/?(?:$|["\'])))~', addcslashes( untrailingslashit( $swap[1] ), '\\$' ), $url, 1 );
	}

	/** Core prints no canonical on a term archive; where no SEO plugin took it over, ours is the only one. */
	public function termCanonical(): void {
		$swap = ( is_category() || is_tag() || is_tax() ) && null === SeoPlugin::active() && false !== has_action( 'wp_head', 'rel_canonical' ) ? $this->addresses() : null;
		if ( null !== $swap ) {
			printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $swap[1] ) );
		}
	}

	/** @return array{0:string,1:string}|null the address on screen and the original's, of a page kept in the original */
	private function addresses(): ?array {
		$term = ( is_category() || is_tag() || is_tax() ) ? get_queried_object() : null;
		$kind = null === $term ? PostAbsent::POST : PostAbsent::TERM;
		$id   = $term instanceof \WP_Term ? $term->term_id : ( is_singular() ? (int) get_queried_object_id() : 0 );
		if ( $this->context->isDefault() || ! self::covers( $kind, $id ) ) {
			return null;
		}
		$own  = $this->availability->publicLanguages( $id, $kind )[0] ?? null;
		$here = $this->availability->urlFor( $id, $kind, $this->context->current() );
		$to   = null === $own ? '' : $this->availability->urlFor( $id, $kind, $own );
		return '' === $here || '' === $to || $here === $to ? null : array( $here, $to );
	}
}
