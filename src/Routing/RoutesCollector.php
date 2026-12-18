<?php
/**
 * Builds a post's translated-slug routes on save: slug from the translated title, a manual override winning,
 * source post_name as fallback; hierarchical types chain ancestors.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Routing;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Core\PostWalk;
use ZeroLingua\Core\WpmlCompat;
use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TermRoutes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class RoutesCollector {

	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/** Post meta: manual per-language slug overrides ( lang => slug ). */
	public const OVERRIDES_META = '_zl_slug_overrides';

	/** Cron hook for the deferred, term-driven full route rebuild. */
	public const REBUILD_EVENT = Persisted::REBUILD_ROUTES;

	/** How long to wait before the rebuild runs, so a burst of writes collapses into one. */
	private const REBUILD_DELAY = 60;

	/** A `routes_changed` is already waiting for `shutdown` in this request (announce()). */
	private bool $announce_armed = false;

	/** @var array<int,true> posts published in this request: they ARRIVE at their address (takenBy()). */
	private array $arrived = array();

	public function __construct(
		private readonly Registry $registry,
		private readonly Routes $routes,
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Hasher $hasher,
		private readonly UrlBases $bases,
		private readonly TermRoutes $term_routes
	) {}

	public function register(): void {
		add_action( 'save_post', array( $this, 'onSave' ), PHP_INT_MAX, 2 );
		add_action( 'before_delete_post', array( $this, 'onDelete' ) );
		add_action( 'wp_trash_post', array( $this, 'onTrash' ) );
		// A translation change can move a post's address (a translated or locked title),
		// as TermRoutesCollector does for terms. Bounded: flushPurge() has already
		// resolved the affected posts, so only those are rebuilt, never rebuildAll().
		add_action( 'zero_lingua/translation_purge', array( $this, 'onTranslationsChanged' ), 10, 2 );
		// %category% structures bake term slugs into post paths, so a term-route
		// change (translated name approved, manual term-slug override) must
		// re-derive post routes.
		add_action( 'zero_lingua/term_routes_changed', array( $this, 'onTermRoutesChanged' ) );
		add_action( self::REBUILD_EVENT, array( $this, 'rebuildAll' ) );
		// The front page moves without a save (Settings → Reading). See onFrontPageChanged().
		add_action( 'update_option_page_on_front', array( $this, 'onFrontPageChanged' ), 10, 3 );
		add_action( 'update_option_show_on_front', array( $this, 'onFrontPageChanged' ), 10, 3 );
		add_action( 'transition_post_status', array( $this, 'onTransition' ), 10, 3 );
	}

	/**
	 * A post published in this request ARRIVES at its address (takenBy()).
	 *
	 * @param mixed $new_status
	 * @param mixed $old_status
	 * @param mixed $post core can hand null
	 */
	public function onTransition( $new_status, $old_status, $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof \WP_Post ) {
			$this->arrived[ $post->ID ] = true;
		}
	}

	/**
	 * Rebuild the routes of the page leaving and the page becoming the static front page (its route is ''), since
	 * Settings → Reading saves neither.
	 *
	 * @param mixed  $old    the option's previous value
	 * @param mixed  $value  its new value
	 * @param string $option which of the two
	 */
	public function onFrontPageChanged( $old, $value, $option = '' ): void {
		if ( 'page_on_front' === $option ) {
			$ids = array(
				is_numeric( $old ) ? (int) $old : 0,
				is_numeric( $value ) ? (int) $value : 0,
			);
		} else {
			$front = get_option( 'page_on_front' );
			$ids   = array( is_numeric( $front ) ? (int) $front : 0 );
		}
		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return;
		}
		$moved = false;
		foreach ( $ids as $id ) {
			$post  = get_post( $id );
			$moved = ( $post instanceof \WP_Post && $this->derive( $id, $post ) ) || $moved;
		}
		if ( $moved ) {
			$this->announce();
		}
	}

	/** `zero_lingua/routes_changed` (the sitemap and every page cache), once per request, at `shutdown` — the shape Lang\ContentLanguages uses. */
	private function announce(): void {
		if ( $this->announce_armed ) {
			return;
		}
		$this->announce_armed = true;
		add_action(
			'shutdown',
			function (): void {
				$this->announce_armed = false;
				Hooks::action( 'zero_lingua/routes_changed' );
			}
		);
	}

	/**
	 * Rebuild the routes of posts whose ADDRESS a translation change can move: those whose title is among the
	 * changed hashes, or that have a parent (a parent's title arrives with the parent only).
	 *
	 * @param int[]         $post_ids
	 * @param string[]|null $hashes The changed hashes, when the caller says them.
	 */
	public function onTranslationsChanged( $post_ids, $hashes = null ): void {
		$changed = is_array( $hashes ) ? array_flip( array_map( 'strval', $hashes ) ) : null;
		// Every owner's row in ONE read, not a get_post() each: the owners of a shared
		// sentence are many, and only their titles are looked at.
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'intval', (array) $post_ids ), false, false );
		}
		foreach ( (array) $post_ids as $pid ) {
			$post = get_post( (int) $pid );
			if ( $post && ( null === $changed || $this->addressReads( $post, $changed ) ) ) {
				$this->onSave( (int) $pid, $post );
			}
		}
	}

	/**
	 * Can this write move this post's address: is one of these hashes its title, or is
	 * it a child (see onTranslationsChanged())?
	 *
	 * @param array<string,int> $changed hash => anything
	 */
	private function addressReads( \WP_Post $post, array $changed ): bool {
		if ( (int) $post->post_parent > 0 ) {
			return true;
		}
		$unit = $this->extractor->unit( (string) $post->post_title );
		return null !== $unit && isset( $changed[ (string) $unit['hash'] ] );
	}

	/**
	 * Queue the full rebuild. No-op unless the permalink structure embeds %category%. Deferred, never inline: the
	 * trigger is a translation write (reachable by a Contributor) and rebuildAll() is O(posts × languages).
	 */
	public function onTermRoutesChanged(): void {
		$perm = get_option( 'permalink_structure' );
		if ( ! is_string( $perm ) || ! str_contains( $perm, '%category%' ) ) {
			return;
		}
		if ( wp_next_scheduled( self::REBUILD_EVENT ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::REBUILD_DELAY, self::REBUILD_EVENT );
	}

	/**
	 * Drop a post's routes when it is trashed (else they linger as orphans that resolve stale URLs).
	 *
	 * @param int $post_id
	 */
	public function onTrash( $post_id ): void {
		$this->routes->deleteForPost( (int) $post_id );
	}

	/**
	 * Drop a deleted post's routes and the addresses it retired (Routes::forgetRetired()).
	 *
	 * @param int $post_id
	 */
	public function onDelete( $post_id ): void {
		$this->routes->deleteForPost( (int) $post_id );
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post ) {
			if ( in_array( $post->post_type, array( 'revision', 'wp_block' ), true ) || 'auto-draft' === $post->post_status ) {
				return;
			}
			$type = get_post_type_object( $post->post_type );
			if ( $type && empty( $type->public ) ) {
				return;
			}
		}
		$this->routes->forgetRetired( (int) $post_id );
	}

	/** Drop every route row for a language (called when a language is removed). */
	public function deleteLang( string $lang ): void {
		$this->routes->deleteForLang( $lang );
	}

	/**
	 * Recompute routes for every public post (after translations change, and from the admin
	 * rebuild button). Unbounded by design, so the ceilings are raised first: a half-done
	 * rebuild leaves translated URLs 404ing.
	 */
	public function rebuildAll(): void {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.set_time_limit
		}
		$ids = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'      => self::STATUSES,
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		// A suffix is decided once the whole pass has moved: the post that holds a path may
		// leave it later in the same pass (WPML's -2 product, behind the one that held -2 until
		// its own turn). So the pass keeps no suffix and notes who got one; those, and only
		// those, are derived again at the end, where a suffix that still holds is kept.
		$this->suffixed = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$this->onSave( (int) $id, $post );
			}
			PostWalk::release( (int) $id );
		}
		$again          = array_keys( $this->suffixed ?? array() );
		$this->suffixed = null;
		foreach ( $again as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$this->onSave( (int) $id, $post );
			}
			PostWalk::release( (int) $id );
		}
	}

	/** @var array<int,true>|null the posts this rebuildAll() pass gave a suffix to; null outside one */
	private ?array $suffixed = null;

	/** @param mixed $post See Translate\Collector::onSave() — core can hand null. */
	public function onSave( int $post_id, $post ): void {
		$this->derive( $post_id, $post );
	}

	/**
	 * onSave(), answering whether a route was written — what onFrontPageChanged() asks.
	 *
	 * @param mixed $post
	 */
	private function derive( int $post_id, $post ): bool {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return false;
		}
		if ( 'wp_block' === $post->post_type || ! in_array( $post->post_status, self::STATUSES, true ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || empty( $type->public ) || ( empty( $type->_builtin ) && false === $type->rewrite ) ) {
			return false;
		}
		$wrote = false;

		$is_front = self::isFrontPage( $post_id );
		// Once per POST, and only if some language asks: what WordPress serves this post
		// at does not vary by language, and get_permalink() is the costly call here.
		$source_path = null;
		// What this post answers at today, read from the TABLE before any write
		// (Routes::storedFor()): a moved path is retired so the Router can 301 it, and a
		// rebuild that writes back what it read retires nothing. Never through pathFor(),
		// whose cached path can outlive the row. A new post (null) has nobody to redirect.
		$stored = null;

		foreach ( $this->registry->enabled() as $lang ) {
			if ( ! empty( $lang['default'] ) ) {
				continue;
			}
			$code       = is_scalar( $lang['code'] ?? null ) ? (string) $lang['code'] : '';
			$stored   ??= $this->routes->storedFor( $post_id );
			$previous   = $stored[ $code ] ?? null;
			// The static front page has no slug — its localized URL is the bare
			// language root (/es/), never /es/<translated-slug>.
			if ( $is_front ) {
				$slug = '';
				$path = '';
			} else {
				$source_path ??= self::sourcePath( $post );
				$taken         = $this->takenBy( $post, $code, $previous );
				$derived       = $this->slugFor( $post, $code );
				$slug          = self::freeSlug( $derived, fn( string $s ): bool => $taken( $this->fullPathFor( $post, $code, $s, $source_path ) ) );
				$path          = $this->fullPathFor( $post, $code, $slug, $source_path );
				if ( $slug !== $derived && null !== $this->suffixed ) {
					$this->suffixed[ $post_id ] = true;
				} elseif ( $slug !== $derived && ! WpmlCompat::importOpen() ) {
					update_post_meta( $post_id, self::OVERRIDES_META, self::withSlug( get_post_meta( $post_id, self::OVERRIDES_META, true ), $code, $slug ) );
				}
			}
			// Unchanged is not rewritten: an upsert bumps the routes cache generation,
			// and a save that moves nothing must not invalidate every cached address.
			if ( $previous === $path ) {
				continue;
			}
			$this->routes->upsert( $post_id, $code, $slug, $path );
			$wrote = true;
			// The language root ('' — a page that stops being the static front page) is no
			// address to retire: the root belongs to whichever page is the front page. Such
			// a page wears its own address again, and a retired row naming it for this page
			// goes (Routes::unretire()).
			if ( null !== $previous && '' !== $previous ) {
				$this->routes->retire( $code, $previous, $post_id );
			} elseif ( '' === $previous ) {
				$this->routes->unretire( $code, $path, $post_id );
			}
		}
		return $wrote;
	}

	/**
	 * $slug, or the first free $slug-2, $slug-3… (as wp_unique_post_slug()), giving up after
	 * 100. A suffix is MATERIALIZED into `_zl_slug_overrides` (L25029), so it stays and is
	 * editable; not while a WPML import is open (the other one is WPML's copy, soon trashed).
	 *
	 * @param callable(string):bool $taken
	 */
	public static function freeSlug( string $slug, callable $taken ): string {
		if ( '' === $slug ) {
			return $slug;
		}
		for ( $n = 1, $try = $slug; $n < 100; $try = $slug . '-' . ( ++$n ) ) {
			if ( ! $taken( $try ) ) {
				return $try;
			}
		}
		return $slug;
	}

	/**
	 * Whether a path of $lang belongs to another public post (yields()). A draft is no
	 * claim; nor is anything when $post is not public, since nobody is served it there.
	 *
	 * @param string|null $held the path $post answers at in $lang today (the table's)
	 * @return callable(string):bool
	 */
	private function takenBy( \WP_Post $post, string $lang, ?string $held ): callable {
		if ( ! is_post_publicly_viewable( $post ) ) {
			return static fn(): bool => false;
		}
		$arrived = isset( $this->arrived[ $post->ID ] );
		return fn( string $path ): bool => null !== Router::firstViewable(
			array_filter( $this->routes->resolveRanked( $lang, array( $path ) )[0] ?? array(), static fn( int $id ): bool => self::yields( $post->ID, $id, ! $arrived && $path === $held ) )
		);
	}

	/**
	 * Whether $self moves off a path $other also holds.
	 *
	 * @param bool $holds $self already answers at the path
	 */
	public static function yields( int $self, int $other, bool $holds ): bool {
		return $other !== $self && ( ! $holds || $other < $self );
	}

	/**
	 * A stored `_zl_slug_overrides` with $slug for $lang.
	 *
	 * @param mixed $overrides
	 * @return array<string,string>
	 */
	public static function withSlug( $overrides, string $lang, string $slug ): array {
		$overrides          = is_array( $overrides ) ? $overrides : array();
		$overrides[ $lang ] = $slug;
		return $overrides;
	}

	/** Whether this post is the static front page — which has NO slug in any language (its localized URL is the bare language root, /es/). */
	public static function isFrontPage( int $post_id ): bool {
		$front = get_option( 'page_on_front' );
		return 'page' === get_option( 'show_on_front' ) && is_numeric( $front ) && (int) $front === $post_id;
	}

	/** Manual override > translated (approved) title > source post_name. */
	public function slugFor( \WP_Post $post, string $lang ): string {
		$overrides = get_post_meta( $post->ID, self::OVERRIDES_META, true );
		$override  = is_array( $overrides ) ? (string) ( $overrides[ $lang ] ?? '' ) : '';
		if ( '' !== $override ) {
			return $override;
		}
		$title = (string) $post->post_title;
		$unit  = $this->extractor->unit( $title );
		if ( $unit ) {
			// served() = approved AND not locked, uncached — write path: a stale
			// memoized miss would persist the source slug (see TermRoutesCollector).
			// A locked title is not prose, so its slug is the source's too: the URL
			// must not assert a translation the page refuses to show.
			$translated = $this->tm->reader()->served( $unit['hash'], $lang );
			if ( null !== $translated ) {
				$reinjected = $this->hasher->reinject( $translated, $unit['placeholders'] );
				$slug       = sanitize_title( $reinjected ?? $translated );
				if ( '' !== $slug ) {
					return $slug;
				}
			}
		}
		return $post->post_name ?: sanitize_title( $title );
	}

	/**
	 * Every join below filters on '' EXPLICITLY, never on falsiness: '0' is a legal
	 * slug (sanitize_title('0') === '0') and must keep its segment.
	 *
	 * @param string $source_path What WordPress serves this post at, relative to the
	 *                            install root — computed once per post by onSave().
	 */
	private function fullPathFor( \WP_Post $post, string $lang, string $slug, string $source_path ): string {
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$parts = array();
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor_id ) {
				$ancestor = get_post( $ancestor_id );
				if ( $ancestor ) {
					$parts[] = $this->slugFor( $ancestor, $lang );
				}
			}
			$parts[] = $slug;
			$path = implode( '/', array_filter( $parts, static fn( string $segment ): bool => '' !== $segment ) );
			// The ancestor chain is only the TAIL of a hierarchical URL: a hierarchical
			// CPT is served under its rewrite base (/company/team/marco/) like a flat
			// one, and the stored path must equal the visitor's URL.
			$front = self::frontOf( $source_path, (string) get_page_uri( $post ) );
			return '' === $front ? $path : $this->bases->localizeBase( $lang, $front, self::baseKinds( $post->post_type ) ) . '/' . $path;
		}

		// Non-hierarchical: rebuild from the SOURCE permalink path so static bases are in
		// the stored path (else resolve() never matches), swapping in the translated slug
		// and mapping the bases. Drafts (?p=…) keep the bare slug; publish re-runs onSave.
		$path = $source_path;
		if ( '' === $path ) {
			return $slug;
		}
		$segments = explode( '/', $path );
		$idx      = array_search( $post->post_name, $segments, true );
		if ( false !== $idx ) {
			$segments[ $idx ] = $slug;
		}
		// %category% support: segments that are the post's own category-chain
		// slugs swap for their translated slugs (falling back to source).
		$perm = get_option( 'permalink_structure' );
		if ( 'post' === $post->post_type && is_string( $perm ) && str_contains( $perm, '%category%' ) ) {
			$chain = $this->categoryChainSlugs( $post );
			foreach ( $segments as $i => $segment ) {
				if ( $i !== $idx && isset( $chain[ $segment ] ) ) {
					$translated = $this->term_routes->pathFor( $chain[ $segment ], $lang );
					if ( null !== $translated && '' !== $translated ) {
						$segments[ $i ] = basename( $translated );
					}
				}
			}
		}
		// A CPT's permastruct is <front><rewrite base>/%type%, all static, possibly several
		// segments; `post` keeps the leading-base-only swap below (its structure may carry
		// %category% or dates, and its front is one base).
		if ( 'post' !== $post->post_type && is_int( $idx ) && $idx > 0 ) {
			$front = $this->bases->localizeBase( $lang, implode( '/', array_slice( $segments, 0, $idx ) ), self::baseKinds( $post->post_type ) );
			$tail  = implode( '/', array_filter( array_slice( $segments, $idx ), static fn( string $segment ): bool => '' !== $segment ) );
			return trim( $front . '/' . $tail, '/' );
		}
		return $this->bases->localizePath( $lang, implode( '/', array_filter( $segments, static fn( string $segment ): bool => '' !== $segment ) ), array( UrlBases::FRONT ) );
	}

	/**
	 * The kinds whose bases a post of this type is served under: the permalink front and the type's own rewrite
	 * base.
	 *
	 * @return string[]
	 */
	private static function baseKinds( string $post_type ): array {
		return array( UrlBases::FRONT, UrlBases::postKind( $post_type ) );
	}

	/**
	 * The post's SOURCE permalink as an install-relative path ('' for a draft). The install
	 * subdirectory comes from the OPTION: a language-filtered home_url() would persist a wrong
	 * full_path.
	 */
	private static function sourcePath( \WP_Post $post ): string {
		$source = LinkLocalizer::sourcePermalink( $post->ID );
		$home   = HomeUrl::path();
		$path   = trim( (string) wp_parse_url( $source, PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		return $path;
	}

	/**
	 * The static segments in front of a hierarchical post's slug chain, found by subtracting
	 * the chain from the served path (rewrite args disagree with each other). '' when they do
	 * not line up (pages, drafts, rewritten permalinks): store the chain alone, safely.
	 */
	private static function frontOf( string $path, string $uri ): string {
		$uri = trim( $uri, '/' );
		if ( '' === $uri || '' === $path || $path === $uri || ! str_ends_with( $path, '/' . $uri ) ) {
			return '';
		}
		return trim( substr( $path, 0, - ( strlen( $uri ) + 1 ) ), '/' );
	}

	/**
	 * The post's category slugs INCLUDING every ancestor (a %category% permalink
	 * carries the whole parent/child chain), keyed slug => term_id.
	 *
	 * @return array<string,int>
	 */
	private function categoryChainSlugs( \WP_Post $post ): array {
		$out = array();
		foreach ( get_the_category( $post->ID ) as $term ) {
			$out[ (string) $term->slug ] = (int) $term->term_id;
			foreach ( get_ancestors( $term->term_id, 'category', 'taxonomy' ) as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id );
				if ( $ancestor instanceof \WP_Term ) {
					$out[ (string) $ancestor->slug ] = (int) $ancestor->term_id;
				}
			}
		}
		return $out;
	}
}
