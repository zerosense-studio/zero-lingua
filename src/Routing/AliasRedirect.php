<?php
/**
 * An old id in a URL still lands on its content: when WordPress 404s a retired id (Store\IdAliases; `?p=`,
 * `?page_id=`, `?add-to-cart=`), 301 to the canonical content in the request's language.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Store\IdAliases;
use ZeroLingua\Store\Routes;

final class AliasRedirect {

	/** The query vars that carry a raw id, and which id sequence each one draws from. */
	public const QUERY_VARS = array(
		'p'             => IdAliases::POST,
		'page_id'       => IdAliases::POST,
		'attachment_id' => IdAliases::POST,
		'cat'           => IdAliases::TERM,
	);

	public function __construct( private readonly IdAliases $aliases, private readonly ?Routes $routes = null ) {}

	public function register(): void {
		// Before redirect_canonical() (priority 10), which would otherwise guess a
		// permalink for the 404 from the query and send the visitor somewhere else.
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
		add_filter( 'woocommerce_add_to_cart_product_id', array( $this, 'addToCart' ) );
	}

	/**
	 * The canonical object a request's query vars point at, when the id they carry is an alias. The first
	 * id-carrying var decides; a var that names a live id means nothing is to be redirected.
	 *
	 * @param array<string,mixed> $vars
	 * @return array{0:string,1:int}|null [ kind, canonical id ]
	 */
	public function target( array $vars ): ?array {
		foreach ( self::QUERY_VARS as $var => $kind ) {
			$id = isset( $vars[ $var ] ) && is_numeric( $vars[ $var ] ) ? (int) $vars[ $var ] : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$canonical = $this->aliases->canonical( $kind, $id );
			return $canonical !== $id ? array( $kind, $canonical ) : null;
		}
		return null;
	}

	public function redirect(): void {
		if ( ! is_404() ) {
			return;
		}
		global $wp_query, $wp;
		$target = $this->target( is_object( $wp_query ) && is_array( $wp_query->query_vars ?? null ) ? $wp_query->query_vars : array() );
		if ( null === $target ) {
			// Only a bare default-language path a slug could be: a prefixed 404 or a bot's
			// dotted probe (/es/.env) reads no retired route (served-cost D·R10).
			$path = is_object( $wp ) ? (string) ( $wp->request ?? '' ) : '';
			$url  = zero_lingua_current_language() === zero_lingua_default_language() && ! str_contains( $path, '.' ) ? $this->retired( $path ) : null;
		} else {
			$url = IdAliases::POST === $target[0] ? get_permalink( $target[1] ) : get_term_link( $target[1] );
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		wp_safe_redirect( $url, 301, 'Zero Lingua' );
		exit;
	}

	/**
	 * Where a default-language path a merged product retired sends its visitor: its original in
	 * the language of the alias, or in the default one. Null for any other path.
	 */
	public function retired( string $path ): ?string {
		$path = trim( $path, '/' );
		$id   = '' === $path ? null : ( $this->routes ?? new Routes() )->lookupOld( zero_lingua_default_language(), $path );
		$to   = null === $id ? $id : $this->aliases->canonical( IdAliases::POST, $id );
		if ( null === $to || $to === $id ) {
			return null;
		}
		$lang = $this->aliases->lang( IdAliases::POST, $id );
		$url  = '' === $lang ? null : zero_lingua_permalink( $to, $lang );
		return $url ?? ( get_permalink( $to ) ?: null );
	}

	/**
	 * `?add-to-cart=<retired product>` adds the canonical product.
	 *
	 * @param mixed $product_id
	 * @return mixed
	 */
	public function addToCart( $product_id ) {
		return is_numeric( $product_id ) && (int) $product_id > 0
			? $this->aliases->canonical( IdAliases::POST, (int) $product_id )
			: $product_id;
	}
}
