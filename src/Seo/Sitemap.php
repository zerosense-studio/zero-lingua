<?php
/**
 * Multilingual XML sitemap at /zero-lingua-sitemap.xml with xhtml:link alternates (core's cannot express
 * hreflang).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seo;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Routing\HostMap;
use ZeroLingua\Routing\ListingPage;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Routes;

final class Sitemap {

	/** The file robots.txt advertises: a public URL crawlers already know, so it never moves. */
	private const PATH = 'zero-lingua-sitemap.xml';

	/** Page N lives at PAGE_PREFIX . N . '.xml' — beside the root, never under a language prefix. */
	private const PAGE_PREFIX = 'zero-lingua-sitemap-';

	/**
	 * The STATE: the stamp every cached page must carry, and the counts that page the
	 * sitemap. Every bust (save_post, a language, a route, a noindex meta, the x-default
	 * setting through purge()) drops this row; a row of another shape reads as a miss.
	 */
	private const CACHE = Persisted::SITEMAP_XML;

	/** One cached file per page, under this stem + the page number, valid only under the state's stamp. */
	private const PAGE_CACHE = Persisted::SITEMAP_PAGE;

	private const TTL = HOUR_IN_SECONDS;

	/**
	 * <url> entries per file. Core's own sitemaps use 2,000; ours are heavier per entry
	 * because each carries the whole alternate cluster (~0.5 KB with three languages),
	 * so 1,000 keeps a file under Memcached's 1 MB item limit up to about six languages.
	 */
	private const MAX_URLS = 1000;

	public function __construct(
		private readonly Registry $registry,
		private readonly Routes $routes,
		private readonly LocalizedUrl $urls,
		private readonly ?Availability $availability = null
	) {}

	public function register( bool $front = false ): void {
		add_action( 'init', array( self::class, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( (array) $v, array( 'zl_sitemap', 'zl_sitemap_page' ) ) );
		// Priority 1, to get in front of core's redirect_canonical (10): with the rewrite
		// rule missing from the stored rules (see requested()), core treats the request as
		// a page, adds a trailing slash and 301s — crawlers pay two requests and index a URL
		// we never published. On a healthy install this is one string comparison.
		add_action( 'template_redirect', array( $this, 'maybeRender' ), 1 );
		add_filter( 'robots_txt', array( $this, 'robots' ) );
		if ( $front ) {
			return; // Cache-bust listeners fire only on writes, never on a front-end read.
		}
		// The sitemap is a public, unauthenticated URL that walks every published
		// post × language. Cache the rendered XML and bust it on the events that
		// change its contents, so it can't be hammered into a query storm.
		add_action( 'save_post', array( $this, 'onSave' ) );
		add_action( 'deleted_post', array( $this, 'flush' ) );
		add_action( 'zero_lingua/languages_changed', array( $this, 'flush' ) );
		add_action( 'zero_lingua/translation_purge', array( $this, 'flush' ) );
		add_action( 'zero_lingua/routes_changed', array( $this, 'flush' ) );
		// A term archive's address or existence: its routes, an edit, a delete. A term
		// gaining or losing its posts is a post's save_post / deleted_post, above.
		add_action( 'zero_lingua/term_routes_changed', array( $this, 'flush' ) );
		add_action( 'edited_term', array( $this, 'flush' ) );
		add_action( 'delete_term', array( $this, 'flush' ) );
		// A noindex flip written straight to meta (WP-CLI, an importer, a bulk
		// `update_post_meta()`) never reaches `save_post`. Scoped to each `SeoPlugin`
		// descriptor's noindex key (`noindexMetaKeyMap()`), so an unrelated meta write costs
		// one array lookup. Terms too: Slim SEO keeps a term's noindex under the same key.
		foreach ( array( 'post', 'term' ) as $object ) {
			foreach ( array( 'added', 'updated', 'deleted' ) as $verb ) {
				add_action( "{$verb}_{$object}_meta", array( $this, 'maybeFlushOnNoindexMeta' ), 10, 3 );
			}
		}
		// …and the two switches that make a whole slice of the site noindex at once
		// (Seo\Indexable): Settings → Reading's «Discourage search engines», and an SEO
		// plugin's noindex or sitemap inclusion per type. One option row each.
		$options = array( 'blog_public', \ZeroLingua\Core\Persisted::SITE_OPTIONS );
		foreach ( SeoPlugin::all() as $plugin ) {
			$options = array_merge( $options, array_filter( array( $plugin->typeNoindexOption ) ), $plugin->sitemapOptions );
		}
		foreach ( array_unique( $options ) as $option ) {
			add_action( 'add_option_' . $option, array( $this, 'flush' ) );
			add_action( 'update_option_' . $option, array( $this, 'flush' ) );
		}
	}

	public function flush(): void {
		self::purge();
	}

	/**
	 * A save, minus the ones that move nothing the sitemap lists: an autosave or a revision
	 * fires save_post every minute while somebody edits (audit 03-10).
	 */
	public function onSave( int $post_id ): void {
		if ( ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			self::purge();
		}
	}

	/**
	 * Busts the cache on a write to the one meta key a descriptor's noindex reads; every
	 * other key returns at once (see register()). Only the key decides.
	 *
	 * @param mixed  $meta_id  Unused; the hook's own id argument (an array on delete).
	 * @param int    $post_id  Unused; kept for the accepted_args=3 arity.
	 * @param string $meta_key
	 */
	public function maybeFlushOnNoindexMeta( $meta_id, $post_id, $meta_key ): void {
		if ( isset( self::noindexMetaKeyMap()[ $meta_key ] ) ) {
			self::purge();
		}
	}

	/**
	 * Every `SeoPlugin` descriptor's `noindexMetaKey`, as a lookup set — built once per process (the descriptors
	 * themselves are static literals, per `SeoPlugin::all()`'s own memoization) rather than on every meta write.
	 *
	 * @return array<string,true>
	 */
	private static function noindexMetaKeyMap(): array {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			foreach ( SeoPlugin::all() as $plugin ) {
				$map[ $plugin->noindexMetaKey ] = true;
			}
		}
		return $map;
	}

	/**
	 * Drops the cached sitemap. Static for callers without an instance (Settings, on an
	 * x-default change). One delete: dropping the state drops its stamp, so every page
	 * cached under another stamp is rebuilt when asked (render()).
	 */
	public static function purge(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * Static so Activator can register the rules BEFORE its activation flush —
	 * otherwise the flush bakes a rules set without the sitemap and the URL 404s
	 * (while robots.txt advertises it) until some unrelated flush happens.
	 *
	 * Stored rules that lack one of these still answer: requested() matches the paths
	 * directly, without a flush.
	 */
	public static function rewrite(): void {
		add_rewrite_rule( '^' . preg_quote( self::PATH, '/' ) . '$', 'index.php?zl_sitemap=1', 'top' );
		add_rewrite_rule( '^' . preg_quote( self::PAGE_PREFIX, '/' ) . '([1-9][0-9]{0,5})\.xml$', 'index.php?zl_sitemap=1&zl_sitemap_page=$matches[1]', 'top' );
	}

	/**
	 * The sitemap's address — the one robots.txt advertises, and Settings → URLs & SEO shows —
	 * or '' while the site asks search engines away (Settings → Reading): there is no sitemap
	 * then (render()), as with core's.
	 */
	public static function url(): string {
		return Indexable::sitePublic() ? HostMap::canonicalRoot() . self::PATH : '';
	}

	/**
	 * @param string $output
	 * @return string
	 */
	public function robots( $output ) {
		// Reads the raw root on purpose: robots.txt is one language-neutral file, and the
		// sitemap lists every language (a `/de/` sitemap URL answers nothing). None while
		// there is no sitemap (url()).
		$url = self::url();
		return '' === $url ? $output : $output . "\nSitemap: " . $url . "\n";
	}

	/** Which sitemap file this request is for: 0 root, N page, null not the sitemap. */
	private static function requested(): ?int {
		if ( get_query_var( 'zl_sitemap' ) ) {
			// An array (`?zl_sitemap_page[]=2`) or junk is the root, never a warning:
			// only a whole positive number names a page.
			$page = get_query_var( 'zl_sitemap_page' );
			return is_scalar( $page ) && 1 === preg_match( '/^[1-9][0-9]{0,5}$/', (string) $page ) ? (int) $page : 0;
		}
		// The path WordPress parsed: the Router's rewrite when a language prefix was
		// routed (REQUEST_URI itself has been handed back to the visitor's URL by now —
		// Router::restoreRequestUri()), else the request as it arrived.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- raw REQUEST_URI is only parsed for its path.
		$req_uri   = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
		$rewritten = Router::rewrittenPath();
		$raw       = $rewritten ?? $req_uri;
		if ( ! str_contains( $raw, 'zero-lingua-sitemap' ) ) {
			return null;
		}
		$path = trim( null !== $rewritten ? $rewritten : (string) wp_parse_url( $req_uri, PHP_URL_PATH ), '/' );
		$home = HomeUrl::path();
		// A path outside the install directory answers null, never passes unstripped
		// (relativeTo() would hand it back unchanged).
		if ( '' !== $home && $path !== $home && ! str_starts_with( $path, $home . '/' ) ) {
			return null;
		}
		return self::pageOfPath( HomeUrl::relativeTo( $path, $home ) );
	}

	public function maybeRender(): void {
		$page = self::requested();
		if ( null === $page ) {
			return;
		}
		$xml = $this->render( $page );
		if ( null === $xml ) {
			// A page past the last one (the sitemap shrank, or somebody guessed), or a site
			// that asks search engines away. Answered the way core's own sitemaps answer an
			// empty page — a real 404 through the theme, never an empty <urlset>.
			global $wp_query;
			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->set_404();
			}
			status_header( 404 );
			nocache_headers();
			return;
		}
		// The path fallback can arrive here on a request WordPress already resolved as a
		// 404 (no rule matched, handle_404() ran). Valid XML under a 404 tells every crawler
		// the file is not there. When the rule DID match this is a no-op.
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url used per node during buildPage() / index().
		exit;
	}

	/**
	 * The XML for one sitemap file — 0 is the root — or null when that page does not
	 * exist. Pages come from their own cache when it carries the current stamp.
	 */
	private function render( int $page ): ?string {
		// A site that asks search engines away (Settings → Reading) has no sitemap: a 404,
		// as core's own answers then, never an empty <urlset>.
		if ( ! Indexable::sitePublic() ) {
			return null;
		}
		$state = $this->state();
		$pages = self::pageCount( $state['posts'] + count( $state['archives'] ) + $state['terms'], $state['per_page'] );
		if ( 0 === $page ) {
			// The root keeps the one-file shape for as long as the site fits in one
			// page, so a small site serves exactly what it served before paging.
			if ( $pages > 1 ) {
				return $this->index( $pages );
			}
			$page = 1;
		}
		if ( $page > $pages ) {
			return null;
		}
		$key    = self::PAGE_CACHE . $page;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && ( $cached['stamp'] ?? null ) === $state['stamp'] && is_string( $cached['xml'] ?? null ) ) {
			return $cached['xml'];
		}
		$xml = $this->buildPage( $state, $page );
		set_transient(
			$key,
			array(
				'stamp' => $state['stamp'],
				'xml'   => $xml,
			),
			self::ttl()
		);
		return $xml;
	}

	/**
	 * What pages the sitemap: how many posts, which archives, which taxonomies and how many of their terms, how
	 * many resources a file holds — and the stamp that makes every cached page valid or stale at once.
	 *
	 * @return array{stamp:string,per_page:int,posts:int,archives:list<string>,taxonomies:list<string>,terms:int}
	 */
	private function state(): array {
		$state = get_transient( self::CACHE );
		if ( is_array( $state ) && isset( $state['stamp'], $state['per_page'], $state['posts'], $state['archives'], $state['taxonomies'], $state['terms'] ) && is_array( $state['archives'] ) && is_array( $state['taxonomies'] ) ) {
			return array(
				'stamp'      => (string) $state['stamp'],
				'per_page'   => max( 1, (int) $state['per_page'] ),
				'posts'      => max( 0, (int) $state['posts'] ),
				'archives'   => array_values( array_map( 'strval', $state['archives'] ) ),
				'taxonomies' => array_values( array_map( 'strval', $state['taxonomies'] ) ),
				'terms'      => max( 0, (int) $state['terms'] ),
			);
		}
		$langs      = $this->registry->live();
		$archives   = array();
		$posts      = 0;
		$taxonomies = array();
		$terms      = 0;
		if ( array() !== $langs ) {
			$seo   = SeoPlugin::active();
			$posts = $this->countPosts( $seo );
			// Post type archives, decided once for the page and the count. Only of a listed
			// type, and never one a page stands behind (Woo's shop is listed as its page).
			$public = get_post_types( array( 'public' => true ), 'objects' );
			foreach ( self::postTypes( $seo, $public ) as $name ) {
				$type = $public[ $name ] ?? null;
				if ( ! is_object( $type ) || empty( $type->has_archive ) || ListingPage::ofArchive( $name ) > 0 || '' === $this->archivePath( $name ) ) {
					continue;
				}
				if ( (bool) Hooks::filter( 'zero_lingua/sitemap_include_archive', true, $name ) ) {
					$archives[] = $name;
				}
			}
			// TERM ARCHIVES: the terms with posts of their own (hide_empty, not hierarchical:
			// as core and Slim SEO count them), of the taxonomies core's sitemap lists (Indexable).
			$taxonomies = Indexable::listedTaxonomies( get_taxonomies( array( 'public' => true ), 'objects' ), $seo );
			$count      = array() !== $taxonomies ? wp_count_terms( array( 'taxonomy' => $taxonomies, 'hide_empty' => true ) ) : 0;
			$terms      = is_numeric( $count ) ? (int) $count : 0;
		}
		$max_urls = Hooks::filter( 'zero_lingua/sitemap_max_urls', self::MAX_URLS );
		$state    = array(
			'stamp'      => bin2hex( random_bytes( 8 ) ),
			'per_page'   => self::perPage( is_numeric( $max_urls ) ? (int) $max_urls : self::MAX_URLS, count( $langs ) ),
			'posts'      => $posts,
			'archives'   => $archives,
			'taxonomies' => $taxonomies,
			'terms'      => $terms,
		);
		set_transient( self::CACHE, $state, self::ttl() );
		return $state;
	}

	/**
	 * One page of the <urlset>: the posts in its slice of the ID order, then the
	 * archives in its slice of theirs, then the terms in theirs (the last pages).
	 *
	 * @param array{stamp:string,per_page:int,posts:int,archives:list<string>,taxonomies:list<string>,terms:int} $state
	 */
	private function buildPage( array $state, int $page ): string {
		$slice = self::slice( $page, $state['per_page'], $state['posts'], count( $state['archives'] ), $state['terms'] );
		// Resolved ONCE for the whole page, the way every consumer of the
		// descriptor does (see ownedSources' docblock): detect() reads constants,
		// so within a request the answer cannot change — and per-post calls would
		// only re-ask it.
		$seo   = SeoPlugin::active();
		$langs = $this->registry->live();
		// x-default: the same RESOLVED language the page <head> prints, from the one
		// rule both surfaces ask (Registry::xDefaultLang) — the condition DECISIONS
		// set for the sitemap carrying it at all. Null when the site emits none.
		$x_default = array() === $langs ? null : $this->registry->xDefaultLang();

		$xml  = self::head();
		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
		if ( null === $slice || array() === $langs ) {
			return $xml . '</urlset>';
		}

		$ids = $slice['limit'] > 0 ? $this->postIds( $slice['offset'], $slice['limit'], $seo ) : array();
		if ( array() !== $ids ) {
			// One page's worth, primed up front: posts, meta only with an SEO plugin live, and
			// routes by post (Routes::preload() caps at 1,000 a language).
			_prime_post_caches( $ids, false, null !== $seo );
			self::primeTerms( $ids );
			$this->routes->primePosts( $ids );
			// …and, on a site that restricted something, the languages each of this page's
			// posts exists in, read once for the page: postEntries() narrows by them.
			if ( null !== $this->availability && $this->availability->restricts() ) {
				$this->availability->prime( PostAbsent::POST, $ids );
			}
		}

		$type_modified = array();
		$noindex_pages = Indexable::noindexPages();
		foreach ( $ids as $id ) {
			$xml .= $this->postEntries( (int) $id, $langs, $x_default, $seo, $type_modified, $noindex_pages );
		}

		// POST TYPE ARCHIVES — same builder as the archive hreflang cluster in the
		// <head> (LocalizedUrl::forArchive, fed the SOURCE archive path), so the
		// sitemap and the page name the same URL per language.
		$archives = array_slice( $state['archives'], $slice['archive_from'], $slice['archive_to'] - $slice['archive_from'] );
		$newest   = $this->newestPerType( $archives );
		foreach ( $archives as $name ) {
			$rel = $this->archivePath( $name );
			if ( '' !== $rel ) {
				$kinds = array( UrlBases::FRONT, UrlBases::archiveKind( $name ) );
				$xml  .= $this->clusterEntries( $langs, $x_default, $newest[ $name ] ?? '', fn( array $lang ): string => $this->urls->forArchive( $rel, $lang, $kinds ) );
			}
		}

		if ( $slice['term_to'] > $slice['term_from'] ) {
			$xml .= $this->termEntries( $state['taxonomies'], $slice['term_from'], $slice['term_to'] - $slice['term_from'], $langs, $seo );
		}
		return $xml . '</urlset>';
	}

	/**
	 * One page's term archives: one read by ascending id, then parents and routes, URLs from
	 * LocalizedUrl::forTerm() in the term's languages, x-default as the head (no <lastmod>, as core).
	 *
	 * @param list<string>                   $taxonomies
	 * @param array<int,array<string,mixed>> $langs the live languages
	 */
	private function termEntries( array $taxonomies, int $offset, int $number, array $langs, ?SeoPlugin $seo ): string {
		$terms = get_terms(
			array(
				'taxonomy'               => $taxonomies,
				'orderby'                => 'term_id',
				'order'                  => 'ASC',
				'number'                 => $number,
				'offset'                 => $offset,
				'hide_empty'             => true,
				'hierarchical'           => false,
				'update_term_meta_cache' => null !== $seo,
			)
		);
		$terms = is_array( $terms ) ? array_values( array_filter( $terms, static fn( $term ): bool => $term instanceof \WP_Term ) ) : array();
		if ( array() === $terms ) {
			return '';
		}
		TermRoutesCollector::primeAncestors( $terms );
		$this->urls->primeTerms( $terms, $langs );
		if ( null !== $this->availability && $this->availability->restricts() ) {
			$this->availability->prime( PostAbsent::TERM, array_map( static fn( \WP_Term $term ): int => (int) $term->term_id, $terms ) );
		}
		$xml       = '';
		$default_x = null === $this->availability ? $this->registry->xDefaultLang() : null;
		foreach ( $terms as $term ) {
			$id      = (int) $term->term_id;
			$include = null === $seo || ! $seo->isTermNoindex( $id );
			if ( ! (bool) Hooks::filter( 'zero_lingua/sitemap_include_term', $include, $id, (string) $term->taxonomy ) ) {
				continue;
			}
			$term_langs = null !== $this->availability ? $this->availability->publicLanguages( $id, PostAbsent::TERM ) : $langs;
			$x_default  = null !== $this->availability ? $this->availability->xDefaultFor( $id, PostAbsent::TERM ) : $default_x;
			$xml       .= $this->clusterEntries( $term_langs, $x_default, '', fn( array $lang ): string => $this->urls->forTerm( $term, $lang ), OriginalOnly::covers( PostAbsent::TERM, $id ) );
		}
		return $xml;
	}

	/**
	 * Primes the page's terms in one read when permalinks carry a taxonomy tag
	 * (`/%category%/%postname%/`), which would otherwise cost a query per post.
	 *
	 * @param list<int> $ids the page's posts, already in the post cache
	 */
	private static function primeTerms( array $ids ): void {
		global $wp_rewrite;
		$extra  = is_object( $wp_rewrite ) && isset( $wp_rewrite->extra_permastructs ) && is_array( $wp_rewrite->extra_permastructs ) ? $wp_rewrite->extra_permastructs : array();
		$tags   = array_map( static fn( $taxonomy ): string => '%' . $taxonomy . '%', array_values( get_taxonomies() ) );
		$tagged = array();
		foreach ( array_unique( array_map( 'strval', array_map( 'get_post_type', $ids ) ) ) as $type ) {
			$raw_struct = 'post' === $type
				? get_option( 'permalink_structure' )
				: ( is_array( $extra[ $type ] ?? null ) ? ( $extra[ $type ]['struct'] ?? '' ) : '' );
			$struct     = is_scalar( $raw_struct ) ? (string) $raw_struct : '';
			foreach ( $tags as $tag ) {
				if ( str_contains( $struct, $tag ) ) {
					$tagged[] = $type;
					break;
				}
			}
		}
		if ( array() !== $tagged ) {
			update_object_term_cache( array_values( array_filter( $ids, static fn( int $id ): bool => in_array( (string) get_post_type( $id ), $tagged, true ) ) ), $tagged );
		}
	}

	/**
	 * The <sitemapindex> the root answers once the site needs more than one page.
	 * No <lastmod> per page: it would cost a query per page, and the protocol makes
	 * it optional — core's own index omits it too.
	 */
	private function index( int $pages ): string {
		$xml  = self::head();
		$xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		$default_code = $this->registry->default()['code'] ?? '';
		$root         = HostMap::canonicalRoot( is_scalar( $default_code ) ? (string) $default_code : '' );
		for ( $n = 1; $n <= $pages; $n++ ) {
			$xml .= "\t<sitemap>\n\t\t<loc>" . esc_url( $root . self::pagePath( $n ) ) . "</loc>\n\t</sitemap>\n";
		}
		return $xml . '</sitemapindex>';
	}

	/**
	 * The post types the sitemap walks: the ones core's own sitemap would list, minus the types the active SEO
	 * plugin marks noindex (Seo\Indexable::listedTypes()).
	 *
	 * @param array<string,mixed>|null $public get_post_types( public, objects ), when the caller has it
	 * @return list<string>
	 */
	private static function postTypes( ?SeoPlugin $seo, ?array $public = null ): array {
		return Indexable::listedTypes( $public ?? get_post_types( array( 'public' => true ), 'objects' ), $seo );
	}

	/** How many published posts the sitemap walks — the same WHERE postIds() pages through. */
	private function countPosts( ?SeoPlugin $seo ): int {
		global $wpdb;
		$types = self::postTypes( $seo );
		if ( array() === $types ) {
			return 0;
		}
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in is one %s per type
	}

	/**
	 * One page of post ids. ORDER BY ID, not by date: an id never changes and a new post takes the next one, so it
	 * lands on the LAST page and every page before it keeps its URLs.
	 *
	 * @return list<int>
	 */
	private function postIds( int $offset, int $limit, ?SeoPlugin $seo ): array {
		global $wpdb;
		$types = self::postTypes( $seo );
		if ( array() === $types || $limit < 1 ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID ASC LIMIT %d OFFSET %d", array_merge( $types, array( $limit, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in is one %s per type
		return array_map( 'intval', $ids );
	}

	/**
	 * The newest post per type, for the archive rows: an archive changes when any post it lists does — and it
	 * lists every published post of its type, noindex or not, so this is read off all of them.
	 *
	 * @param list<string> $types
	 * @return array<string,string> type => W3C datetime
	 */
	private function newestPerType( array $types ): array {
		if ( array() === $types ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_type, MAX(post_modified_gmt) AS modified FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) GROUP BY post_type", $types ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in is one %s per type
		$out = array();
		foreach ( $rows as $row ) {
			$modified = self::lastmod( (string) ( $row['modified'] ?? '' ) );
			if ( '' !== $modified ) {
				$out[ (string) $row['post_type'] ] = $modified;
			}
		}
		return $out;
	}

	/** A post type's SOURCE archive path, home-relative, or '' when it has none. */
	private function archivePath( string $post_type ): string {
		return HomeUrl::relativeTo( (string) wp_parse_url( LinkLocalizer::sourceArchiveLink( $post_type ), PHP_URL_PATH ), HomeUrl::path() );
	}

	private static function ttl(): int {
		$ttl = Hooks::filter( 'zero_lingua/sitemap_ttl', self::TTL );
		return is_numeric( $ttl ) ? (int) $ttl : self::TTL;
	}

	/**
	 * Resources per file, so that resources × languages stays within $max_urls — at
	 * least one, so a site with more languages than the limit still pages.
	 * Pure — unit-tested.
	 */
	public static function perPage( int $max_urls, int $languages ): int {
		return max( 1, intdiv( max( 1, $max_urls ), max( 1, $languages ) ) );
	}

	/**
	 * How many files $resources need — never fewer than one, so a site with nothing
	 * to list still answers an empty <urlset> at the root.
	 * Pure — unit-tested.
	 */
	public static function pageCount( int $resources, int $per_page ): int {
		return max( 1, intdiv( max( 0, $resources ) + max( 1, $per_page ) - 1, max( 1, $per_page ) ) );
	}

	/**
	 * Which resources page $page (1-based) holds: `limit` posts from `offset` in the ID order, then the archives
	 * from `archive_from` up to (not including) `archive_to`, then the terms from `term_from` to `term_to`.
	 *
	 * @return array{offset:int,limit:int,archive_from:int,archive_to:int,term_from:int,term_to:int}|null
	 */
	public static function slice( int $page, int $per_page, int $posts, int $archives, int $terms = 0 ): ?array {
		$per_page = max( 1, $per_page );
		$posts    = max( 0, $posts );
		$archives = max( 0, $archives );
		$total    = $posts + $archives + max( 0, $terms );
		if ( $page < 1 || $page > self::pageCount( $total, $per_page ) ) {
			return null;
		}
		$from = ( $page - 1 ) * $per_page;
		$to   = min( $from + $per_page, $total );
		return array(
			'offset'       => min( $from, $posts ),
			'limit'        => max( 0, min( $to, $posts ) - $from ),
			'archive_from' => min( max( 0, $from - $posts ), $archives ),
			'archive_to'   => min( max( 0, $to - $posts ), $archives ),
			'term_from'    => max( 0, $from - $posts - $archives ),
			'term_to'      => max( 0, $to - $posts - $archives ),
		);
	}

	/**
	 * A home-relative path as a sitemap file: 0 for the root, N for page N, null for anything else. A page number
	 * is a whole number from 1, with no leading zero — `-01.xml` is not page 1, so no page has two addresses.
	 */
	public static function pageOfPath( string $rel ): ?int {
		if ( self::PATH === $rel ) {
			return 0;
		}
		if ( 1 === preg_match( '/^' . preg_quote( self::PAGE_PREFIX, '/' ) . '([1-9][0-9]{0,5})\.xml$/', $rel, $m ) ) {
			return (int) $m[1];
		}
		return null;
	}

	/** The home-relative path of page $page — the root for 0. Pure — unit-tested. */
	public static function pagePath( int $page ): string {
		return $page < 1 ? self::PATH : self::PAGE_PREFIX . $page . '.xml';
	}

	/**
	 * One post's <url> entries, one per language it serves in (the others 301), x-default
	 * where that language's visitor is sent (Availability).
	 *
	 * @param array<int,array<string,mixed>> $langs         the live languages, in order
	 * @param array<string,mixed>|null       $x_default     the site's x-default language, or null
	 * @param array<string,string>           $type_modified newest lastmod per post type, updated here
	 * @param array<int,true>|null           $noindex_pages Indexable::noindexPages(), read once for the page
	 */
	private function postEntries( int $id, array $langs, ?array $x_default, ?SeoPlugin $seo, array &$type_modified, ?array $noindex_pages = null ): string {
		$permalink = LinkLocalizer::sourcePermalink( $id );
		if ( ! $permalink ) {
			return '';
		}
		$post    = get_post( $id );
		$type    = $post instanceof \WP_Post && property_exists( $post, 'post_type' ) ? (string) $post->post_type : (string) get_post_type( $id );
		$include = ! Indexable::postNoindex( $id, $type, $seo, $noindex_pages );
		if ( ! (bool) Hooks::filter( 'zero_lingua/sitemap_include', $include, $id ) ) {
			return '';
		}
		$alone = OriginalOnly::covers( PostAbsent::POST, $id );
		if ( null !== $this->availability && ( $this->availability->restricts() || $alone ) ) {
			$codes = array();
			foreach ( $this->availability->publicLanguages( $id ) as $l ) {
				$codes[ self::langCode( $l ) ] = true;
			}
			$langs = array_values( array_filter( $langs, static fn( array $l ): bool => isset( $codes[ self::langCode( $l ) ] ) ) );
			if ( array() === $langs ) {
				return '';
			}
			$x_default = null !== $x_default ? $this->availability->xDefaultFor( $id ) : null;
		}
		$raw_modified = $post instanceof \WP_Post && property_exists( $post, 'post_modified_gmt' ) ? $post->post_modified_gmt : get_post_field( 'post_modified_gmt', $id );
		$modified     = self::lastmod( is_scalar( $raw_modified ) ? (string) $raw_modified : '' );
		return $this->clusterEntries( $langs, $x_default, $modified, fn( array $lang ): string => $this->urls->forPost( $id, $lang, $permalink ), $alone );
	}

	/**
	 * Build one resource's URLs once per language and reuse the x-default URL when already built.
	 *
	 * @param array<int,array<string,mixed>>       $langs
	 * @param array<string,mixed>|null             $x_default
	 * @param callable(array<string,mixed>):string $build
	 * @param bool                                 $alone     kept in the original: its address and no alternates, as in the head (L28294)
	 */
	private function clusterEntries( array $langs, ?array $x_default, string $lastmod, callable $build, bool $alone = false ): string {
		$locs    = array();
		$by_code = array();
		foreach ( $langs as $lang ) {
			$href                               = $build( $lang );
			$locs[]                             = array( $lang, $href );
			$by_code[ self::langCode( $lang ) ] = $href;
		}
		if ( $alone ) {
			return $this->entries( $locs, $lastmod, '', false );
		}
		$x_href = null !== $x_default ? ( $by_code[ self::langCode( $x_default ) ] ?? $build( $x_default ) ) : '';
		return $this->entries( $locs, $lastmod, $x_href );
	}

	/**
	 * One <url> per language for a single resource, every one carrying the same alternate cluster: the live
	 * languages' hrefs, plus x-default when the site emits one, plus the resource's <lastmod> when it has one.
	 *
	 * @param array<int,array{0:array<string,mixed>,1:string}> $locs           (language, href) per live language
	 * @param string                                           $lastmod        W3C datetime, or '' for none
	 * @param string                                           $x_default_href '' when the site emits no x-default
	 */
	private function entries( array $locs, string $lastmod, string $x_default_href, bool $cluster = true ): string {
		$alternates = '';
		$escaped    = array();
		foreach ( $locs as [ $lang, $href ] ) {
			$esc_href  = esc_url( $href );
			$escaped[] = $esc_href;
			// The head's codes (Registry::hreflangTags()): two for the variant that keeps the short catch-all.
			foreach ( $cluster ? $this->registry->hreflangTags( $lang ) : array() as $tag ) {
				$alternates .= "\t\t" . '<xhtml:link rel="alternate" hreflang="' . esc_attr( $tag ) . '" href="' . $esc_href . '" />' . "\n";
			}
		}
		if ( '' !== $x_default_href ) {
			$alternates .= "\t\t" . '<xhtml:link rel="alternate" hreflang="x-default" href="' . esc_url( $x_default_href ) . '" />' . "\n";
		}

		$lastmod_xml = '' !== $lastmod ? "\t\t<lastmod>" . esc_html( $lastmod ) . "</lastmod>\n" : '';
		$xml         = '';
		foreach ( $escaped as $esc_href ) {
			$xml .= "\t<url>\n\t\t<loc>" . $esc_href . "</loc>\n" . $lastmod_xml . $alternates . "\t</url>\n";
		}
		return $xml;
	}

	/** @param array<string,mixed> $lang */
	private static function langCode( array $lang ): string {
		return is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
	}

	/** The XML prolog and the stylesheet a browser reads it with; crawlers ignore the second line (L26265). */
	private static function head(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<?xml-stylesheet type="text/css" href="' . esc_url( ZERO_LINGUA_URL . 'assets/sitemap.css?ver=' . ZERO_LINGUA_VERSION ) . '"?>' . "\n";
	}

	/**
	 * A MySQL GMT datetime as the W3C form the protocol wants (`2026-09-07T10:15:00Z`),
	 * or '' when the row carries none — the zero date a post keeps until its first save.
	 */
	private static function lastmod( string $mysql_gmt ): string {
		if ( '' === $mysql_gmt || str_starts_with( $mysql_gmt, '0000' ) ) {
			return '';
		}
		$ts = strtotime( $mysql_gmt . ' UTC' );
		return false === $ts ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}
}
