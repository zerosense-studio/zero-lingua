<?php
/**
 * WooCommerce's endpoints (`order-received`, `view-order`…) in the language of their page; translations are
 * `endpoint:<key>` cells in `zl_url_bases`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Woo;

use ZeroLingua\Lang\Context;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\UrlBases;

final class Endpoints {

	private ?\Closure $mask;

	/**
	 * @param callable|null $mask returns WooCommerce's endpoint mask, or null without
	 *                            WooCommerce; null asks WC()->query
	 */
	public function __construct(
		private readonly UrlBases $bases,
		private readonly Context $context,
		?callable $mask = null
	) {
		$this->mask = null === $mask ? null : \Closure::fromCallable( $mask );
	}

	public function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( $this, 'queryVars' ), 20 );
		// After WC_Query::add_endpoints() (init, 10), with the mask it used.
		add_action( 'init', array( $this, 'addAliases' ), 11 );
		add_action( 'template_redirect', array( $this, 'redirectAlias' ), 1 );
		add_filter( 'woocommerce_get_endpoint_url', array( $this, 'endpointUrl' ), 20, 4 );
	}

	/**
	 * The default language's endpoint slugs, handed to WooCommerce as its own. An endpoint WooCommerce has
	 * switched off (an empty slug) stays off: a translation is not a reason to open an address the shop closed.
	 *
	 * @param mixed $vars key => slug
	 * @return mixed
	 */
	public function queryVars( $vars ) {
		if ( ! is_array( $vars ) ) {
			return $vars;
		}
		foreach ( $this->bases->activeDefaults() as $kind => $slug ) {
			if ( 'endpoint' !== UrlBases::groupOf( $kind ) ) {
				continue;
			}
			$key     = UrlBases::nameOf( $kind );
			$current = isset( $vars[ $key ] ) && is_string( $vars[ $key ] ) ? trim( $vars[ $key ], '/' ) : '';
			if ( '' === $current || $current === $slug ) {
				continue;
			}
			UrlBases::rememberOriginal( $kind, $current );
			$vars[ $key ] = $slug;
		}
		return $vars;
	}

	/** The slug WooCommerce registered before, kept parseable — the address every link sent before the translation still carries. */
	public function addAliases(): void {
		if ( ! $this->anyDefaultEndpoint() || ! function_exists( 'add_rewrite_endpoint' ) ) {
			return;
		}
		$mask = null !== $this->mask ? ( $this->mask )() : self::wooMask();
		if ( null === $mask ) {
			return;
		}
		foreach ( $this->aliases() as $pair ) {
			add_rewrite_endpoint( $pair[0], (int) $mask );
		}
	}

	public function redirectAlias(): void {
		if ( ! $this->anyDefaultEndpoint() ) {
			return;
		}
		global $wp;
		$target = $this->aliasVerdict(
			strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against two literals.
			is_object( $wp ) ? (string) ( $wp->request ?? '' ) : '',
			is_object( $wp ) && is_array( $wp->query_vars ?? null ) ? $wp->query_vars : array(),
			(string) ( $_SERVER['REQUEST_URI'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only its path's trailing slash and its query are read back.
		);
		if ( null === $target ) {
			return;
		}
		wp_safe_redirect( $target, 301, 'Zero Lingua' );
		exit;
	}

	/**
	 * Where a request that arrived through an alias endpoint goes, or null.
	 *
	 * @param array<string,mixed> $query_vars
	 */
	public function aliasVerdict( string $method, string $request, array $query_vars, string $uri ): ?string {
		if ( ( 'GET' !== $method && 'HEAD' !== $method ) || ! $this->context->isUnprefixedDefault() ) {
			return null;
		}
		$path = self::aliasPath( $request, $query_vars, $this->aliases() );
		if ( null === $path ) {
			return null;
		}
		$raw   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		return HomeUrl::root() . $path . ( str_ends_with( $raw, '/' ) ? '/' : '' ) . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * The request path with its alias endpoint segment replaced by the canonical slug.
	 *
	 * @param array<string,mixed>                  $query_vars
	 * @param array<string,array{0:string,1:string}> $aliases key => [ old slug, canonical slug ]
	 */
	public static function aliasPath( string $request, array $query_vars, array $aliases ): ?string {
		$request = trim( $request, '/' );
		foreach ( $aliases as $pair ) {
			list( $old, $slug ) = $pair;
			if ( ! array_key_exists( $old, $query_vars ) ) {
				continue;
			}
			$value = is_scalar( $query_vars[ $old ] ) ? trim( (string) $query_vars[ $old ], '/' ) : '';
			$tail  = '' !== $value ? $old . '/' . $value : $old;
			if ( $request !== $tail && ! str_ends_with( $request, '/' . $tail ) ) {
				continue;
			}
			return substr( $request, 0, strlen( $request ) - strlen( $tail ) ) . ( '' !== $value ? $slug . '/' . $value : $slug );
		}
		return null;
	}

	/**
	 * An endpoint URL in the language being served: the segment behind the page's permalink swapped for this
	 * language's slug.
	 *
	 * @param mixed $url
	 * @param mixed $endpoint the slug WooCommerce resolved the key to
	 * @param mixed $value
	 * @param mixed $permalink
	 * @return mixed
	 */
	public function endpointUrl( $url, $endpoint = '', $value = '', $permalink = '' ) {
		unset( $value );
		if ( ! is_string( $url ) || ! is_string( $endpoint ) || '' === $endpoint || ! $this->context->localizingLinks() ) {
			return $url;
		}
		$slug = $this->bases->localizeEndpoint( $this->context->code(), $endpoint );
		if ( null === $slug ) {
			return $url;
		}
		return self::swapSegment( $url, is_string( $permalink ) ? $permalink : '', $endpoint, $slug );
	}

	/** `…/checkout/order-received/123/?key=x` → `…/checkout/<slug>/123/?key=x`, only at that seam. */
	public static function swapSegment( string $url, string $permalink, string $endpoint, string $slug ): string {
		$base = rtrim( explode( '?', $permalink, 2 )[0], '/' );
		if ( '' === $base ) {
			return $url;
		}
		$needle = $base . '/' . $endpoint;
		if ( ! str_starts_with( $url, $needle ) ) {
			return $url;
		}
		$rest = substr( $url, strlen( $needle ) );
		if ( '' !== $rest && ! in_array( $rest[0], array( '/', '?', '#' ), true ) ) {
			return $url; // `order-received-extra`: not this segment
		}
		return $base . '/' . $slug . $rest;
	}

	/** @return array<string,array{0:string,1:string}> key => [ slug WooCommerce registered, slug served ] */
	private function aliases(): array {
		$out = array();
		foreach ( $this->bases->kinds() as $row ) {
			if ( 'endpoint' === $row['group'] && '' !== $row['original'] && $row['base'] !== $row['original'] ) {
				$out[ $row['name'] ] = array( $row['original'], $row['base'] );
			}
		}
		return $out;
	}

	/** A cheap no before anything asks WooCommerce: no default-language endpoint cell applies. */
	private function anyDefaultEndpoint(): bool {
		foreach ( array_keys( $this->bases->activeDefaults() ) as $kind ) {
			if ( 'endpoint' === UrlBases::groupOf( $kind ) ) {
				return true;
			}
		}
		return false;
	}

	private static function wooMask(): ?int {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->query ) || ! is_object( $wc->query ) || ! method_exists( $wc->query, 'get_endpoints_mask' ) ) {
			return null;
		}
		return (int) $wc->query->get_endpoints_mask();
	}
}
