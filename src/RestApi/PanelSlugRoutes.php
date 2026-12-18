<?php
/**
 * A translated slug: /slug. A class of its own since 0.11 (L26303): PanelRoutes builds it and registers its
 * routes.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestApi;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\RequestText;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;

final class PanelSlugRoutes {

	public function __construct(
		private readonly Authz $authz,
		private readonly RoutesCollector $routes,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly PanelRepaint $repaint
	) {}

	/**
	 * permission_callback for /slug: a slug is public-facing, so a post's slug
	 * needs the publish tier on THAT post as one of its editors (Authz::canSlugPost);
	 * a term's slug needs its taxonomy's manage capability (manage_categories for built-ins).
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function canEditSlugReq( $request ) {
		$raw_id = $request->get_param( 'id' );
		$id     = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		if ( 'term' === sanitize_key( RequestText::param( $request, 'kind' ) ) ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return false;
			}
			$tax = get_taxonomy( $term->taxonomy );
			if ( ! $tax || ! current_user_can( (string) ( $tax->cap->manage_terms ?? 'manage_categories' ) ) ) {
				return false;
			}
		} elseif ( ! $this->authz->canSlugPost( $id ) ) {
			return false;
		}
		return RateLimit::check( 'write' );
	}

	/**
	 * Set / clear the manual per-language slug override for a post or term. Empty slug = remove the override (the
	 * slug follows the translated title/name again).
	 *
	 * @param \WP_REST_Request $request
	 */
	public function setSlug( $request ): \WP_REST_Response {
		$raw_kind = $request->get_param( 'kind' );
		$raw_id   = $request->get_param( 'id' );
		$raw_lang = $request->get_param( 'lang' );
		$raw_slug = $request->get_param( 'slug' );
		$kind     = sanitize_key( is_scalar( $raw_kind ) ? (string) $raw_kind : '' );
		$id       = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		$lang     = sanitize_key( is_scalar( $raw_lang ) ? (string) $raw_lang : '' );
		$slug     = sanitize_title( is_scalar( $raw_slug ) ? (string) $raw_slug : '' );

		if ( 'term' === $kind ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return rest_ensure_response( array( 'error' => __( 'Term not found', 'zero-lingua' ) ) );
			}
			$this->applyOverride( $slug, $lang, get_term_meta( $id, TermRoutesCollector::OVERRIDES_META, true ), function ( $overrides ) use ( $id ) {
				empty( $overrides ) ? delete_term_meta( $id, TermRoutesCollector::OVERRIDES_META ) : update_term_meta( $id, TermRoutesCollector::OVERRIDES_META, $overrides );
			} );
			$this->term_routes_collector->onEditTerm( $id ); // rebuild the term + its subtree
			Hooks::action( 'zero_lingua/routes_changed' );
			return rest_ensure_response(
				array(
					'slug'   => $this->term_routes_collector->slugFor( $term, $lang ),
					'custom' => '' !== $slug,
				)
			);
		}

		$post = get_post( $id );
		if ( ! $post ) {
			return rest_ensure_response( array( 'error' => __( 'Post not found', 'zero-lingua' ) ) );
		}
		// The static front page has no slug — its localized URL is the language
		// root (/es/). The panel hides the editor; reject direct calls too so a
		// stored-but-ignored override can never mislead anyone.
		if ( RoutesCollector::isFrontPage( $id ) ) {
			return rest_ensure_response( array( 'error' => __( 'The front page has no slug — it serves at the language root.', 'zero-lingua' ) ) );
		}
		$this->applyOverride( $slug, $lang, get_post_meta( $id, RoutesCollector::OVERRIDES_META, true ), function ( $overrides ) use ( $id ) {
			empty( $overrides ) ? delete_post_meta( $id, RoutesCollector::OVERRIDES_META ) : update_post_meta( $id, RoutesCollector::OVERRIDES_META, $overrides );
		} );
		$this->routes->onSave( $id, $post );
		if ( is_post_type_hierarchical( $post->post_type ) && function_exists( 'get_pages' ) ) {
			foreach ( get_pages( array( 'child_of' => $id, 'post_type' => $post->post_type, 'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ) ) ) ?: array() as $child ) {
				if ( $child instanceof \WP_Post ) {
					$this->routes->onSave( $child->ID, $child );
				}
			}
		}
		Hooks::action( 'zero_lingua/routes_changed' );
		return rest_ensure_response(
			array(
				'slug'   => $this->routes->slugFor( $post, $lang ),
				'custom' => '' !== $slug,
				'items'  => $this->repaint->repaint( $id ),
			)
		);
	}

	/**
	 * Merge one language's override into the stored map and persist it.
	 *
	 * @param mixed                        $stored current meta value
	 * @param callable(array<mixed>): void $save   persists (or deletes) the merged map
	 */
	private function applyOverride( string $slug, string $lang, $stored, callable $save ): void {
		$overrides = is_array( $stored ) ? $stored : array();
		if ( '' === $slug ) {
			unset( $overrides[ $lang ] );
		} else {
			$overrides[ $lang ] = $slug;
		}
		$save( $overrides );
	}
}
