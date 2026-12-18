<?php
/**
 * A headless read in a language (`?lang=`, Router::languageAsked(), L26927): every viewable post
 * type and taxonomy of `wp/v2` answers `lang` and `translations` ({code: id} over the live
 * languages the object is in: one id, posts are never duplicated) and its served slug, and
 * `?slug=` is read as that language spells it; an object absent from the language answers 404.
 * Title, content, excerpt, terms and links are the page call's (PageCallLanguage). Woo's catalog
 * (`wc/store/v1/products`, by id or slug) alike. Built only for such a read: no other request
 * pays a line of it.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\RestLang;

use ZeroLingua\Lang\Availability;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\RouteTable;
use ZeroLingua\Store\Routes;

final class RestLanguage {

	public function __construct(
		private readonly string $code,
		private readonly bool $target,
		private readonly Availability $avail,
		private readonly Routes $routes,
		private readonly RouteTable $term_routes
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'hook' ), 99 );
		add_filter( 'rest_dispatch_request', array( $this, 'before' ), 10, 4 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'store' ), 10, 3 );
		// A page of posts: their absences and routes in one read each, before each row asks.
		add_filter(
			'the_posts',
			function ( $posts ) {
				$ids = is_array( $posts ) ? array_map( static fn( $p ): int => (int) ( $p->ID ?? 0 ), $posts ) : array();
				$this->avail->prime( PostAbsent::POST, $ids );
				$this->routes->primePosts( $ids );
				return $posts;
			}
		);
	}

	/** `rest_api_init`, late: every type and taxonomy is registered by now. */
	public function hook(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( is_post_type_viewable( $type ) && 'wp/v2' === ( $type->rest_namespace ?: 'wp/v2' ) ) {
				add_filter( "rest_prepare_{$type->name}", fn( $r, $post, $req ) => $post instanceof \WP_Post ? $this->prepare( $r, $req, $post->ID, PostAbsent::POST ) : $r, 10, 3 );
			}
		}
		foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $tax ) {
			if ( is_taxonomy_viewable( $tax ) && 'wp/v2' === ( $tax->rest_namespace ?: 'wp/v2' ) ) {
				add_filter( "rest_prepare_{$tax->name}", fn( $r, $term, $req ) => $term instanceof \WP_Term ? $this->prepare( $r, $req, $term->term_id, PostAbsent::TERM ) : $r, 10, 3 );
			}
		}
	}

	/**
	 * After the route grants access, a post asked by id in a language it is absent from is not
	 * found (a listing never holds one: ContentPresence); `?slug=` of a listing names the served
	 * slugs, each read back to its object's own (a slug no route knows stays as it is).
	 *
	 * @param mixed $response
	 * @param mixed $request
	 * @param mixed $route
	 * @param mixed $handler
	 * @return mixed
	 */
	public function before( $response, $request, $route, $handler ) {
		$callback   = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$controller = is_array( $callback ) ? ( $callback[0] ?? null ) : null;
		$terms      = $controller instanceof \WP_REST_Terms_Controller;
		$route      = self::storeRoute( $handler );
		$store      = null !== $route;
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! ( $store || $terms || $controller instanceof \WP_REST_Posts_Controller ) ) {
			return $response;
		}
		$raw_id = $request->get_param( 'id' );
		$id     = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		if ( ! $store && ! $terms && 'get_item' === $callback[1] && $id > 0 && ! $this->avail->serves( $id, $this->code ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own message, in core's domain.
		}
		$raw_slug = $request->get_param( 'slug' );
		$slug_in  = is_array( $raw_slug ) || is_string( $raw_slug ) ? $raw_slug : array();
		$asked    = ( $store || 'get_items' === $callback[1] ) && $this->target ? wp_parse_slug_list( $slug_in ) : array();
		if ( array() !== $asked ) {
			$found = ( $terms ? $this->term_routes : $this->routes )->idsBySlug( $this->code, $asked );
			$slugs = array();
			foreach ( $asked as $slug ) {
				// Woo's catalog: only products answer a slug (a page may be spelled alike).
				$ids = $store ? array_filter( $found[ $slug ] ?? array(), static fn( int $o ): bool => in_array( get_post_type( $o ), array( 'product', 'product_variation' ), true ) ) : ( $found[ $slug ] ?? array() );
				foreach ( array() === $ids ? array( 0 ) : $ids as $object ) {
					$slugs[] = 0 === $object ? $slug : (string) ( $terms ? ( get_term( $object )->slug ?? '' ) : get_post_field( 'post_name', $object ) );
				}
			}
			$slugs = array_values( array_unique( $slugs ) );
			$request->set_param( 'slug', $store ? ( 'one' === $route ? $slugs[0] : implode( ',', $slugs ) ) : $slugs ); // Woo's is one string
		}
		return $response;
	}

	/**
	 * Woo's catalog: each product row gets prepare()'s fields; one asked alone (by id or slug) in a
	 * language it is absent from is not found, as Woo says it (a listing never holds one).
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public function store( $response, $handler, $request ) {
		$route = self::storeRoute( $handler );
		if ( null === $route || ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ( $request instanceof \WP_REST_Request && 'edit' === $request['context'] ) ) {
			return $response;
		}
		// A variation is where its product is (`parent`, 0 for a product).
		if ( 'one' === $route && ! $this->avail->serves( (int) ( ( $data['parent'] ?? 0 ) ?: ( $data['id'] ?? 0 ) ), $this->code ) ) {
			return new \WP_Error( 'woocommerce_rest_product_invalid_id', __( 'Invalid product ID.', 'woocommerce' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Woo's own message.
		}
		if ( 'one' === $route ) {
			self::localValues( $data );
			$response->set_data( $this->fields( $data, (int) ( $data['id'] ?? 0 ), PostAbsent::POST ) );
			return $response;
		}
		$ids = array_map( 'intval', array_column( $data, 'id' ) ); // Woo's query reads ids: no `the_posts` primed them
		$this->avail->prime( PostAbsent::POST, $ids );
		$this->routes->primePosts( $ids );
		foreach ( $data as $k => $row ) {
			is_array( $row ) && self::localValues( $row );
			$data[ $k ] = is_array( $row ) && isset( $row['id'] ) ? $this->fields( $row, (int) $row['id'], PostAbsent::POST ) : $row;
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * A local attribute's values (no `pa_*` term) as the product page's dropdown names them, by
	 * Woo's seam for it (Frontend\WooAttributes::option); the slug stays: it is the cart's key.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function localValues( array $row ): void {
		$product = null;
		foreach ( is_array( $row['attributes'] ?? null ) ? $row['attributes'] : array() as $attribute ) {
			foreach ( is_object( $attribute ) && null === ( $attribute->taxonomy ?? null ) ? (array) ( $attribute->terms ?? array() ) : array() as $term ) {
				$product ??= function_exists( 'wc_get_product' ) ? wc_get_product( is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0 ) : false;
				$term->name = apply_filters( 'woocommerce_variation_option_name', $term->name, null, $attribute->name, $product );
			}
		}
	}

	/**
	 * 'one' (by id or slug), 'list' or null: the Store API route a REST handler runs, if Woo's catalog.
	 *
	 * @param mixed $handler
	 */
	private static function storeRoute( $handler ): ?string {
		$route = is_array( $handler ) && is_array( $handler['callback'] ?? null ) ? ( $handler['callback'][0] ?? null ) : null;
		$v1 = 'Automattic\WooCommerce\StoreApi\Routes\V1\\';
		return match ( true ) {
			is_a( $route, $v1 . 'ProductsById' ) || is_a( $route, $v1 . 'ProductsBySlug' ) => 'one',
			is_a( $route, $v1 . 'Products' ) => 'list',
			default => null,
		};
	}

	/**
	 * `rest_prepare_{type|taxonomy}`, never for `context=edit`: `lang`, `translations` and the
	 * served slug (the last segment of the object's route in a target language).
	 *
	 * @param mixed $response
	 * @param mixed $request
	 * @return mixed
	 */
	private function prepare( $response, $request, int $id, string $kind ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ( $request instanceof \WP_REST_Request && 'edit' === $request['context'] ) ) {
			return $response;
		}
		$response->set_data( $this->fields( $data, $id, $kind ) );
		return $response;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function fields( array $data, int $id, string $kind ): array {
		$path = $this->target && isset( $data['slug'] ) ? (string) ( PostAbsent::TERM === $kind ? $this->term_routes : $this->routes )->pathFor( $id, $this->code ) : '';
		if ( '' !== $path ) {
			$data['slug'] = basename( $path );
		}
		$data['lang']         = $this->code;
		$data['translations'] = array();
		foreach ( $this->avail->publicLanguages( $id, $kind ) as $lang ) {
			$code                          = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$data['translations'][ $code ] = $id;
		}
		$data['translations'] = (object) $data['translations'];
		return $data;
	}
}
