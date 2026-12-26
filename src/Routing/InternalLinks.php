<?php
/**
 * Where a WRITTEN internal href goes in this language, for a page of them at once (hrefs Frontend\ServedLinks
 * found), built by the same LocalizedUrl builders a permalink filter uses.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Availability;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;

final class InternalLinks {

	/** First segments that are WordPress' own plumbing, never a page. */
	private const PLUMBING = array( 'wp-admin' => true, 'wp-content' => true, 'wp-includes' => true, 'wp-json' => true );

	/** Segments that name a feed. */
	private const FEEDS = array( 'feed' => true, 'rss' => true, 'rss2' => true, 'atom' => true, 'rdf' => true );

	/** How deep a chain of parent pages is primed before the permalinks are asked. */
	private const PARENT_LEVELS = 8;

	/** The kinds whose base WordPress routes only posts of one type under (UrlBases groups). */
	private const POST_GROUPS = array( 'post', 'archive' );

	/** @var array<string,?string> "lang|href" => the localized href, null = leave it. */
	private array $memo = array();

	/** @var array<string,int> normalised path => post id (0 = none), this instance. */
	private array $post_at_memo = array();

	/** @var array<int,string> post id => source permalink, this instance. */
	private array $source_urls = array();

	/** @var array<string,bool>|null known bases sorted longest-first, memoized per instance. */
	private ?array $known_bases_memo = null;

	/** @var array<string,string>|null public taxonomy => normalised base, memoized per instance. */
	private ?array $tax_bases_memo = null;

	/** Blog ID whose instance memos are currently held. */
	private ?int $blog_id = null;

	/** @var \Closure():array<int,string> */
	private \Closure $known_bases;

	/** @var \Closure():array<int,string> */
	private \Closure $post_bases;

	/**
	 * @param \Closure|null $known_bases The source bases WordPress routes; defaults to
	 *                                   UrlBases::detected()'s keys.
	 * @param \Closure|null $post_bases  Those routing only one post type's posts and archive
	 *                                   pages; defaults to postBasesOf() the registered kinds.
	 */
	public function __construct(
		private readonly Registry $registry,
		private readonly Routes $routes,
		private readonly TermRoutes $term_routes,
		private readonly LocalizedUrl $urls,
		private readonly UrlBases $bases,
		?\Closure $known_bases = null,
		?\Closure $post_bases = null,
		private readonly ?Availability $availability = null
	) {
		$this->known_bases = $known_bases ?? fn(): array => array_map( 'strval', array_keys( $this->bases->detected() ) );
		$this->post_bases  = $post_bases ?? fn(): array => self::postBasesOf( $this->bases->kinds() );
	}

	/**
	 * The page's hrefs that change, and what they change to.
	 *
	 * @param string[]            $hrefs decoded, as the page carries them
	 * @param array<string,mixed> $lang  the page's language row
	 * @return array<string,string> href => localized href, ONLY the ones that differ
	 */
	public function localizeAll( array $hrefs, array $lang ): array {
		$this->syncBlog();
		$code   = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		$prefix = Registry::prefixOf( $lang );
		$host   = HostMap::hostFor( $code );
		if ( '' === $code || ( null === $host && ( '' === $prefix || $this->registry->servesBare( $lang ) ) ) ) {
			return array();
		}
		$home      = HomeUrl::root();
		$home_auth = self::authority( $home );
		$home_path = HomeUrl::path();
		// The prefixed default's own URL space is finished: the default has no translated
		// route, so a link already under its prefix cannot move — settled in parse(),
		// before any query.
		$default_code = $this->registry->default()['code'] ?? '';
		$is_default   = ! empty( $lang['default'] ) || ( is_scalar( $default_code ) ? (string) $default_code : '' ) === $code;

		$rest_prefix = self::restPrefix();
		$todo        = array();
		foreach ( $hrefs as $href ) {
			$href = (string) $href;
			if ( array_key_exists( $code . '|' . $href, $this->memo ) || isset( $todo[ $href ] ) ) {
				continue;
			}
			$link = $this->parse( $href, $code, $home_auth, $home_path, $is_default, $rest_prefix );
			if ( null === $link ) {
				$this->memo[ $code . '|' . $href ] = null;
				continue;
			}
			$todo[ $href ] = $link;
		}

		if ( array() !== $todo ) {
			$this->resolve( $todo, $lang );
		}

		$out = array();
		foreach ( $hrefs as $href ) {
			$to = $this->memo[ $code . '|' . (string) $href ] ?? null;
			if ( null !== $to ) {
				$out[ (string) $href ] = $to;
			}
		}
		return $out;
	}

	/**
	 * Settle every parsed href into the memo, in as few questions as the page allows.
	 *
	 * @param array<string,array{rel:string,norm:string,query:string,frag:string,form:string,where:string}> $todo
	 * @param array<string,mixed>                                                                            $lang
	 */
	private function resolve( array $todo, array $lang ): void {
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';

		// Under the page's own prefix: a path that IS one of this language's routes is
		// finished. Only the rest can be a source slug written under the prefix.
		$unrestricted = null === $this->availability || ! $this->availability->restricts();
		$routed_slugs = $unrestricted ? $this->routes->routedSourceSlugs( $code ) : null;
		$current_noop = $unrestricted && ( array() === $routed_slugs || ( null === $routed_slugs && false === $this->routes->hasAnyFor( $code ) ) );
		$current      = array();
		foreach ( $todo as $href => $link ) {
			if ( 'current' === $link['where'] ) {
				if ( $current_noop ) {
					$this->memo[ $code . '|' . $href ] = null;
					unset( $todo[ $href ] );
					continue;
				}
				if ( null !== $routed_slugs && '' !== $link['norm'] ) {
					$last = substr( $link['norm'], (int) strrpos( '/' . $link['norm'], '/' ) );
					if ( ! isset( $routed_slugs[ $last ] ) && ! isset( $routed_slugs[ strtolower( rawurlencode( $last ) ) ] ) ) {
						$this->memo[ $code . '|' . $href ] = null;
						unset( $todo[ $href ] );
						continue;
					}
				}
				$current[] = $link['rel'];
			}
		}
		if ( array() === $todo ) {
			return;
		}
		$routed = array();
		foreach ( array() === $current ? array() : array_keys( $this->routes->resolveMany( $code, $current ) ) as $path ) {
			$routed[ self::norm( (string) $path ) ] = true;
		}

		$paths = array();
		foreach ( $todo as $href => $link ) {
			if ( 'current' === $link['where'] && isset( $routed[ $link['norm'] ] ) ) {
				$this->memo[ $code . '|' . $href ] = null;
				unset( $todo[ $href ] );
				continue;
			}
			if ( '' !== $link['norm'] ) {
				$paths[ $link['norm'] ] = true;
			}
		}

		$posts = $this->postsAt( array_map( 'strval', array_keys( $paths ) ) );
		// Every matched post's route, asked at once, before forPost() asks them one by one
		// (Routes::primeMissing(): nothing at all when the language's preload was complete).
		$this->routes->primeMissing( array_values( $posts ), $code );
		$this->availability?->prime( PostAbsent::POST, array_values( $posts ) );
		$left   = array_diff_key( $paths, $posts );
		$terms  = $this->termsAt( array_map( 'strval', array_keys( $left ) ) );
		$this->availability?->prime( PostAbsent::TERM, array_map( static fn( \WP_Term $t ): int => (int) $t->term_id, array_values( $terms ) ) );
		$bases     = null;
		$page_auth = HostMap::hostFor( $code ) ?? HostMap::authorityOfUrl( HostMap::canonicalRoot() );
		$suffix    = static fn( array $link ): string => $link['query'] . $link['frag'];

		foreach ( $todo as $href => $link ) {
			$target = null;
			$norm   = $link['norm'];
			if ( 'source' === $link['where'] && '' === $norm ) {
				$target = LocalizedUrl::withPrefix( $lang, '' );
			} elseif ( isset( $posts[ $norm ] ) ) {
				$target = $this->forPost( $posts[ $norm ], $link, $lang );
			} elseif ( 'source' === $link['where'] && isset( $terms[ $norm ] ) ) {
				$term   = $terms[ $norm ];
				$target = $this->availability?->unavailableTarget( (int) $term->term_id, PostAbsent::TERM, $code )
					?? ( null !== $this->term_routes->pathFor( $term->term_id, $code )
						? $this->urls->forTerm( $term, $lang )
						: $this->urls->forContentPath( $link['rel'], $lang ) );
			} elseif ( 'source' === $link['where'] ) {
				// Neither a post nor a term: localized where WordPress routes the path under
				// its bases itself, left where only the site's own code could answer — a slug
				// under a post type's base that is no post of it (see routedUnder()).
				$bases ??= $this->knownBases();
				if ( self::routedUnder( $norm, $bases ) ) {
					$target = $this->urls->forContentPath( $link['rel'], $lang );
				}
			}
			if ( null === $target ) {
				$this->memo[ $code . '|' . $href ] = null;
				continue;
			}
			$keep_abs = 'root' !== $link['form'];
			if ( ! $keep_abs ) {
				$target_auth = HostMap::authorityOfUrl( $target );
				$keep_abs    = '' !== $target_auth && $target_auth !== $page_auth;
			}
			$served = ( $keep_abs ? $target : self::pathOf( $target ) ) . $suffix( $link );
			$this->memo[ $code . '|' . $href ] = $served !== trim( $href ) ? $served : null;
		}
	}

	/**
	 * A matched post's URL here — or null to leave the href as written.
	 *
	 * @param array{rel:string,norm:string,query:string,frag:string,form:string,where:string} $link
	 * @param array<string,mixed>                                                             $lang
	 */
	private function forPost( int $post_id, array $link, array $lang ): ?string {
		$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
		// Not in this language: where the 301 would send it (DECISIONS L24967).
		$away = $this->availability?->unavailableTarget( $post_id, PostAbsent::POST, $code );
		if ( null !== $away ) {
			return $away;
		}
		if ( 'current' === $link['where'] ) {
			// `/<lang>/<source-slug>/` moves only when this language HAS a route for the
			// post and it is another path; with no route the rebase IS what is written.
			$route = $this->routes->pathFor( $post_id, $code );
			if ( null === $route || self::norm( $route ) === $link['norm'] ) {
				return null;
			}
		}
		$source = $this->source_urls[ $post_id ] ??= LinkLocalizer::sourcePermalink( $post_id );
		return '' === $source ? null : $this->urls->forPost( $post_id, $lang, $source );
	}

	/**
	 * Read one href: is it a page of this site, and where does it stand?
	 *
	 * @return array{rel:string,norm:string,query:string,frag:string,form:string,where:string}|null
	 */
	private function parse( string $href, string $code, string $home_auth, string $home_path, bool $is_default = false, ?string $rest_prefix = null ): ?array {
		$url = trim( $href );
		if ( '' === $url || '#' === $url[0] || '?' === $url[0] ) {
			return null;
		}
		if ( '/' === $url[0] ) {
			$form = '/' === ( $url[1] ?? '' ) ? 'absolute' : 'root';
		} elseif ( str_starts_with( $url, 'https://' ) || str_starts_with( $url, 'http://' ) ) {
			$form = 'absolute';
		} elseif ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) ) {
			if ( ! in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ) {
				return null;
			}
			$form = 'absolute';
		} else {
			return null; // document-relative: resolved against a URL that differs per language
		}

		$frag = '';
		$at   = strpos( $url, '#' );
		if ( false !== $at ) {
			$frag = substr( $url, $at );
			$url  = substr( $url, 0, $at );
		}
		$query = '';
		$at    = strpos( $url, '?' );
		if ( false !== $at ) {
			$query = substr( $url, $at );
			$url   = substr( $url, 0, $at );
		}

		$mapped_code = null;
		if ( 'absolute' === $form ) {
			$full              = str_starts_with( $url, '//' ) ? 'https:' . $url : $url;
			$mapped_code       = HostMap::codeForUrl( $full );
			$from_default_host = false;
			if ( null !== $mapped_code && $mapped_code !== $code ) {
				$mapped_row = $this->registry->get( $mapped_code );
				if ( empty( $mapped_row['default'] ) ) {
					return null; // another dedicated language host, pointed at on purpose
				}
				$from_default_host = true;
				$mapped_code       = null; // canonical default host: treat as source
			}
			if ( ! $from_default_host && null === $mapped_code && self::authority( $full ) !== $home_auth ) {
				return null;
			}
			$path = (string) wp_parse_url( $full, PHP_URL_PATH );
		} else {
			$path = $url;
		}

		$trimmed = trim( $path, '/' );
		if ( '' !== $home_path && $trimmed !== $home_path && ! str_starts_with( $trimmed, $home_path . '/' ) ) {
			return null; // outside the directory WordPress lives in
		}
		$rel = HomeUrl::relativeTo( $path, $home_path );
		if ( '' === $rel && '' !== $query ) {
			return null; // a query aimed at the home: an endpoint, not a page
		}

		$where = $mapped_code === $code ? 'current' : 'source';
		if ( 'current' === $where && ( '' === $rel || $is_default ) ) {
			return null;
		}
		if ( '' !== $rel ) {
			$segments = explode( '/', $rel );
			$first    = strtolower( $segments[0] );
			$last     = (string) end( $segments );
			if ( isset( self::PLUMBING[ $first ] ) || $first === ( $rest_prefix ?? self::restPrefix() ) ) {
				return null;
			}
			if ( str_contains( $last, '.' ) ) {
				return null;
			}
			foreach ( $segments as $seg ) {
				if ( isset( self::FEEDS[ strtolower( $seg ) ] ) ) {
					return null;
				}
			}
			$row = $this->registry->byPrefix( $segments[0] );
			if ( null !== $row && ! empty( $row['enabled'] ) && Registry::prefixOf( $row ) === $segments[0] ) {
				$rest     = implode( '/', array_slice( $segments, 1 ) );
				$row_code = is_scalar( $row['code'] ?? null ) ? (string) $row['code'] : '';
				if ( $row_code === $code ) {
					if ( '' === $rest || $is_default ) {
						return null; // this language's own front door, or the default's own URL
					}
					$where = 'current';
				} elseif ( ! empty( $row['default'] ) && $this->registry->defaultPrefixed() ) {
					$where = 'source'; // the prefixed default: its URL IS the source URL
				} else {
					return null; // another language, pointed at on purpose
				}
				$rel = $rest;
			}
		}

		return array(
			'rel'   => $rel,
			'norm'  => self::norm( $rel ),
			'query' => $query,
			'frag'  => $frag,
			'form'  => $form,
			'where' => $where,
		);
	}

	/**
	 * The PUBLICLY VIEWABLE posts whose SOURCE permalink is one of these paths.
	 *
	 * @param string[] $paths normalised (norm())
	 * @return array<string,int> path => post id
	 */
	private function postsAt( array $paths ): array {
		if ( array() === $paths ) {
			return array();
		}
		$out     = array();
		$missing = array();
		foreach ( $paths as $path ) {
			$path = (string) $path;
			if ( isset( $this->post_at_memo[ $path ] ) ) {
				if ( $this->post_at_memo[ $path ] > 0 ) {
					$out[ $path ] = $this->post_at_memo[ $path ];
				}
			} else {
				$missing[] = $path;
			}
		}
		if ( array() === $missing ) {
			return $out;
		}

		$want  = array_flip( $missing );
		$slugs = array();
		foreach ( $missing as $path ) {
			$last = substr( $path, (int) strrpos( '/' . $path, '/' ) );
			// post_name stores sanitize_title()'s spelling: lower case, non-ASCII
			// percent-encoded with lower-case hex. Asked both ways, since a page may
			// print either.
			$slugs[ $last ]                                = true;
			$slugs[ strtolower( rawurlencode( $last ) ) ] = true;
		}
		global $wpdb;
		$slugs = array_map( 'strval', array_keys( $slugs ) );
		$in    = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batched slug lookup, memoized per request.
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->posts} WHERE post_name IN ({$in}) AND post_status = 'publish' ORDER BY ID ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is one %s per slug
				$slugs
			)
		);
		$rows = array_values(
			array_filter(
				$rows,
				static fn( $row ): bool => is_object( $row ) && isset( $row->ID, $row->post_type ) && is_post_type_viewable( (string) $row->post_type )
			)
		);
		$found_now = array();
		if ( array() !== $rows ) {
			$this->prime( $rows );
			$home_path = HomeUrl::path();
			foreach ( $rows as $row ) {
				$id                       = (int) $row->ID;
				$source                   = LinkLocalizer::sourcePermalink( $id );
				$this->source_urls[ $id ] = $source;
				$path                     = self::norm( HomeUrl::relativeTo( (string) wp_parse_url( $source, PHP_URL_PATH ), $home_path ) );
				if ( '' !== $path && isset( $want[ $path ] ) && ! isset( $found_now[ $path ] ) ) {
					$found_now[ $path ] = array( 'id' => $id, 'source' => $source );
					$out[ $path ]       = $id;
				}
			}
		}
		foreach ( $missing as $path ) {
			$entry                       = $found_now[ $path ] ?? null;
			$this->post_at_memo[ $path ] = null !== $entry ? $entry['id'] : 0;
		}
		return $out;
	}

	/**
	 * Put the candidate rows — and what their permalinks will ask for — in the
	 * cache, so verifying N candidates is not N more queries.
	 *
	 * @param array<int,object> $rows
	 */
	private function prime( array $rows ): void {
		if ( function_exists( 'update_post_cache' ) ) {
			update_post_cache( $rows );
		}
		// Parent pages: get_page_uri() walks the chain through get_post().
		$seen = array();
		$next = $rows;
		for ( $level = 0; $level < self::PARENT_LEVELS && function_exists( '_prime_post_caches' ); $level++ ) {
			$missing = array();
			foreach ( $next as $row ) {
				$parent = (int) ( $row->post_parent ?? 0 );
				if ( $parent > 0 && ! isset( $seen[ $parent ] ) ) {
					$seen[ $parent ] = true;
					if ( false === wp_cache_get( $parent, 'posts' ) ) {
						$missing[] = $parent;
					}
				}
			}
			if ( array() === $missing ) {
				break;
			}
			_prime_post_caches( $missing, false, false );
			$next = array_filter( array_map( static fn( int $id ) => wp_cache_get( $id, 'posts' ), $missing ), 'is_object' );
		}
		// A permastruct that names a category or an author asks for them per post.
		$raw_struct = get_option( 'permalink_structure' );
		$structure  = is_scalar( $raw_struct ) ? (string) $raw_struct : '';
		$ids       = array_map( static fn( $row ): int => (int) $row->ID, $rows );
		if ( str_contains( $structure, '%category%' ) && function_exists( 'update_object_term_cache' ) ) {
			update_object_term_cache( $ids, 'post' );
		}
		// …and so does a post type whose OWN permastruct names one of its taxonomies —
		// WooCommerce's `/shop/%product_cat%/`, a CPT UI rewrite with `%tax%` — through its
		// post_type_link filter (wc_product_post_type_link() reads get_the_terms() per
		// product). The same term cache, filled for each such type in one read.
		$by_type = array();
		foreach ( $rows as $row ) {
			$by_type[ (string) $row->post_type ][] = (int) $row->ID;
		}
		foreach ( $by_type as $type => $type_ids ) {
			if ( 'post' !== $type && function_exists( 'update_object_term_cache' ) && array() !== RoutesCollector::namedTaxonomies( (string) $type ) ) {
				update_object_term_cache( $type_ids, (string) $type );
			}
		}
		if ( str_contains( $structure, '%author%' ) && function_exists( 'cache_users' ) ) {
			cache_users( array_values( array_unique( array_map( static fn( $row ): int => (int) ( $row->post_author ?? 0 ), $rows ) ) ) );
		}
	}

	/**
	 * The terms whose SOURCE archive path is one of these: `<taxonomy base>/<chain>`.
	 * No query at all unless some path sits under a public taxonomy's base (any path does, if one has none).
	 *
	 * @param string[] $paths normalised
	 * @return array<string,\WP_Term> path => term
	 */
	private function termsAt( array $paths ): array {
		if ( array() === $paths ) {
			return array();
		}
		if ( null === $this->tax_bases_memo ) {
			$this->tax_bases_memo = array();
			foreach ( (array) get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
				$this->tax_bases_memo[ (string) $taxonomy ] = self::norm( UrlBases::taxonomyBase( (string) $taxonomy ) );
			}
		}
		$bases      = $this->tax_bases_memo;
		$taxonomies = array();
		$slugs      = array();
		foreach ( $paths as $path ) {
			$path = (string) $path;
			foreach ( $bases as $taxonomy => $base ) {
				if ( '' === $base || str_starts_with( $path, $base . '/' ) ) {
					$taxonomies[ $taxonomy ] = true;
					$slugs[ substr( $path, (int) strrpos( '/' . $path, '/' ) ) ] = true;
				}
			}
		}
		if ( array() === $slugs ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'               => array_keys( $taxonomies ),
				'slug'                   => array_map( 'strval', array_keys( $slugs ) ),
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);
		$want = array_flip( $paths );
		$out  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term || ! isset( $bases[ $term->taxonomy ] ) ) {
				continue;
			}
			$path = self::norm( UrlBases::under( $bases[ $term->taxonomy ], TermRoutesCollector::sourceChain( $term ) ) );
			if ( isset( $want[ $path ] ) && ! isset( $out[ $path ] ) ) {
				$out[ $path ] = $term;
			}
		}
		return $out;
	}

	/**
	 * The known bases, normalised, each with whether only a post type's posts live under it.
	 *
	 * @return array<string,bool>
	 */
	private function knownBases(): array {
		if ( null !== $this->known_bases_memo ) {
			return $this->known_bases_memo;
		}
		$posts = array();
		foreach ( ( $this->post_bases )() as $base ) {
			$posts[ self::norm( (string) $base ) ] = true;
		}
		$out = array();
		foreach ( ( $this->known_bases )() as $base ) {
			$norm = self::norm( (string) $base );
			if ( '' !== $norm ) {
				$out[ $norm ] = isset( $posts[ $norm ] );
			}
		}
		uksort( $out, static fn( $a, $b ): int => strlen( (string) $b ) <=> strlen( (string) $a ) );
		return $this->known_bases_memo = $out;
	}

	/**
	 * The bases WordPress routes nothing under but one post type's posts and its archive's
	 * pages: a post type's rewrite base and its archive's, keyed as detected() keys them —
	 * unless a kind of another group shares the segment (a taxonomy called like the type
	 * routes its terms there).
	 *
	 * @param array<string,array{group:string,original:string,derived:bool}> $kinds UrlBases::kinds()
	 * @return array<int,string>
	 */
	private static function postBasesOf( array $kinds ): array {
		$posts = array();
		$other = array();
		foreach ( $kinds as $row ) {
			if ( 'endpoint' === $row['group'] || $row['derived'] ) {
				continue;
			}
			if ( in_array( $row['group'], self::POST_GROUPS, true ) ) {
				$posts[ $row['original'] ] = true;
			} else {
				$other[ $row['original'] ] = true;
			}
		}
		return array_map( 'strval', array_keys( array_diff_key( $posts, $other ) ) );
	}

	/**
	 * Whether WordPress routes this path under its bases itself (longest base first): only
	 * bases (an archive); after a post type's base, only the archive's pages; after any other
	 * base (taxonomy, author, search, front), anything.
	 *
	 * @param array<string,bool> $bases normalised base => only a post type's posts under it
	 */
	private static function routedUnder( string $path, array $bases ): bool {
		$posts = null;
		while ( '' !== $path ) {
			$rest = null;
			foreach ( $bases as $base => $posts_only ) {
				$base = (string) $base;
				if ( $path === $base ) {
					return true;
				}
				if ( str_starts_with( $path, $base . '/' ) ) {
					$rest  = substr( $path, strlen( $base ) + 1 );
					$posts = $posts_only;
					break;
				}
			}
			if ( null === $rest ) {
				break;
			}
			$path = $rest;
		}
		return null !== $posts && ( ! $posts || 1 === preg_match( '#^page/\d+$#', $path ) );
	}

	/**
	 * Which page of this site a URL names, spelt one way — or null when it names none.
	 *
	 * The home-relative path, language prefix included, normalised like every path
	 * here, then its query and its fragment: `/x/`, `https://www.home/x` and
	 * `//home/X/` are one key, `/x/?a=1` and `/x/#b` are two others. For
	 * Frontend\ServedLinks, which leaves a link to the page on screen as written.
	 */
	public static function pageKey( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || ( '/' !== $url[0] && ! preg_match( '#^https?://#i', $url ) ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		$mapped = null;
		if ( isset( $parts['host'] ) ) {
			$full   = str_starts_with( $url, '//' ) ? 'https:' . $url : $url;
			$mapped = HostMap::codeForUrl( $full );
			if ( null === $mapped && self::authority( $full ) !== self::authority( HomeUrl::root() ) ) {
				return null;
			}
		}
		$path      = (string) ( $parts['path'] ?? '' );
		$home_path = HomeUrl::path();
		$trimmed   = trim( $path, '/' );
		if ( '' !== $home_path && $trimmed !== $home_path && ! str_starts_with( $trimmed, $home_path . '/' ) ) {
			return null;
		}
		$head = null !== $mapped ? '@' . $mapped . ':' : '';
		return $head . self::norm( HomeUrl::relativeTo( $path, $home_path ) ) . '?' . ( $parts['query'] ?? '' ) . '#' . ( $parts['fragment'] ?? '' );
	}

	/** One spelling for a path on both sides of a comparison. */
	private static function norm( string $path ): string {
		return strtolower( rawurldecode( trim( $path, '/' ) ) );
	}

	/** host[:port], lower case, without a leading `www.` — `example.com` IS `www.example.com`. */
	private static function authority( string $url ): string {
		$auth = HostMap::authorityOfUrl( $url );
		return str_starts_with( $auth, 'www.' ) ? substr( $auth, 4 ) : $auth;
	}

	/** The path of an absolute URL we built, for an href that was written root-relative. */
	private static function pathOf( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $path ? '/' : $path;
	}

	private static function restPrefix(): string {
		return function_exists( 'rest_get_url_prefix' ) ? strtolower( trim( (string) rest_get_url_prefix(), '/' ) ) : 'wp-json';
	}

	/** Drop per-instance memos when WordPress switches blogs within a request. */
	private function syncBlog(): void {
		$bid = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( null !== $this->blog_id && $this->blog_id !== $bid ) {
			$this->memo             = array();
			$this->post_at_memo     = array();
			$this->source_urls      = array();
			$this->known_bases_memo = null;
			$this->tax_bases_memo   = null;
		}
		$this->blog_id = $bid;
	}
}
