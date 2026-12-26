<?php
/**
 * Translated-slug routing table for taxonomy terms (mirror of Routes):
 * (lang, full_path) → term_id for requests, (term_id, lang) → full_path for links.
 * full_path is the slug chain without the taxonomy base (UrlBases maps that per language).
 * Only non-default languages have rows.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Store;

use ZeroLingua\Core\Persisted;

final class TermRoutes extends RouteTable {

	protected const ID        = 'term_id';
	protected const GROUP     = 'zl_term_routes';
	protected const GEN       = Persisted::TERM_ROUTES_GEN;
	protected const PACK_KIND = 't';

	protected static function table(): string {
		return Schema::termRoutes();
	}

	protected static function oldTable(): ?string {
		return Schema::has( Schema::TERM_ROUTES_OLD_SINCE ) ? Schema::termRoutesOld() : null;
	}

	/**
	 * pathFor() for many terms in these languages, caching «no route» for misses.
	 *
	 * @param int[]    $term_ids
	 * @param string[] $langs
	 */
	public function primeMissing( array $term_ids, array $langs ): void {
		if ( null !== $this->routePack( false ) ) {
			return;
		}
		$miss = $this->missingPairs( $term_ids, $langs );
		if ( array() === $miss ) {
			return;
		}
		if ( null !== $this->routePack( true ) ) {
			return;
		}
		$ids = array();
		foreach ( $miss as $pairs ) {
			$ids += $pairs;
		}
		foreach ( $this->fetchByIds( array_keys( $ids ), array_map( 'strval', array_keys( $miss ) ) ) as $row ) {
			$term_id = is_numeric( $row['term_id'] ?? null ) ? (int) $row['term_id'] : 0;
			$lang    = is_scalar( $row['lang'] ?? null ) ? (string) $row['lang'] : '';
			if ( isset( $miss[ $lang ][ $term_id ] ) ) {
				unset( $miss[ $lang ][ $term_id ] );
				$path = is_scalar( $row['full_path'] ?? null ) ? (string) $row['full_path'] : '';
				$this->remember( $term_id, $lang, $path );
			}
		}
		foreach ( $miss as $lang => $pairs ) {
			foreach ( array_keys( $pairs ) as $term_id ) {
				$this->remember( $term_id, $lang, null );
			}
		}
	}

	/** @var array<int,true> posts a query handed back whose terms pathFor() has not asked yet (expectPosts()). */
	private array $expected = array();

	protected function syncBlog(): bool {
		$changed = parent::syncBlog();
		if ( $changed ) {
			$this->expected = array();
		}
		return $changed;
	}

	/**
	 * Note the posts a query found (LinkLocalizer, at `the_posts`): past the cap,
	 * pathFor()'s next miss asks all their cached terms at once.
	 *
	 * @param int[] $post_ids
	 */
	public function expectPosts( array $post_ids ): void {
		$this->syncBlog();
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( count( $this->expected ) >= self::PRELOAD_CAP ) {
				return;
			}
			if ( $post_id > 0 ) {
				$this->expected[ $post_id ] = true;
			}
		}
	}

	/**
	 * The public terms of these posts, read from WordPress' caches alone (no query).
	 *
	 * @param int[] $post_ids
	 * @return int[]
	 */
	public static function termsOf( array $post_ids ): array {
		$public = array_flip( array_map( 'strval', (array) get_taxonomies( array( 'public' => true ) ) ) );
		$ids    = array();
		foreach ( $post_ids as $post_id ) {
			$post = wp_cache_get( $post_id, 'posts' );
			$type = is_object( $post ) ? (string) ( $post->post_type ?? '' ) : '';
			foreach ( '' !== $type ? get_object_taxonomies( $type ) : array() as $taxonomy ) {
				$terms = isset( $public[ $taxonomy ] ) ? wp_cache_get( $post_id, $taxonomy . '_relationships' ) : false;
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$ids[ (int) ( $term instanceof \WP_Term ? $term->term_id : $term ) ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	/**
	 * pathFor()'s miss: lazy preload on first miss (most pages render no term link),
	 * then batch-prime listed posts' terms past the cap, then single-row fallback.
	 */
	protected function miss( int $term_id, string $lang ): ?string {
		$memo = $term_id . '|' . $lang;
		$this->preload( $lang );
		if ( array_key_exists( $memo, $this->path_memo ) ) {
			return $this->path_memo[ $memo ];
		}
		if ( isset( $this->preloaded[ $lang ] ) ) {
			return $this->path_memo[ $memo ] = null;
		}
		if ( array() !== $this->expected ) {
			$terms          = self::termsOf( array_keys( $this->expected ) );
			$this->expected = array();
			$this->primeMissing( array_merge( array_slice( $terms, 0, self::PRELOAD_CAP - 1 ), array( $term_id ) ), array( $lang ) );
			if ( array_key_exists( $memo, $this->path_memo ) ) {
				return $this->path_memo[ $memo ];
			}
		}

		global $wpdb;
		$table = Schema::termRoutes();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT full_path FROM {$table} WHERE term_id = %d AND lang = %s", $term_id, $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $this->remember( $term_id, $lang, null !== $row ? (string) $row['full_path'] : null );
	}

	/**
	 * The terms that retired $full_path in $lang, newest first (multiple taxonomies may share a path).
	 *
	 * @return int[]
	 */
	public function lookupOld( string $lang, string $full_path ): array {
		$pack = $this->routePack();
		if ( null !== $pack ) {
			if ( ! $pack['has_old'] ) {
				return array();
			}
			$trimmed = trim( $full_path, '/' );
			if ( isset( $pack['old'] ) && ( $pack['ascii'] || 0 === preg_match( '/[^\x00-\x7F]/', $trimmed ) ) ) {
				return $pack['old'][ $lang ][ strtolower( $trimmed ) ] ?? array();
			}
		}
		$sql = self::retiredSql( $lang, $full_path, false );
		global $wpdb;
		return null !== $sql ? array_map( 'intval', (array) $wpdb->get_col( $sql ) ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public function deleteForTerm( int $term_id ): void {
		$this->deleteRows( $term_id, true );
	}
}
