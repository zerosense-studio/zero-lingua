<?php
/**
 * What a language does not have leaves its listings and its menus (Availability::guard() 301s the
 * object itself): an anti-join on zl_post_absent in `posts_where`, so pagination stays right,
 * menu items dropped with their children, and WooCommerce's related, upsell and cross-sell ids. Not registered on a site that restricted nothing, nor in
 * wp-admin or under a switch. Term listings are not filtered: get_terms() backs the persistently
 * cached wp_get_object_terms(), which would store a post without its category.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\ContentLanguages;
use ZeroLingua\Lang\Context;
use ZeroLingua\Store\PostAbsent;

final class ContentPresence {

	/** The query var a listing carries its language in, from pre_get_posts to posts_where. */
	public const QUERY_VAR = 'zl_absent_lang';

	private bool $where_hooked = false;

	public function __construct(
		private readonly Context $context,
		private readonly PostAbsent $absent,
		private readonly ContentLanguages $languages
	) {}

	public function register( bool $woo = false ): void {
		if ( ! $this->absent->hasRows() ) {
			return;
		}
		add_action( 'pre_get_posts', array( $this, 'onPreGetPosts' ) );
		add_filter( 'wp_get_nav_menu_items', array( $this, 'menuItems' ), 10, 1 );
		if ( $woo ) {
			add_filter( 'woocommerce_related_products', array( $this, 'products' ), 20, 1 );
			add_filter( 'woocommerce_product_get_upsell_ids', array( $this, 'products' ), 20, 1 );
			add_filter( 'woocommerce_cart_crosssell_ids', array( $this, 'products' ), 20, 1 );
		}
	}

	/**
	 * Product ids WooCommerce lists with no query to narrow (related, upsells, cross-sells):
	 * those the language does not have leave, asked in one read.
	 *
	 * @param mixed $ids
	 * @return mixed
	 */
	public function products( $ids ) {
		if ( ! is_array( $ids ) || array() === $ids || ! $this->visitorSide() ) {
			return $ids;
		}
		$lang = $this->context->code();
		$this->absent->prime( PostAbsent::POST, $ids );
		$kept = array_filter( $ids, fn( $id ): bool => $this->absent->serves( PostAbsent::POST, (int) $id, $lang ) );
		return count( $kept ) === count( $ids ) ? $ids : array_values( $kept );
	}

	/**
	 * Mark a listing with its language; the clause itself is added in `posts_where`, so a
	 * query that suppresses filters is not narrowed.
	 *
	 * @param mixed $query
	 */
	public function onPreGetPosts( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $this->visitorSide() || ! $this->absent->hasRows() ) {
			return;
		}
		// A singular query is the guard's (a 301); narrowing it would 404 first.
		if ( $query->is_singular() || 'nav_menu_item' === $query->get( 'post_type' ) ) {
			return;
		}
		$query->set( self::QUERY_VAR, $this->context->code() );
		if ( ! $this->where_hooked ) {
			$this->where_hooked = true;
			add_filter( 'posts_where', array( $this, 'postsWhere' ), 10, 2 );
		}
	}

	/**
	 * @param string $where
	 * @param mixed  $query
	 * @return string
	 */
	public function postsWhere( $where, $query ) {
		if ( ! $query instanceof \WP_Query ) {
			return $where;
		}
		$raw_lang = $query->get( self::QUERY_VAR );
		$lang     = is_scalar( $raw_lang ) ? (string) $raw_lang : '';
		if ( '' === $lang ) {
			return $where;
		}
		global $wpdb;
		$p = $wpdb->posts;
		// A listing that may hold variations (Woo's Store API): a variation is where its product is.
		$id = in_array( 'product_variation', (array) $query->get( 'post_type' ), true ) ? "IF( {$p}.post_type = 'product_variation', {$p}.post_parent, {$p}.ID )" : "{$p}.ID";
		return $where . $this->absent->antiJoin( $id, $lang, PostAbsent::POST );
	}

	/**
	 * `wp_get_nav_menu_items`: the items of this language, and nothing hanging off one
	 * that is not.
	 *
	 * @param mixed $items
	 * @return mixed
	 */
	public function menuItems( $items ) {
		if ( ! is_array( $items ) || array() === $items || ! $this->visitorSide() || ! $this->absent->hasRows() ) {
			return $items;
		}
		$lang    = $this->context->code();
		$targets = array( PostAbsent::POST => array(), PostAbsent::TERM => array() );
		foreach ( $items as $item ) {
			$kind = self::targetKind( $item );
			if ( null !== $kind ) {
				$targets[ $kind ][] = (int) ( $item->object_id ?? 0 );
			}
		}
		$this->absent->prime( PostAbsent::POST, $targets[ PostAbsent::POST ] );
		$this->absent->prime( PostAbsent::TERM, $targets[ PostAbsent::TERM ] );

		return self::withoutOrphans(
			$items,
			function ( object $item ) use ( $lang ): bool {
				// The item's own set wins, read from the meta WordPress primed with the items.
				$own = $this->languages->setOf( PostAbsent::POST, (int) ( $item->ID ?? 0 ) );
				if ( null !== $own ) {
					return in_array( $lang, $own, true );
				}
				$kind = self::targetKind( $item );
				return null === $kind || $this->absent->serves( $kind, (int) ( $item->object_id ?? 0 ), $lang );
			}
		);
	}

	/**
	 * The items $keep keeps, and no descendant of one it drops. Pure.
	 *
	 * @param array<int|string,object> $items
	 * @param callable(object):bool    $keep
	 * @return array<int|string,object>
	 */
	public static function withoutOrphans( array $items, callable $keep ): array {
		$dropped = array();
		foreach ( $items as $item ) {
			if ( ! $keep( $item ) ) {
				$dropped[ (int) ( $item->ID ?? 0 ) ] = true;
			}
		}
		if ( array() === $dropped ) {
			return $items;
		}
		do {
			$grew = false;
			foreach ( $items as $item ) {
				$id = (int) ( $item->ID ?? 0 );
				if ( ! isset( $dropped[ $id ] ) && isset( $dropped[ (int) ( $item->menu_item_parent ?? 0 ) ] ) ) {
					$dropped[ $id ] = true;
					$grew           = true;
				}
			}
		} while ( $grew );
		return array_values( array_filter( $items, static fn( object $item ): bool => ! isset( $dropped[ (int) ( $item->ID ?? 0 ) ] ) ) );
	}

	/** The id sequence a menu item's target lives in, or null for a link that is no object. */
	private static function targetKind( object $item ): ?string {
		return match ( (string) ( $item->type ?? '' ) ) {
			'post_type' => PostAbsent::POST,
			'taxonomy'  => PostAbsent::TERM,
			default     => null,
		};
	}

	/** A visitor's read: not wp-admin (a page's own admin-ajax call is not), and not inside an explicit switch (a collector's read at source). */
	private function visitorSide(): bool {
		return ! $this->context->adminSide() && ! $this->context->switched();
	}
}
