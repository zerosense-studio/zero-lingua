<?php
/**
 * Internal-link localization: WP-generated permalinks rewritten to the current language's URL (the default too
 * in prefixed-default mode), with translated slugs from the routes table.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Context;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;

final class LinkLocalizer {

	private static int $suspended = 0;

	public function __construct(
		private readonly Context $context,
		private readonly Routes $routes,
		private readonly TermRoutes $term_routes,
		private readonly LocalizedUrl $urls,
		private readonly ?Availability $availability = null
	) {}

	public function register(): void {
		add_action( 'wp', array( $this, 'preloadRoutes' ), 1 );
		// REST never fires `wp`, yet REST responses embed permalinks: preload here too so
		// each embedded link is a memo hit, not a cold pathFor() miss.
		add_action( 'rest_api_init', array( $this, 'preloadRoutes' ) );
		add_filter( 'page_link', array( $this, 'localize' ), 10, 2 );
		add_filter( 'post_link', array( $this, 'localize' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'localize' ), 10, 2 );
		add_filter( 'term_link', array( $this, 'localizeTerm' ), 10, 2 );
		// Every other archive URL, or such a link exits the language. One method per shape,
		// because each names its KIND (UrlBases): a post type archive and a taxonomy at the
		// same segment may translate it differently.
		add_filter( 'post_type_archive_link', array( $this, 'localizeTypeArchive' ), 10, 2 );
		foreach ( array( 'year_link', 'month_link', 'day_link' ) as $filter ) {
			add_filter( $filter, array( $this, 'localizeDateArchive' ) );
		}
		add_filter( 'author_link', array( $this, 'localizeAuthorArchive' ) );
		add_filter( 'search_link', array( $this, 'localizeSearchLink' ) );
		// The head's feed links (`/feed/`, `/comments/feed/`): the served language has its own feed.
		add_filter( 'feed_link', array( $this, 'localizeFeed' ) );
	}

	/**
	 * Warm the current-language post route set in one query before any link is rendered,
	 * so every localize()/hreflang/switcher lookup is a memo hit.
	 */
	public function preloadRoutes(): void {
		if ( ! $this->context->localizingLinks() ) {
			return;
		}
		// A prefixed default preloads too: its (empty) set marks the language complete,
		// so pathFor() answers null from the memo and the rebase branch runs.
		$raw_code = $this->context->current()['code'] ?? '';
		$code     = is_scalar( $raw_code ) ? (string) $raw_code : '';
		$current = function_exists( 'get_queried_object_id' ) && function_exists( 'is_singular' ) && ( is_singular() || ( function_exists( 'is_home' ) && is_home() ) ) ? (int) get_queried_object_id() : 0;
		$this->routes->preload( $code, $current );
		if ( null !== $this->availability && $this->availability->restricts() ) {
			$this->availability->preload();
		}
		// PAST Routes::PRELOAD_CAP the preload holds only a slice, so the posts each query
		// hands back are primed in one statement per query (Routes::primeMissing()) instead
		// of one read per linked post. A post linked only from content keeps its own read.
		$truncated = $this->routes->truncated( $code );
		if ( ( ! $truncated || $this->priming ) && $this->expecting ) {
			return;
		}
		$shop    = ListingPage::ofArchive( 'product' );
		$queried = (array) ( $GLOBALS['wp_query']->posts ?? array() );
		if ( $shop > 0 ) {
			$queried[] = $shop;
		}
		if ( $truncated && ! $this->priming ) {
			$this->priming = true;
			$this->primeListed( $queried );
			add_filter( 'the_posts', array( $this, 'primeListed' ), PHP_INT_MAX );
		}
		// Term routes are NOT warmed here (TermRoutes::pathFor() preloads on first miss). Only
		// queried posts are noted, for no query, so a miss past the cap asks all their terms at once.
		if ( ! $this->expecting ) {
			$this->expecting = true;
			$this->expectTerms( $queried );
			add_filter( 'the_posts', array( $this, 'expectTerms' ), PHP_INT_MAX );
		}
	}

	/** Whether the_posts is noting posts for the term routes this request (preloadRoutes()). */
	private bool $expecting = false;

	/** @var int[] the posts listed since the last term link: their terms are read at once for serves(). */
	private array $listed = array();

	/**
	 * `the_posts` of a view that localizes links: the posts a query hands back, noted for the
	 * term routes and read at once for serves() (no query on a site that restricted nothing).
	 *
	 * @param mixed $posts
	 * @return mixed
	 */
	public function expectTerms( $posts ) {
		if ( is_array( $posts ) && array() !== $posts ) {
			$ids = array_map( static fn( $post ): int => $post instanceof \WP_Post ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 ), $posts );
			$this->term_routes->expectPosts( $ids );
			if ( null !== $this->availability && $this->availability->restricts() ) {
				$this->availability->prime( PostAbsent::POST, $ids );
				$this->listed = array_slice( array_merge( $this->listed, $ids ), 0, Routes::PRELOAD_CAP );
			}
		}
		return $posts;
	}

	/** Whether the_posts is priming routes this request (preloadRoutes()). */
	private bool $priming = false;

	/**
	 * `the_posts`, only while the language's preload is truncated: the routes of the posts
	 * a query hands back, in one read, capped at a preload's worth.
	 *
	 * @param mixed $posts
	 * @return mixed
	 */
	public function primeListed( $posts ) {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			$id = $post instanceof \WP_Post ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}
		if ( array() !== $ids ) {
			$raw_code = $this->context->current()['code'] ?? '';
			$this->routes->primeMissing( array_slice( array_keys( $ids ), 0, Routes::PRELOAD_CAP ), is_scalar( $raw_code ) ? (string) $raw_code : '' );
		}
		return $posts;
	}

	/**
	 * Permalink without our localization (for hreflang/sitemap/switcher/router). Parks the HOME filter
	 * too, load-bearing: core returns home_url('/') verbatim for a static front page, which would be the
	 * current language's home. The two suspensions stay separate flags (a sitemap parks only one).
	 */
	public static function sourcePermalink( int $post_id ): string {
		return self::source( static fn() => get_permalink( $post_id ) );
	}

	/**
	 * The SOURCE-language archive URL of a post type, or '' when it has none, read like
	 * sourcePermalink(). For the sitemap, which runs on a request that HAS a language and
	 * must not let it into the path it hands LocalizedUrl::forArchive().
	 */
	public static function sourceArchiveLink( string $post_type ): string {
		return self::source( static fn() => get_post_type_archive_link( $post_type ) );
	}

	/**
	 * $read with this localizer and the home shim parked. A counter restored in `finally`,
	 * so nested reads and throws can never leave links unlocalized for the rest of the request.
	 *
	 * @param callable():(string|false) $read
	 */
	private static function source( callable $read ): string {
		++self::$suspended;
		HomeUrl::suspend();
		try {
			$url = $read();
		} finally {
			HomeUrl::resume();
			--self::$suspended;
		}
		return $url ? (string) $url : '';
	}

	/**
	 * @param string             $url
	 * @param int|\WP_Post|mixed $post
	 * @return string
	 */
	public function localize( $url, $post ) {
		if ( self::$suspended > 0 || ! $this->context->localizingLinks() || ! is_string( $url ) ) {
			return $url;
		}
		$post_id = $post instanceof \WP_Post ? $post->ID : ( is_numeric( $post ) ? (int) $post : 0 );
		if ( ! $post_id ) {
			return $url;
		}
		$lang = (array) $this->context->current();
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		// Not in this language: where the 301 would send it (DECISIONS L24967).
		$away = $this->availability?->unavailableTarget( $post_id, PostAbsent::POST, $code );
		if ( null !== $away ) {
			return $away;
		}
		$host = HostMap::hasAny() ? HostMap::hostFor( $code ) : null;
		$home = HomeUrl::root();
		if ( null !== $host ) {
			if ( HostMap::authorityOfUrl( $url ) === $host && HostMap::authorityOfUrl( $home ) !== $host ) {
				return $url;
			}
			return $this->urls->forPost( $post_id, $lang, $url );
		}
		// Re-entry guard at a segment boundary: a permalink fed back through the filter
		// must not collect a second prefix via forPost()'s rebase branch.
		$prefix = Registry::prefixOf( $lang );
		if ( '' !== $prefix && str_starts_with( $url, $home ) ) {
			$rest = ltrim( substr( $url, strlen( $home ) ), '/' );
			if ( $rest === $prefix || str_starts_with( $rest, $prefix . '/' ) ) {
				return $url;
			}
		}
		return $this->urls->forPost( $post_id, $lang, $url );
	}

	/**
	 * Localize a taxonomy term link: translated base + translated term path from the term routes; falls back to
	 * the base-mapped source path when the term has no route row yet.
	 *
	 * @param string|mixed        $url
	 * @param \WP_Term|mixed|null $term
	 * @return string|mixed
	 */
	public function localizeTerm( $url, $term = null ) {
		if ( self::$suspended > 0 || ! $this->context->localizingLinks() || ! is_string( $url ) ) {
			return $url;
		}
		$lang = (array) $this->context->current();
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		$rel  = $this->relativeToLocalize( $url, $lang, $code );
		if ( null === $rel ) {
			return $url;
		}
		if ( $term instanceof \WP_Term && array() !== $this->listed && $this->availability?->restricts() ) {
			$this->availability->prime( PostAbsent::TERM, array_merge( TermRoutes::termsOf( $this->listed ), array( (int) $term->term_id ) ) );
			$this->listed = array();
		}
		$away = $term instanceof \WP_Term ? $this->availability?->unavailableTarget( (int) $term->term_id, PostAbsent::TERM, $code ) : null;
		if ( null !== $away ) {
			return $away;
		}
		// The branch TEST stays here: a $term that is not a real WP_Term (the filter allows
		// it) must fall through to the path-shaped fallback, which localizes what it was
		// HANDED. When the row exists, forTerm() re-derives the lookup from its memo.
		if ( $term instanceof \WP_Term && null !== $this->term_routes->pathFor( $term->term_id, $code ) ) {
			return $this->urls->forTerm( $term, $lang );
		}
		$kinds = $term instanceof \WP_Term ? array( UrlBases::FRONT, UrlBases::taxKind( (string) $term->taxonomy ) ) : array();
		return $this->urls->forContentPath( $rel, $lang, $kinds );
	}

	/**
	 * @param string|mixed $url
	 * @param string|mixed $post_type
	 * @return string|mixed
	 */
	public function localizeTypeArchive( $url, $post_type = '' ) {
		if ( self::$suspended > 0 || ! $this->context->localizingLinks() || ! is_string( $url ) ) {
			return $url;
		}
		$type = is_string( $post_type ) ? $post_type : '';
		if ( '' !== $type ) {
			$page = ListingPage::ofArchive( $type );
			if ( $page > 0 ) {
				return $this->localize( $url, $page );
			}
		}
		return $this->localizeArchive( $url, '' !== $type ? array( UrlBases::FRONT, UrlBases::archiveKind( $type ) ) : array() );
	}

	/**
	 * @param string|mixed $url
	 * @return string|mixed
	 */
	public function localizeDateArchive( $url ) {
		return $this->localizeArchive( $url, array( UrlBases::FRONT ) );
	}

	/**
	 * @param string|mixed $url
	 * @return string|mixed
	 */
	public function localizeAuthorArchive( $url ) {
		return $this->localizeArchive( $url, array( UrlBases::FRONT, UrlBases::AUTHOR ) );
	}

	/**
	 * Core's search permastruct is `root + search_base`, no front.
	 *
	 * @param string|mixed $url
	 * @return string|mixed
	 */
	public function localizeSearchLink( $url ) {
		return $this->localizeArchive( $url, array( UrlBases::SEARCH ) );
	}

	/**
	 * @param string|mixed $url
	 * @return string|mixed
	 */
	public function localizeFeed( $url ) {
		return $this->localizeArchive( $url );
	}

	/**
	 * Localize a non-term archive URL (CPT archive, date, author, search): re-entry guard here, assembly in
	 * LocalizedUrl::forArchive(), which owns the every-base walk and its rationale.
	 *
	 * @param string|mixed $url
	 * @param string[]     $kinds what the archive is, when the caller knows (see UrlBases)
	 * @return string|mixed
	 */
	public function localizeArchive( $url, array $kinds = array() ) {
		if ( self::$suspended > 0 || ! $this->context->localizingLinks() || ! is_string( $url ) ) {
			return $url;
		}
		$lang = (array) $this->context->current();
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		$rel  = $this->relativeToLocalize( $url, $lang, $code );
		return null === $rel ? $url : $this->urls->forArchive( $rel, $lang, $kinds );
	}

	/** @param array<string,mixed> $lang */
	private function relativeToLocalize( string $url, array $lang, string $code ): ?string {
		$host   = HostMap::hasAny() ? HostMap::hostFor( $code ) : null;
		$prefix = Registry::prefixOf( $lang );
		$home   = HomeUrl::root();
		if ( ( null === $host && '' === $prefix ) || ! str_starts_with( $url, $home ) ) {
			return null;
		}
		$rel = trim( substr( $url, strlen( $home ) ), '/' );
		if ( null !== $host ? ( HostMap::authorityOfUrl( $url ) === $host && HostMap::authorityOfUrl( $home ) !== $host ) : ( $rel === $prefix || str_starts_with( $rel, $prefix . '/' ) ) ) {
			return null;
		}
		return $rel;
	}
}
