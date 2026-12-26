<?php
/**
 * Translated-slug routing table, both ways: (lang, full_path) → post_id for requests, (post_id, lang) →
 * full_path for links.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class Routes extends RouteTable {

	protected const ID                 = 'post_id';
	protected const GROUP              = 'zl_routes';
	protected const GEN                = Persisted::ROUTES_GEN;
	protected const PACK_KIND          = 'p';
	protected const RESOLVE_FILLS_MEMO = true;

	/** What one pruneRetired() call takes at most: deleted posts, and copied rows. */
	public const PRUNE_BATCH = 500;

	protected static function table(): string {
		return Schema::routes();
	}

	protected static function oldTable(): ?string {
		return Schema::has( Schema::ROUTES_OLD_SINCE ) ? Schema::routesOld() : null;
	}

	/**
	 * pathFor() for many posts in one language, caching «no route» for misses.
	 *
	 * @param int[] $post_ids
	 */
	public function primeMissing( array $post_ids, string $lang ): void {
		if ( null !== $this->routePack( false ) ) {
			return;
		}
		$miss = $this->missingPairs( $post_ids, array( $lang ) )[ $lang ] ?? array();
		if ( array() === $miss ) {
			return;
		}
		$this->primePosts( array_keys( $miss ) );
		foreach ( array_keys( $miss ) as $post_id ) {
			if ( ! array_key_exists( $post_id . '|' . $lang, $this->path_memo ) ) {
				$this->remember( $post_id, $lang, null );
			}
		}
	}

	/**
	 * Source post_names of posts that carry a translated route in $lang (from OPcache pack), or null if unavailable.
	 *
	 * @return array<string,true>|null
	 */
	public function routedSourceSlugs( string $lang ): ?array {
		$this->syncBlog();
		if ( '' === $lang ) {
			return array();
		}
		$pack = $this->routePack();
		if ( null === $pack || ! isset( $pack['slugs'] ) ) {
			return null;
		}
		return $pack['slugs'][ $lang ] ?? array();
	}

	/** Did this language's preload stop at the cap — so a route missing from the memo may still exist? */
	public function truncated( string $lang ): bool {
		$this->syncBlog();
		return isset( $this->preload_tried[ $lang ] ) && ! isset( $this->preloaded[ $lang ] );
	}

	/**
	 * Loads every language's route of these posts into the memo and object cache.
	 *
	 * @param int[] $post_ids
	 */
	public function primePosts( array $post_ids ): void {
		$this->syncBlog();
		if ( null !== $this->routePack( false ) ) {
			return;
		}
		$ids = array();
		foreach ( $post_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! isset( $this->post_loaded[ $id ] ) ) {
				$ids[ $id ] = true;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		// full_path read as a column, never via get_var: the front page's '' stays a route.
		foreach ( $this->fetchByIds( array_keys( $ids ) ) as $row ) {
			$post_id = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			$lang    = is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '';
			if ( ! array_key_exists( $post_id . '|' . $lang, $this->path_memo ) ) {
				$path = is_scalar( $row['full_path'] ?? null ) ? (string) $row['full_path'] : '';
				$this->remember( $post_id, $lang, $path );
			}
		}
		foreach ( array_keys( $ids ) as $id ) {
			$this->post_loaded[ $id ] = true;
		}
	}

	/**
	 * Routes of a page's worth of paths at once (path => post id, absent = not a route), for Frontend\ServedLinks:
	 * no query per link.
	 *
	 * @param string[] $paths edge-slash-free, as the table stores them
	 * @return array<string,int>
	 */
	public function resolveMany( string $lang, array $paths ): array {
		$this->syncBlog();
		$paths = array_values( array_unique( array_filter( array_map( static fn( $p ): string => trim( (string) $p, '/' ), $paths ), static fn( string $p ): bool => '' !== $p ) ) );
		if ( '' === $lang || array() === $paths ) {
			return array();
		}
		$out  = array();
		$pack = $this->routePack();
		if ( null !== $pack ) {
			$can_use = $pack['ascii'];
			if ( ! $can_use ) {
				$can_use = true;
				foreach ( $paths as $p ) {
					if ( 1 === preg_match( '/[^\x00-\x7F]/', $p ) ) {
						$can_use = false;
						break;
					}
				}
			}
			if ( $can_use ) {
				$lang_paths = $pack['by_path'][ $lang ] ?? array();
				foreach ( $paths as $p ) {
					$ids = $lang_paths[ strtolower( $p ) ] ?? array();
					if ( array() !== $ids ) {
						$out[ $p ] = $ids[0];
					}
				}
				return $out;
			}
		}
		if ( isset( $this->preloaded[ $lang ] ) ) {
			$want = array_flip( $paths );
			$tail = '|' . $lang;
			foreach ( $this->path_memo as $key => $path ) {
				if ( null !== $path && str_ends_with( (string) $key, $tail ) && isset( $want[ $path ] ) && ! isset( $out[ $path ] ) ) {
					$out[ $path ] = (int) $key;
				}
			}
			return $out;
		}
		global $wpdb;
		$table = Schema::routes();
		$in    = MemoryState::placeholders( count( $paths ), '%s', ', ' );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, full_path FROM {$table} WHERE lang = %s AND full_path IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %s per path
				array_merge( array( $lang ), $paths )
			),
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$path = (string) ( $row['full_path'] ?? '' );
			if ( '' !== $path && ! isset( $out[ $path ] ) ) {
				$out[ $path ] = (int) $row['post_id'];
			}
		}
		return $out;
	}

	/**
	 * One bounded batch of the one-time `zl_routes_old_pruned_v1` sweep: rows of posts that no
	 * longer exist, and copies of a row except the newest (the one lookupOld() reads).
	 */
	public function pruneRetired( int $batch = self::PRUNE_BATCH ): bool {
		$table = self::oldTable();
		if ( null === $table ) {
			return true;
		}
		global $wpdb;
		$posts   = $wpdb->posts;
		$gone    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT o.post_id FROM {$table} o LEFT JOIN {$posts} p ON p.ID = o.post_id WHERE p.ID IS NULL LIMIT %d", $batch ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$removed = 0;
		if ( array() !== $gone ) {
			$in       = MemoryState::placeholders( count( $gone ), '%d', ', ' );
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id IN ({$in})", ...$gone ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		}
		$copied = (array) $wpdb->get_results( $wpdb->prepare( "SELECT lang, full_path, post_id, COUNT(*) AS n, MAX(retired_at) AS newest FROM {$table} GROUP BY lang, full_path, post_id HAVING n > 1 LIMIT %d", $batch ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		foreach ( $copied as $row ) {
			$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE lang = %s AND full_path = %s AND post_id = %d AND retired_at <= %s ORDER BY retired_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(string) $row['lang'],
					(string) $row['full_path'],
					(int) $row['post_id'],
					(string) $row['newest'],
					(int) $row['n'] - 1
				)
			);
		}
		if ( $removed > 0 ) {
			static::bumpGen();
		}
		return ( count( $gone ) < $batch && count( $copied ) < $batch ) || 0 === $removed;
	}

	/**
	 * The post that last answered at $full_path in $lang before moving away, or null.
	 * Read by the Router ONLY after the live lookup has missed (live always wins).
	 */
	public function lookupOld( string $lang, string $full_path ): ?int {
		$pack = $this->routePack();
		if ( null !== $pack ) {
			if ( ! $pack['has_old'] ) {
				return null;
			}
			$trimmed = trim( $full_path, '/' );
			if ( isset( $pack['old'] ) && ( $pack['ascii'] || 0 === preg_match( '/[^\x00-\x7F]/', $trimmed ) ) ) {
				$ids = $pack['old'][ $lang ][ strtolower( $trimmed ) ] ?? array();
				return $ids[0] ?? null;
			}
		}
		$sql = self::retiredSql( $lang, $full_path, true );
		if ( null === $sql ) {
			return null;
		}
		global $wpdb;
		$id = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return null !== $id ? (int) $id : null;
	}

	/** Every language of the post in one read (switcher + hreflang ask them in a row). */
	protected function miss( int $post_id, string $lang ): ?string {
		global $wpdb;
		$table  = Schema::routes();
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT lang, full_path FROM {$table} WHERE post_id = %d", $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$result = null;
		foreach ( $rows as $row ) {
			$row_lang = (string) $row['lang'];
			if ( $row_lang === $lang ) {
				$result = (string) $row['full_path'];
			} elseif ( ! array_key_exists( $post_id . '|' . $row_lang, $this->path_memo ) ) {
				$this->remember( $post_id, $row_lang, (string) $row['full_path'] );
			}
		}
		$this->post_loaded[ $post_id ] = true;
		return $this->remember( $post_id, $lang, $result );
	}

	public function deleteForPost( int $post_id ): void {
		$this->deleteRows( $post_id, false );
	}

	/**
	 * These posts' live routes as stored, uncached (Wpml\ImportRows::postRows()).
	 *
	 * @param list<int> $post_ids
	 * @return array<int,array<string,mixed>>
	 */
	public function rowsOfPosts( array $post_ids ): array {
		global $wpdb;
		$in     = implode( ',', array_map( 'intval', $post_ids ) );
		$routes = Schema::routes();
		return (array) $wpdb->get_results( "SELECT post_id, lang, slug, full_path FROM {$routes} WHERE post_id IN ({$in}) ORDER BY post_id, lang", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- our table, ints.
	}
}
