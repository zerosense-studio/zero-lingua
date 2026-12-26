<?php
/**
 * Builds translated-slug routes for taxonomy TERMS, the mirror of RoutesCollector: slug from the approved
 * translated name, a manual override winning, source slug as fallback; ancestors chained.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\Retry;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Seo\OriginalOnly;
use ZeroLingua\Store\MemoryState;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class TermRoutesCollector {

	/** Term meta: the term's name-hash (reverse lookup on translation change). */
	public const NAME_HASH_META = '_zl_name_hash';

	/** Term meta: manual per-language slug overrides ( lang => slug ). */
	public const OVERRIDES_META = '_zl_slug_overrides';

	public function __construct(
		private readonly Registry $registry,
		private readonly TermRoutes $routes,
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher
	) {}

	public function register(): void {
		add_action( 'created_term', array( $this, 'onSaveTerm' ), PHP_INT_MAX );
		add_action( 'edited_term', array( $this, 'onEditTerm' ), PHP_INT_MAX );
		add_action( 'delete_term', array( $this, 'onDeleteTerm' ) );
		add_action( 'edit_terms', array( $this, 'onBefore' ), 10, 2 );
		add_action( 'create_term', fn( $id, $tt_id, $taxonomy ) => $this->onBefore( $id, $taxonomy ), 1, 3 );
		// Translations changed → rebuild exactly the terms whose NAME hash is in
		// the purge set (runs once per request, on shutdown, off the response path).
		add_action( 'zero_lingua/translation_purge', array( $this, 'onTranslationsChanged' ), 10, 2 );
		add_action(
			Persisted::RETRY,
			function (): void {
				Retry::run(
					Retry::TERM,
					function ( array $ids ): void {
						array_map( array( $this, 'onEditTerm' ), $ids );
						Hooks::action( 'zero_lingua/routes_changed' ); // no save goes with it, so nothing else tells the page caches
					}
				);
				Retry::run(
					Retry::TERMS,
					function (): void {
						$since = MemoryState::failures();
						Retry::open( Retry::ALL ); // a process that dies in here owes them all the same
						$this->rebuildAll();
						if ( MemoryState::failures() === $since || ! Retry::later( Retry::TERMS, '' ) ) {
							Retry::later( Retry::ALL, '' ); // the posts', once these are in: a path may carry a category's
						}
					}
				);
			},
			9 // before the posts', whose paths may carry a category's
		);
		// Language added / removed / went live → keep the rows in step.
		add_action( 'zero_lingua/languages_changed', array( $this, 'onLanguagesChanged' ) );
	}

	/**
	 * The term AS STORED (`WP_Term::get_instance()`, no filters): every read here feeds a write,
	 * and a translating save context (REST under /es/, a language switch) would make get_term()
	 * return the TRANSLATED name and stamp the wrong hash.
	 *
	 * @return \WP_Term|null
	 */
	private static function stored( int $term_id ): ?\WP_Term {
		$term = \WP_Term::get_instance( $term_id );
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * A term about to change, noted before it does (Retry::open()).
	 *
	 * @param mixed $term_id
	 * @param mixed $taxonomy
	 */
	public function onBefore( $term_id, $taxonomy ): void {
		if ( is_numeric( $term_id ) && is_string( $taxonomy ) && self::isPublicTaxonomy( $taxonomy ) ) {
			Retry::open( Retry::TERM, (string) (int) $term_id );
		}
	}

	/** @param int|mixed $term_id */
	public function onSaveTerm( $term_id ): void {
		$since = MemoryState::failures();
		$term  = self::stored( is_numeric( $term_id ) ? (int) $term_id : 0 );
		if ( null === $term && is_numeric( $term_id ) ) {
			Retry::held( Retry::TERM, (int) $term_id, $since );
		}
		if ( ! $term instanceof \WP_Term || ! self::isPublicTaxonomy( $term->taxonomy ) ) {
			return;
		}
		$unit = $this->extractor->unit( (string) $term->name );
		if ( $unit ) {
			update_term_meta( $term->term_id, self::NAME_HASH_META, (string) $unit['hash'] );
		} else {
			delete_term_meta( $term->term_id, self::NAME_HASH_META );
		}

		// What the term answers at today, read from the TABLE once (TermRoutes::storedFor()),
		// never through pathFor(), whose cached path can outlive its row. An unchanged path is
		// not rewritten: each upsert bumps the term-routes cache generation. Same rule as
		// RoutesCollector::onSave() for posts.
		$stored = null;
		foreach ( $this->registry->enabled() as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				continue;
			}
			$code     = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$stored ??= $this->routes->storedFor( $term->term_id );
			$was      = $stored[ $code ] ?? null;
			$derived  = $this->slugFor( $term, $code );
			$path     = $this->fullPathFor( $term, $code, $derived );
			// Only a term that ARRIVES at a path asks who holds it, so one that moved nothing
			// stays one read. A pair an older build left on one path stays as the Router serves it.
			$slug = $was === $path ? $derived : RoutesCollector::freeSlug( $derived, fn( string $s ): bool => $this->taken( $term, $code, $this->fullPathFor( $term, $code, $s ), $was ) );
			if ( Retry::held( Retry::TERM, $term->term_id, $since ) ) { // as RoutesCollector::derive(): it keeps the address it has
				wp_cache_delete( $term->term_id, 'term_meta' );
				return;
			}
			if ( $slug !== $derived ) {
				$path = $this->fullPathFor( $term, $code, $slug );
				if ( null !== $this->suffixed ) {
					$this->suffixed[ (int) $term->term_id ] = true;
				} elseif ( ! WpmlCompat::importOpen() ) { // as RoutesCollector::derive()
					update_term_meta( $term->term_id, self::OVERRIDES_META, RoutesCollector::withSlug( get_term_meta( $term->term_id, self::OVERRIDES_META, true ), $code, $slug ) );
				}
			}
			if ( $was === $path ) {
				continue;
			}
			// The address it leaves answers 301 to the new one (L24987, as RoutesCollector does).
			if ( null !== $was ) {
				$this->routes->retire( $code, $was, $term->term_id );
			}
			if ( Retry::held( Retry::TERM, $term->term_id, $since ) ) {
				return;
			}
			$this->routes->upsert( $term->term_id, $code, $slug, $path );
		}
		Retry::held( Retry::TERM, $term->term_id, $since );
	}

	/**
	 * An edit can rename the term (new slug) which changes every DESCENDANT's
	 * full_path in a hierarchical taxonomy — rebuild the subtree.
	 *
	 * @param int|mixed $term_id
	 */
	public function onEditTerm( $term_id ): void {
		$id = is_numeric( $term_id ) ? (int) $term_id : 0;
		$this->onSaveTerm( $id );
		$term = self::stored( $id );
		if ( $term instanceof \WP_Term && is_taxonomy_hierarchical( $term->taxonomy ) ) {
			$since    = MemoryState::failures();
			$children = get_terms(
				array(
					'taxonomy'   => $term->taxonomy,
					'child_of'   => $term->term_id,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			Retry::held( Retry::TERM, $id, $since );
			foreach ( is_array( $children ) ? $children : array() as $child_id ) {
				$this->onSaveTerm( (int) $child_id );
			}
		}

		/**
		 * Fires after a term's routes changed (rename, translation, slug override). RoutesCollector listens:
		 * %category% permalink structures bake term slugs into POST paths, which must then be re-derived.
		 *
		 * @param int $term_id The term whose routes changed.
		 */
		Hooks::action( 'zero_lingua/term_routes_changed', $id );
	}

	/** @param int|mixed $term_id */
	public function onDeleteTerm( $term_id ): void {
		$this->routes->deleteForTerm( is_numeric( $term_id ) ? (int) $term_id : 0 );
	}

	/**
	 * @param int[]    $post_ids unused (posts rebuild through RoutesCollector)
	 * @param string[] $hashes   source hashes whose translations changed
	 */
	public function onTranslationsChanged( $post_ids, $hashes ): void {
		$hashes = array_values( array_filter( array_map( 'strval', (array) $hashes ) ) );
		if ( empty( $hashes ) ) {
			return;
		}
		$since    = MemoryState::failures();
		$term_ids = get_terms(
			array(
				'taxonomy'   => self::publicTaxonomies(),
				'hide_empty' => false,
				'fields'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded: only terms whose stamped name-hash changed this request.
					array(
						'key'     => self::NAME_HASH_META,
						'value'   => $hashes,
						'compare' => 'IN',
					),
				),
			)
		);
		// …and a term nobody stamped yet (created while the plugin slept or was off), found by the name whose
		// translation changed: stamped and routed here, by onEditTerm().
		// Only while the sweep is owed: past it, every term is stamped (activation owes it again, Core\Activator).
		$names     = get_option( 'zl_term_routes_v1' ) ? array() : array_values( $this->tm->rows()->sourcesForHashes( $hashes ) );
		$unstamped = array() === $names ? array() : get_terms(
			array(
				'taxonomy'   => self::publicTaxonomies(),
				'hide_empty' => false,
				'fields'     => 'ids',
				'name'       => $names,
				'meta_query' => array( array( 'key' => self::NAME_HASH_META, 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the names saved this request
			)
		);
		if ( MemoryState::failures() !== $since ) {
			array_map( static fn( string $hash ): bool => Retry::later( Retry::HASH, $hash ), $hashes );
		}
		foreach ( array_merge( is_array( $term_ids ) ? $term_ids : array(), is_array( $unstamped ) ? $unstamped : array() ) as $tid ) {
			$this->onEditTerm( (int) $tid );
		}
	}

	/**
	 * Language set changed: rebuild all rows, and drop rows of a language that no
	 * longer exists in the registry (rebuildAll only upserts enabled ones).
	 *
	 * @param string|mixed $code the language whose state changed
	 */
	public function onLanguagesChanged( $code ): void {
		if ( self::$owed ) {
			update_option( 'zl_term_routes_v1', 0, true ); // Migration::TABLE's sweep, by tandas
			return;
		}
		// Whoever wrote may hold another Registry; ours memoized the list before it (the CA rows a
		// fresh install missed until wp-admin, 13-11).
		$this->registry->forget();
		$code = sanitize_key( is_scalar( $code ) ? (string) $code : '' );
		if ( '' !== $code && null === $this->registry->get( $code ) ) {
			$this->routes->deleteForLang( $code );
		}
		$this->rebuildAll();
		// …and said once, as an edited term says it: a %category% structure bakes term slugs
		// into post paths, which Settings derived before this ran, from the source slugs of a
		// language that had no term routes yet (audit 03-10). 0: every term.
		Hooks::action( 'zero_lingua/term_routes_changed', 0 );
	}

	/** Recompute routes for every term of every public taxonomy (backfill / resync). */
	public function rebuildAll(): void {
		$ids = get_terms(
			array(
				'taxonomy'   => self::publicTaxonomies(),
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		// As RoutesCollector::rebuildAll(): no suffix is kept during the pass, and the terms that
		// got one are derived again at the end, once every term has moved.
		$this->suffixed = array();
		foreach ( is_array( $ids ) ? $ids : array() as $tid ) {
			$this->onSaveTerm( (int) $tid );
		}
		$again          = array_keys( $this->suffixed ?? array() );
		$this->suffixed = null;
		foreach ( $again as $tid ) {
			$this->onSaveTerm( (int) $tid );
		}
	}

	/**
	 * rebuildAll() by tandas, for the Upgrader's sweep (L26768): from the stored cursor, in term-id order, until
	 * $deadline; resumable and idempotent. The terms given a suffix are kept with the cursor and derived again
	 * at the end, once every term has moved, as rebuildAll() does. True once done.
	 */
	public function rebuildUntil( float $deadline ): bool {
		global $wpdb;
		$taxonomies     = self::publicTaxonomies();
		$state    = (array) get_option( Persisted::TERM_ROUTES_CURSOR, array() ) + array( 'after' => 0, 'again' => array() );
		$suffixed = array();
		foreach ( (array) $state['again'] as $again_id ) {
			if ( is_numeric( $again_id ) ) {
				$suffixed[ (int) $again_id ] = true;
			}
		}
		$this->suffixed = $suffixed;
		do {
			$ids = array() === $taxonomies ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN (" . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') AND term_id > %d ORDER BY term_id LIMIT 50', ...array_merge( $taxonomies, array( (int) $state['after'] ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core's table, placeholders built here
			if ( array() !== $taxonomies && MemoryState::readFailed() ) { // no list is not the end of the list
				$this->suffixed = null;
				return false;
			}
			foreach ( $ids as $tid ) {
				$this->onSaveTerm( (int) $tid );
				$state['after'] = (int) $tid;
			}
			$state['again'] = array_keys( $this->suffixed ?? array() );
			update_option( Persisted::TERM_ROUTES_CURSOR, $state, false ); // a batch done twice is the same batch
		} while ( array() !== $ids && microtime( true ) < $deadline );
		$this->suffixed = null;
		if ( array() !== $ids ) {
			return false;
		}
		foreach ( $state['again'] as $tid ) {
			$this->onSaveTerm( (int) $tid );
		}
		delete_option( Persisted::TERM_ROUTES_CURSOR );
		return true;
	}

	/** Set while the setup card's answer writes the languages: the rebuild of every term is owed, not done. */
	public static bool $owed = false;

	/** @var array<int,true>|null the terms this rebuildAll() pass gave a suffix to; null outside one */
	private ?array $suffixed = null;

	/**
	 * The term's slug for a language: manual override > translated (approved)
	 * name > source slug. Same derivation chain as posts (title → slug).
	 */
	public function slugFor( \WP_Term $term, string $lang ): string {
		$since     = MemoryState::failures();
		$overrides = get_term_meta( $term->term_id, self::OVERRIDES_META, true );
		if ( MemoryState::failures() !== $since ) {
			wp_cache_delete( $term->term_id, 'term_meta' ); // core keeps a failed read as «no meta»
		}
		$override = is_array( $overrides ) ? (string) ( $overrides[ $lang ] ?? '' ) : '';
		if ( '' !== $override ) {
			return $override;
		}
		return $this->translatedSlug( (string) $term->name, $lang, PostAbsent::TERM, $term->term_id ) ?? (string) $term->slug;
	}

	/**
	 * The slug the served translation of $text gives in $lang — slugFor() without the
	 * override; null when there is none, or when it stays in the original ($kind, $id: PostAbsent's).
	 * The panel's placeholder for a post's title too.
	 */
	public function translatedSlug( string $text, string $lang, string $kind, int $id ): ?string {
		$unit = OriginalOnly::covers( $kind, $id ) ? null : $this->extractor->unit( $text );
		// served() = approved AND not locked: a locked name falls through to the source
		// slug like an untranslated one. Uncached on purpose: slugFor() is a WRITE path,
		// and a miss memoized earlier in the request would bake the source slug in.
		$slug = $unit ? $this->slugOf( $this->tm->reader()->served( $unit['hash'], $lang ), $unit ) : '';
		return '' !== $slug ? $slug : null;
	}

	/**
	 * slugFor() for a LIST of terms in every language, with ONE read of the served names
	 * (TranslationMemory::servedMany() — the same rule, as fresh) instead of one per term
	 * and language (the panel's term rows show each term's slug per language).
	 *
	 * @param \WP_Term[] $terms
	 * @param string[]   $langs
	 * @return array<int,array<string,string>> term id => lang => slug
	 */
	public function slugsFor( array $terms, array $langs ): array {
		$units = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$units[ (int) $term->term_id ] = OriginalOnly::covers( PostAbsent::TERM, $term->term_id ) ? null : $this->extractor->unit( (string) $term->name );
			}
		}
		$served = $this->tm->reader()->servedMany( array_map( static fn( array $u ): string => (string) $u['hash'], array_filter( $units ) ), $langs );
		$out    = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$overrides = get_term_meta( $term->term_id, self::OVERRIDES_META, true );
			$unit      = $units[ (int) $term->term_id ] ?? null;
			foreach ( $langs as $lang ) {
				$override = is_array( $overrides ) ? (string) ( $overrides[ $lang ] ?? '' ) : '';
				$slug     = '' !== $override ? $override : ( $unit ? $this->slugOf( $served[ (string) $unit['hash'] ][ $lang ] ?? null, $unit ) : '' );
				$out[ (int) $term->term_id ][ $lang ] = '' !== $slug ? $slug : (string) $term->slug;
			}
		}
		return $out;
	}

	/**
	 * A served name as a slug — '' when there is none, or it sanitizes to nothing.
	 *
	 * @param array{hash:string,placeholders:array<int,string>} $unit
	 */
	private function slugOf( ?string $translated, array $unit ): string {
		if ( null === $translated ) {
			return '';
		}
		$reinjected = $this->hasher->reinject( $translated, $unit['placeholders'] );
		return sanitize_title( $reinjected ?? $translated );
	}

	/** The term's SOURCE slug chain (parent/child for hierarchical taxonomies). */
	public static function sourceChain( \WP_Term $term ): string {
		$parts = array();
		foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $ancestor_id ) {
			$ancestor = get_term( (int) $ancestor_id );
			if ( $ancestor instanceof \WP_Term ) {
				$parts[] = (string) $ancestor->slug;
			}
		}
		$parts[] = (string) $term->slug;
		return implode( '/', array_filter( $parts, static fn( string $segment ): bool => '' !== $segment ) );
	}

	/**
	 * The ancestors of these terms into the term cache, a level at a time: one read per level
	 * for the whole batch (_prime_term_caches()), so the get_ancestors() and get_term() of
	 * sourceChain() — CachePurge's archive subjects, LocalizedUrl::forTerm(), the sitemap's
	 * term archives — answer from the cache, and not one query per ancestor.
	 *
	 * @param \WP_Term[] $terms
	 */
	public static function primeAncestors( array $terms ): void {
		$seen  = array();
		$level = $terms;
		while ( array() !== $level && function_exists( '_prime_term_caches' ) ) {
			$parents = array();
			foreach ( $level as $term ) {
				$parent = (int) $term->parent;
				if ( $parent > 0 && ! isset( $seen[ $parent ] ) ) {
					$seen[ $parent ]    = true;
					$parents[ $parent ] = (string) $term->taxonomy;
				}
			}
			if ( array() === $parents ) {
				return;
			}
			_prime_term_caches( array_keys( $parents ), false );
			$level = array();
			foreach ( $parents as $parent => $taxonomy ) {
				$term = get_term( $parent, $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$level[] = $term;
				}
			}
		}
	}

	private function fullPathFor( \WP_Term $term, string $lang, string $slug ): string {
		if ( ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
			return $slug;
		}
		$parts = array();
		foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $ancestor_id ) {
			$ancestor = self::stored( (int) $ancestor_id );
			if ( $ancestor instanceof \WP_Term ) {
				$parts[] = $this->slugFor( $ancestor, $lang );
			}
		}
		$parts[] = $slug;
		return implode( '/', array_filter( $parts, static fn( string $segment ): bool => '' !== $segment ) );
	}

	/**
	 * Whether a path of $lang belongs to another term under the same taxonomy base — the Router serves one term
	 * per base there (L20920), so a category and a tag may share a path (L25029).
	 *
	 * @param string|null $held the path $term answers at in $lang today (the table's)
	 */
	private function taken( \WP_Term $term, string $lang, string $path, ?string $held ): bool {
		$base = UrlBases::taxonomyBase( $term->taxonomy );
		foreach ( $this->routes->resolveRanked( $lang, array( $path ) )[0] ?? array() as $id ) {
			$other = RoutesCollector::yields( $term->term_id, $id, $path === $held ) ? self::stored( $id ) : null;
			if ( null !== $other && UrlBases::taxonomyBase( $other->taxonomy ) === $base ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] */
	private static function publicTaxonomies(): array {
		return array_values( get_taxonomies( array( 'public' => true ) ) );
	}

	private static function isPublicTaxonomy( string $taxonomy ): bool {
		$tax = get_taxonomy( $taxonomy );
		return $tax && ! empty( $tax->public );
	}
}
