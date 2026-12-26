<?php
/**
 * WHAT APPROVING ONE CELL WOULD DO — the drafts a caller may promote in a unit and one language, the field
 * overrides among them, and who may not, by identity.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

use ZeroLingua\RestApi\PanelItemRoutes;
use ZeroLingua\RestApi\PanelRepaint;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;

final class ApprovePlan {

	/** The walk's page read (SetRoutes::fromPage()), for the plan being asked. */
	private \Closure $page;

	/** @var array<string,array<int,array{slot:string,hash:string,slotOwn:array<mixed>}>> the manager's rows per unit, for this verb's run */
	private array $manager = array();

	/** @var array<int,array<string,array<string,mixed>>> PanelRepaint::composedParagraphs() per post, for this verb's run */
	private array $composed = array();

	public function __construct(
		private readonly Units $units,
		private readonly TranslationMemory $tm,
		private readonly Authz $authz,
		private readonly PanelRepaint $repaint,
		private readonly PanelItemRoutes $items
	) {}

	/**
	 * How many rows of a cell's plan a count has not counted yet — marking them counted.
	 *
	 * @param array<string,array<string,true>>                                       $counted lang => row => true
	 * @param array{allowed:string[],slots:array<int,array{0:string,1:string}>} $plan
	 */
	public static function fresh( array &$counted, string $lang, array $plan ): int {
		$new              = array_diff_key( array_fill_keys( $plan['allowed'], true ) + array_fill_keys( array_map( static fn( array $slot ): string => $slot[0] . '|' . $slot[1], $plan['slots'] ), true ), $counted[ $lang ] ?? array() );
		$counted[ $lang ] = ( $counted[ $lang ] ?? array() ) + $new;
		return count( $new );
	}

	/**
	 * What approving one cell would do: the rows not yet approved this caller may promote,
	 * and the ones it may not — by identity. A cell with none has nothing to refuse.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array{allowed:string[],slots:array<int,array{0:string,1:string}>,refused:array<int,array<string,mixed>>,auto:string[]}
	 */
	public function of( array $unit, string $lang, \Closure $page ): array {
		$this->page = $page;
		$none   = array( 'allowed' => array(), 'slots' => array(), 'refused' => array(), 'auto' => array() );
		$hashes = $this->units->hashes( $unit );
		$drafts = array();
		$auto   = array();
		// EVERYTHING NOT YET APPROVED (Marco, 03-10, «C»): a draft, and an `auto` row too — served
		// but signed by nobody (the AI auto-approved, or a WPML import: `wpml`, `wpml-length`).
		foreach ( ( $this->page )( 'reviews|' . $lang, $unit['kind'], $hashes ) ?? $this->tm->rows()->reviewsForHashes( $hashes, $lang ) as $hash => $review ) {
			if ( TranslationMemory::REVIEW_APPROVED !== (string) $review ) {
				$drafts[] = (string) $hash;
			}
			if ( TranslationMemory::REVIEW_AUTO === (string) $review ) {
				$auto[ (string) $hash ] = true;
			}
		}
		$slot_drafts = $this->ownSlotDrafts( $unit, $hashes, $lang );
		if ( array() === $drafts && array() === $slot_drafts ) {
			return $none;
		}
		// A cell the unit does not owe (0.9): it does not exist in the language, or it is
		// written in it. The whole unit, by identity, before any question of who is asking.
		$not_owed = $this->units->refusal( $unit, $lang );
		if ( null !== $not_owed ) {
			return array( 'refused' => array( Refusal::make( $unit['id'], $unit['kind'], $lang, $not_owed ) ) ) + $none;
		}
		$ident = array( 'id' => $unit['id'], 'kind' => $unit['kind'] );
		// /approve's own door for a post: its publish tier. A component inside a document
		// is not gated as a whole, exactly as /approve never gated a page's components —
		// its strings meet the per-hash tier below.
		if ( 'post' === $unit['kind'] && ! $this->authz->canPublishPost( (int) $unit['id'] ) ) {
			return array( 'refused' => array( Refusal::make( $unit['id'], $unit['kind'], $lang, 'forbidden' ) ) ) + $none;
		}
		$held = array();
		if ( array() !== $drafts && Units::isPost( $unit['kind'] ) ) {
			foreach ( $this->composed( (int) $unit['id'] ) as $hash => $paragraph ) {
				if ( is_array( $paragraph['holed'] ?? null ) && in_array( $lang, $paragraph['holed'], true ) ) {
					$held[ (string) $hash ] = true;
				}
			}
		} elseif ( array() !== $drafts && 'string' === $unit['kind'] && $this->heldAsString( (string) $unit['id'], $lang ) ) {
			$held[ (string) $unit['id'] ] = true;
		}
		$unfit   = array() === $drafts ? array() : ( ( $this->page )( 'unfit|' . $lang, $unit['kind'], $drafts ) ?? array_fill_keys( $this->tm->writer()->unservable( $drafts, $lang ), true ) );
		$allowed = array();
		$slots   = array();
		$refused = array();
		foreach ( $drafts as $hash ) {
			if ( ! $this->authz->canApproveHash( $hash ) ) {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'approve_tier', $ident );
			} elseif ( isset( $held[ $hash ] ) ) {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'held_source_words', $ident );
			} elseif ( isset( $unfit[ $hash ] ) ) {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'marks_differ', $ident );
			} else {
				$allowed[] = $hash;
			}
		}
		foreach ( $slot_drafts as [ $hash, $slot ] ) {
			// A slot row is another translation OF THE SAME SOURCE HASH: the same tier.
			if ( ! $this->authz->canApproveHash( $hash ) ) {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'approve_tier', $ident, $slot );
			} elseif ( array() !== $this->tm->writer()->unservable( array( $hash ), $lang, $slot ) ) {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'marks_differ', $ident, $slot );
			} else {
				$slots[] = array( $hash, $slot );
			}
		}
		// `auto`: which of the allowed are served already — the dry-run says them apart.
		return array( 'allowed' => $allowed, 'slots' => $slots, 'refused' => $refused, 'auto' => array_values( array_filter( $allowed, static fn( string $h ): bool => isset( $auto[ $h ] ) ) ) );
	}

	/**
	 * Is this string a composed paragraph a bulk approve must hold back? Asked when the set names it as a string
	 * (decision 7), so the server holds it as /approve does and no client filters `holed`.
	 */
	private function heldAsString( string $hash, string $lang ): bool {
		$source = (string) ( ( ( $this->page )( 'sources', 'string', array( $hash ) ) ?? $this->tm->rows()->sourcesForHashes( array( $hash ) ) )[ $hash ] ?? '' );
		if ( ! str_contains( $source, '<' ) ) {
			return false;
		}
		foreach ( $this->tm->ownership()->owningPostIds( $hash ) as $post_id ) {
			$paragraph = $this->composed( (int) $post_id )[ $hash ] ?? null;
			if ( null !== $paragraph && is_array( $paragraph['holed'] ?? null ) && in_array( $lang, $paragraph['holed'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A post's composed paragraphs, read once per post in this verb's run: the plan asks them
	 * per (post, language) and per owner of a composed string — each read parsed the post and
	 * its components and sent six statements (18 of the 49 of a dry-run of Pages on the dev site;
	 * the audit's Dup7). A write between two asks moves one language's rows, never the next.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function composed( int $post_id ): array {
		return $this->composed[ $post_id ] ??= $this->repaint->composedParagraphs( $post_id );
	}

	/**
	 * The unit's FIELD OVERRIDES that are drafts in this language — the rows the
	 * translation manager lists with a `slot` it owns in that language (`slotOwn`), which
	 * is exactly what its «approve all» promotes (PLAN-DEUDA D32). Asked of the store first: a unit
	 * with no slot draft at all never builds the manager's list.
	 *
	 * @param array{id:int|string,kind:string} $unit
	 * @param string[]                         $hashes
	 * @return array<int,array{0:string,1:string}> [hash, slot]
	 */
	private function ownSlotDrafts( array $unit, array $hashes, string $lang ): array {
		if ( ! Units::isPost( $unit['kind'] ) && 'term' !== $unit['kind'] ) {
			return array();
		}
		$stored = ( $this->page )( 'slots|' . $lang, $unit['kind'], $hashes ) ?? $this->tm->rows()->slotDraftsAmong( $hashes, $lang );
		if ( array() === $stored ) {
			return array();
		}
		// THE MANAGER'S OWN LIST, never a second derivation of which slots a unit offers
		// (places, the field doors' stamp, the SEO keys — PanelItemRoutes::itemStrings()). Once per
		// unit: which slots it offers does not depend on the language asked, nor on approving one.
		$key = $unit['kind'] . '|' . $unit['id'];
		if ( ! isset( $this->manager[ $key ] ) ) {
			$request = new \WP_REST_Request( 'GET', '/zero-lingua/v1/item-strings' );
			$request->set_param( 'id', (string) $unit['id'] );
			$request->set_param( 'kind', 'term' === $unit['kind'] ? 'term' : 'post' );
			$resp  = $this->items->itemStrings( $request );
			$data  = $resp->get_data();
			$items = is_array( $data ) && is_array( $data['strings'] ?? null ) ? $data['strings'] : array();
			$rows  = array();
			foreach ( $items as $item ) {
				if ( is_array( $item ) ) {
					$rows[] = array(
						'slot'    => is_scalar( $item['slot'] ?? null ) ? (string) $item['slot'] : '',
						'hash'    => is_scalar( $item['hash'] ?? null ) ? (string) $item['hash'] : '',
						'slotOwn' => is_array( $item['slotOwn'] ?? null ) ? $item['slotOwn'] : array(),
					);
				}
			}
			$this->manager[ $key ] = $rows;
		}
		$out = array();
		foreach ( $this->manager[ $key ] as $row ) {
			$slot = $row['slot'];
			$hash = $row['hash'];
			if ( '' === $slot || ! in_array( $lang, $row['slotOwn'], true ) || ! in_array( $slot, $stored[ $hash ] ?? array(), true ) ) {
				continue;
			}
			$out[] = array( $hash, $slot );
		}
		return $out;
	}
}
