<?php
/**
 * Data for the in-Etch panel (content hub), split for the lazy panel: currentContext() is the
 * landing view (page, components, loops, with status); pillDescriptors() the cheap per-type
 * counts; pillItems() one pill's items with status, fetched on demand via REST.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Blocks\BlockFormats;
use ZeroLingua\Bricks\Documents as BricksDocuments;
use ZeroLingua\Bricks\Templates as BricksTemplates;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Registry;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\Router;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Routing\UrlBases;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Status;
use ZeroLingua\Store\Producer;
use ZeroLingua\Selector\Selector;
use ZeroLingua\Security\Authz;

final class Hub {

	/** Fixed content types shown as their own pills, in display order. (Posts +
	 *  custom post types are grouped under the "post types" dropdown instead.) The
	 *  values are structural defaults; the DISPLAYED label is the translated
	 *  pillLabel() so the pills localize like the rest of the panel. */
	private const PILLS = array(
		'wp_template' => 'Templates',
		'wp_block'    => 'Components',
		'page'        => 'Pages',
	);

	/** Post types never offered in the "post types" dropdown. */
	private const PT_EXCLUDE = array( 'page', 'attachment', 'wp_template', 'wp_block', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_face', 'wp_font_family' );

	/** How many items each content type contributes to a global search. */
	private const SEARCH_PER_TYPE = 20;

	/** The pieces (L26303), built on first use: one item and its rows, and the global search. */
	private ?HubRows $rows = null;
	private ?HubSearch $searcher = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly Routes $routes,
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly LoopTranslator $loops,
		private readonly StringMembership $membership,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly MenuTranslator $menus,
		private readonly LocalizedUrl $urls,
		private readonly ?WsFormTranslator $ws_forms
	) {}

	public function rows(): HubRows {
		$home = get_option( 'home' );
		return $this->rows ??= new HubRows( $this->registry, $this->status, $this->routes, $this->extractor, $this->tm, $this->loops, $this->term_routes_collector, $this->taxonomies, $this->menus, $this->urls, $this->ws_forms, untrailingslashit( is_scalar( $home ) ? (string) $home : '' ) );
	}
	public function searcher(): HubSearch { return $this->searcher ??= new HubSearch( $this->rows(), $this->tm, $this->loops, $this->membership, $this->taxonomies, $this->menus, array_keys( self::PILLS ), self::PT_EXCLUDE, self::SEARCH_PER_TYPE ); }

	/**
	 * The page being edited + its components + its loops, with per-language
	 * status. The landing view of the panel.
	 *
	 * @return array{context:array{title:string,postType:string},langs:array<int,array{code:string,locale:string,name:string,flag:string,region:string,prefix:string,enabled:bool,live:bool,pack:bool,formality:string,tone:string,fallback:string}>,items:array<int,array<string,mixed>>}
	 */
	public function currentContext( int $post_id ): array {
		$non_default = $this->rows()->nonDefault();

		$post   = get_post( $post_id );
		$blocks = $post ? array_values( parse_blocks( (string) $post->post_content ) ) : array();

		$refs = array_values( array_filter( array_map( 'intval', $this->extractor->componentRefs( $blocks ) ) ) );
		// The page and every component it uses, read once (primePostRows()) before each is
		// built: asked row by row, it is a COUNT per language per row.
		$this->rows()->primePostRows( array_merge( array( $post_id ), $refs ), $non_default );

		$items   = array();
		// The page's row carries what its loops show (`loops`, Status::completenessOf()) from what
		// is stored on it: no loop runs on the page load of a page an editor sees (BuilderPanel),
		// one statement per language when the page has rows.
		$items[] = $this->rows()->postItem( $post_id, $non_default, 'post' );

		foreach ( $refs as $ref ) {
			if ( get_post( $ref ) && ( Authz::siteWide() || Authz::canEditPost( $ref ) ) ) {
				$items[] = $this->rows()->postItem( $ref, $non_default, 'component' );
			}
		}

		foreach ( Authz::siteWide() ? $this->extractor->loopIds( $blocks ) : array() as $loop_id ) {
			$items[] = $this->rows()->loopItem( (string) $loop_id, $non_default );
		}

		return array(
			'context' => array(
				'title'    => $this->rows()->plainTitle( $post_id ),
				// The RAW slug, never its localized label: the bar gates the template
				// residue note on it (canvasBar.residue) and the AI's trust list reads it
				// (barAiLandsLive); a gate on a label breaks in every language but English.
				'postType' => (string) get_post_type( $post_id ),
			),
			'langs'   => array_map( $this->rows()->langChip( ... ), $non_default ),
			'items'   => array_values( array_filter( $items ) ),
		);
	}

	/**
	 * The non-default languages as display chips — the panel's canonical language
	 * list, available even when no page is open in the builder.
	 *
	 * @return array<int,array{code:string,locale:string,name:string,flag:string,region:string,prefix:string,enabled:bool,live:bool,pack:bool,formality:string,tone:string,fallback:string}>
	 */
	public function languages(): array {
		return array_map( $this->rows()->langChip( ... ), $this->rows()->nonDefault() );
	}

	/** Translatable display label for a fixed pill type (keys stay English/stable). */
	private function pillLabel( string $type ): string {
		switch ( $type ) {
			case 'wp_template':
				return __( 'Templates', 'zero-lingua' );
			case 'wp_block':
				return __( 'Components', 'zero-lingua' );
			case 'page':
				return __( 'Pages', 'zero-lingua' );
			default:
				return $type;
		}
	}

	/**
	 * Cheap {type,label,count} per content type (no status). For the pill bar.
	 *
	 * @return array<int,array{key:string,label:string,count:int}>
	 */
	public function pillDescriptors(): array {
		$out = array();
		foreach ( self::PILLS as $type => $label ) {
			$counts = wp_count_posts( $type );
			$count  = (int) ( $counts->publish ?? 0 );
			if ( 'wp_template' === $type ) {
				$count -= count( $this->searcher()->hiddenIn( array( 'wp_template' ) ) );
			}
			if ( $count > 0 ) {
				$out[] = array( 'key' => $type, 'label' => $this->pillLabel( $type ), 'count' => $count );
			}
		}
		// JSON loops are an ETCH concept, and loop DATA outlives Etch (stored in
		// the DB; translations must not orphan — Etch may return). But without a
		// RUNNING Etch the loop blocks render empty, so there is nothing these
		// strings could serve: the surface steps aside, the data stays. Same
		// split as signposts — surfaces follow etchActive(), data the folder.
		$loops = $this->loops->loopList();
		if ( ! empty( $loops ) && BlockFormats::etchActive() ) {
			$out[] = array( 'key' => 'json-loops', 'label' => __( 'JSON Loops', 'zero-lingua' ), 'count' => count( $loops ) );
		}
		// Taxonomies need a door of their own. The pill says «Terms», not «Taxonomies»: every
		// pill names what its rows are and counts them. It also stays distinct from a `Projects`
		// post type next to a `Projects` taxonomy; per-taxonomy chips live in the scope's filter.
		$terms = $this->termTally( '' );
		$total = array_sum( array_column( $terms, 'count' ) );
		if ( $total > 0 ) {
			$out[] = array( 'key' => 'terms', 'label' => __( 'Terms', 'zero-lingua' ), 'count' => (int) $total );
		}
		// Menus are the third axis: not content, and not what classifies it, but how
		// a visitor reaches it. Listed apart, their labels keep the one fact that
		// makes them findable — which menu they are in.
		$menus = wp_get_nav_menus();
		if ( ! empty( $menus ) ) {
			$out[] = array( 'key' => 'menus', 'label' => __( 'Menus', 'zero-lingua' ), 'count' => count( $menus ) );
		}
		// Forms (WS Form): another way a visitor reads the site, behind the host's
		// own per-form Translations toggle. The pill appears whenever forms EXIST —
		// with none enabled its list renders the loud «enable it in Form Settings»
		// note instead of standing empty and mute; the count is
		// what the door actually lists.
		$forms = $this->ws_forms?->formsList() ?? array();
		if ( ! empty( $forms ) ) {
			$enabled = array_values( array_filter( $forms, static fn( array $f ): bool => ! empty( $f['enabled'] ) ) );
			$out[]   = array( 'key' => 'forms', 'label' => __( 'Forms', 'zero-lingua' ), 'count' => count( $enabled ) );
		}
		$strings = $this->membership->countOrphans( $this->claimedElsewhere() );
		if ( $strings > 0 ) {
			$out[] = array( 'key' => 'strings', 'label' => __( 'Strings', 'zero-lingua' ), 'count' => $strings );
		}
		return $out;
	}

	/**
	 * Posts + every public custom post type, for the "post types" dropdown. The
	 * built-in `post` comes first (flagged native); CPTs follow.
	 *
	 * @return array<int,array{key:string,label:string,count:int,native:bool}>
	 */
	public function postTypeDescriptors(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $slug => $obj ) {
			if ( in_array( $slug, self::PT_EXCLUDE, true ) ) {
				continue;
			}
			$counts = wp_count_posts( $slug );
			$out[]  = array(
				'key'    => $slug,
				'label'  => $obj->labels->name ?? $slug,
				'count'  => (int) ( $counts->publish ?? 0 ) - count( $this->searcher()->hiddenIn( array( $slug ) ) ),
				'native' => ! empty( $obj->_builtin ),
			);
		}
		// Built-in `post` first, then CPTs (keeps a stable, familiar order).
		usort( $out, static fn( $a, $b ) => ( $b['native'] <=> $a['native'] ) ?: strcmp( $a['label'], $b['label'] ) );
		return $out;
	}

	/**
	 * One pill's items + per-language status, paginated and searchable.
	 *
	 * @param string[] $kinds
	 * @param string[] $taxonomies
	 * @param int[]    $ids
	 * @return array{items:array<int,array<string,mixed>>,total:int,offset:int}
	 */
	public function pillItems( string $type, int $offset, int $limit, string $search, array $kinds = array(), array $taxonomies = array(), array $ids = array() ): array {
		$non_default = $this->rows()->nonDefault();
		if ( 'set' !== $type && ! Authz::listsScope( $type ) ) {
			return array( 'items' => array(), 'total' => 0, 'offset' => $offset );
		}

		// An explicit set of posts (the bar's «N linked pages need work» door). The ids come
		// from the client, but the server only lists what the generic branch below would list
		// anyway: published, public types.
		if ( 'set' === $type ) {
			$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
			if ( empty( $ids ) ) {
				return array( 'items' => array(), 'total' => 0, 'offset' => $offset );
			}
			$query = new \WP_Query( self::setQuery( $ids ) + array( 'posts_per_page' => $limit, 'offset' => $offset ) );
			$items = array();
			$this->rows()->primePostRows( wp_list_pluck( $query->posts, 'ID' ), $non_default );
			foreach ( $query->posts as $post ) {
				if ( is_object( $post ) ) {
					$items[] = $this->rows()->postItem( (int) $post->ID, $non_default, 'post' );
				}
			}
			return array( 'items' => $items, 'total' => (int) $query->found_posts, 'offset' => $offset );
		}

		if ( 'shared' === $type ) {   // the console's fixed row (L26119), not a scope of its own
			$items = array_values( array_filter( array( Authz::siteWide() ? $this->rows()->sharedItem( $non_default ) : null ) ) );
			return array( 'items' => $items, 'total' => count( $items ), 'offset' => 0 );
		}

		if ( 'json-loops' === $type ) {
			$all   = $this->loops->loopList();
			$page  = array_slice( $all, $offset, $limit );
			$items = array();
			foreach ( $page as $loop ) {
				$items[] = $this->rows()->loopItem( $loop['id'], $non_default, $loop['name'] );
			}
			return array( 'items' => $items, 'total' => count( $all ), 'offset' => $offset );
		}

		if ( 'terms' === $type ) {
			return $this->termRows( $non_default, $offset, $limit, $search, $taxonomies );
		}

		if ( 'menus' === $type ) {
			return $this->menuRows( $non_default, $offset, $limit, $search );
		}

		if ( 'forms' === $type ) {
			return $this->formRows( $non_default, $offset, $limit, $search );
		}

		if ( 'strings' === $type ) {
			return $this->stringRows( $non_default, $offset, $limit, $search, $kinds );
		}

		// Accept the fixed pills (incl. non-public wp_template/wp_block) plus any
		// public post type (post + CPTs surfaced by the "post types" dropdown); «All content» is all of them.
		$type_obj = get_post_type_object( $type );
		$types    = Selector::ALL === $type ? $this->searcher()->searchTypes() : $type;
		if ( ! isset( self::PILLS[ $type ] ) && ! ( $type_obj && $type_obj->public ) && Selector::ALL !== $type ) {
			return array( 'items' => array(), 'total' => 0, 'offset' => $offset );
		}

		$query = new \WP_Query(
			Authz::listQuery(
				array(
					'post_type'      => $types,
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'offset'         => $offset,
					's'              => $search,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'post__not_in'   => $this->searcher()->hiddenIn( (array) $types ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one tiny fixed list.
				)
			)
		);

		$items = array();
		$this->rows()->primePostRows( wp_list_pluck( $query->posts, 'ID' ), $non_default );
		foreach ( $query->posts as $post ) {
			if ( is_object( $post ) ) {
				$items[] = $this->rows()->postItem( (int) $post->ID, $non_default, 'post' );
			}
		}
		return array( 'items' => $items, 'total' => (int) $query->found_posts, 'offset' => $offset );
	}

	/**
	 * Which of these posts the set scope lists, asked by the listing and by the bar that counts them
	 * (/link-targets stamps `listed`), so the two cannot disagree. Same vars as setQuery().
	 *
	 * @param int[] $ids
	 * @return int[] the ids the set scope lists, each once, in the order given
	 */
	public function setMembers( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$query = new \WP_Query(
			self::setQuery( $ids ) + array(
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		return array_values( array_map( static fn( $p ): int => $p instanceof \WP_Post ? (int) $p->ID : (int) $p, (array) $query->posts ) );
	}

	/**
	 * The set scope's query vars without the paging — see setMembers().
	 *
	 * @param int[] $ids
	 * @return array<string,mixed>
	 */
	private static function setQuery( array $ids ): array {
		return Authz::listQuery(
			array(
				'post_type'   => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status' => 'publish',
				'post__in'    => $ids,
				'orderby'     => 'post__in',
			)
		);
	}

	/**
	 * One page of the *orphan* string pool — strings in no post (site name, tagline, menus, taxonomy terms) —
	 * optionally filtered by source text.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @param string[]                       $kinds
	 * @return array{items:array<int,array<string,mixed>>,total:int,offset:int,kinds:array<string,int>}
	 */
	private function stringRows( array $non_default, int $offset, int $limit, string $search, array $kinds = array() ): array {
		// Everything a live container already gives a door to stays out of the
		// residue — assembled once in claimedElsewhere() so this list and the count
		// behind the pill cannot answer two different questions.
		$page  = $this->membership->orphans( $offset, $limit, $search, $this->claimedElsewhere(), $kinds );
		$this->rows()->primeStatusFor( array_column( (array) $page['items'], 'hash' ), $non_default );
		$items = array();
		foreach ( $page['items'] as $row ) {
			$items[] = $this->rows()->stringItem( (string) $row['hash'], (string) $row['source_text'], $non_default, (int) ( $row['producers'] ?? 0 ) );
		}
		// `kinds` rides every page: the chips must keep their counts while a filter
		// is on, and those counts are of the UNFILTERED pool (what each chip would
		// show), so the client never has to remember a tally from a previous fetch.
		return array( 'items' => $items, 'total' => (int) $page['total'], 'offset' => $offset, 'kinds' => $page['kinds'] );
	}

	/**
	 * The terms scope: one row per term, the row shape every scope emits. A term is a container with several
	 * translatable outputs, like a post, so it is listed per term, not per name-hash.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @param string[]                       $taxonomies
	 * @return array{items:array<int,array<string,mixed>>,total:int,offset:int,taxonomies:array<string,array{label:string,count:int}>}
	 */
	private function termRows( array $non_default, int $offset, int $limit, string $search, array $taxonomies ): array {
		$tally = $this->termTally( $search );
		// Narrowed against the taxonomies that EXIST, never against the tally, which is
		// already narrowed by the search. Intersecting with the tally would mean that
		// selecting «Tags» and then typing a word only categories match empties the
		// selection — and the empty-means-all fallback below would then list the very
		// categories the filter excludes, under a chip still painted as pressed.
		$known  = TaxonomyTranslator::panelTaxonomies();
		$wanted = array_values( array_intersect( $taxonomies, $known ) );
		$asked  = array() !== array_filter( array_map( 'strval', $taxonomies ) );
		if ( $asked && array() === $wanted ) {
			// A filter that matches nothing is a true answer. Falling through to
			// «everything» is a false one.
			return array( 'items' => array(), 'total' => 0, 'offset' => $offset, 'taxonomies' => $tally );
		}
		$query  = array(
			'taxonomy'   => array() !== $wanted ? $wanted : $known,
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
			'number'     => max( 1, $limit ),
			'offset'     => max( 0, $offset ),
		);
		if ( '' !== $search ) {
			$query['search'] = $search;
		}
		if ( empty( $query['taxonomy'] ) ) {
			return array( 'items' => array(), 'total' => 0, 'offset' => $offset, 'taxonomies' => $tally );
		}

		$terms = get_terms( $query );
		$this->taxonomies->primeNames( is_array( $terms ) ? $terms : array() );
		$this->rows()->primeTermSlugs( is_array( $terms ) ? $terms : array(), $non_default );
		$term_hashes = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				foreach ( array_keys( $this->taxonomies->stringsFor( $term ) ) as $h ) {
					$term_hashes[] = (string) $h;
				}
			}
		}
		$this->rows()->primeStatusFor( $term_hashes, $non_default );
		// …and every row's term route in every language, in one read (termItem()'s esUrl).
		$this->urls->primeTerms( is_array( $terms ) ? $terms : array(), $non_default );
		$items = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$items[] = $this->rows()->termItem( $term, $non_default );
			}
		}

		$total = $tally;
		if ( array() !== $wanted ) {
			$total = array_intersect_key( $total, array_flip( $wanted ) );
		}
		return array(
			'items'      => $items,
			'total'      => (int) array_sum( array_column( $total, 'count' ) ),
			'offset'     => $offset,
			'taxonomies' => $tally,
		);
	}

	/**
	 * How many terms each panel taxonomy holds, with its registered label — the scope's filter chips, and the
	 * pill's own count.
	 *
	 * @return array<string,array{label:string,count:int}>
	 */
	private function termTally( string $search ): array {
		$out = array();
		foreach ( TaxonomyTranslator::panelTaxonomies() as $slug ) {
			$args = array( 'taxonomy' => $slug, 'hide_empty' => false, 'fields' => 'count' );
			if ( '' !== $search ) {
				$args['search'] = $search;
			}
			$count = get_terms( $args );
			$count = is_wp_error( $count ) ? 0 : (int) $count;
			if ( 0 === $count ) {
				continue;
			}
			$taxonomy      = get_taxonomy( $slug );
			$out[ $slug ] = array(
				'label' => $taxonomy ? (string) $taxonomy->labels->name : $slug,
				'count' => $count,
			);
		}
		return $out;
	}

	/**
	 * The MENUS scope: one row per navigation menu, its items' labels inside.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array{items:array<int,array<string,mixed>>,total:int,offset:int}
	 */
	private function menuRows( array $non_default, int $offset, int $limit, string $search ): array {
		$all    = wp_get_nav_menus();
		$needle = mb_strtolower( trim( $search ) );
		if ( '' !== $needle ) {
			$all = array_values(
				array_filter( $all, fn( $menu ): bool => false !== mb_strpos( mb_strtolower( (string) $menu->name ), $needle ) )
			);
		}
		$items = array();
		foreach ( array_slice( $all, $offset, $limit ) as $menu ) {
			$items[] = $this->rows()->menuItem( $menu, $non_default );
		}
		return array( 'items' => $items, 'total' => count( $all ), 'offset' => $offset );
	}

	/**
	 * The Forms door: only forms with the toggle enabled are listed, but `forms_total` says how many exist, so an
	 * empty list shows the «enable Zerø Lingua in each form» note instead of silence.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array{items:array<int,array<string,mixed>>,total:int,offset:int,forms_total:int}
	 */
	private function formRows( array $non_default, int $offset, int $limit, string $search ): array {
		$all     = $this->ws_forms?->formsList() ?? array();
		$enabled = array_values( array_filter( $all, static fn( array $f ): bool => ! empty( $f['enabled'] ) ) );
		$needle  = mb_strtolower( trim( $search ) );
		if ( '' !== $needle ) {
			$enabled = array_values(
				array_filter( $enabled, fn( array $f ): bool => false !== mb_strpos( mb_strtolower( (string) $f['label'] ), $needle ) )
			);
		}
		$items = array();
		foreach ( array_slice( $enabled, $offset, $limit ) as $form ) {
			$items[] = $this->rows()->formItem( $form, $non_default );
		}
		return array( 'items' => $items, 'total' => count( $enabled ), 'offset' => $offset, 'forms_total' => count( $all ) );
	}

	/**
	 * Every hash a live container claims that SQL cannot prove itself: site identity, loop units, menu labels.
	 *
	 * @return string[]
	 */
	public function claimedElsewhere(): array {
		$out = array_keys( $this->rows()->identityHashes() );
		foreach ( $this->loops->loopList() as $loop ) {
			foreach ( array_keys( $this->loops->loopUnits( (string) $loop['id'] ) ) as $hash ) {
				$out[] = (string) $hash;
			}
		}
		foreach ( $this->menus->allStrings() as $hash ) {
			$out[] = (string) $hash;
		}
		foreach ( $this->ws_forms?->allStrings() ?? array() as $hash ) {
			$out[] = (string) $hash;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Site name + tagline as translatable items, each titled with a friendly label.
	 *
	 * @return array{items:array<int,array<string,mixed>>}
	 */
	public function siteIdentity(): array {
		$non_default = $this->rows()->nonDefault();
		$identity    = $this->rows()->identityHashes();
		$hashes      = array_keys( $identity );
		$primed      = $this->tm->sources()->primeSourceRows( $hashes );
		try {
			foreach ( $identity as $hash => $meta ) {
				if ( ! $this->tm->sources()->sourceRowHolds( $hash, $meta['skeleton'], true, Producer::SITE ) ) {
					$this->tm->sources()->upsertSource( $hash, $meta['skeleton'], true, Producer::SITE );
				}
			}
		} finally {
			$this->tm->sources()->unprimeSourceRows( $primed );
		}
		$this->rows()->primeStatusFor( $hashes, $non_default );
		return array( 'items' => array_values( array_map( fn( string $h, array $m ): array => $this->rows()->identityItem( $h, $m, $non_default ), $hashes, $identity ) ) );
	}

	/**
	 * The source (default) language as a chip — for the panel's "translating from"
	 * label and as the fixed top of the language list.
	 *
	 * @return array<string,mixed>
	 */
	public function sourceLang(): array {
		$chip = $this->rows()->langChip( $this->registry->default() );
		// Site-wide prefixed-default switch rides on the source chip: one field,
		// two surfaces (panel boot cfg.source + MCP /mcp/site-status). The
		// x-default choice rides along for the same reason — both are edited from
		// the source popover, which renders from boot cfg, not from the (lazily
		// fetched) Settings snapshot.
		$chip['prefixed'] = $this->registry->defaultPrefixed();
		$chip['xDefault'] = $this->registry->xDefault();
		return $chip;
	}

	/**
	 * Visible template ids for the FRONT-END ES mode: templates render on every served page (header/footer live
	 * inside them), so their strings join the in-place editable map.
	 *
	 * @return int[]
	 */
	public function feTemplateIds(): array {
		$ids = get_posts(
			array(
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
				'numberposts'  => 20,
				'fields'       => 'ids',
				'post__not_in' => $this->searcher()->hiddenIn( array( 'wp_template' ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one tiny fixed list.
			)
		);
		$ids = array_map( 'intval', $ids );
		// ADDED, never replacing: on a Bricks site the header, footer, popups and any
		// section the render used are bricks_template posts, and their strings need a
		// station on the served page too (Bricks\Templates says why and how). Etch and
		// FSE keep exactly what they have.
		if ( BricksDocuments::active() ) {
			foreach ( BricksTemplates::ids() as $id ) {
				if ( ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		if ( defined( 'ELEMENTOR_VERSION' ) && \ZeroLingua\Elementor\Documents::active() ) {
			foreach ( \ZeroLingua\Elementor\Templates::ids() as $id ) {
				if ( ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * The same door for a term archive: delegates to LocalizedUrl::forTerm() so there is one
	 * answer to where a term lives in a language. On Hub because the admin-bar chip holds Hub.
	 *
	 * @param array<string,mixed> $lang
	 */
	public function esUrlForTerm( \WP_Term $term, array $lang ): string {
		return $this->urls->forTerm( $term, $lang );
	}

	/**
	 * And for the listing on screen (archives, blog, their later pages): the switcher's generic
	 * branch, so the chip cannot send an editor where the switcher on the page would not.
	 *
	 * @param array<string,mixed> $lang
	 */
	public function esUrlForListing( array $lang ): string {
		return $this->urls->forArchive( Router::sourceRequest(), $lang, UrlBases::kindsOfQuery() );
	}
}
