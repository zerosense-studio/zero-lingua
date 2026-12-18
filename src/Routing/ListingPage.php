<?php
/**
 * The page a listing is served from: the blog index's posts page, or WooCommerce's shop page (its product
 * archive lives at the shop page's path).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

final class ListingPage {

	/**
	 * The page behind the listing on screen, and the tail its pagination adds to that page's
	 * address — or null when the listing is no page's (a post type archive of its own, a
	 * date, an author, a search, a term), or when nothing on screen is a listing.
	 *
	 * A term filtered on the shop (`/shop/?product_cat=hats`) is the term's: WP_Query sets
	 * both is_tax and is_post_type_archive for it, and Seo\Head and the switcher must agree.
	 *
	 * @return array{id:int,tail:string}|null
	 */
	public static function onScreen(): ?array {
		if ( ! function_exists( 'is_home' ) || is_search() || is_category() || is_tag() || is_tax() ) {
			return null;
		}
		$queried = is_home() ? get_queried_object() : null;
		$shop    = null === $queried && is_post_type_archive( 'product' ) ? self::ofArchive( 'product' ) : 0;
		$page    = self::pageOf( $queried, $shop );
		if ( $page <= 0 || ! is_post_publicly_viewable( $page ) ) {
			return null;
		}
		global $wp_rewrite;
		$base = is_object( $wp_rewrite ) && isset( $wp_rewrite->pagination_base ) ? (string) $wp_rewrite->pagination_base : 'page';
		$raw_paged = get_query_var( 'paged' );
		return array(
			'id'   => $page,
			'tail' => self::tail( is_numeric( $raw_paged ) ? (int) $raw_paged : 0, $base ),
		);
	}

	/**
	 * Which page stands behind a listing: the blog index's own page when WordPress queried one, else the shop page
	 * WooCommerce named for the product archive (0 when it named none — `wc_get_page_id()` answers -1 for that).
	 *
	 * @param mixed $queried get_queried_object() of the blog index, null elsewhere
	 * @param int   $shop    wc_get_page_id( 'shop' ) on the product archive, 0 elsewhere
	 */
	public static function pageOf( $queried, int $shop ): int {
		if ( $queried instanceof \WP_Post ) {
			return (int) $queried->ID;
		}
		return max( 0, $shop );
	}

	/** @var array<string,int> Per-request memo for ofArchive(). */
	private static array $archive_memo = array();

	/**
	 * The page behind a post type's archive, or 0: WooCommerce's shop page when viewable and
	 * still registered at the page's path (DefaultBases can move it). Memoized in memory.
	 */
	public static function ofArchive( string $post_type ): int {
		if ( 'product' !== $post_type || ! function_exists( 'wc_get_page_id' ) ) {
			return 0;
		}
		$shop = (int) wc_get_page_id( 'shop' );
		if ( $shop <= 0 ) {
			return 0;
		}
		$type    = get_post_type_object( 'product' );
		$archive = is_object( $type ) && property_exists( $type, 'has_archive' ) && is_string( $type->has_archive ) ? $type->has_archive : '';
		if ( '' === $archive ) {
			return 0;
		}
		$post = get_post( $shop );
		$blog = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;
		$key  = $blog . ':' . $shop . ':' . ( $post instanceof \WP_Post ? $post->post_status . ':' . $post->post_name : '0' ) . ':' . $archive;
		if ( array_key_exists( $key, self::$archive_memo ) ) {
			return self::$archive_memo[ $key ];
		}
		return self::$archive_memo[ $key ] = ( is_post_publicly_viewable( $post ) && self::samePath( $archive, (string) get_page_uri( $shop ) ) ) ? $shop : 0;
	}

	public static function forget(): void {
		self::$archive_memo = array();
	}

	/**
	 * Two home-relative paths name the same address: edge slashes and percent-encoding
	 * aside, since WooCommerce registers the archive at the URL-decoded page path. Pure.
	 */
	public static function samePath( string $a, string $b ): bool {
		$a = trim( rawurldecode( $a ), '/' );
		return '' !== $a && trim( rawurldecode( $b ), '/' ) === $a;
	}

	/**
	 * The path a listing's page $paged adds behind its address: nothing for the first page,
	 * `<base>/N` after it, `base` being the site's pagination base (`page` unless a plugin
	 * renamed it). Pure.
	 */
	public static function tail( int $paged, string $base = 'page' ): string {
		$base = trim( $base, '/' );
		return $paged > 1 && '' !== $base ? $base . '/' . $paged : '';
	}

	/**
	 * $url with $tail added as path segments, in the URL's own trailing-slash shape: a site
	 * whose permalinks end in a slash gets one after the tail too, one whose permalinks do
	 * not, none — the shape the Router and core's canonical compare against. Pure.
	 */
	public static function withTail( string $url, string $tail ): string {
		$tail = trim( $tail, '/' );
		if ( '' === $tail ) {
			return $url;
		}
		$slashed = str_ends_with( $url, '/' );
		return rtrim( $url, '/' ) . '/' . $tail . ( $slashed ? '/' : '' );
	}
}
