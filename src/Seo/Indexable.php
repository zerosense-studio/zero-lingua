<?php
/**
 * What a search engine may index, for the sitemap and the head's hreflang.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

final class Indexable {

	/** The pages WooCommerce marks noindex itself, by the key its page settings use. */
	private const WOO_NOINDEX_PAGES = array( 'cart', 'checkout', 'myaccount' );

	/**
	 * Does the site let search engines in? Settings → Reading's «Discourage search engines»
	 * stores `blog_public` = '0', and core's wp_robots_noindex() then prints noindex on every
	 * page it serves. An autoloaded option.
	 */
	public static function sitePublic(): bool {
		$val = get_option( 'blog_public', '1' );
		return '0' !== ( is_scalar( $val ) ? (string) $val : '' );
	}

	/**
	 * The post types whose posts the sitemap lists: what core's own sitemap lists — public,
	 * not attachments, viewable (WP_Sitemaps_Posts::get_object_subtypes()) — through the
	 * `wp_sitemaps_post_types` filter every plugin uses to take its non-pages out of it,
	 * minus a type the active SEO plugin marks noindex as a whole or leaves out of its own sitemap.
	 *
	 * @param array<string,mixed> $public name => post type object, as get_post_types( public, objects )
	 * @return list<string>
	 */
	public static function listedTypes( array $public, ?SeoPlugin $seo ): array {
		unset( $public['attachment'] );
		$viewable = array();
		foreach ( $public as $key => $type ) {
			if ( is_object( $type ) && is_post_type_viewable( $type instanceof \WP_Post_Type ? $type : ( isset( $type->name ) && is_string( $type->name ) ? $type->name : '' ) ) ) {
				$viewable[ $key ] = $type;
			}
		}
		return self::listed( $viewable, 'wp_sitemaps_post_types', $seo );
	}

	/**
	 * The taxonomies whose term archives the sitemap lists: what core's sitemap lists, with a pretty URL
	 * (`rewrite`), minus those the SEO plugin noindexes whole.
	 *
	 * @param array<string,mixed> $public name => taxonomy object, as get_taxonomies( public, objects )
	 * @return list<string>
	 */
	public static function listedTaxonomies( array $public, ?SeoPlugin $seo ): array {
		unset( $public['post_format'] );
		$viewable = array();
		foreach ( $public as $key => $tax ) {
			if ( is_object( $tax ) && ! empty( $tax->rewrite ) && is_taxonomy_viewable( $tax instanceof \WP_Taxonomy ? $tax : ( isset( $tax->name ) && is_string( $tax->name ) ? $tax->name : '' ) ) ) {
				$viewable[ $key ] = $tax;
			}
		}
		return self::listed( $viewable, 'wp_sitemaps_taxonomies', $seo );
	}

	/**
	 * Core's sitemap filter applied the way core applies it, name => object; a callback that hands back something
	 * else is ignored rather than trusted.
	 *
	 * @param array<string,object> $viewable
	 * @param non-empty-string     $filter
	 * @return list<string>
	 */
	private static function listed( array $viewable, string $filter, ?SeoPlugin $seo ): array {
		$filtered = apply_filters( $filter, $viewable );
		$out      = array();
		foreach ( is_array( $filtered ) ? $filtered : $viewable as $key => $object ) {
			$name = is_object( $object ) && isset( $object->name ) ? (string) $object->name : (string) $key;
			if ( '' !== $name && isset( $viewable[ $name ] ) && ( null === $seo || ! ( $seo->isTypeNoindex( $name ) || $seo->isSitemapExcluded( $name ) ) ) ) {
				$out[ $name ] = $name;
			}
		}
		return array_values( $out );
	}

	/**
	 * The pages a plugin marks noindex by their id, as a set: WooCommerce's cart, checkout and
	 * account (its page settings, autoloaded options). Empty without WooCommerce.
	 *
	 * @return array<int,true>
	 */
	public static function noindexPages(): array {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return array();
		}
		$out = array();
		foreach ( self::WOO_NOINDEX_PAGES as $page ) {
			$id = (int) wc_get_page_id( $page );
			if ( $id > 0 ) {
				$out[ $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * Is this post noindex: one of the pages its plugin marks so, marked so itself by the
	 * active SEO plugin, or of a type that plugin marks so.
	 *
	 * @param array<int,true>|null $pages noindexPages(), when the caller asks for many posts
	 */
	public static function postNoindex( int $post_id, string $post_type, ?SeoPlugin $seo, ?array $pages = null ): bool {
		if ( isset( ( $pages ?? self::noindexPages() )[ $post_id ] ) ) {
			return true;
		}
		return null !== $seo && ( $seo->isNoindex( $post_id ) || $seo->isTypeNoindex( $post_type ) );
	}

	/**
	 * Does the page on screen say noindex?
	 *
	 * @param int $listing_page the page behind the listing on screen, 0 when there is none
	 */
	public static function screenNoindex( ?SeoPlugin $seo, int $listing_page = 0 ): bool {
		$robots = apply_filters( 'wp_robots', array() );
		if ( is_array( $robots ) && ! empty( $robots['noindex'] ) ) {
			return true;
		}
		// A term archive: the term's own switch or its taxonomy's, as the sitemap asks them.
		$term = ( is_category() || is_tag() || is_tax() ) ? get_queried_object() : null;
		if ( $term instanceof \WP_Term ) {
			return null !== $seo && ( $seo->isTermNoindex( (int) $term->term_id ) || $seo->isTypeNoindex( $term->taxonomy ) );
		}
		$post_id = is_singular() ? (int) get_queried_object_id() : $listing_page;
		return $post_id > 0 && self::postNoindex( $post_id, (string) get_post_type( $post_id ), $seo );
	}
}
