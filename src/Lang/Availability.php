<?php
/**
 * Per-language public availability. A language is public when it is the source or `live`; a live language
 * serves APPROVED strings and falls back to source.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Security\Authz;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\Router;
use ZeroLingua\Store\PostAbsent;

final class Availability {

	/**
	 * @param PostAbsent|null                                  $absent  Where content does not exist; null = everything
	 *                                                                  exists everywhere (the two callers that only need
	 *                                                                  the offline gate build it that way).
	 * @param (\Closure(int,string,array<string,mixed>):string)|null $url_for The URL of an object (`p` post, `t` term) in a
	 *                                                                  language — LocalizedUrl, handed in so the redirect
	 *                                                                  target is built by the builder every other surface uses.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Context $context,
		private readonly ?PostAbsent $absent = null,
		private readonly ?\Closure $url_for = null
	) {}

	public function register(): void {
		add_action( 'wp', array( $this, 'guard' ) );
		// REST never reaches `wp` (rest_api_loaded() serves and dies inside parse_request),
		// so an offline language needs this second seam or appliers would run on every
		// /<prefix>/wp-json/… call. rest_api_init fires before dispatch and any applier.
		add_action( 'rest_api_init', array( $this, 'guardRest' ) );
	}

	/** Whether the current user may preview an offline language `$code`. */
	public function canPreviewOffline( string $code ): bool {
		if ( ! Authz::translator() ) {
			return false;
		}
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		return ! \ZeroLingua\ReviewerInvite\ReviewerInvite::isMagicReviewer( $uid )
			|| ( new \ZeroLingua\ReviewerInvite\ReviewerInvite( $this->registry ) )->canUserWriteLanguage( $uid, $code );
	}

	/** Enforce per-language visibility: a non-default language that is not live redirects every URL to the source. */
	public function guard(): void {
		// Deliberately NOT Context::translating(): this is a REDIRECT, not a render.
		// An explicit language switch (zero_lingua_switch_language) must be able to
		// render an offline language into an email without also 302-ing the admin
		// screen that asked for it.
		if ( is_admin() ) {
			return;
		}
		$code = $this->context->code();
		if ( $this->context->isDefault() || '' === $code || $this->registry->isLive( $code ) || $this->canPreviewOffline( $code ) ) {
			// Not an offline language (or an editor previewing one): only the content half.
			$this->guardContent();
			return;
		}

		// Offline → source. The equivalent source page only when the path is one the
		// source publishes anyway (Router::arrivedAsSourcePath), else home (not a soft
		// 404 elsewhere); never answer differently for a real translated slug, or the
		// embargo leaks which slugs exist. Home in canonical form (no 302→301 hop), via
		// the raw accessor: if this moves after HomeUrl arms, home_url('/') would loop.
		$default = $this->registry->default();
		$prefix  = $this->registry->defaultPrefixed() ? Registry::prefixOf( $default ) : '';
		$def_code = is_scalar( $default['code'] ?? null ) ? (string) $default['code'] : '';
		$method   = strtoupper( sanitize_key( wp_unslash( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' ) ) );
		wp_safe_redirect(
			HostMap::canonicalRoot( $def_code ) . self::offlineTarget(
				$prefix,
				is_404() ? null : Router::arrivedAsSourcePath( $code ),
				$method
			),
			302
		);
		exit;
	}

	/* --------------------------------------------- the object's languages -- */

	/**
	 * May this language show this object? `$kind` is `p` (a post of any type, a menu item)
	 * or `t` (a term). True for everything on a site that restricted nothing — and then
	 * without a query.
	 */
	public function serves( int $id, string $lang, string $kind = PostAbsent::POST ): bool {
		return null === $this->absent || $this->absent->serves( $kind, $id, $lang );
	}

	/** Has anything on this site been restricted? Read before looking at the request at all. */
	public function restricts(): bool {
		return null !== $this->absent && $this->absent->hasRows();
	}

	/** Preload the whole absence table in one query while small (Store\PostAbsent::preloadAll()). */
	public function preload(): void {
		$this->absent?->preloadAll();
	}

	/**
	 * Read many objects' rows at once (a sitemap, a menu) — nothing while nothing is
	 * restricted.
	 *
	 * @param int[] $ids
	 */
	public function prime( string $kind, array $ids ): void {
		$this->absent?->prime( $kind, $ids );
	}

	/**
	 * The languages a URL of this object is advertised in: enabled, live, and the object exists there — in the
	 * registry's order; one of a kind kept in the original, in the original's alone.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function publicLanguages( int $id, string $kind = PostAbsent::POST ): array {
		$out = array_values( array_filter( $this->registry->live(), fn( array $lang ): bool => $this->serves( $id, is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '', $kind ) ) );
		if ( count( $out ) < 2 || ! OriginalOnly::covers( $kind, $id ) ) {
			return $out;
		}
		$own = array_values( array_filter( $out, static fn( array $lang ): bool => ! empty( $lang['default'] ) ) );
		return array_slice( array() === $own ? $out : $own, 0, 1 );
	}

	/**
	 * x-default for one object, as the head and the sitemap print it: the site's choice
	 * (Registry::xDefaultLang(), null for none), unless the object is not in that language —
	 * then where that language's visitor is sent (landingLanguage()).
	 *
	 * @return array<string,mixed>|null
	 */
	public function xDefaultFor( int $id, string $kind = PostAbsent::POST ): ?array {
		$x_default = $this->registry->xDefaultLang();
		$x_code    = null !== $x_default && is_scalar( $x_default['code'] ?? null ) ? (string) $x_default['code'] : '';
		if ( null !== $x_default && OriginalOnly::covers( $kind, $id ) ) {
			return $this->publicLanguages( $id, $kind )[0] ?? null;
		}
		if ( null === $x_default || $this->serves( $id, $x_code, $kind ) ) {
			return $x_default;
		}
		return $this->redirectLanguageFor( $id, $kind, $x_code );
	}

	/** @param array<string,mixed> $lang */
	public function urlFor( int $id, string $kind, array $lang ): string {
		return null === $this->url_for ? '' : (string) ( $this->url_for )( $id, $kind, $lang );
	}

	/**
	 * Where this object is found when not here: the default language if it exists there,
	 * else the first live registry language it exists in, else null (no public language).
	 *
	 * @return array<string,mixed>|null
	 */
	public function landingLanguage( int $id, string $kind = PostAbsent::POST ): ?array {
		$default  = $this->registry->default();
		$def_code = is_scalar( $default['code'] ?? null ) ? (string) $default['code'] : '';
		if ( $this->serves( $id, $def_code, $kind ) ) {
			return $default;
		}
		return $this->publicLanguages( $id, $kind )[0] ?? null;
	}

	/**
	 * Where an excluded language `$from_lang` redirects to: its per-language override when that
	 * target is public and serves this object (never self, never absent/offline), else landingLanguage().
	 *
	 * @return array<string,mixed>|null
	 */
	public function redirectLanguageFor( int $id, string $kind, string $from_lang ): ?array {
		$to = null !== $this->absent ? $this->absent->redirectTo( $kind, $id, $from_lang ) : null;
		if ( null !== $to && '' !== $to && $to !== $from_lang ) {
			foreach ( $this->publicLanguages( $id, $kind ) as $lang ) {
				if ( ( is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '' ) === $to ) {
					return $lang;
				}
			}
		}
		return $this->landingLanguage( $id, $kind );
	}

	/**
	 * The 301 target for this object requested in $lang, or null when there is none to give: the object exists in
	 * $lang, it exists in no public language, or no URL could be built.
	 */
	public function unavailableTarget( int $id, string $kind, string $lang, string $query = '' ): ?string {
		if ( $id <= 0 || $this->serves( $id, $lang, $kind ) || null === $this->url_for ) {
			return null;
		}
		$landing = $this->redirectLanguageFor( $id, $kind, $lang );
		if ( null === $landing ) {
			return null;
		}
		$url = (string) ( $this->url_for )( $id, $kind, $landing );
		if ( '' !== $url && '' !== $query ) {
			$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . ltrim( $query, '?&' );
		}
		/**
		 * Where a request for content in a language it does not exist in is sent (301),
		 * and where that language's links to it point (LinkLocalizer, InternalLinks).
		 *
		 * @param string $url     The same content in its landing language, query string kept.
		 * @param int    $id      The post or term id.
		 * @param string $kind    `post` or `term`.
		 * @param string $lang    The language requested.
		 * @param string $landing The language the URL is in.
		 */
		$landing_code = is_scalar( $landing['code'] ?? null ) ? (string) $landing['code'] : '';
		$url          = Hooks::filter( 'zero_lingua/unavailable_redirect', '' !== $url ? $url : null, $id, PostAbsent::TERM === $kind ? 'term' : 'post', $lang, $landing_code );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * The content half of guard(): a singular post, term archive or posts page asked for
	 * in a language it does not exist in → 301 to where it does. GET/HEAD only (a redirect
	 * drops a body). No editor exemption: a restriction is content that is not there.
	 */
	private function guardContent(): void {
		if ( ! $this->restricts() ) {
			return;
		}
		$this->absent?->preloadAll();
		$method = strtoupper( sanitize_key( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}
		$object = self::requestedObject();
		if ( null === $object ) {
			return;
		}
		$target = $this->unavailableTarget( $object[0], $object[1], $this->context->code(), (string) wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a query string travels as it came; wp_safe_redirect sanitizes the location.
		if ( null !== $target ) {
			if ( ! headers_sent() ) {
				// Bound browser/CDN caching of this 301 so target changes or re-enabling the language take effect promptly.
				header( 'Cache-Control: ' . ( is_user_logged_in() ? 'private, no-cache' : 'public, max-age=300' ) );
			}
			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	/**
	 * The object this request is FOR, when it is one: [id, kind].
	 *
	 * @return array{0:int,1:string}|null
	 */
	private static function requestedObject(): ?array {
		if ( is_singular() ) {
			return array( (int) get_queried_object_id(), PostAbsent::POST );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? array( (int) $term->term_id, PostAbsent::TERM ) : null;
		}
		if ( is_home() ) {
			$page = get_queried_object();
			return $page instanceof \WP_Post ? array( (int) $page->ID, PostAbsent::POST ) : null;
		}
		$listing = ListingPage::onScreen();
		if ( null !== $listing && $listing['id'] > 0 ) {
			return array( $listing['id'], PostAbsent::POST );
		}
		return null;
	}

	/**
	 * Where an offline language's request lands, home-relative (pure, unit-tested).
	 *
	 * @param string      $default_prefix the default language's prefix, '' when the default serves at the root
	 * @param string|null $rel            the source-language path this request arrived with, or null
	 * @param string      $method         HTTP request method, uppercase
	 */
	private static function offlineTarget( string $default_prefix, ?string $rel, string $method ): string {
		$home = '' !== $default_prefix ? $default_prefix . '/' : '';
		if ( null === $rel || '' === $rel || ( 'GET' !== $method && 'HEAD' !== $method ) ) {
			return $home;
		}
		$segments = explode( '/', rtrim( $rel, '/' ) );
		if ( '.well-known' === $segments[0] || str_contains( (string) end( $segments ), '.' ) ) {
			return $home;
		}
		return $home . $rel;
	}

	/**
	 * The REST half of guard(): no redirect for API clients; the request drops back to the SOURCE language, so
	 * every applier short-circuits on Context::isDefault() and /<prefix>/wp-json/… answers what /wp-json/… does.
	 */
	public function guardRest(): void {
		if ( $this->context->isDefault() ) {
			return;
		}
		$code = $this->context->code();
		if ( '' === $code || $this->registry->isLive( $code ) ) {
			return;
		}
		// Registry::default() always yields a language (it synthesizes one from the
		// site locale as a last resort), so this reset always lands on a real source
		// code. Even in the impossible '' case the failure is closed, not open: the
		// TM has no rows for language '' so every string falls back to source.
		$raw_def = $this->registry->default()['code'] ?? '';
		$this->context->set( is_scalar( $raw_def ) ? (string) $raw_def : '' );
	}
}
