<?php
/**
 * URL comparison for the WPML dry run (Plan): what WPML serves vs what Zerø Lingua would serve
 * with copies' slugs as overrides and WPML's translated bases as the base map.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Routing\RoutesCollector;

final class PlanUrls {

	public function __construct(
		private readonly Source $wpml
	) {}

	/**
	 * The address of every public post and term, per language: what WPML serves (only
	 * when WPML is loaded in this process) and what Zerø Lingua would serve with the
	 * copies' slugs as overrides and WPML's translated bases as the base map.
	 *
	 * @param array<int,array<string,string>>            $post_slugs canonical post id => lang => copy slug
	 * @param array<int,array<string,string>>            $term_slugs canonical term id => lang => copy slug
	 * @param callable(string, array<string,mixed>):void $note       records an unresolved/notable item
	 * @return array<string,mixed>
	 */
	public function compare( array $post_slugs, array $term_slugs, callable $note ): array {
		$default = $this->wpml->defaultLanguage();
		$langs   = array_column( $this->wpml->languages(), 'code' );
		$bases   = $this->wpml->bases();
		$wpml_on = has_action( 'wpml_switch_language' ) && function_exists( 'icl_object_id' );
		$home_opt = get_option( 'home' );
		$home     = trailingslashit( is_scalar( $home_opt ) ? (string) $home_opt : '' );

		// By kind, the way UrlBases stores them (L17270): a post type's base and a taxonomy's are
		// translated apart even on one segment, and the DEFAULT language's translation is a
		// base WordPress registers, so what WPML serves there is carried too.
		$base_map      = array(); // WPML kind (post:<type>, tax:<taxonomy>) => lang => translated base
		$default_moves = array(); // kind => [registered, what WPML serves in the default language]
		foreach ( $bases as $kind => $base ) {
			foreach ( $base['translations'] as $lang => $translated ) {
				if ( $translated === $base['source'] ) {
					continue;
				}
				$base_map[ $kind ][ $lang ] = $translated;
				if ( $lang === $default ) {
					$default_moves[ $kind ] = array( 'registered' => $base['source'], 'wpml' => $translated );
				}
			}
		}
		foreach ( $default_moves as $kind => $move ) {
			$note( 'default_language_base_carried', array( 'kind' => $kind ) + $move );
		}

		$rows    = array();
		$summary = array( 'checked' => 0, 'same' => 0, 'changed' => 0, 'display_as_translated' => 0, 'zl_only' => 0 );
		foreach ( $this->wpml->groups( 'post_' ) as $type => $groups ) {
			$object = get_post_type_object( $type );
			// A type WPML does not translate answers the same address in every language
			// under both plugins: nothing to compare.
			if ( in_array( $type, Plan::NOT_CONTENT, true ) || ! $object || ! is_post_type_viewable( $object ) || in_array( $type, array( 'bricks_template', 'elementor_library' ), true ) || 0 === $this->wpml->postTypeMode( $type ) ) {
				continue;
			}
			foreach ( $groups as $group ) {
				if ( null === $group['original'] ) {
					continue;
				}
				$original = get_post( $group['original']['id'] );
				if ( ! $original instanceof \WP_Post || 'publish' !== $original->post_status ) {
					continue;
				}
				$own = (string) $group['original']['lang'];
				if ( $wpml_on ) {
					do_action( 'wpml_switch_language', $own ); // its terms, read as the original has them
				}
				$native = $this->nativePath( $original );
				foreach ( $langs as $lang ) {
					$member = $lang === $group['original']['lang'] ? $group['original'] : null;
					foreach ( $group['copies'] as $copy ) {
						if ( $copy['lang'] === $lang ) {
							$member = $copy;
						}
					}
					$zl = $this->predictPath( $original, $native, $lang, $default, $base_map[ 'post:' . $type ] ?? array(), (string) ( $bases[ 'post:' . $type ]['source'] ?? '' ), $post_slugs, $term_slugs );
					if ( null === $member && 2 === $this->wpml->postTypeMode( $type ) ) {
						// «Display as translated» with no copy: WPML answers under the
						// language directory with the original's slug, and its own
						// get_permalink() drops the directory (/product/<slug>/ 301s to the
						// default language while /en/product/<slug>/ answers 200). Nothing
						// to compare in-process; the crawl checks it.
						++$summary['checked'];
						++$summary['display_as_translated'];
						continue;
					}
					$wpml = null;
					if ( $wpml_on && null !== $member && 'publish' === get_post_status( $member['id'] ) ) {
						do_action( 'wpml_switch_language', $lang );
						$wpml = self::relative( (string) get_permalink( $member['id'] ), $home );
						do_action( 'wpml_switch_language', $own );
					}
					$this->compareUrl( $rows, $summary, $type, $original->ID, $lang, $wpml, $zl, $wpml_on );
				}
			}
		}
		foreach ( $this->wpml->groups( 'tax_' ) as $taxonomy => $groups ) {
			$tax = get_taxonomy( $taxonomy );
			if ( ! $tax || empty( $tax->public ) || ! is_array( $tax->rewrite ) || 'nav_menu' === $taxonomy ) {
				continue;
			}
			foreach ( $groups as $group ) {
				if ( null === $group['original'] ) {
					continue;
				}
				$original = Plan::termByTaxonomyId( $group['original']['id'] );
				if ( null === $original ) {
					continue;
				}
				$native = trim( (string) ( $tax->rewrite['slug'] ?? $taxonomy ), '/' ) . '/' . $original->slug;
				foreach ( $langs as $lang ) {
					$member = $lang === $group['original']['lang'] ? $group['original'] : null;
					foreach ( $group['copies'] as $copy ) {
						if ( $copy['lang'] === $lang ) {
							$member = $copy;
						}
					}
					$tax_base = (string) ( $bases[ 'tax:' . $taxonomy ]['source'] ?? '' );
					$zl       = self::localizeLeading( $native, $tax_base, (string) ( $base_map[ 'tax:' . $taxonomy ][ $lang ] ?? '' ) );
					$zl       = $lang === $default ? $zl : $lang . '/' . $zl;
					if ( $lang !== $default && isset( $term_slugs[ $original->term_id ][ $lang ] ) ) {
						$zl = dirname( $zl ) . '/' . $term_slugs[ $original->term_id ][ $lang ];
					}
					$wpml = null;
					if ( $wpml_on && null !== $member ) {
						$term = Plan::termByTaxonomyId( $member['id'] );
						do_action( 'wpml_switch_language', $lang );
						$link = null === $term ? '' : get_term_link( (int) $term->term_id, $taxonomy );
						$wpml = is_string( $link ) ? self::relative( $link, $home ) : null;
					}
					$this->compareUrl( $rows, $summary, 'tax:' . $taxonomy, $original->term_id, $lang, $wpml, $zl, $wpml_on );
				}
			}
		}
		if ( $wpml_on ) {
			do_action( 'wpml_switch_language', $default );
		}

		$endpoints = array();
		foreach ( $this->wpml->endpoints() as $endpoint => $translated ) {
			foreach ( $translated as $lang => $slug ) {
				if ( $slug !== $endpoint ) {
					$endpoints[ $endpoint ][ $lang ] = $slug;
				}
			}
		}

		return array(
			'wpml_loaded'            => $wpml_on,
			'summary'                => $summary,
			'base_map'               => $base_map,
			'default_language_bases' => $default_moves,
			'translated_endpoints'   => $endpoints,
			'changed'                => array_slice( $rows, 0, 400 ),
		);
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,int>         $summary
	 */
	private function compareUrl( array &$rows, array &$summary, string $type, int $id, string $lang, ?string $wpml, string $zl, bool $wpml_on ): void {
		++$summary['checked'];
		if ( ! $wpml_on ) {
			return;
		}
		if ( null === $wpml ) {
			// WPML serves nothing here and we would: content with no copy in this
			// language, shown in the source language under the prefix.
			++$summary['zl_only'];
			$rows[] = array( 'type' => $type, 'id' => $id, 'lang' => $lang, 'wpml' => null, 'zl' => $zl );
			return;
		}
		if ( rtrim( $wpml, '/' ) === rtrim( $zl, '/' ) ) {
			++$summary['same'];
			return;
		}
		++$summary['changed'];
		$rows[] = array( 'type' => $type, 'id' => $id, 'lang' => $lang, 'wpml' => $wpml, 'zl' => $zl );
	}

	/** The path WordPress itself gives a post, before any language plugin touches it. */
	private function nativePath( \WP_Post $post ): string {
		$front_id = get_option( 'page_on_front' );
		if ( 'page' === get_option( 'show_on_front' ) && ( is_numeric( $front_id ) ? (int) $front_id : 0 ) === $post->ID ) {
			return '';
		}
		if ( 'page' === $post->post_type ) {
			return trim( (string) get_page_uri( $post ), '/' );
		}
		if ( 'post' === $post->post_type ) {
			$perm = get_option( 'permalink_structure' );
			$perm = is_scalar( $perm ) ? (string) $perm : '';
			$swap = array( '%postname%' => $post->post_name, '%post_id%' => (string) $post->ID, '%category%' => str_contains( $perm, '%category%' ) ? implode( '/', array_keys( self::termChain( $post, 'category' ) ) ) : '' );
			foreach ( array( '%year%' => 0, '%monthnum%' => 5, '%day%' => 8 ) as $tag => $at ) {
				$swap[ $tag ] = substr( $post->post_date, $at, 0 === $at ? 4 : 2 );
			}
			return trim( strtr( $perm, $swap ), '/' );
		}
		$struct = RoutesCollector::struct( $post->post_type );
		if ( '' === $struct ) {
			return '';
		}
		$slug = is_post_type_hierarchical( $post->post_type ) ? (string) get_page_uri( $post ) : $post->post_name;
		$swap = array( '%' . $post->post_type . '%' => $slug );
		foreach ( RoutesCollector::namedTaxonomies( $post->post_type ) as $taxonomy ) {
			$swap[ '%' . $taxonomy . '%' ] = implode( '/', array_keys( self::termChain( $post, $taxonomy ) ) );
		}
		return trim( (string) preg_replace( '#/+#', '/', strtr( $struct, $swap ) ), '/' );
	}

	/** @return array<string,int> slug => term id: the term a permalink takes (the deepest, then the oldest; of a post's categories, the oldest) unless its own hook picks another (an SEO plugin's main category), ancestors first */
	private static function termChain( \WP_Post $post, string $taxonomy ): array {
		$terms = get_the_terms( $post->ID, $taxonomy );
		$core  = 'post' === $post->post_type; // get_permalink()'s own rule for %category%, the default one when it has none
		if ( $core && ! is_array( $terms ) ) {
			$default = get_option( 'default_category' );
			$terms   = array_filter( array( get_term( is_numeric( $default ) ? (int) $default : 0, $taxonomy ) ), static fn( $t ): bool => $t instanceof \WP_Term );
		}
		if ( ! is_array( $terms ) || array() === $terms ) {
			return array();
		}
		usort( $terms, static fn( \WP_Term $a, \WP_Term $b ): int => array( $core ? 0 : $b->parent, $a->term_id ) <=> array( $core ? 0 : $a->parent, $b->term_id ) );
		$hook = $core && 'category' === $taxonomy ? 'post_link_category' : ( 'product_cat' === $taxonomy ? 'wc_product_post_type_link_product_cat' : '' );
		$main = '' === $hook ? $terms[0] : get_term( apply_filters( $hook, $terms[0], $terms, $post ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core's and WooCommerce's own; a term or its id, as core takes it
		$main = $main instanceof \WP_Term ? $main : $terms[0];
		$out  = array();
		foreach ( array_reverse( array_merge( array( $main->term_id ), get_ancestors( $main->term_id, $taxonomy, 'taxonomy' ) ) ) as $id ) {
			$term = get_term( (int) $id );
			if ( $term instanceof \WP_Term ) {
				$out[ $term->slug ] = $term->term_id;
			}
		}
		return $out;
	}

	/**
	 * What RoutesCollector would store once the copy's slug is the override and WPML's bases are the base map:
	 * prefix, localized leading base, translated slug(s).
	 *
	 * @param array<string,string>            $type_bases lang => the post type's translated base
	 * @param array<int,array<string,string>> $post_slugs canonical post id => lang => copy slug
	 * @param array<int,array<string,string>> $term_slugs canonical term id => lang => copy slug
	 */
	private function predictPath( \WP_Post $original, string $native, string $lang, string $default, array $type_bases, string $source_base, array $post_slugs, array $term_slugs ): string {
		if ( '' === $native ) {
			return $lang === $default ? '' : $lang . '/';
		}
		$segments = explode( '/', $native );
		$chain    = array_reverse( get_post_ancestors( $original ) );
		$chain[]  = $original->ID;
		// Its own slug, after each ancestor's for a hierarchical type; none where the address carries the ID alone.
		$own    = RoutesCollector::ownSegment( $segments, $original->post_name );
		$offset = null === $own ? count( $segments ) : max( 0, $own + 1 - count( $chain ) );
		foreach ( null === $own || $lang === $default ? array() : $chain as $i => $post_id ) {
			$segments[ $offset + $i ] = $post_slugs[ $post_id ][ $lang ] ?? $segments[ $offset + $i ];
		}
		$terms = array();
		foreach ( RoutesCollector::namedTaxonomies( $original->post_type ) as $taxonomy ) {
			$terms += self::termChain( $original, $taxonomy );
		}
		// The type's base among the leading static segments, and on both sides of its slug the terms the address carries.
		$fixed = RoutesCollector::fixedSegments( $original->post_type, $offset );
		foreach ( array_keys( $segments ) as $i ) {
			if ( null !== $own && $i >= $offset && $i <= $own ) {
				continue;
			}
			if ( $i < $fixed ) {
				$segments[ $i ] = '' !== $source_base && $segments[ $i ] === $source_base ? $type_bases[ $lang ] ?? $segments[ $i ] : $segments[ $i ];
			} elseif ( $lang !== $default && isset( $terms[ $segments[ $i ] ] ) ) {
				$segments[ $i ] = $term_slugs[ $terms[ $segments[ $i ] ] ][ $lang ] ?? $segments[ $i ];
			}
		}
		$path = implode( '/', $segments );
		return $lang === $default ? $path : $lang . '/' . $path;
	}

	private static function localizeLeading( string $path, string $source, string $translated ): string {
		$segments = explode( '/', $path );
		if ( '' !== $source && '' !== $translated && $segments[0] === $source ) {
			$segments[0] = $translated;
		}
		return implode( '/', $segments );
	}

	private static function relative( string $url, string $home ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = (string) wp_parse_url( $home, PHP_URL_PATH );
		if ( '' !== $base && '/' !== $base && str_starts_with( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		return trim( $path, '/' );
	}
}
