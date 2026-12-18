<?php
/**
 * The hub's global search: one capped result set across every translatable surface, and the templates and
 * types it leaves out (L26303).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

use ZeroLingua\Elementor\Documents;
use ZeroLingua\Frontend\LoopTranslator;
use ZeroLingua\Frontend\MenuTranslator;
use ZeroLingua\Frontend\TaxonomyTranslator;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;

final class HubSearch {

	/** @var int[]|null memo: wp_template IDs the panel hides (see hiddenTemplateIds). */
	private ?array $hidden_templates = null;

	/** @var int[]|null */
	private ?array $kits = null;

	/**
	 * @param string[] $pills      the fixed pills' types, in pill order (Hub::PILLS)
	 * @param string[] $pt_exclude the post types never offered (Hub::PT_EXCLUDE)
	 * @param int      $per_type   how many items each content type contributes (Hub::SEARCH_PER_TYPE)
	 */
	public function __construct(
		private readonly HubRows $rows,
		private readonly TranslationMemory $tm,
		private readonly LoopTranslator $loops,
		private readonly StringMembership $membership,
		private readonly TaxonomyTranslator $taxonomies,
		private readonly MenuTranslator $menus,
		private readonly array $pills,
		private readonly array $pt_exclude,
		private readonly int $per_type
	) {}

	/**
	 * Global search: one unified, capped result set across every translatable surface — content types, JSON loops
	 * and the flat string pool.
	 *
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function search( string $search ): array {
		$search      = trim( $search );
		$non_default = $this->rows->nonDefault();
		$items       = array();
		// How many there really are, so the panel tells a complete answer from a truncated one.
		// Only post-type queries are capped (SEARCH_PER_TYPE), so their found_posts is summed;
		// other sections return whole and count what they contributed.
		$capped_found    = 0;
		$capped_returned = 0;
		/** @var array<string,int[]> post type => ids, collected before any item is built. */
		$found_posts = array();

		// An empty query returns everything (capped per type) so the panel can
		// browse the whole site grouped by section; a query filters it. Each item
		// is tagged with its `section` (post type / loops / strings / site) so the
		// panel can stack the results under section headers.
		// A reviewer alone finds the posts of its types and nothing of the site's (Authz::listsScope()).
		$site = Authz::siteWide();
		foreach ( array_filter( $this->searchTypes(), array( Authz::class, 'listsScope' ) ) as $type ) {
			$args = array(
				'post_type'      => $type,
				'post_status'    => 'publish',
				'posts_per_page' => $this->per_type,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'post__not_in'   => $this->hiddenIn( array( $type ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- one tiny fixed list.
			);
			if ( '' !== $search ) {
				$args['s'] = $search;
			}
			$query           = new \WP_Query( Authz::listQuery( $args ) );
			$capped_found   += (int) $query->found_posts;
			$capped_returned += count( $query->posts );
			// COLLECTED FIRST, BUILT SECOND. The items cannot be built here, because
			// building one asks completenessOf() — and that has to be able to
			// read a status map primed over the WHOLE page. Two passes over a bounded
			// list (SEARCH_PER_TYPE per type) is the price of one query per language
			// instead of two per item per language.
			foreach ( $query->posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					$found_posts[ $type ][] = (int) $post->ID;
				}
			}
		}
		$search_terms = $site ? $this->searchTerms( $search ) : array();
		$needle       = mb_strtolower( $search );
		// THE LOOPS, MENUS AND SITE NAME THIS PAGE LISTS, decided before the prime so
		// their hashes join it (unprimed, TranslationMemory asks for such a hash alone,
		// one read per row and language; primed here, they cost nothing more than the
		// posts').
		$hit_loops = array();
		foreach ( $site ? $this->loops->loopList() : array() as $loop ) {
			if ( '' === $search || false !== mb_strpos( mb_strtolower( (string) $loop['name'] ), $needle ) ) {
				$hit_loops[] = $loop;
			}
		}
		$hit_menus = array();
		foreach ( $site ? wp_get_nav_menus() : array() as $menu ) {
			$hashes  = $this->menus->stringsFor( (int) $menu->term_id );
			$sources = $this->tm->rows()->sourcesForHashes( $hashes );
			// A menu matches on its NAME *or* on any label inside it. Matching the name
			// alone would make every nav label unfindable: the container row would not
			// be emitted, and marking its hashes as answered-for would suppress the
			// loose row too — a search for «Contacto» returning nothing on a site whose
			// main menu says Contacto.
			$hit = '' === $search
				|| false !== mb_strpos( mb_strtolower( (string) $menu->name ), $needle );
			if ( ! $hit ) {
				foreach ( $sources as $text ) {
					if ( false !== mb_strpos( mb_strtolower( (string) $text ), $needle ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( $hit ) {
				$hit_menus[] = array( $menu, $hashes );
			}
		}
		$identity     = $site ? $this->rows->identityHashes() : array();
		$hit_identity = array();
		foreach ( $identity as $hash => $meta ) {
			if ( '' === $search || false !== mb_strpos( mb_strtolower( $meta['label'] . ' ' . $meta['value'] ), $needle ) ) {
				$hit_identity[ (string) $hash ] = true;
			}
		}
		$listed = array_keys( $hit_identity );
		foreach ( $hit_loops as $loop ) {
			foreach ( array_keys( $this->loops->loopUnits( (string) $loop['id'] ) ) as $hash ) {
				$listed[] = (string) $hash;
			}
		}
		foreach ( $hit_menus as $hit_menu ) {
			foreach ( $hit_menu[1] as $hash ) {
				$listed[] = (string) $hash;
			}
		}
		// One status query per language for the whole page instead of per item and language
		// (tests/scale-check.php). The counters stay the only arithmetic, so primed and unprimed
		// surfaces cannot disagree.
		$this->rows->primeSearchStatus( $found_posts, $search_terms, $non_default, $listed );
		foreach ( $found_posts as $type => $ids ) {
			foreach ( $ids as $pid ) {
				$item            = $this->rows->postItem( (int) $pid, $non_default, 'post' );
				$item['section'] = $type;
				$items[]         = $item;
			}
		}

		foreach ( $hit_loops as $loop ) {
			$item            = $this->rows->loopItem( (string) $loop['id'], $non_default, (string) $loop['name'] );
			$item['section'] = 'json-loops';
			$items[]         = $item;
		}

		// Containers first, so a hit lands on the THING rather than on one of the
		// strings inside it: a category is a category, not four loose texts.
		$seen = array();
		foreach ( $search_terms as $term ) {
			$item            = $this->rows->termItem( $term, $non_default );
			$item['section'] = 'terms';
			$items[]         = $item;
			foreach ( array_keys( $this->taxonomies->stringsFor( $term ) ) as $hash ) {
				$seen[ (string) $hash ] = true;
			}
		}
		// A menu nothing matched is not listed, so nothing in it is answered for.
		foreach ( $hit_menus as $hit_menu ) {
			foreach ( $hit_menu[1] as $hash ) {
				$seen[ (string) $hash ] = true;
			}
			$item            = $this->rows->menuItem( $hit_menu[0], $non_default );
			$item['section'] = 'menus';
			$items[]         = $item;
		}

		// Site identity keeps its own section. It is two strings, it has a labelled
		// block of its own in the panel, and the client still orders and titles a
		// «site» section — dropping it here would make the site's own name
		// unfindable while every surface goes on believing it is there.
		foreach ( $identity as $hash => $meta ) {
			$seen[ (string) $hash ] = true;
			if ( isset( $hit_identity[ (string) $hash ] ) ) {
				$item            = $this->rows->identityItem( (string) $hash, $meta, $non_default );
				$item['section'] = 'site';
				$items[]         = $item;
			}
		}

		// Then the site-global index, not the pool: a door decides where a string is navigated,
		// never whether it can be found (the pool would hide every term). The index rows' counts,
		// lock, verdict and term are read together, not per string.
		$index        = $site ? $this->membership->index( $this->per_type, $search, array_keys( $seen ) ) : array();
		$index_hashes = array_map( static fn( array $row ): string => (string) $row['hash'], $index );
		$this->rows->primeStatusFor( $index_hashes, $non_default );
		$named        = $this->rows->termsForHashes( $index_hashes );
		foreach ( $index as $row ) {
			$hash            = (string) $row['hash'];
			$item            = $this->rows->stringItem( $hash, (string) $row['source_text'], $non_default, (int) ( $row['producers'] ?? 0 ), $named[ $hash ] ?? null );
			$item['section'] = 'strings';
			$items[]         = $item;
		}

		// The uncapped sections are whole, so the real total is «everything that came
		// back» minus «the post-type rows that came back» plus «the post-type rows
		// that EXIST». Guarded so total can never be smaller than the list it
		// describes — a «30 of 12» would be a lie too.
		$total = max( count( $items ), count( $items ) - $capped_returned + $capped_found );
		return array( 'items' => $items, 'total' => $total );
	}

	/**
	 * Terms matching a global search — capped like every other section. get_terms() searches name and slug.
	 *
	 * @return \WP_Term[]
	 */
	private function searchTerms( string $search ): array {
		$taxonomies = TaxonomyTranslator::panelTaxonomies();
		if ( empty( $taxonomies ) ) {
			return array();
		}
		$args = array(
			'taxonomy'   => $taxonomies,
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
			'number'     => $this->per_type,
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		$terms = get_terms( $args );
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn( $t ): bool => $t instanceof \WP_Term ) ) : array();
	}

	/**
	 * wp_template posts the panel must NOT list: Etch's builder doesn't surface the auto-generated blog-home
	 * template (slug `home`), so offering it here would dead-end the user on a template they can't open.
	 *
	 * @return int[] published wp_template IDs to hide
	 */
	private function hiddenTemplateIds(): array {
		if ( null !== $this->hidden_templates ) {
			return $this->hidden_templates;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'wp_template',
				'post_status'      => 'publish',
				'name'             => 'home',
				'fields'           => 'ids',
				'numberposts'      => 1,
				'suppress_filters' => true,
			)
		);
		return $this->hidden_templates = array_map( 'intval', $ids );
	}

	/**
	 * The ids a listing of these types leaves out: Etch's hidden home template, and Elementor's Kits (design
	 * tokens with no page to open, as Elementor\Templates leaves them out).
	 *
	 * @param string[] $types
	 * @return int[]
	 */
	public function hiddenIn( array $types ): array {
		$out = in_array( 'wp_template', $types, true ) ? $this->hiddenTemplateIds() : array();
		if ( in_array( Documents::TEMPLATE_POST_TYPE, $types, true ) ) {
			$this->kits ??= array_map( 'intval', get_posts( array( 'post_type' => Documents::TEMPLATE_POST_TYPE, 'post_status' => 'publish', 'meta_key' => Documents::META_TEMPLATE_TYPE, 'meta_value' => 'kit', 'fields' => 'ids', 'numberposts' => 10, 'suppress_filters' => true ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- a handful of Kit rows.
			$out          = array_merge( $out, $this->kits );
		}
		return $out;
	}

	/**
	 * Content types swept by global search, in pill order (Templates, Components, Pages, then
	 * posts and public CPTs). Public because McpRoutes' pending_overview scans the same universe.
	 *
	 * @return array<int,string>
	 */
	public function searchTypes(): array {
		$types = $this->pills;
		foreach ( array_keys( get_post_types( array( 'public' => true ), 'names' ) ) as $slug ) {
			if ( ! in_array( $slug, $this->pt_exclude, true ) && ! in_array( $slug, $types, true ) ) {
				$types[] = $slug;
			}
		}
		return $types;
	}
}
