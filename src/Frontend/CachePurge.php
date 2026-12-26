<?php
/**
 * The page cache is told, by name, which pages a translation just made stale (L11473): one listener
 * on our purge seams, asked during the request and flushed once at `shutdown` (a REST reply: before it leaves), per post in every
 * language plus its loop pages and archives (L21750); everything, once, for global strings, mixed
 * batches and route changes. Runs before the routes rebuild (priority 5). Every vendor call was read
 * in its own source and is guarded (L26323); unknown caches use the two `*_handled` filters.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;

final class CachePurge {

	/** Before RoutesCollector::onTranslationsChanged (10): the URLs a cache holds are the ones served until now, and the rebuild moves them. */
	public const PRIORITY = 5;

	/**
	 * Elementor's per-document rendered-HTML cache. Its name is the whole contract,
	 * so it is spelled once (`core/base/document.php`, Elementor 4.2.4) and pinned by
	 * the unit test beside the fourteen page-cache names.
	 */
	public const ELEMENTOR_CACHE_META = '_elementor_element_cache';

	/** @var array<int, bool> What each blog asked for and flush() has not emptied: everything… */
	private static array $all_by_blog = array();

	/** @var array<int, array<int, string[]>> …or each blog's post URLs, by blog then post. */
	private static array $urls_by_blog = array();

	private static function blogId(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	}

	/**
	 * The URL of a post in a language, or null when it has none there: zero_lingua_permalink() in
	 * production, which owns the rules. Injected so the table can be exercised without routes.
	 *
	 * @var \Closure(int, string): ?string
	 */
	private readonly \Closure $permalink;

	/**
	 * The archives that list each of these posts, in every language: post id => URLs.
	 *
	 * @var \Closure(int[]): array<int, string[]>
	 */
	private readonly \Closure $archives;

	/**
	 * @param null|\Closure(int, string): ?string             $permalink Defaults to zero_lingua_permalink().
	 * @param null|\Closure(int[]): array<int, string[]> $archives  Defaults to archivesOf().
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly TranslationMemory $tm,
		?\Closure $permalink = null,
		?\Closure $archives = null
	) {
		$this->permalink = $permalink ?? static function ( int $post_id, string $lang ): ?string {
			return function_exists( 'zero_lingua_permalink' ) ? zero_lingua_permalink( $post_id, $lang ) : null;
		};
		$this->archives  = $archives ?? \Closure::fromCallable( array( $this, 'archivesOf' ) );
	}

	public function register(): void {
		add_action( 'zero_lingua/translation_purge', array( $this, 'onTranslationsChanged' ), self::PRIORITY, 2 );
		add_action( 'zero_lingua/routes_changed', array( $this, 'purgeAll' ) );
		// A REST reply leaves before `shutdown`, and LiteSpeed purges by a header of the reply:
		// the panel's and the agent's saves flush here, while the reply can still carry it.
		add_filter(
			'rest_post_dispatch',
			function ( $reply ) {
				self::flushNow( $this->tm );
				return $reply;
			},
			PHP_INT_MAX
		);
	}

	/**
	 * @param mixed $post_ids int[] from TranslationMemory::flushPurge(); empty = a site-global string.
	 * @param mixed $hashes   string[] — the batch's source hashes, asked for their owners.
	 */
	public function onTranslationsChanged( $post_ids, $hashes = array() ): void {
		$bid = self::blogId();
		if ( ! empty( self::$all_by_blog[ $bid ] ) && ! self::elementor() ) {
			return; // everything is owed already: no URL to name, nothing to ask
		}
		$ids = array();
		foreach ( (array) $post_ids as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id > 0 ) {
				$ids[ $id ] = true;
			}
		}
		$hash_list = array_values( array_filter( (array) $hashes, 'is_string' ) );
		if ( empty( $ids ) || \ZeroLingua\Live\LiveTexts::holdsAny( $hash_list ) || ! empty( $this->tm->ownership()->unownedHashes( $hash_list ) ) ) {
			$this->purgeAll();
			return;
		}

		// Every owner's post row and routes in two reads, before urlsFor() asks for them
		// post by post and language by language: otherwise a string many posts carry costs
		// its purge one get_post() and two route reads per post.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_keys( $ids ), false, false );
		}

		// And the pages that print one of them through a query loop (LoopPages): stale
		// as much as the post's own page, and purged with it. A loop in a template, or
		// more pages than a per-URL purge should name, is everything, once — and so is an
		// owner that is a template itself: its text is on every page it is applied to.
		$loop_pages = $this->loopPages( array_keys( $ids ) );
		if ( null === $loop_pages ) {
			$this->purgeAll();
			return;
		}
		if ( array() !== $loop_pages && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $loop_pages, false, false );
		}
		$owners = array_keys( $ids );
		$ids   += array_fill_keys( $loop_pages, true );

		self::purgeElementor( array_keys( $ids ) );
		if ( ! empty( self::$all_by_blog[ $bid ] ) ) {
			return; // the page cache is owed whole; Elementor's documents are ours whoever purges it
		}
		( new \ZeroLingua\Store\Routes() )->primePosts( array_keys( $ids ) );

		// And the archives that list the posts that changed (archivesOf()): the post rides there
		// too. Each URL once, with the first post that lists it, so a category fifty posts share
		// is purged once and not fifty times.
		$archives = ( $this->archives )( $owners );
		$given    = array();

		foreach ( array_keys( $ids ) as $id ) {
			$urls = $this->urlsFor( $id );
			foreach ( (array) ( $archives[ $id ] ?? array() ) as $url ) {
				if ( is_string( $url ) && '' !== $url && ! isset( $given[ $url ] ) && ! in_array( $url, $urls, true ) ) {
					$given[ $url ] = true;
					$urls[]        = $url;
				}
			}
			/**
			 * Whether a listener already purged this post's URLs. Return true and the
			 * built-in table is skipped for this post. Documented in docs/HOOKS.md.
			 *
			 * @param bool     $handled False.
			 * @param int      $post_id The post whose translations changed, or a page whose query loop prints one.
			 * @param string[] $urls    Its URLs in every language it serves — empty for a post nobody can see —
			 *                          and, for a post that changed, the archives that list it (archivesOf()).
			 */
			if ( Hooks::filter( 'zero_lingua/purge_post_handled', false, $id, $urls ) ) {
				continue;
			}
			if ( ! empty( $urls ) ) {
				self::$urls_by_blog[ $bid ][ $id ] = array_values( array_unique( array_merge( self::$urls_by_blog[ $bid ][ $id ] ?? array(), $urls ) ) );
				self::arm();
			}
		}
	}

	/**
	 * THE ONE PURGE OF A PROCESS: what it asked for, emptied — everything once, or each post's
	 * URLs where the plugin purges by URL — and forgotten. Last on `shutdown` (arm()); by hand
	 * where a long process purges as it goes (flushNow()).
	 */
	public static function flush(): void {
		\ZeroLingua\Store\ServingPack::settle(); // A visit after the purge must not store a page from an old pack.
		[ $all_map, $urls_map ] = array( self::$all_by_blog, self::$urls_by_blog );
		self::$all_by_blog      = array();
		self::$urls_by_blog     = array();
		$blogs                  = array_values( array_unique( array_merge( array_keys( $all_map ), array_keys( $urls_map ) ) ) );
		if ( array() === $blogs ) {
			return;
		}
		$current = self::blogId();
		$ms      = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		foreach ( $blogs as $bid ) {
			$all      = ! empty( $all_map[ $bid ] );
			$pending  = $urls_map[ $bid ] ?? array();
			$switched = $ms && $bid > 0 && $bid !== $current;
			if ( $switched ) {
				switch_to_blog( $bid );
			}
			try {
				self::flushOne( $all, $pending );
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Flush one blog's pending purge queue inside that blog's context.
	 *
	 * @param array<int, string[]> $pending
	 */
	private static function flushOne( bool $all, array $pending ): void {
		/**
		 * Whether a listener already purged the whole page cache. Return true and
		 * the built-in table is skipped for this call. Documented in docs/HOOKS.md.
		 *
		 * @param bool $handled False.
		 */
		if ( ( ! $all && array() === $pending ) || ( $all && Hooks::filter( 'zero_lingua/purge_all_handled', false ) ) ) {
			return;
		}
		if ( $all ) {
			self::purgeElementor( null );
		}
		foreach ( self::present() as $plugin ) {
			$by_url = ! $all && isset( $plugin['urls'] ) ? $plugin['urls'] : null;
			$purged = null !== $by_url;
			if ( null !== $by_url ) {
				foreach ( $pending as $id => $urls ) {
					$purged = $by_url( $urls, $id ) && $purged;
				}
			}
			if ( ! $purged ) {
				$plugin['all']();
			}
		}
	}

	/** The memory's changed texts and the purge they ask for, now: a step of a long process (AiQueue::drain()). */
	public static function flushNow( TranslationMemory $tm ): void {
		$tm->purge()->flushPurge();
		self::flush();
	}

	/** flush() last on this process' `shutdown`, once however many purges it asks for. */
	private static function arm(): void {
		if ( ! has_action( 'shutdown', array( self::class, 'flush' ) ) ) {
			add_action( 'shutdown', array( self::class, 'flush' ), PHP_INT_MAX, 0 );
		}
	}

	/**
	 * The pages whose query loop prints one of these posts, or null for «everywhere»: one LoopPages
	 * statement per batch, and none for an unpublished post (asked of the status, not of the type, since
	 * a non-queryable type is still looped). A template-like owner answers null; a synced pattern or Etch
	 * component purges the pages that insert it (LoopPages::using()). Built at purge time only.
	 *
	 * @param int[] $post_ids
	 * @return int[]|null
	 */
	private function loopPages( array $post_ids ): ?array {
		$types  = array();
		$blocks = array();
		foreach ( $post_ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
				if ( in_array( (string) $post->post_type, LoopPages::EVERYWHERE, true ) ) {
					return null;
				}
				if ( LoopPages::SYNCED === (string) $post->post_type ) {
					$blocks[] = (int) $id;   // nobody loops over a pattern: no type to ask for
					continue;
				}
				$types[ (string) $post->post_type ] = true;
			}
		}
		$lookup = new LoopPages();
		$pages  = array() === $types ? array() : $lookup->of( ...array_map( 'strval', array_keys( $types ) ) );
		if ( null === $pages || array() === $blocks ) {
			return $pages;
		}
		$used = $lookup->using( ...$blocks );
		if ( null === $used ) {
			return null;
		}
		$pages = array_values( array_unique( array_merge( $pages, $used ) ) );
		return count( $pages ) > LoopPages::MOST ? null : $pages;
	}

	/**
	 * The archives that list a post, in every language: its type's archive, its public terms', the blog page and
	 * Woo's shop, built over the SOURCE path like the sitemap and the head.
	 *
	 * @param int[] $post_ids
	 * @return array<int, string[]>
	 */
	private function archivesOf( array $post_ids ): array {
		[ $subjects, $langs ] = $this->archiveSubjects( $post_ids );
		if ( array() === $subjects ) {
			return array();
		}
		$terms = array();
		foreach ( $subjects as $list ) {
			foreach ( $list as $subject ) {
				if ( $subject instanceof \WP_Term ) {
					$terms[ $subject->term_id ] = $subject;
				}
			}
		}
		$urls = new LocalizedUrl( $this->registry, new Routes(), new TermRoutes(), new UrlBases() );
		$urls->primeTerms( array_values( $terms ), $langs );

		$built = array();
		$out   = array();
		foreach ( $subjects as $id => $list ) {
			$all = array();
			foreach ( $list as $subject ) {
				$key = $subject instanceof \WP_Term ? 'term:' . $subject->term_id : $subject;
				if ( ! isset( $built[ $key ] ) ) {
					$built[ $key ] = $this->subjectUrls( $subject, $langs, $urls );
				}
				$all = array_merge( $all, $built[ $key ] );
			}
			$out[ $id ] = array_values( array_unique( array_filter( $all ) ) );
		}
		return $out;
	}

	/**
	 * What lists each viewable post, and in which live languages: `type:<type>` or the blog page
	 * (`page:<id>` / `front`), the page serving its archive (ListingPage::ofArchive()), and each term of a
	 * public, queryable taxonomy with its ancestors (include_children). None on plain permalinks.
	 *
	 * @param int[] $post_ids
	 * @return array{0: array<int, array<int, string|\WP_Term>>, 1: array<int, array<string, mixed>>}
	 */
	private function archiveSubjects( array $post_ids ): array {
		$posts = array();
		foreach ( $post_ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof \WP_Post && is_post_publicly_viewable( $post ) ) {
				$posts[ (int) $id ] = $post;
			}
		}
		$permalink_structure = get_option( 'permalink_structure' );
		if ( array() === $posts || '' === ( is_scalar( $permalink_structure ) ? (string) $permalink_structure : '' ) ) {
			return array( array(), array() );
		}
		$langs = $this->registry->live();
		$types = array_values( array_unique( array_map( static fn( \WP_Post $post ): string => (string) $post->post_type, $posts ) ) );
		if ( function_exists( 'update_object_term_cache' ) ) {
			update_object_term_cache( array_keys( $posts ), $types );
		}
		// Each post's terms, the hierarchical ones apart: their ancestors list the post too.
		$terms   = array();
		$nesting = array();
		foreach ( $posts as $id => $post ) {
			foreach ( get_object_taxonomies( (string) $post->post_type, 'objects' ) as $taxonomy ) {
				if ( ! $taxonomy instanceof \WP_Taxonomy || ! $taxonomy->public || ! $taxonomy->publicly_queryable ) {
					continue;
				}
				$of = get_the_terms( $id, $taxonomy->name );
				foreach ( is_array( $of ) ? $of : array() as $term ) {
					if ( $term instanceof \WP_Term ) {
						$terms[ $id ][] = array( $term, (bool) $taxonomy->hierarchical );
						if ( $taxonomy->hierarchical ) {
							$nesting[] = $term;
						}
					}
				}
			}
		}
		TermRoutesCollector::primeAncestors( $nesting );

		$out = array();
		foreach ( $posts as $id => $post ) {
			$type = (string) $post->post_type;
			$list = array();
			if ( 'post' !== $type ) {
				$list[] = 'type:' . $type;
			} elseif ( 'page' !== get_option( 'show_on_front' ) ) {
				$list[] = 'front';
			} else {
				$posts_page = get_option( 'page_for_posts' );
				if ( is_numeric( $posts_page ) && (int) $posts_page > 0 ) {
					$list[] = 'page:' . (int) $posts_page;
				}
			}
			$page = ListingPage::ofArchive( $type );
			if ( $page > 0 ) {
				$list[] = 'page:' . $page;
			}
			$listed = array();
			foreach ( $terms[ $id ] ?? array() as [ $term, $nested ] ) {
				$chain = array( $term );
				foreach ( $nested ? get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) : array() as $ancestor_id ) {
					$ancestor = get_term( (int) $ancestor_id, $term->taxonomy );
					if ( $ancestor instanceof \WP_Term ) {
						$chain[] = $ancestor;
					}
				}
				foreach ( $chain as $one ) {
					if ( ! isset( $listed[ $one->term_id ] ) ) {
						$listed[ $one->term_id ] = true;
						$list[]                  = $one;
					}
				}
			}
			$out[ $id ] = $list;
		}
		return array( $out, $langs );
	}

	/**
	 * One subject's URLs (archiveSubjects()) in every language: a term by forTerm(), the type's
	 * archive by typeArchiveUrls(), the front door by forArchive(), a page by its own urlsFor().
	 *
	 * @param string|\WP_Term                  $subject
	 * @param array<int, array<string, mixed>> $langs
	 * @return string[]
	 */
	private function subjectUrls( $subject, array $langs, LocalizedUrl $urls ): array {
		$out = array();
		if ( $subject instanceof \WP_Term ) {
			foreach ( $langs as $lang ) {
				$out[] = $urls->forTerm( $subject, $lang );
			}
			return $out;
		}
		if ( 'front' === $subject ) {
			foreach ( $langs as $lang ) {
				$out[] = $urls->forArchive( '', $lang );
			}
			return $out;
		}
		if ( str_starts_with( $subject, 'page:' ) ) {
			return $this->urlsFor( (int) substr( $subject, 5 ) );
		}
		return str_starts_with( $subject, 'type:' ) ? self::typeArchiveUrls( substr( $subject, 5 ), $langs, $urls ) : array();
	}

	/**
	 * A post type's archive in every language, or none for a type without one.
	 *
	 * @param array<int, array<string, mixed>> $langs
	 * @return string[]
	 */
	private static function typeArchiveUrls( string $type, array $langs, LocalizedUrl $urls ): array {
		$source = LinkLocalizer::sourceArchiveLink( $type );
		if ( '' === $source ) {
			return array();
		}
		$rel   = HomeUrl::relativeTo( (string) wp_parse_url( $source, PHP_URL_PATH ), HomeUrl::path() );
		$kinds = array( UrlBases::FRONT, UrlBases::archiveKind( $type ) );
		$out   = array();
		foreach ( $langs as $lang ) {
			$out[] = $urls->forArchive( $rel, $lang, $kinds );
		}
		return $out;
	}

	/** Every page, at the end of the process (flush()): it wins over any URL asked for. */
	public function purgeAll(): void {
		$bid                         = self::blogId();
		self::$all_by_blog[ $bid ]   = true;
		unset( self::$urls_by_blog[ $bid ] );
		self::arm();
	}

	/**
	 * Elementor's document cache (`_elementor_element_cache`): rendered HTML per post, not invalidated by a meta
	 * write, so it defeats every rung-4 seam (the source alt is baked in).
	 *
	 * @param int[]|null $post_ids Null purges every document's cache.
	 */
	private static function purgeElementor( ?array $post_ids ): void {
		if ( ! self::elementor() ) {
			return;
		}
		if ( null === $post_ids ) {
			delete_post_meta_by_key( self::ELEMENTOR_CACHE_META );
			return;
		}
		foreach ( $post_ids as $post_id ) {
			delete_post_meta( (int) $post_id, self::ELEMENTOR_CACHE_META );
		}
	}

	/** Is Elementor on this site (its document cache is post meta: purgeElementor())? */
	private static function elementor(): bool {
		return defined( 'ELEMENTOR_VERSION' ) || did_action( 'elementor/loaded' );
	}

	/**
	 * The URLs a post serves, in every language — what the SEO head advertises as
	 * alternates: the source permalink and the translated permalink per enabled
	 * language (null for a language that is not live, for the default language
	 * unless it is prefixed — see the constructor). Empty for a post that is not
	 * publicly viewable: no cache holds it.
	 *
	 * @return string[]
	 */
	public function urlsFor( int $post_id ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return array();
		}
		$urls   = array();
		$source = LinkLocalizer::sourcePermalink( $post_id );
		if ( '' !== $source ) {
			$urls[] = $source;
		}
		foreach ( $this->registry->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$url  = ( $this->permalink )( $post_id, $code );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * @return array<string, array{all: callable(): void, urls?: callable(string[], int): bool}>
	 */
	private static function present(): array {
		$out = array();
		foreach ( self::table() as $slug => $plugin ) {
			if ( ! $plugin['present']() ) {
				continue;
			}
			unset( $plugin['present'] );
			$out[ $slug ] = $plugin;
		}
		if ( ! isset( $out['cloudflare'] ) ) {
			self::sayCloudflareUnreachable();
		}
		return $out;
	}

	/**
	 * The Cloudflare plugin is loaded (its CLOUDFLARE_PLUGIN_DIR, cloudflare.php) and its hooks object is found
	 * neither as a global nor on its hooks (cloudflareHooks()): a release that registers it some other way.
	 */
	private static function sayCloudflareUnreachable(): void {
		static $said = false;
		if ( $said || ! defined( 'CLOUDFLARE_PLUGIN_DIR' ) || ! ( defined( 'WP_CLI' ) && WP_CLI ) || ! class_exists( 'WP_CLI' ) || ! method_exists( 'WP_CLI', 'warning' ) ) {
			return;
		}
		$said = true;
		\WP_CLI::warning( 'Zerø Lingua: the Cloudflare plugin is active, but its purge cannot be reached from WP-CLI — Cloudflare (APO included) was not purged. Purge it from its settings page, or from wp-admin.' );
	}

	/** A global holding an object that answers $method — the shape WP Fastest Cache and Cloudflare expose. */
	private static function globalObject( string $name, string $method ): ?object {
		$value = $GLOBALS[ $name ] ?? null;
		return is_object( $value ) && method_exists( $value, $method ) ? $value : null;
	}

	/**
	 * The Cloudflare plugin's hooks object: `$cloudflareHooks`, or where WP-CLI made that a local (it
	 * loads WordPress inside a method), the object its loader registered on `transition_post_status`
	 * (L22463). Recognised by its two purge methods, not its class, which was renamed between releases.
	 */
	private static function cloudflareHooks(): ?object {
		$hooks = self::globalObject( 'cloudflareHooks', 'purgeCacheEverything' );
		if ( null !== $hooks ) {
			return $hooks;
		}
		foreach ( array( 'transition_post_status', 'init' ) as $name ) {
			$registered = $GLOBALS['wp_filter'][ $name ] ?? null;
			if ( ! $registered instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $registered->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$object = is_array( $callback['function'] ?? null ) ? ( $callback['function'][0] ?? null ) : null;
					if ( is_object( $object ) && method_exists( $object, 'purgeCacheEverything' ) && method_exists( $object, 'purgeCacheByRelevantURLs' ) ) {
						return $object;
					}
				}
			}
		}
		return null;
	}

	/** Kinsta's purge object: `$kinsta_cache` is the MU plugin's root, its `kinsta_cache_purge` property the purger. */
	private static function kinstaPurger(): ?object {
		$root = $GLOBALS['kinsta_cache'] ?? null;
		if ( ! is_object( $root ) || ! isset( $root->kinsta_cache_purge ) || ! is_object( $root->kinsta_cache_purge ) ) {
			return null;
		}
		return $root->kinsta_cache_purge;
	}

	/**
	 * The table.
	 *
	 * @return array<string, array{present: callable(): bool, all: callable(): void, urls?: callable(string[], int): bool}>
	 */
	private static function table(): array {
		return array(
			'flyingpress'          => array(
				'present' => static fn(): bool => class_exists( '\FlyingPress\Purge' ),
				'all'     => static function (): void {
					if ( method_exists( '\FlyingPress\Purge', 'purge_pages' ) ) {
						\FlyingPress\Purge::purge_pages();
					} elseif ( method_exists( '\FlyingPress\Purge', 'purge_everything' ) ) {
						\FlyingPress\Purge::purge_everything();
					}
				},
				'urls'    => static function ( array $urls ): bool {
					if ( ! method_exists( '\FlyingPress\Purge', 'purge_urls' ) ) {
						return false;
					}
					\FlyingPress\Purge::purge_urls( $urls );
					return true;
				},
			),
			'wp-rocket'            => array(
				'present' => static fn(): bool => function_exists( 'rocket_clean_domain' ),
				'all'     => static function (): void {
					rocket_clean_domain();
				},
				'urls'    => static function ( array $urls ): bool {
					if ( ! function_exists( 'rocket_clean_files' ) ) {
						return false;
					}
					rocket_clean_files( $urls );
					return true;
				},
			),
			'litespeed-cache'      => array(
				'present' => static fn(): bool => defined( 'LSCWP_V' ),
				'all'     => static function (): void {
					do_action( 'litespeed_purge_all' );
				},
				'urls'    => static function ( array $urls ): bool {
					foreach ( $urls as $url ) {
						do_action( 'litespeed_purge_url', $url );
					}
					return true;
				},
			),
			'w3-total-cache'       => array(
				'present' => static fn(): bool => function_exists( 'w3tc_flush_all' ),
				'all'     => static function (): void {
					w3tc_flush_all();
				},
				'urls'    => static function ( array $urls ): bool {
					if ( ! function_exists( 'w3tc_flush_url' ) ) {
						return false;
					}
					foreach ( $urls as $url ) {
						w3tc_flush_url( $url );
					}
					return true;
				},
			),
			'wp-super-cache'       => array(
				'present' => static fn(): bool => function_exists( 'wp_cache_clear_cache' ),
				'all'     => static function (): void {
					wp_cache_clear_cache();
				},
				'urls'    => static function ( array $urls ): bool {
					if ( ! function_exists( 'wpsc_delete_url_cache' ) ) {
						return false;
					}
					foreach ( $urls as $url ) {
						wpsc_delete_url_cache( $url );
					}
					return true;
				},
			),
			'cache-enabler'        => array(
				'present' => static fn(): bool => class_exists( 'Cache_Enabler' ),
				'all'     => static function (): void {
					if ( method_exists( 'Cache_Enabler', 'clear_site_cache' ) ) {
						\Cache_Enabler::clear_site_cache();
					} elseif ( method_exists( 'Cache_Enabler', 'clear_complete_cache' ) ) {
						\Cache_Enabler::clear_complete_cache();
					}
				},
				'urls'    => static function ( array $urls ): bool {
					if ( ! method_exists( 'Cache_Enabler', 'clear_page_cache_by_url' ) ) {
						return false;
					}
					foreach ( $urls as $url ) {
						\Cache_Enabler::clear_page_cache_by_url( $url );
					}
					return true;
				},
			),
			'nginx-helper'         => array(
				'present' => static fn(): bool => class_exists( 'Nginx_Helper' ),
				'all'     => static function (): void {
					do_action( 'rt_nginx_helper_purge_all' );
				},
				'urls'    => static function ( array $urls ): bool {
					$purger = self::globalObject( 'nginx_purger', 'purge_url' );
					if ( null === $purger || ! method_exists( $purger, 'purge_url' ) ) {
						return false;
					}
					foreach ( $urls as $url ) {
						$purger->purge_url( $url );
					}
					return true;
				},
			),
			'sg-cachepress'        => array(
				'present' => static fn(): bool => function_exists( 'sg_cachepress_purge_cache' ),
				'all'     => static function (): void {
					if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
						sg_cachepress_purge_everything();
					} else {
						sg_cachepress_purge_cache();
					}
				},
				'urls'    => static function ( array $urls ): bool {
					foreach ( $urls as $url ) {
						sg_cachepress_purge_cache( $url );
					}
					return true;
				},
			),
			'wp-fastest-cache'     => array(
				'present' => static fn(): bool => null !== self::globalObject( 'wp_fastest_cache', 'deleteCache' ),
				'all'     => static function (): void {
					$wpfc = self::globalObject( 'wp_fastest_cache', 'deleteCache' );
					if ( null !== $wpfc && method_exists( $wpfc, 'deleteCache' ) ) {
						$wpfc->deleteCache();
					}
				},
			),
			'breeze'               => array(
				'present' => static fn(): bool => class_exists( 'Breeze_PurgeCache' ),
				'all'     => static function (): void {
					if ( has_action( 'breeze_clear_all_cache' ) ) {
						do_action( 'breeze_clear_all_cache' );
					} elseif ( method_exists( 'Breeze_PurgeCache', 'breeze_cache_flush' ) ) {
						\Breeze_PurgeCache::breeze_cache_flush();
					}
				},
			),
			'hummingbird'          => array(
				'present' => static fn(): bool => class_exists( '\Hummingbird\WP_Hummingbird' ),
				'all'     => static function (): void {
					do_action( 'wphb_clear_page_cache' );
				},
			),
			'kinsta'               => array(
				'present' => static fn(): bool => null !== self::kinstaPurger(),
				'all'     => static function (): void {
					$purger = self::kinstaPurger();
					if ( null === $purger ) {
						return;
					}
					if ( method_exists( $purger, 'purge_complete_site_cache' ) ) {
						$purger->purge_complete_site_cache();
					} elseif ( method_exists( $purger, 'purge_complete_caches' ) ) {
						$purger->purge_complete_caches();
					}
				},
			),
			'wpengine'             => array(
				'present' => static fn(): bool => class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ),
				'all'     => static function (): void {
					\WpeCommon::purge_varnish_cache();
				},
			),
			'cloudflare'           => array(
				'present' => static fn(): bool => null !== self::cloudflareHooks(),
				'all'     => static function (): void {
					$hooks = self::cloudflareHooks();
					if ( null !== $hooks && method_exists( $hooks, 'purgeCacheEverything' ) ) {
						$hooks->purgeCacheEverything();
					}
				},
				'urls'    => static function ( array $urls, int $post_id ): bool {
					$hooks = self::cloudflareHooks();
					if ( null === $hooks || ! method_exists( $hooks, 'purgeCacheByRelevantURLs' ) ) {
						return false;
					}
					// The plugin computes the post's related URLs (permalink, home, feeds,
					// archives) and offers the list to this filter before purging; our
					// translated URLs ride on it, so one API call covers every language.
					$ours = static function ( $list ) use ( $urls ): array {
						return array_merge( is_array( $list ) ? $list : array(), $urls );
					};
					add_filter( 'cloudflare_purge_by_url', $ours );
					$hooks->purgeCacheByRelevantURLs( array( $post_id ) );
					remove_filter( 'cloudflare_purge_by_url', $ours );
					return true;
				},
			),
		);
	}
}
