<?php
/**
 * The rows a hierarchical list screen prints, worked out as WordPress does in PHP (tree walk,
 * ancestors first, orphans last; WP_Posts_List_Table / WP_Terms_List_Table private methods), so
 * the language columns prime exactly those rows in one go. It decides only what is primed: a
 * missed row is read alone. Pure; ListSliceTest and tests/served-cost-check.php E3/E5.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Admin;

final class ListSlice {

	/**
	 * The post ids one screen of a hierarchical post list prints.
	 *
	 * @param object[]      $pages     The query's posts, in its order — objects with ID and post_parent
	 *                                 (the `id=>parent` rows wp_edit_posts_query() asks for).
	 * @param callable|null $parent_of int $id → int its parent (0 for none), for an ancestor the
	 *                                 list does not hold; defaults to the list's own rows.
	 * @return int[]
	 */
	public static function posts( array $pages, int $pagenum, int $per_page, bool $searching, ?callable $parent_of = null ): array {
		$parents = array();
		foreach ( $pages as $page ) {
			$id             = (int) ( $page->ID ?? 0 );
			$parent         = (int) ( $page->post_parent ?? 0 );
			$parents[ $id ] = $parent === $id ? 0 : $parent; // core repairs a page that is its own parent
		}
		$parent_of = $parent_of ?? static fn( int $id ): int => $parents[ $id ] ?? 0;

		$list     = array();
		$children = null;
		if ( $searching ) {
			$list = array_keys( $parents ); // a search ignores the hierarchy
		} else {
			$children = array();
			foreach ( $parents as $id => $parent ) {
				if ( $parent > 0 ) {
					$children[ $parent ][] = $id;
				} else {
					$list[] = $id;
				}
			}
		}

		$start = max( 0, ( $pagenum - 1 ) * $per_page );
		$end   = $start + $per_page;
		$count = 0;
		/** @var array<int,true> $shown */
		$shown = array();
		foreach ( $list as $id ) {
			if ( $count >= $end ) {
				break;
			}
			if ( $count >= $start ) {
				$shown[ $id ] = true;
			}
			++$count;
			if ( null !== $children ) {
				self::pageRows( $children, $count, $id, $start, $end, $shown, $parents, $parent_of );
			}
		}
		// The last screen takes the orphans — children whose parent is not in the list.
		if ( null !== $children && $count < $end ) {
			foreach ( $children as $orphans ) {
				foreach ( $orphans as $id ) {
					if ( $count >= $end ) {
						break;
					}
					if ( $count >= $start ) {
						$shown[ $id ] = true;
					}
					++$count;
				}
			}
		}
		return array_map( 'intval', array_keys( $shown ) );
	}

	/**
	 * _page_rows(): a parent's children, depth first.
	 *
	 * @param array<int,int[]> $children
	 * @param array<int,true>  $shown
	 * @param array<int,int>   $parents
	 */
	private static function pageRows( array &$children, int &$count, int $parent, int $start, int $end, array &$shown, array $parents, callable $parent_of ): void {
		if ( ! isset( $children[ $parent ] ) ) {
			return;
		}
		foreach ( $children[ $parent ] as $id ) {
			if ( $count >= $end ) {
				break;
			}
			// A screen that starts inside a subtree prints its ancestors first.
			if ( $count === $start && ( $parents[ $id ] ?? 0 ) > 0 ) {
				self::ancestors( $parents[ $id ], $shown, $parent_of );
			}
			if ( $count >= $start ) {
				$shown[ $id ] = true;
			}
			++$count;
			self::pageRows( $children, $count, $id, $start, $end, $shown, $parents, $parent_of );
		}
		unset( $children[ $parent ] ); // what is left once the walk is done are the orphans
	}

	/**
	 * The term ids one screen of a hierarchical taxonomy list prints.
	 *
	 * @param object[]          $terms     The table's items, in its order — objects with term_id and parent.
	 * @param array<int,int[]>  $children  _get_term_hierarchy() — parent id => child ids; [] when searching.
	 * @param callable          $parent_of int $id → int its parent (0 for none).
	 * @return int[]
	 */
	public static function terms( array $terms, array $children, int $start, int $per_page, bool $searching, callable $parent_of ): array {
		$count = 0;
		/** @var array<int,true> $shown */
		$shown = array();
		self::termRows( array_values( $terms ), $children, max( 0, $start ), max( 0, $start ) + $per_page, $count, 0, $searching, $parent_of, $shown );
		return array_map( 'intval', array_keys( $shown ) );
	}

	/**
	 * WP_Terms_List_Table::_rows(): the list is walked once per level, each term taken out
	 * as it is placed, its children walked right after it.
	 *
	 * @param object[]         $terms
	 * @param array<int,int[]> $children
	 * @param array<int,true>  $shown
	 */
	private static function termRows( array $terms, array $children, int $start, int $end, int &$count, int $parent_term, bool $searching, callable $parent_of, array &$shown ): void {
		foreach ( $terms as $key => $term ) {
			if ( $count >= $end ) {
				break;
			}
			$id     = (int) ( $term->term_id ?? 0 );
			$parent = (int) ( $term->parent ?? 0 );
			if ( $parent !== $parent_term && ! $searching ) {
				continue;
			}
			if ( $count === $start && $parent > 0 && ! $searching ) {
				self::ancestors( $parent, $shown, $parent_of );
			}
			if ( $count >= $start ) {
				$shown[ $id ] = true;
			}
			++$count;
			unset( $terms[ $key ] );
			if ( isset( $children[ $id ] ) && ! $searching ) {
				self::termRows( $terms, $children, $start, $end, $count, $id, $searching, $parent_of, $shown );
			}
		}
	}

	/**
	 * An ancestor chain, from $id up — stopped by a loop, as core stops it for terms.
	 *
	 * @param array<int,true> $shown
	 */
	private static function ancestors( int $id, array &$shown, callable $parent_of ): void {
		$seen = array();
		while ( $id > 0 && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ]  = true;
			$shown[ $id ] = true;
			$id           = (int) $parent_of( $id );
		}
	}
}
