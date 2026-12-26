<?php
/**
 * What Routes (posts) and TermRoutes (terms) share: a translated-path table keyed by
 * (object id, lang), its request memo, its object cache under a generation that
 * writes move, and the table of paths an object has LEFT. Each subclass names its
 * tables, its id column, its cache group and its generation option; what differs stays there.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Lang\Registry;

abstract class RouteTable {

	/** Object-cache TTL for the forward (object→path) lookup. */
	protected const TTL = DAY_IN_SECONDS;

	/** What the object cache holds for «no route»: an empty array, never a scalar — and a cached value is a route only when it is a string. */
	protected const NO_ROUTE = array();

	/** Cap on rows preloaded per language (protects memory on huge sites). */
	public const PRELOAD_CAP = 1000;

	/** The id column (`post_id`, `term_id`), the cache group and the generation option. */
	protected const ID        = '';
	protected const GROUP     = '';
	protected const GEN       = '';
	protected const PACK_KIND = '';

	/** Whether a row resolveRanked() finds goes into the memo (posts: yes; terms: no). */
	protected const RESOLVE_FILLS_MEMO = false;

	/** @var array<string,?string> "id|lang" => full_path (request memo). */
	protected array $path_memo = array();

	/** @var array<string,true> langs whose full route set is in the memo. */
	protected array $preloaded = array();

	/**
	 * @var array<string,true> langs preload() has already run for, complete or not. A
	 * TRUNCATED load leaves the language incomplete (pathFor() still falls back to a
	 * single-row query) but must not be retried: every later preload() of an over-cap
	 * language would re-run the whole cap+1-row query.
	 */
	protected array $preload_tried = array();

	/**
	 * @var array<int,true> objects whose routes in EVERY language are in the memo, so a
	 * language with no row for one of them has no route. Filled by Routes only.
	 */
	protected array $post_loaded = array();

	/** Blog ID whose route memos are currently held. */
	protected ?int $blog_id = null;

	/** Drop per-request route memos when WordPress switches blogs within a request. */
	protected function syncBlog(): bool {
		$bid     = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$changed = null !== $this->blog_id && $this->blog_id !== $bid;
		if ( $changed ) {
			$this->path_memo     = array();
			$this->preloaded     = array();
			$this->preload_tried = array();
			$this->post_loaded   = array();
		}
		$this->blog_id = $bid;
		return $changed;
	}

	/** The live table. */
	abstract protected static function table(): string;

	/** The table of retired paths, or null while the schema does not have it yet (Schema::has()). */
	abstract protected static function oldTable(): ?string;

	/** pathFor() past the memo, the preload and the object cache: read the table. */
	abstract protected function miss( int $id, string $lang ): ?string;

	/**
	 * Compiled OPcache route pack for this table, or null when writes happened this request or pack is off.
	 *
	 * @return array{by_id:array<int,array<string,string>>,by_path:array<string,array<string,list<int>>>,ascii:bool,has_old:bool,old?:array<string,array<string,list<int>>>|null,slugs?:array<string,array<string,true>>}|null
	 */
	protected function routePack( bool $compile = true ): ?array {
		if ( '' === static::PACK_KIND || ServingPack::moved( static::GEN ) || ! ServingPack::enabled() ) {
			return null;
		}
		return ServingPack::routes( static::PACK_KIND, static::cacheKey(), static::table(), static::oldTable(), static::ID, $compile );
	}

	/** Whether $lang has any translated route in this table when known cheaply, or null if unknown. */
	public function hasAnyFor( string $lang ): ?bool {
		$this->syncBlog();
		if ( '' === $lang ) {
			return false;
		}
		$pack = $this->routePack();
		if ( null !== $pack ) {
			return ! empty( $pack['by_path'][ $lang ] );
		}
		if ( isset( $this->preloaded[ $lang ] ) ) {
			$tail = '|' . $lang;
			foreach ( $this->path_memo as $key => $path ) {
				if ( null !== $path && str_ends_with( (string) $key, $tail ) ) {
					return true;
				}
			}
			return false;
		}
		return null;
	}

	/**
	 * Load a language's route set in ONE query (plus every language of $also_id when > 0, so
	 * hreflang/switcher incur no miss query). Past the cap the lang stays incomplete.
	 */
	public function preload( string $lang, int $also_id = 0 ): void {
		$this->syncBlog();
		if ( '' === $lang || isset( $this->preload_tried[ $lang ] ) ) {
			return;
		}
		if ( null !== $this->routePack() ) {
			return; // Not «preloaded»: the memo is empty, and a write in this request sets the pack aside.
		}
		$this->preload_tried[ $lang ] = true;
		global $wpdb;
		$table  = static::table();
		$id     = static::ID;
		$also   = $also_id > 0 && ! isset( $this->post_loaded[ $also_id ] );
		$sql    = $also
			? $wpdb->prepare( "(SELECT {$id}, lang, full_path, 0 AS own FROM {$table} WHERE lang = %s LIMIT %d) UNION ALL (SELECT {$id}, lang, full_path, 1 AS own FROM {$table} WHERE {$id} = %d)", $lang, self::PRELOAD_CAP + 1, $also_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->prepare( "SELECT {$id}, full_path FROM {$table} WHERE lang = %s LIMIT %d", $lang, self::PRELOAD_CAP + 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$failed = ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' );
		$held   = 0;
		foreach ( $failed ? array() : $rows as $row ) {
			$this->path_memo[ (int) $row[ $id ] . '|' . (string) ( $row['lang'] ?? $lang ) ] = (string) $row['full_path'];
			$held += 0 === (int) ( $row['own'] ?? 0 ) ? 1 : 0;
		}
		if ( ! $failed && $held <= self::PRELOAD_CAP ) {
			$this->preloaded[ $lang ] = true;
		}
		if ( ! $failed && $also ) {
			$this->post_loaded[ $also_id ] = true;
		}
	}

	public function upsert( int $object_id, string $lang, string $slug, string $full_path ): void {
		global $wpdb;
		$table = static::table();
		$id    = static::ID;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} ({$id}, lang, slug, full_path) VALUES (%d, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE slug = VALUES(slug), full_path = VALUES(full_path)",
				$object_id,
				$lang,
				$slug,
				$full_path
			)
		);
		$this->invalidate();
		// Not every write moves the generation (bumpGen()), so a SECOND upsert of the same
		// key in one request (save override → rebuild → read back) would read the
		// stale cached path — drop this key explicitly under the current gen.
		wp_cache_delete( $this->pathKey( $object_id, $lang ), static::GROUP );
	}

	/**
	 * The objects on each path and the shorter ones the Router falls back to, in one read,
	 * matched in SQL (collation handles case/encoding); a shared path returns every object,
	 * lowest id first. $with_preload: preload()'s SELECT rides along. Bounded by
	 * Schema::PATH_PREFIXES and PATH_CHARS. A failed statement preloads nothing.
	 *
	 * @param array<int,string> $paths position => path
	 * @return array<int,int[]> the same positions => the ids on that path, lowest
	 *                          first (empty: no route)
	 */
	public function resolveRanked( string $lang, array $paths, bool $with_preload = false ): array {
		$this->syncBlog();
		$rank = array();   // trimmed path => its rank, the first position it holds
		$of   = array();   // position in $paths => rank, for the paths asked
		$out  = array();   // position in $paths => ids
		foreach ( $paths as $i => $path ) {
			$out[ $i ] = array();
			$path      = trim( (string) $path, '/' );
			if ( ! array_key_exists( $path, $rank ) ) {
				if ( count( $rank ) >= Schema::PATH_PREFIXES || ! Schema::holdsPath( $path ) ) {
					continue;
				}
				$rank[ $path ] = count( $rank );
			}
			$of[ $i ] = $rank[ $path ];
		}
		if ( '' === $lang || array() === $rank ) {
			return $out;
		}
		$pack = $this->routePack();
		if ( null !== $pack ) {
			$can_use = $pack['ascii'];
			if ( ! $can_use ) {
				$can_use = true;
				foreach ( array_keys( $rank ) as $p ) {
					if ( 1 === preg_match( '/[^\x00-\x7F]/', (string) $p ) ) {
						$can_use = false;
						break;
					}
				}
			}
			if ( $can_use ) {
				$lang_paths = $pack['by_path'][ $lang ] ?? array();
				$by_rank    = array();
				foreach ( $rank as $p => $k ) {
					$key           = strtolower( (string) $p );
					$by_rank[ $k ] = $lang_paths[ $key ] ?? array();
				}
				foreach ( $of as $i => $k ) {
					$out[ $i ] = $by_rank[ $k ] ?? array();
				}
				return $out;
			}
		}
		$args = array();
		foreach ( $rank as $path => $k ) {
			array_push( $args, (string) $path, $k );
		}
		$args[] = $lang;
		foreach ( array_keys( $rank ) as $path ) {
			$args[] = (string) $path;
		}
		global $wpdb;
		$table      = static::table();
		$id_col     = static::ID;
		$cols       = static::RESOLVE_FILLS_MEMO ? "{$id_col}, full_path" : $id_col;
		$case       = implode( ' ', array_fill( 0, count( $rank ), 'WHEN full_path = %s THEN %d' ) );
		$in         = MemoryState::placeholders( count( $rank ), '%s', ', ' );
		$preload    = $with_preload && ! isset( $this->preload_tried[ $lang ] );
		$with_langs = $preload && static::RESOLVE_FILLS_MEMO;
		$lang_col   = $with_langs ? ', lang' : '';
		$sql        = "SELECT {$cols}, CASE {$case} END AS k{$lang_col} FROM {$table} WHERE lang = %s AND full_path IN ({$in})";
		if ( $preload ) {
			$sql = "({$sql}) UNION ALL (SELECT {$id_col}, full_path, -1{$lang_col} FROM {$table} WHERE lang = %s LIMIT %d)";
			array_push( $args, $lang, self::PRELOAD_CAP + 1 );
			if ( $with_langs ) {
				$sql .= " UNION ALL (SELECT {$id_col}, full_path, -2, lang FROM {$table} WHERE {$id_col} IN (SELECT {$id_col} FROM {$table} WHERE lang = %s AND full_path IN ({$in})))";
				array_push( $args, $lang, ...array_map( 'strval', array_keys( $rank ) ) );
			}
		}
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one WHEN and one %s per path, then preload and matched-post langs
		$failed = ! is_array( $rows ) || '' !== (string) $wpdb->last_error;
		$found  = array();
		$held   = 0;
		foreach ( $failed ? array() : $rows as $row ) {
			if ( ! isset( $row['k'], $row[ $id_col ] ) ) {
				continue;
			}
			$k  = (int) $row['k'];
			$id = (int) $row[ $id_col ];
			if ( isset( $row['full_path'] ) ) {
				$this->path_memo[ $id . '|' . (string) ( $row['lang'] ?? $lang ) ] = (string) $row['full_path'];
			}
			if ( -1 === $k ) {
				++$held;
			} elseif ( $k >= 0 ) {
				$found[ $k ][ $id ] = $id;
			}
		}
		if ( $preload && ! $failed ) {
			$this->preload_tried[ $lang ] = true;
			if ( $held <= self::PRELOAD_CAP ) {
				$this->preloaded[ $lang ] = true;
			}
			if ( $with_langs ) {
				foreach ( $found as $ids ) {
					$this->post_loaded += array_fill_keys( $ids, true );
				}
			}
		}
		foreach ( $found as $k => $ids ) {
			ksort( $ids );
			$found[ $k ] = array_values( $ids );
		}
		foreach ( $of as $i => $k ) {
			$out[ $i ] = $found[ $k ] ?? array();
		}
		return $out;
	}

	/**
	 * Forward lookup (object → translated path). Hot: fires once per internal link on a
	 * localized page. Memoized per request and behind the object cache so a link-heavy page
	 * does not turn into one SELECT per link; misses are cached too (NO_ROUTE).
	 */
	public function pathFor( int $object_id, string $lang ): ?string {
		$this->syncBlog();
		$pack = $this->routePack( false );
		if ( null !== $pack ) {
			return $pack['by_id'][ $object_id ][ $lang ] ?? null;
		}
		$memo = $object_id . '|' . $lang;
		if ( array_key_exists( $memo, $this->path_memo ) ) {
			return $this->path_memo[ $memo ];
		}
		// Whole language set was preloaded → an absent object truly has no route. The
		// same for an object whose every language was read (Routes::miss()).
		if ( isset( $this->preloaded[ $lang ] ) || isset( $this->post_loaded[ $object_id ] ) ) {
			return $this->path_memo[ $memo ] = null;
		}
		if ( $this->fromCache( $object_id, $lang ) ) {
			return $this->path_memo[ $memo ];
		}
		$pack = $this->routePack( true );
		if ( null !== $pack ) {
			return $pack['by_id'][ $object_id ][ $lang ] ?? null;
		}
		return $this->miss( $object_id, $lang );
	}

	/**
	 * The objects whose route in $lang ends in each of these slugs: slug => ids, one read,
	 * uncached (a REST `?slug=` asked by language, RestLang\RestLanguage).
	 *
	 * @param string[] $slugs
	 * @return array<string,int[]>
	 */
	public function idsBySlug( string $lang, array $slugs ): array {
		global $wpdb;
		$table = static::table();
		$id    = static::ID;
		$in    = MemoryState::placeholders( count( $slugs ) );
		$out   = array();
		foreach ( array() === $slugs ? array() : (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$id} AS id, slug FROM {$table} WHERE lang = %s AND slug IN ({$in})", $lang, ...$slugs ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- our table; one %s per slug.
			$out[ (string) $row['slug'] ][] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * What the table holds for this object NOW, every language — straight from it, never the memo or the object
	 * cache.
	 *
	 * @return array<string,string> lang => full_path
	 */
	public function storedFor( int $object_id ): array {
		global $wpdb;
		$table = static::table();
		$id    = static::ID;
		$out   = array();
		// A column of a row, never get_var(): the front page's '' is a route (see pathFor()).
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT lang, full_path FROM {$table} WHERE {$id} = %d", $object_id ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ (string) $row['lang'] ] = (string) $row['full_path'];
		}
		return $out;
	}

	/**
	 * Remember that $object_id USED to answer at $full_path in $lang, so the Router can send a visitor who still
	 * holds that address to the current one. Written by the collector only when it REPLACES a path.
	 */
	public function retire( string $lang, string $full_path, int $object_id ): void {
		$table = static::oldTable();
		if ( null === $table ) {
			return;
		}
		$this->unretire( $lang, $full_path, $object_id );
		global $wpdb;
		$id = static::ID;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (lang, full_path, {$id}) VALUES (%s, %s, %d)", $lang, $full_path, $object_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		static::bumpGen();
	}

	/**
	 * Take $full_path out of retirement for $object_id: it wears that address AGAIN.
	 * RoutesCollector asks it for a page leaving the language root (see Routes); retire()
	 * asks it first. One statement, on the lang_path prefix index.
	 */
	public function unretire( string $lang, string $full_path, int $object_id ): void {
		$table = static::oldTable();
		if ( null === $table ) {
			return;
		}
		global $wpdb;
		$id = static::ID;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE lang = %s AND full_path = %s AND {$id} = %d", $lang, $full_path, $object_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		static::bumpGen();
	}

	/** Forget every address $object_id retired: when it is DELETED, never trashed. */
	public function forgetRetired( int $object_id ): void {
		$table = static::oldTable();
		if ( null === $table ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( $table, array( static::ID => $object_id ), array( '%d' ) );
		static::bumpGen();
	}

	/**
	 * Delete every route row for a language — called when a language is removed, so
	 * its rows don't linger forever (a rebuild only upserts ENABLED languages).
	 */
	public function deleteForLang( string $lang ): void {
		global $wpdb;
		$wpdb->delete( static::table(), array( 'lang' => $lang ), array( '%s' ) );
		$this->invalidate();
	}

	/** Delete the object's live rows (and its retired ones when $retired). */
	protected function deleteRows( int $object_id, bool $retired ): void {
		global $wpdb;
		$wpdb->delete( static::table(), array( static::ID => $object_id ), array( '%d' ) );
		if ( $retired ) {
			$this->forgetRetired( $object_id );
		}
		$this->invalidate();
		// Not every write moves the generation (bumpGen()), so a path a reader cached
		// AFTER the last move would outlive the rows for up to a day. Drop the object's key in
		// every enabled language under the current generation, as upsert() drops its own.
		$gen = static::cacheKey();
		foreach ( ( new Registry() )->enabled() as $lang ) {
			$code = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			wp_cache_delete( $gen . ':path:' . $object_id . ':' . $code, static::GROUP );
		}
	}

	/**
	 * Pairs not yet in the memo, a complete preload/object load, or the object cache.
	 *
	 * @param int[]    $object_ids
	 * @param string[] $langs
	 * @return array<string,array<int,true>> lang => object id => true
	 */
	protected function missingPairs( array $object_ids, array $langs ): array {
		$this->syncBlog();
		$miss = array();
		foreach ( $langs as $lang ) {
			$lang = (string) $lang;
			if ( '' === $lang || isset( $this->preloaded[ $lang ] ) ) {
				continue;
			}
			foreach ( $object_ids as $object_id ) {
				$object_id = (int) $object_id;
				$memo      = $object_id . '|' . $lang;
				if ( $object_id <= 0 || array_key_exists( $memo, $this->path_memo ) || isset( $this->post_loaded[ $object_id ] ) ) {
					continue;
				}
				if ( ! $this->fromCache( $object_id, $lang ) ) {
					$miss[ $lang ][ $object_id ] = true;
				}
			}
		}
		return $miss;
	}

	/**
	 * Chunked SELECT of (id, lang, full_path) for $ids, optionally narrowed to $langs.
	 *
	 * @param int[]         $ids
	 * @param string[]|null $langs
	 * @return array<int,array<string,mixed>>
	 */
	protected function fetchByIds( array $ids, ?array $langs = null ): array {
		global $wpdb;
		$table = static::table();
		$id    = static::ID;
		$rows  = array();
		foreach ( array_chunk( $ids, self::PRELOAD_CAP ) as $chunk ) {
			$in_ids = MemoryState::placeholders( count( $chunk ), '%d', ', ' );
			if ( null === $langs ) {
				$sql = $wpdb->prepare( "SELECT {$id}, lang, full_path FROM {$table} WHERE {$id} IN ({$in_ids})", $chunk ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			} else {
				$in_langs = MemoryState::placeholders( count( $langs ), '%s', ', ' );
				$sql      = $wpdb->prepare( "SELECT {$id}, lang, full_path FROM {$table} WHERE {$id} IN ({$in_ids}) AND lang IN ({$in_langs})", array_merge( $chunk, $langs ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
			array_push( $rows, ...(array) $wpdb->get_results( $sql, ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( MemoryState::readFailed() ) {
				break; // remember() asks the same before it keeps a «no route»
			}
		}
		return $rows;
	}

	/** Prepared query on the retired-paths table, or null before the schema has it. */
	protected static function retiredSql( string $lang, string $full_path, bool $one ): ?string {
		$table = static::oldTable();
		if ( null === $table ) {
			return null;
		}
		global $wpdb;
		$id = static::ID;
		return (string) $wpdb->prepare(
			"SELECT {$id} FROM {$table} WHERE lang = %s AND full_path = %s ORDER BY retired_at DESC" . ( $one ? ' LIMIT 1' : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$lang,
			trim( $full_path, '/' )
		);
	}

	/** The object cache's answer into the memo, when it has one (a route, or «no route»). */
	protected function fromCache( int $object_id, string $lang ): bool {
		$found  = false;
		$cached = wp_cache_get( $this->pathKey( $object_id, $lang ), static::GROUP, false, $found );
		if ( $found ) {
			$this->path_memo[ $object_id . '|' . $lang ] = is_string( $cached ) ? $cached : null;
		}
		return $found;
	}

	/** A path read from the table (null: no route) into the memo and the object cache. */
	protected function remember( int $object_id, string $lang, ?string $path ): ?string {
		if ( null === $path && MemoryState::readFailed() ) {
			return $this->path_memo[ $object_id . '|' . $lang ] = null; // for this request alone: «no route» was not said
		}
		wp_cache_set( $this->pathKey( $object_id, $lang ), ( null === $path ? self::NO_ROUTE : $path ), static::GROUP, self::TTL );
		return $this->path_memo[ $object_id . '|' . $lang ] = $path;
	}

	protected function pathKey( int $object_id, string $lang ): string {
		return static::cacheKey() . ':path:' . $object_id . ':' . $lang;
	}

	/** Cache namespace for the forward lookup. Bumping the (autoloaded) generation orphans every cached path in one O(1) write. */
	protected static function cacheKey(): string {
		if ( function_exists( 'wp_load_alloptions' ) ) {
			$all = wp_load_alloptions();
			if ( array_key_exists( static::GEN, $all ) ) {
				return 'r' . ( is_numeric( $all[ static::GEN ] ) ? (int) $all[ static::GEN ] : 0 );
			}
		}
		$gen = get_option( static::GEN, 1 );
		return 'r' . ( is_numeric( $gen ) ? (int) $gen : 0 );
	}

	/** Drop the request memo and move the cross-request generation. */
	protected function invalidate(): void {
		$this->syncBlog();
		$this->path_memo   = array();
		$this->preloaded   = array();
		$this->post_loaded = array();
		// Must clear too, or a write followed by a preload in the same request would
		// see an empty memo and refuse to re-warm it — every later lookup would then
		// fall through to a single-row query against data we just changed.
		$this->preload_tried = array();
		static::bumpGen();
	}

	/** Move the cross-request route generation (ServingPack::move()) without wiping forward memos. */
	public static function bumpGen(): void {
		ServingPack::move( static::GEN );
	}
}
