<?php
/**
 * Nav menu item labels: register on menu save, translate at render.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Frontend;

use ZeroLingua\Lang\Context;
use ZeroLingua\Render\SourceOnFailure;
use ZeroLingua\Seam\SweepRequest;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\NoTranslate;
use ZeroLingua\Translate\Resolver;
use ZeroLingua\Store\Producer;

final class MenuTranslator {

	/** @var array<string,string> `menu:<id>` => the hash of the label printed there, on an editor's page: two labels may be translated alike. */
	private array $said = array();

	public function __construct(
		private readonly Extractor $extractor,
		private readonly TranslationMemory $tm,
		private readonly Resolver $resolver,
		private readonly Context $context
	) {}

	/** Deterministic slot for one nav menu item (`menu:<id>`, always <= 25 bytes). */
	public static function itemSlot( int $item_id ): string {
		return $item_id > 0 ? 'menu:' . $item_id : '';
	}

	/** Slot of a live nav menu item object (`db_id`, falling back to `ID`), or '' for synthetic items. */
	public static function slotOf( object $item ): string {
		$id = isset( $item->db_id ) && is_numeric( $item->db_id ) && (int) $item->db_id > 0
			? (int) $item->db_id
			: ( isset( $item->ID ) && is_numeric( $item->ID ) ? (int) $item->ID : 0 );
		return self::itemSlot( $id );
	}

	/**
	 * A menu item's label AS TEXT — entities decoded: `the_title` writes an inherited one's `&` as `&#038;`.
	 */
	private static function label( object $item ): string {
		return html_entity_decode( (string) ( $item->title ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** What an item with no label of its own says: its page's title or its term's name, as stored; '' for any other. */
	private static function inherited( object $item ): string {
		if ( ! isset( $item->title, $item->post_title, $item->object_id, $item->type ) || '' !== $item->post_title || ! is_scalar( $item->object_id ) ) {
			return '';
		}
		if ( 'post_type' === $item->type ) {
			$post = get_post( (int) $item->object_id );
			return $post instanceof \WP_Post ? $post->post_title : '';
		}
		$term = 'taxonomy' === $item->type ? get_term( (int) $item->object_id, is_string( $item->object ?? null ) ? $item->object : '' ) : null;
		return $term instanceof \WP_Term ? $term->name : '';
	}

	/**
	 * The text an item is, at source: the label typed on it, or the title or name it inherits, whose row it
	 * shares. Hashed as `the_title` curls it («L’agenda»), it would be a second row for one text.
	 */
	public static function written( object $item ): string {
		$text = self::inherited( $item );
		return '' !== $text ? $text : self::label( $item );
	}

	/**
	 * The items that are out: each whose «CSS Classes» hold `zl-notranslate` or `notranslate`, and every
	 * item under it, neither collected nor served translated (menu titles are translated before the HTML
	 * seam's NoTranslate::says()). Classes only, from the items in hand: no read.
	 *
	 * @param array<int|string,mixed> $items
	 * @return array<string,true> the `db_id`s that are out
	 */
	private static function refused( array $items ): array {
		$parents = array();
		$own     = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || ! isset( $item->db_id ) || ! is_scalar( $item->db_id ) ) {
				continue;
			}
			$id             = (string) $item->db_id;
			$parents[ $id ] = isset( $item->menu_item_parent ) && is_scalar( $item->menu_item_parent ) ? (string) $item->menu_item_parent : '';
			$classes        = isset( $item->classes ) ? ( is_array( $item->classes ) ? implode( ' ', array_filter( $item->classes, 'is_string' ) ) : $item->classes ) : '';
			if ( is_string( $classes ) && str_contains( $classes, 'notranslate' ) && NoTranslate::says( null, $classes ) ) {
				$own[ $id ] = true;
			}
		}
		if ( array() === $own ) {
			return array();
		}
		$out = array();
		foreach ( array_keys( $parents ) as $id ) {
			for ( $at = (string) $id, $hops = 0; isset( $parents[ $at ] ) && $hops <= 64; $at = $parents[ $at ], ++$hops ) {
				if ( isset( $own[ $at ] ) ) {
					$out[ (string) $id ] = true;
					break;
				}
			}
		}
		return $out;
	}

	/** @param array<string,true> $refused refused() */
	private static function isRefused( object $item, array $refused ): bool {
		return array() !== $refused && isset( $item->db_id ) && is_scalar( $item->db_id ) && isset( $refused[ (string) $item->db_id ] );
	}

	/**
	 * A refused item's inherited label, read again at source: on a translated page `the_title` and get_term()
	 * have already translated it. From the caches wp_get_nav_menu_items() primed.
	 */
	private function asWritten( object $item ): void {
		$text = $this->context->atSource( static fn() => self::inherited( $item ) );
		if ( '' !== $text && isset( $item->title, $item->type, $item->object_id ) ) {
			$item->title = 'post_type' === $item->type ? $this->context->atSource( static fn() => apply_filters( 'the_title', $text, (int) $item->object_id ) ) : $text; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, asked exactly as wp_setup_nav_menu_item() asks it.
		}
	}

	public function registerCollector(): void {
		add_action( 'wp_update_nav_menu', array( $this, 'collect' ) );
	}

	/**
	 * Collect every existing menu — the backfill for menus nobody edited since a collector
	 * change (collect() fires only on wp_update_nav_menu).
	 */
	public function rebuildAll(): void {
		foreach ( wp_get_nav_menus() as $menu ) {
			$this->collect( (int) $menu->term_id );
		}
	}

	public function registerApplier(): void {
		add_filter( 'wp_nav_menu_objects', array( $this, 'translate' ) );
		add_filter( 'nav_menu_link_attributes', array( $this, 'barSlotAttr' ), 10, 2 );
	}

	/**
	 * `nav_menu_link_attributes`: stamps `data-zl-slot="menu:<id>"` ONLY for an editor's
	 * translating bar on a translated page — 0 bytes for visitors and SweepRequest.
	 *
	 * @param mixed $atts
	 * @param mixed $item
	 * @return mixed
	 */
	public function barSlotAttr( $atts, $item ) {
		if ( ! is_array( $atts ) || ! is_object( $item ) || ! $this->context->translating() || is_admin() || SweepRequest::measuring() || ! Authz::barEnabled() || ! Authz::barHere() ) {
			return $atts;
		}
		if ( self::isRefused( $item, self::refused( array( $item ) ) ) ) {
			return $atts;
		}
		$slot = self::slotOf( $item );
		if ( '' !== $slot ) {
			$atts['data-zl-slot'] = $slot;
			if ( isset( $this->said[ $slot ] ) ) {
				$atts['data-zl-said'] = $this->said[ $slot ];
			}
		}
		return $atts;
	}

	/**
	 * Slot map for one menu: hash => list of `menu:<id>` slots in menu order, at source.
	 *
	 * @return array<string,string[]>
	 */
	public function slotsFor( int $menu_id ): array {
		$items = $this->context->atSource( static fn() => wp_get_nav_menu_items( $menu_id ) );
		if ( ! is_array( $items ) ) {
			return array();
		}
		$out     = array();
		$refused = self::refused( $items );
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || self::isRefused( $item, $refused ) ) {
				continue;
			}
			$slot = self::slotOf( $item );
			$unit = '' !== $slot ? $this->extractor->unit( $this->context->atSource( static fn() => self::written( $item ) ) ) : null;
			if ( $unit ) {
				$out[ (string) $unit['hash'] ][] = $slot;
			}
		}
		return $out;
	}

	/**
	 * Resolves nav menu item IDs (from the bar's `[data-zl-slot="menu:<id>"]`) to their source
	 * hash and slot, at source. Bounded by the caller; skips non-menu posts and `zl-notranslate`.
	 *
	 * @param int[] $ids
	 * @return array<string,array{hash:string,source:string,slot:string}> slot => info
	 */
	public function slotsForIds( array $ids ): array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $n ): bool => $n > 0 ) ) ), 0, 200 );
		if ( array() === $ids ) {
			return array();
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
		return $this->context->atSource(
			function () use ( $ids ): array {
				$out = array();
				foreach ( $ids as $id ) {
					$post = get_post( $id );
					if ( ! $post instanceof \WP_Post || 'nav_menu_item' !== $post->post_type ) {
						continue;
					}
					$item = function_exists( 'wp_setup_nav_menu_item' ) ? wp_setup_nav_menu_item( $post ) : $post;
					if ( ! is_object( $item ) || self::isRefused( $item, self::refused( array( $item ) ) ) ) {
						continue;
					}
					$unit = $this->extractor->unit( self::written( $item ) );
					if ( $unit ) {
						$slot         = self::itemSlot( $id );
						$out[ $slot ] = array( 'hash' => (string) $unit['hash'], 'source' => (string) $unit['skeleton'], 'slot' => $slot );
					}
				}
				return $out;
			}
		);
	}

	public function collect( int $menu_id ): void {
		$this->stringsFor( $menu_id );
	}

	/**
	 * Every source hash this menu contributes, derived LIVE from wp_get_nav_menu_items(): the one definition of
	 * what belongs to a menu (sibling of Status::postHashes()).
	 *
	 * @return string[] hashes, in menu order
	 */
	public function stringsFor( int $menu_id ): array {
		// AT SOURCE, or the collector eats its own output: an inherited title passes through
		// `the_title`, which TitleTranslator rewrites on translated pages — where this runs
		// too (the admin-bar chip) — and the visitor's language would become source rows.
		$items = $this->context->atSource( static fn() => wp_get_nav_menu_items( $menu_id ) );
		if ( ! is_array( $items ) ) {
			return array();
		}
		$units   = array();
		$refused = self::refused( $items );
		foreach ( $items as $item ) {
			// An item marked `zl-notranslate` (or under one) is not the menu's text (refused()).
			if ( self::isRefused( $item, $refused ) ) {
				continue;
			}
			$unit = $this->extractor->unit( $this->context->atSource( static fn() => self::written( $item ) ) );
			if ( $unit && ! isset( $units[ (string) $unit['hash'] ] ) ) {
				$units[ (string) $unit['hash'] ] = (string) $unit['skeleton'];
			}
		}
		if ( empty( $units ) ) {
			return array();
		}

		// NOT «does a row exist» — that reads an absence as a fact. upsertSource is here for
		// the GREATEST(is_global) latch (else a label first typed in an Author's draft stays
		// approvable by them) and the producers OR (else a label shared with a
		// zero_lingua_text() string keeps the mask the code sweep may delete). unstamped()
		// keeps steady state at one SELECT and no writes.
		foreach ( $this->tm->sources()->unstamped( array_keys( $units ), Producer::MENU ) as $hash ) {
				// Site-global: a nav label is site chrome, so approving its translation is an
				// editor-tier act (L26343).
			$this->tm->sources()->upsertSource( $hash, (string) $units[ $hash ], true, Producer::MENU );
		}
		return array_keys( $units );
	}

	/**
	 * Every hash every live menu contributes — the claim the Strings pool asks about. Menus live outside the meta
	 * tables, so this cannot be a JOIN: it is handed to the pool as an exclusion.
	 *
	 * @return string[]
	 */
	public function allStrings(): array {
		$out = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			foreach ( $this->stringsFor( (int) $menu->term_id ) as $hash ) {
				$out[ $hash ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * `wp_nav_menu_objects`: the menu's labels, translated — or, when translating throws,
	 * the items as they are (SourceOnFailure) rather than a 500 for the whole page.
	 *
	 * @param array<int,object> $items
	 * @return array<int,object>
	 */
	public function translate( $items ) {
		if ( ! $this->context->translating() || ! is_array( $items ) ) {
			return $items;
		}
		try {
			return $this->translateItems( $items );
		} catch ( \Throwable $e ) {
			SourceOnFailure::log( 'menu', $e );
			return $items;
		}
	}

	/**
	 * translate() itself, unguarded. translate() is the only caller.
	 *
	 * @param array<int,object> $items
	 * @return array<int,object>
	 */
	private function translateItems( array $items ): array {
		$lang = $this->context->code();
		// The whole menu's labels in ONE read (Resolver::primeTexts() keys exactly as
		// translateText() looks up, misses included). A refused item is served as written
		// and not asked for; an inherited label is re-read at source (asWritten()).
		$refused  = self::refused( $items );
		$printed  = PrintedPage::active();
		$reader   = $this->tm->reader();
		$by_place = $printed || $reader->anyOwnWords( $lang );
		$labels   = array();
		$slots    = array();
		$decoded  = array();
		foreach ( $items as $item ) {
			if ( self::isRefused( $item, $refused ) ) {
				$this->asWritten( $item );
				continue;
			}
			if ( ! empty( $item->title ) && is_string( $item->title ) ) {
				$text = self::label( $item );
				$slot = self::slotOf( $item );
				// A label nobody typed came translated with its page's title: its own words, and the bar, ask by what is written.
				$written   = '' !== $slot && $by_place ? $this->context->atSource( static fn() => self::written( $item ) ) : $text;
				$decoded[] = array( $item, $text, $slot, $written );
				foreach ( array_unique( array( $text, $written ) ) as $label ) {
					$labels[] = $label;
					if ( '' !== $slot ) {
						$slots[ $label ][] = $slot;
					}
				}
			}
		}
		if ( array() === $decoded ) {
			return $items;
		}
		$this->resolver->primeTexts( $labels, $lang, false, $slots );
		foreach ( $decoded as [ $item, $text, $slot, $written ] ) {
			$hash       = '' !== $slot && ( $printed || $written !== $text ) ? (string) ( $this->extractor->unit( $written )['hash'] ?? '' ) : '';
			$has_own    = $written !== $text && $reader->hasOwnWords( $hash, $lang ) && $reader->translateRow( $hash, $lang, null, $slot ) !== $reader->translateRow( $hash, $lang );
			$translated = $this->resolver->translateText( $has_own ? $written : $text, $lang, false, false, '' === $slot ? null : $slot );
			if ( $printed && '' !== $hash ) {
				// The row whose words these are: one kept under the title as `the_title` curls it, while the title has none.
				$hash                = $has_own || null === $translated || $written === $text ? $hash : (string) ( $this->extractor->unit( $text )['hash'] ?? '' );
				$this->said[ $slot ] = $hash;
				PrintedPage::slotted( $hash, $translated ?? $text );
			}
			if ( null !== $translated ) {
				$item->title = $translated;
			}
		}
		return $items;
	}
}
