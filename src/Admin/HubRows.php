<?php
/**
 * One hub item and its language rows: the builders every scope of the panel shares (Hub's
 * pills, the current context and the global search), with the per-request memos they read.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Frontend\LinkLocalizer;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Frontend\WsFormTranslator;
use ZeroLingua\Lang\Flag;
use ZeroLingua\Lang\Registry;
use ZeroLingua\ReviewerInvite\ReviewerInvite;
use ZeroLingua\Routing\LocalizedUrl;
use ZeroLingua\Routing\RoutesCollector;
use ZeroLingua\Routing\TermRoutesCollector;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\PostAbsent;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\Routes;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\PrintedSet;
use ZeroLingua\Translate\Status;

final class HubRows {

	/** @var array<int,array<string,string>> term id => lang => slug, read for a whole list (termItem()) */
	private array $term_slugs = array();

	/** @var array<string,array<string,true>> hash => lang => true: served its previous text's translation (previousAmong()) */
	private array $previous = array();

	/** @var array<string,true> the hashes previousAmong() has asked about */
	private array $previous_asked = array();

	/** @var array{enabled:string[],langs:string[],hashes:string[],pages:int,from:string[]}|null */
	private ?array $shared = null;

	/** @var array<string,mixed>|null what $shared was filtered from: another set (a list written since) asks again */
	private ?array $shared_of = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly Status $status,
		private readonly Routes $routes,
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly LoopTranslator $loops,
		private readonly TermRoutesCollector $term_routes_collector,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly MenuTranslator $menus,
		private readonly LocalizedUrl $urls,
		private readonly ?WsFormTranslator $ws_forms,
		private readonly string $home
	) {}

	/**
	 * A post title as plain text for the panel. `the_title` runs wptexturize (`&#038;`), and
	 * panel.js `esc()` escapes everything again; decode once here so the client is the only
	 * layer that escapes.
	 */
	public function plainTitle( int $post_id ): string {
		return html_entity_decode( (string) get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Prime the per-request status map with every hash this page's items will be measured
	 * against (postHashes() and the taxonomy collector memoize, so it costs nothing extra), so
	 * completenessOf() answers from one row set per language, not two COUNT(*) per item. $listed
	 * adds the loop, menu and site-name rows. An unprimed hash falls through to the database
	 * (TranslationMemory::primeUnasked()): priming makes it faster, never wrong.
	 *
	 * @param array<string,int[]>              $found_posts post type => ids
	 * @param \WP_Term[]                       $terms
	 * @param array<int,array<string,mixed>>   $non_default
	 * @param string[]                         $listed      the hashes of the page's loop, menu and site-name rows
	 */
	public function primeSearchStatus( array $found_posts, array $terms, array $non_default, array $listed = array() ): void {
		// The found posts' rows, meta, seam rows and routes in one go (primePostRows()'s
		// reads), before postHashes() and postItem() read them one post at a time.
		$all_ids = array_values( array_unique( array_merge( array(), ...array_values( $found_posts ) ) ) );
		if ( array() !== $all_ids ) {
			$this->status->primeForPosts( $all_ids );
			$this->routes->primePosts( $all_ids );
		}
		$hashes = array();
		$sets   = array();
		foreach ( $found_posts as $ids ) {
			foreach ( $ids as $pid ) {
				$sets[ (int) $pid ] = $this->status->postHashes( (int) $pid );
				foreach ( $sets[ (int) $pid ] as $h ) {
					$hashes[ (string) $h ] = true;
				}
			}
		}
		$this->primePrevious( $sets, array_map( static fn( array $lang ): string => self::str( $lang['code'] ?? '' ), $non_default ) );
		$this->taxonomies->primeNames( $terms );
		$this->primeTermSlugs( $terms, $non_default );
		$this->urls->primeTerms( $terms, $non_default );
		foreach ( $terms as $term ) {
			foreach ( array_keys( $this->taxonomies->stringsFor( $term ) ) as $h ) {
				$hashes[ (string) $h ] = true;
			}
		}
		foreach ( $listed as $h ) {
			$hashes[ (string) $h ] = true;
		}
		if ( array() !== $hashes ) {
			$this->status->primeCompleteness( array_keys( $hashes ) );
		}
		$this->primeStatusFor( array_keys( $hashes ), $non_default );
	}

	/**
	 * Prime the status map for one page of rows, in every target language: the one place that decides how priming
	 * happens, so completenessOf() avoids two COUNT(*) per item per language (tests/scale-check.php).
	 *
	 * @param string[]                       $hashes
	 * @param array<int,array<string,mixed>> $non_default
	 */
	public function primeStatusFor( array $hashes, array $non_default ): void {
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( empty( $hashes ) ) {
			return;
		}
		// The lock and machine verdict of every hash too, not only each language's counts:
		// completenessOf() asks those per ROW.
		$this->status->primeHashes( $hashes, array_map( static fn( array $lang ): string => self::str( $lang['code'] ?? '' ), $non_default ) );
	}

	/**
	 * A PAGE OF POST ROWS READ ONCE, before postItem() reads each row: the posts and their
	 * meta, the seam's rows, the lock and machine verdict of every hash they carry, each
	 * language's counts, and every row's routes, instead of several statements per row.
	 * Status::primeRows() and the routes; what each row reads is unchanged.
	 *
	 * @param int[]                          $post_ids
	 * @param array<int,array<string,mixed>> $non_default
	 */
	public function primePostRows( array $post_ids, array $non_default ): void {
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( array() === $post_ids ) {
			return;
		}
		$codes = array_map( static fn( array $lang ): string => self::str( $lang['code'] ?? '' ), $non_default );
		$this->primePrevious( $this->status->primeRows( $post_ids, $codes ), $codes );
		$this->routes->primePosts( $post_ids );
	}

	/**
	 * previousCount() for a list of pages read once: their rows (Status::primeRows()'s answer) and
	 * what each language of them prints (pageHashes(), memoised by it), one read for all.
	 *
	 * @param array<int,string[]> $sets  post id => its hashes
	 * @param string[]            $codes
	 */
	public function primePrevious( array $sets, array $codes ): void {
		foreach ( array_keys( $sets ) as $post_id ) {
			foreach ( $codes as $code ) {
				$sets[ $post_id ] = array_merge( $sets[ $post_id ], $this->status->pageHashes( (int) $post_id, $code )[0] );
			}
		}
		$this->previousAmong( array_merge( array(), ...array_values( $sets ) ) );
	}

	/**
	 * How many of a page's texts the public reads in their previous text's translation in this
	 * language (L26423): the chip's card says so. Boot rows and repaint rows (PanelRepaint) alike.
	 *
	 * @param string[] $hashes
	 */
	public function previousCount( array $hashes, string $code ): int {
		return count( array_filter( $this->previousAmong( $hashes ), static fn( array $langs ): bool => isset( $langs[ $code ] ) ) );
	}

	/**
	 * Of these hashes, those served their previous text's translation, per language: asked once
	 * per hash for the whole list.
	 *
	 * @param string[] $hashes
	 * @return array<string,array<string,true>>
	 */
	private function previousAmong( array $hashes ): array {
		$ask = array_values( array_diff( array_map( 'strval', $hashes ), array_keys( $this->previous_asked ) ) );
		if ( array() !== $ask ) {
			$this->previous       += $this->tm->rows()->servingPreviousAmong( $ask );
			$this->previous_asked += array_fill_keys( $ask, true );
		}
		return array_intersect_key( $this->previous, array_flip( array_map( 'strval', $hashes ) ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>
	 */
	public function postItem( int $post_id, array $non_default, string $kind ): array {
		// Hoisted out of the loop: postHashes() is get_post + parse_blocks + the full
		// Extractor walk + the meta reads, so it is asked once per post, not per language.
		$hashes = $this->status->postHashes( $post_id );
		$rows   = array();
		foreach ( $non_default as $lang ) {
			// A page counts what it prints in each language (L25803); `printed` false: its own text, never looked at.
			$code                = self::str( $lang['code'] ?? '' );
			[ $mine, $measured ] = 'post' === $kind ? $this->status->pageHashes( $post_id, $code ) : array( $hashes, true );
			$rows[]              = $this->langRow( $lang, $mine, $post_id ) + array( 'printed' => $measured, 'previous' => $this->previousCount( $mine, $code ) ) + $this->sharedLeft( $post_id, $hashes, $code ) + $this->postLangExtras( $post_id, $lang );
		}
		$title    = $this->plainTitle( $post_id );
		$routable = is_post_type_viewable( (string) get_post_type( $post_id ) );
		$front    = RoutesCollector::isFrontPage( $post_id );
		return array(
			'id'       => $post_id,
			'kind'     => $kind,
			'name'     => '' !== $title ? $title : ( '#' . $post_id ),
			'path'     => $routable && ! $front ? $this->sourcePathOf( LinkLocalizer::sourcePermalink( $post_id ), (string) get_page_uri( $post_id ) ) : '/',
			'etchUrl'  => $this->home . '/?etch=magic&post_id=' . $post_id,
			'routable' => $routable,
			// The static front page is not "a page called Home" — it IS the
			// homepage, served at each language root. The panel's popovers label
			// it as such instead of by its arbitrary title.
			'front'    => $front,
			'langs'    => $rows,
		);
	}

	/**
	 * «N shared · fix once» on a page's chip (L26119): what it prints from elsewhere that is left in $code, of the
	 * row's own set (shared()). Only for whoever may open those texts (siteWide), else nothing rides the row.
	 *
	 * @param string[] $own
	 * @return array{shared?:int}
	 */
	public function sharedLeft( int $post_id, array $own, string $code ): array {
		return Authz::siteWide() ? array( 'shared' => Status::left( $this->status->completenessOf( array_values( array_intersect( PrintedSet::sharedOf( $post_id, $code, $own ), $this->shared()['hashes'] ) ), $code, $post_id ) ) ) : array();
	}

	/**
	 * The site's shared texts (PrintedSet::shared()) in the active languages, only those the store holds an
	 * original for: one with none is listed nowhere, so it is not counted either. One set for every language.
	 *
	 * @return array{enabled:string[],langs:string[],hashes:string[],pages:int,from:string[]}
	 */
	public function shared(): array {
		$codes = static fn( array $list ): array => array_map( static fn( array $l ): string => (string) $l['code'], $list );
		$set   = PrintedSet::shared( $codes( $this->registry->enabled() ), $codes( $this->nonDefault() ) );
		if ( null !== $this->shared && $this->shared_of === $set ) {
			return $this->shared;
		}
		$this->shared_of = $set;
		$known = $this->tm->rows()->sourcesForHashes( $set['hashes'] );
		return $this->shared = array( 'hashes' => array_values( array_filter( $set['hashes'], static fn( string $h ): bool => isset( $known[ $h ] ) ) ) ) + $set;
	}

	/**
	 * THE CONSOLE'S FIXED ROW «shared texts» (L26119): what the pages print from elsewhere, once, a chip per
	 * language; null while no page has. Its chip opens «all texts» on them (kind `shared`).
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>|null
	 */
	public function sharedItem( array $non_default ): ?array {
		$set = $this->shared();
		if ( array() === $set['hashes'] ) {
			return null;
		}
		$this->status->primeHashes( $set['hashes'], $set['langs'] );
		$from = implode( ', ', array_unique( array_filter( array_map( array( PrintedSet::class, 'label' ), $set['from'] ) ) ) );
		return array(
			'id'    => 'shared',
			'kind'  => 'shared',
			'name'  => __( 'shared texts', 'zero-lingua' ),
			/* translators: %1$d: how many pages print one of the site's shared texts; %2$s: where they come from («menu, header, site-wide»). Cut at the row's width: the count first. */
			'sub'   => sprintf( _n( 'on %1$d page · %2$s', 'on %1$d pages · %2$s', $set['pages'], 'zero-lingua' ), $set['pages'], $from ),
			'langs' => array_map( fn( array $lang ): array => $this->langRow( $lang, $set['hashes'] ), $non_default ),
		);
	}

	/**
	 * Per-language URL extras for a routable post row: effective slug, its override, the slug an empty override
	 * gives, and the live URL. Shared with PanelRoutes' repaint rows, so no change leaves a stale esUrl.
	 *
	 * @param array<string,mixed> $lang
	 * @return array<string,mixed>
	 */
	public function postLangExtras( int $post_id, array $lang ): array {
		if ( ! is_post_type_viewable( (string) get_post_type( $post_id ) ) ) {
			return array();
		}
		// The static front page has NO slug in any language (it serves at the
		// bare language root, /es/): omit the slug fields so the panel never
		// offers an editor whose value the route rebuild would ignore.
		if ( RoutesCollector::isFrontPage( $post_id ) ) {
			return array( 'esUrl' => $this->esUrl( $post_id, $lang ) );
		}
		$overrides = get_post_meta( $post_id, RoutesCollector::OVERRIDES_META, true );
		$overrides = is_array( $overrides ) ? $overrides : array();
		$code      = self::str( $lang['code'] ?? '' );
		$path      = $this->routes->pathFor( $post_id, $code );
		$post_name = self::str( get_post_field( 'post_name', $post_id ) );
		$post_ttl  = self::str( get_post_field( 'post_title', $post_id ) );
		return array(
			'slug'       => ( null !== $path && '' !== $path ) ? basename( $path ) : $post_name,
			'slugCustom' => isset( $overrides[ $code ] ),
			'slugAuto'   => isset( $overrides[ $code ] ) ? $this->term_routes_collector->translatedSlug( $post_ttl, $code, PostAbsent::POST, $post_id ) : null,
			'esUrl'      => $this->esUrl( $post_id, $lang ),
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>
	 */
	public function loopItem( string $loop_id, array $non_default, ?string $name = null ): array {
		$hashes = array_keys( $this->loops->loopUnits( $loop_id ) );
		$rows   = array();
		foreach ( $non_default as $lang ) {
			// Status::completenessOf gives the real approved count (serving is approved-only) and
			// the machine-value discount, without which a URL field would never complete. No post
			// id: a loop owns no SEO meta (same as McpRoutes::pendingOverview's loop branch).
			$rows[] = $this->langRow( $lang, $hashes );
		}
		return array(
			'id'    => $loop_id,
			'kind'  => 'loop',
			'name'  => $name ?? $loop_id,
			'langs' => $rows,
		);
	}

	/**
	 * One flat source string as a hub item: editable inline, no page to open.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>
	 */
	public function stringItem( string $hash, string $source, array $non_default, int $producers = 0, ?\WP_Term $term = null ): array {
		$rows = array();
		foreach ( $non_default as $lang ) {
			// Status::completenessOf, as in loopItem(): the real approved count and the machine-value
			// discount, so a string that is a URL reads «not_translated» with nothing owed; a
			// hand-typed per-language value puts it back in the denominator.
			$rows[] = $this->langRow( $lang, array( $hash ) );
		}
		$label = trim( preg_replace( '/\s+/', ' ', $source ) ?? $source );
		$item  = array(
			'id'    => $hash,
			'kind'  => 'string',
			'name'  => '' !== $label ? $label : $hash,
			'langs' => $rows,
		);
		// No per-language slug editor here: it belongs to the term's own row (termItem), and
		// checking every string row would cost a get_terms() each. `$term` comes only from
		// global search, where a term's description can land as loose text (capped at 20 rows).
		$sub = $this->stringSub( $term, $producers );
		if ( '' !== $sub ) {
			$item['sub'] = $sub;
		}
		return $item;
	}

	/**
	 * What a site-global string is, for the row's subtitle (a taxonomy, a menu, the site identity), so the pool is
	 * not an anonymous heap. The term answer wins because it is proven (stamped name-hash) and names the taxonomy.
	 */
	private function stringSub( ?\WP_Term $term, int $producers ): string {
		if ( $term ) {
			$taxonomy = get_taxonomy( $term->taxonomy );
			return $taxonomy ? (string) $taxonomy->labels->singular_name : $term->taxonomy;
		}
		// A row REACHES this labeller only when no live container claims it (the
		// pool and the search-strings section both exclude claimed hashes), so a
		// MENU or LOOP bit here is provenance of a claim that no longer exists —
		// the label says the residue fact, not the ghost container.
		if ( $producers & Producer::MENU ) {
			return __( 'No longer in any menu', 'zero-lingua' );
		}
		if ( $producers & Producer::FIELD ) {
			return __( 'Custom field', 'zero-lingua' );
		}
		if ( $producers & Producer::LOOP ) {
			return __( 'No longer in any loop', 'zero-lingua' );
		}
		if ( $producers & Producer::SITE ) {
			return __( 'Site identity', 'zero-lingua' );
		}
		if ( $producers & Producer::SEO ) {
			return __( 'SEO template', 'zero-lingua' );
		}
		// A LIVE CONTAINER, unlike its neighbours above, so it says what the row IS
		// rather than what it stopped being: a consent banner is chrome that exists
		// for as long as the plugin does, and a row of it is never a leftover. Named,
		// because a row with no subtitle at all is what this labeller exists to end.
		if ( $producers & Producer::COOKIE ) {
			return __( 'Cookie banner', 'zero-lingua' );
		}
		if ( $producers & Producer::SCRIPT ) {
			return __( 'Written by a script', 'zero-lingua' );
		}
		if ( $producers & Producer::WOO ) {
			return __( 'No longer a WooCommerce attribute', 'zero-lingua' );
		}
		if ( $producers & Producer::CODE ) {
			return __( 'Theme or plugin code', 'zero-lingua' );
		}
		// Residues of forms and terms: a live form's strings never reach here (claimedElsewhere())
		// and a live term is answered by the $term branch, so these bits mean the form or term is
		// gone. Last, so they never change a row that already has an answer (FORM|FIELD still
		// says «Custom field»).
		if ( $producers & Producer::FORM ) {
			return __( 'No longer in any form', 'zero-lingua' );
		}
		if ( $producers & Producer::TERM ) {
			return __( 'No longer in any taxonomy', 'zero-lingua' );
		}
		// The HTML seam's rows (rung 5), last: the seam only offers hashes with no row, so another
		// producer sharing the mask names a container and wins. A live fact, but it names a page,
		// not a door: no post owns these rows, and the HTML layer keeps no provenance
		// (Store\Producer::OBSERVED). «Seen on a page» is the whole truth available.
		if ( $producers & Producer::OBSERVED ) {
			return __( 'Seen on a page', 'zero-lingua' );
		}
		return '';
	}

	/**
	 * The first term, in name order, whose name each hash is — one term query for the whole
	 * list, not one per string row.
	 *
	 * @param string[] $hashes
	 * @return array<string,\WP_Term>
	 */
	public function termsForHashes( array $hashes ): array {
		$hashes = array_values( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) );
		if ( array() === $hashes ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'     => TaxonomyTranslator::panelTaxonomies(),
				'hide_empty'   => false,
				'meta_key'     => TermRoutesCollector::NAME_HASH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed-key lookup for the whole page of rows (admin panel).
				'meta_value'   => $hashes, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => 'IN',
			)
		);
		$wanted = array_flip( $hashes );
		$out    = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$hash = self::str( get_term_meta( $term->term_id, TermRoutesCollector::NAME_HASH_META, true ) );
			if ( isset( $wanted[ $hash ] ) && ! isset( $out[ $hash ] ) ) {
				$out[ $hash ] = $term;
			}
		}
		return $out;
	}

	/**
	 * One term as a hub item: its name, description and own custom fields, counted
	 * together, with the per-language slug editor posts already have.
	 *
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>
	 */
	public function termItem( \WP_Term $term, array $non_default ): array {
		// stringsFor() COLLECTS as it derives, so opening this scope is what makes a
		// term whose fields nobody ever rendered translatable. See its docblock.
		$hashes    = array_keys( $this->taxonomies->stringsFor( $term ) );
		$overrides = get_term_meta( $term->term_id, TermRoutesCollector::OVERRIDES_META, true );
		$overrides = is_array( $overrides ) ? $overrides : array();
		$taxonomy  = get_taxonomy( $term->taxonomy );

		$rows = array();
		foreach ( $non_default as $lang ) {
			$code   = self::str( $lang['code'] ?? '' );
			$rows[] = $this->langRow( $lang, $hashes, 0, (int) $term->term_id )
				+ array(
					'slug'       => $this->term_slugs[ (int) $term->term_id ][ $code ] ?? $this->term_routes_collector->slugFor( $term, $code ),
					'slugCustom' => isset( $overrides[ $code ] ),
					'slugAuto'   => isset( $overrides[ $code ] ) ? $this->term_routes_collector->translatedSlug( (string) $term->name, $code, PostAbsent::TERM, $term->term_id ) : null,
					'esUrl'      => $this->urls->forTerm( $term, $lang ),
				);
		}
		$src_url = $this->urls->forTerm( $term, $this->registry->default() );
		return array(
			'id'       => $term->term_id,
			'kind'     => 'term',
			'name'     => (string) $term->name,
			'path'     => $this->sourcePathOf( $src_url, (string) $term->slug ),
			'sub'      => $taxonomy ? (string) $taxonomy->labels->singular_name : (string) $term->taxonomy,
			'routable' => true,
			'term'     => array( 'id' => $term->term_id, 'taxonomy' => (string) $term->taxonomy ),
			'langs'    => $rows,
		);
	}

	/**
	 * One menu as a hub item. Its own NAME is not translated — it is the container's
	 * title, an administration label like a loop's, and it renders nowhere public.
	 *
	 * @param object                         $menu       a nav_menu WP_Term
	 * @param array<int,array<string,mixed>> $non_default
	 * @return array<string,mixed>
	 */
	public function menuItem( $menu, array $non_default ): array {
		$term_id = $menu instanceof \WP_Term ? (int) $menu->term_id : ( property_exists( $menu, 'term_id' ) && is_numeric( $menu->term_id ) ? (int) $menu->term_id : 0 );
		$name    = $menu instanceof \WP_Term ? (string) $menu->name : ( property_exists( $menu, 'name' ) ? self::str( $menu->name ) : '' );
		$hashes  = $this->menus->stringsFor( $term_id );
		$rows    = array();
		foreach ( $non_default as $lang ) {
			$rows[] = $this->langRow( $lang, $hashes );
		}
		return array(
			'id'    => $term_id,
			'kind'  => 'menu',
			'name'  => $name,
			'sub'   => __( 'Menu', 'zero-lingua' ),
			'langs' => $rows,
		);
	}

	/**
	 * One WS Form as a hub item. Like a menu, its NAME is the container's title — an administration label that
	 * renders nowhere public — so it is not offered for translation itself.
	 *
	 * @param array{id:int,label:string,enabled:bool}  $form
	 * @param array<int,array<string,mixed>>           $non_default
	 * @return array<string,mixed>
	 */
	public function formItem( array $form, array $non_default ): array {
		$hashes = $this->ws_forms?->stringsFor( (int) $form['id'] ) ?? array();
		$rows   = array();
		foreach ( $non_default as $lang ) {
			$rows[] = $this->langRow( $lang, $hashes );
		}
		return array(
			'id'    => (int) $form['id'],
			'kind'  => 'form',
			'name'  => (string) $form['label'],
			'sub'   => __( 'Form', 'zero-lingua' ),
			'langs' => $rows,
		);
	}

	/**
	 * The site's identity strings (name + tagline) — orphan strings, but special and few, so the panel surfaces
	 * them in their own labelled block.
	 *
	 * @return array<string,array{field:string,label:string,value:string,skeleton:string}> keyed by hash
	 */
	public function identityHashes(): array {
		$out    = array();
		$fields = \ZeroLingua\Frontend\SiteStrings::readingSource(
			static fn(): array => array(
				'name'    => array( 'label' => 'Site name', 'value' => self::str( get_option( 'blogname' ) ) ),
				'tagline' => array( 'label' => 'Tagline', 'value' => self::str( get_option( 'blogdescription' ) ) ),
			)
		);
		foreach ( $fields as $field => $def ) {
			$value = trim( $def['value'] );
			if ( '' === $value ) {
				continue;
			}
			$unit = $this->extractor->unit( $value );
			if ( $unit ) {
				$out[ (string) $unit['hash'] ] = array( 'field' => $field, 'label' => $def['label'], 'value' => $value, 'skeleton' => (string) $unit['skeleton'] );
			}
		}
		return $out;
	}

	/**
	 * One identity string as a panel item. On top of stringItem it carries the source value + per-language
	 * translated TEXT (the site identity cards render the actual strings).
	 *
	 * @param array{field:string,label:string,value:string,skeleton:string} $meta
	 * @param array<int,array<string,mixed>>                                $non_default
	 * @return array<string,mixed>
	 */
	public function identityItem( string $hash, array $meta, array $non_default ): array {
		$item           = $this->stringItem( $hash, $meta['value'], $non_default );
		$item['name']   = $meta['label'] . ': ' . $meta['value'];
		$item['field']  = $meta['field'];
		$item['label']  = $meta['label'];
		$item['source'] = $meta['value'];
		$translations   = $this->tm->rows()->translationsFor( $hash );
		$langs          = is_array( $item['langs'] ?? null ) ? $item['langs'] : array();
		foreach ( $langs as $i => $row ) {
			if ( is_array( $row ) ) {
				$row['value'] = (string) ( $translations[ self::str( $row['code'] ?? '' ) ] ?? '' );
				$langs[ $i ]  = $row;
			}
		}
		$item['langs'] = $langs;
		return $item;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function nonDefault(): array {
		return ReviewerInvite::scopeLanguages( $this->registry, array_values( array_filter( $this->registry->enabled(), static fn( $l ) => empty( $l['default'] ) ) ) );
	}

	/**
	 * One language's row for a set of hashes: its chip, its status word and its counts — Status::completenessOf,
	 * THE count, asked the same way by every kind of item.
	 *
	 * @param array<string,mixed> $lang
	 * @param string[]            $hashes
	 * @return array<string,mixed>
	 */
	private function langRow( array $lang, array $hashes, int $post_id = 0, int $term_id = 0 ): array {
		$c = $this->status->completenessOf( $hashes, self::str( $lang['code'] ?? '' ), $post_id, $term_id );
		return $this->langChip( $lang ) + array( 'status' => self::word( $c ) ) + self::counts( $c ) + ( $post_id > 0 ? array( 'loops' => $c['loops'] ?? array(), 'loopsDrafts' => $c['loopsDrafts'] ?? array() ) : array() );
	}

	/**
	 * @param array<string,mixed> $lang
	 * @return array{code:string,locale:string,name:string,flag:string,region:string,prefix:string,enabled:bool,live:bool,pack:bool,formality:string,tone:string,fallback:string}
	 */
	public function langChip( array $lang ): array {
		$code   = self::str( $lang['code'] ?? '' );
		$locale = self::str( $lang['locale'] ?? '' );
		return array(
			'code'      => $code,
			'locale'    => self::str( $lang['locale'] ?? $code, $code ),
			'name'      => self::str( $lang['native_name'] ?? $code, $code ),
			'flag'      => Flag::url( $code, $locale ),
			'region'    => Flag::regionName( $code, $locale ),
			'prefix'    => self::str( $lang['prefix'] ?? '' ),
			'enabled'   => ! empty( $lang['enabled'] ),
			// Per-language public visibility — drives the rail "live" badge and the
			// go-live / take-offline toggle in the panel.
			'live'      => $this->registry->isLive( $code ),
			// WordPress' own pack for this locale on disk — without it dates and
			// core strings serve in the source language beside our translations.
			// The boot chip carries it so the langedit popover can SAY so.
			'pack'      => \ZeroLingua\Lang\LanguagePacks::installed( $locale ),
			// The language's AI brief (register + tone line), mirrored from
			// Settings::languageRows so the langedit popover can render its fields
			// before the settings snapshot has been fetched.
			'formality' => Registry::formalityOf( $lang ),
			'tone'      => Registry::toneOf( $lang ),
			'fallback'  => $this->registry->fallbackOf( $code ),
		);
	}

	/**
	 * Public: AdminBarChip builds its language links with it, so chip and panel agree.
	 *
	 * @param array<string,mixed> $lang
	 */
	public function esUrl( int $post_id, array $lang ): string {
		$type = get_post_type_object( (string) get_post_type( $post_id ) );
		if ( $type && empty( $type->_builtin ) && false === $type->rewrite ) {
			$source = \ZeroLingua\Frontend\LinkLocalizer::sourcePermalink( $post_id );
			if ( '' !== $source && str_contains( $source, '?' ) ) {
				return ( new \ZeroLingua\Routing\LocalizedUrl( $this->registry, $this->routes, new \ZeroLingua\Store\TermRoutes(), new \ZeroLingua\Routing\UrlBases() ) )->forPost( $post_id, $lang, $source );
			}
		}
		$path = $this->routes->pathFor( $post_id, self::str( $lang['code'] ?? '' ) ) ?? (string) get_page_uri( $post_id );
		return \ZeroLingua\Routing\LocalizedUrl::withPrefix( $lang, trim( $path, '/' ) );
	}

	/** @param int[] $post_ids esUrl() for many pages, their routes in one read. */
	public function primeUrls( array $post_ids ): void {
		$this->routes->primePosts( $post_ids );
	}

	/**
	 * The raw completeness tuple, alongside the status word: `in_progress` cannot tell «nothing pending» from «six
	 * drafts waiting», and the panel sizes its approve buttons from it.
	 *
	 * @param array{total:int,translated:int,approved:int,unread?:int} $c
	 * @return array<string,int>
	 */
	public static function counts( array $c ): array {
		return array(
			'total'      => (int) $c['total'],
			'translated' => (int) $c['translated'],
			'approved'   => (int) ( $c['approved'] ?? 0 ),
			'unread'     => (int) ( $c['unread'] ?? 0 ),   // served, read by nobody: «to approve · live»
		);
	}

	/**
	 * Derived per-language status, the panel's wire vocabulary for every langs[] row (boot and
	 * PanelRoutes::itemLangs()). Fully translated but not approved is `needs_review`: serving is approved-only.
	 *
	 * @param array{total:int,translated:int,approved?:int} $c
	 */
	public static function word( array $c ): string {
		// One derivation for the whole plugin (Status::label, shared with the
		// wp-admin column/metabox); only the panel's wire vocabulary differs.
		return match ( Status::label( $c ) ) {
			'translated'   => 'translated',
			'needs_review' => 'needs_review',
			'partial'      => 'in_progress',
			'none'         => 'none',
			default        => 'not_translated',   // untranslated
		};
	}

	/**
	 * Every listed term's slug in every target language, read once for termItem().
	 *
	 * @param \WP_Term[]                     $terms
	 * @param array<int,array<string,mixed>> $non_default
	 */
	public function primeTermSlugs( array $terms, array $non_default ): void {
		$this->status->primeTerms( $terms );
		$this->term_slugs += $this->term_routes_collector->slugsFor( $terms, array_map( static fn( array $l ): string => self::str( $l['code'] ?? '' ), $non_default ) );
	}

	private function sourcePathOf( string $url, string $fallback = '' ): string {
		$home = trim( (string) wp_parse_url( $this->home, PHP_URL_PATH ), '/' );
		$path = '' !== $url ? trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) : '';
		if ( '' !== $home && str_starts_with( $path, $home ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		if ( '' === $path ) {
			$path = trim( $fallback, '/' );
		}
		return '' === $path ? '/' : '/' . $path . '/';
	}

	private static function str( mixed $value, string $fallback = '' ): string {
		return is_scalar( $value ) ? (string) $value : $fallback;
	}
}
