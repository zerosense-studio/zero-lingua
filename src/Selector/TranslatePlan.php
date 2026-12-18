<?php
/**
 * WHAT TRANSLATING ONE CELL WOULD SEND — the strings the engine would be paid for in a unit and one language,
 * and who may not have them, by identity.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

use ZeroLingua\Security\Authz;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\Extractor;

final class TranslatePlan {

	/** The walk's page read (SetRoutes::fromPage()), for the plan being asked. */
	private \Closure $page;

	public function __construct(
		private readonly Units $units,
		private readonly TranslationMemory $tm,
		private readonly Authz $authz,
		private readonly Extractor $extractor
	) {}

	/**
	 * What translating one cell would send, and what this caller may not have (resolveItem()'s
	 * doors). Work is what the engine would be paid for, and only work can be refused.
	 * `figure`: a figure with a unit (decision 17), said apart in the dry run. `$spare` (a whole
	 * scope re-translated, DECISIONS 2026-10-05): locked and person-made rows (byPerson()) are
	 * left as they are and returned as `spared`, not refused.
	 *
	 * @param array{id:int|string,kind:string,post:int} $unit
	 * @return array{todo:array<string,array{max:string,type:?string,chars:int,bytes:int,figure:bool}>,refused:array<int,array<string,mixed>>,spared?:string[]}
	 */
	public function of( array $unit, string $lang, bool $force, \Closure $page, bool $spare = false ): array {
		$this->page = $page;
		$hashes = $this->units->hashes( $unit );
		if ( array() === $hashes ) {
			return array( 'todo' => array(), 'refused' => array() );
		}
		$sources = ( $this->page )( 'sources', $unit['kind'], $hashes ) ?? $this->tm->rows()->sourcesForHashes( $hashes );
		$locked  = ( $this->page )( 'locked', $unit['kind'], $hashes ) ?? array_flip( $this->tm->sources()->lockedAmong( $hashes, $lang ) );
		$have    = ( $this->page )( 'have', $unit['kind'], $hashes ) ?? $this->tm->rows()->translationsForHashes( $hashes );
		$work    = array();
		foreach ( $hashes as $hash ) {
			// A LOCKED source is still WORK for this question — it is owed, and the only
			// reason it is not sent is the lock — so it stays in and is refused below, by
			// identity (`source_locked`), after the caller's own doors: «unlock it» is
			// something a person can do, and silence read as «already done».
			if ( ! isset( $sources[ $hash ] ) || $this->extractor->isMachineValue( (string) $sources[ $hash ] ) ) {
				continue;
			}
			// Already translated means a TEXT, not a row: an empty row is owed (PLAN-DEUDA D67).
			if ( ! $force && TranslationMemory::isTranslatedText( $have[ $hash ][ $lang ] ?? null ) ) {
				continue;
			}
			$work[] = $hash;
		}
		// …and a text written in $lang owes nothing there (L27077): payable() would drop it uncounted.
		$written = array() === $work ? array() : ( ( $this->page )( 'written', $unit['kind'], $hashes ) ?? $this->tm->sources()->writtenAmong( $work, '' ) );
		$work    = array_values( array_diff( $work, array_keys( $written, $lang, true ) ) );
		if ( array() === $work ) {
			return array( 'todo' => array(), 'refused' => array() );
		}
		// Work, in a cell the unit does not owe (0.9): refused whole, by identity — never
		// sent to the engine, never queued. Before the caller's own doors, because no
		// permission would make it owed.
		$not_owed = $this->units->refusal( $unit, $lang );
		if ( null !== $not_owed ) {
			return array( 'todo' => array(), 'refused' => array( Refusal::make( $unit['id'], $unit['kind'], $lang, $not_owed ) ) );
		}
		$ident   = SetRoutes::ident( $unit );
		$is_post = Units::isPost( $unit['kind'] );
		if ( $is_post ) {
			if ( ! Authz::canEditPost( (int) $unit['id'] ) ) {
				return array( 'todo' => array(), 'refused' => array( Refusal::make( $unit['id'], $unit['kind'], $lang, 'forbidden' ) ) );
			}
			$max  = $this->authz->canPublishPost( (int) $unit['id'] ) ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
			$type = get_post_type( (int) $unit['id'] ) ?: null;
			// The post's texts may be shared with others: each hash asks its own doors (M2), as PanelAiRoutes does.
			$this->authz->primeApproval( $work );
		} else {
			$max  = $this->authz->canApproveOwnerless() ? TranslationMemory::REVIEW_APPROVED : TranslationMemory::REVIEW_DRAFT;
			$type = null;
		}
		$allowed = array();
		$refused = array();
		$maxes   = array();
		foreach ( $work as $hash ) {
			if ( $this->authz->canTranslateHash( $hash ) ) {
				$allowed[]      = $hash;
				$maxes[ $hash ] = $is_post && TranslationMemory::REVIEW_APPROVED === $max && ! $this->authz->canApproveHash( $hash ) ? TranslationMemory::REVIEW_DRAFT : $max;
			} else {
				$refused[] = Refusal::make( $hash, 'string', $lang, 'translate_tier', $ident );
			}
		}
		if ( array() !== $locked && array() !== $allowed ) {
			$keep = array();
			foreach ( $allowed as $hash ) {
				if ( isset( $locked[ $hash ] ) ) {
					$refused[] = Refusal::make( $hash, 'string', $lang, 'source_locked', $ident );
				} else {
					$keep[] = $hash;
				}
			}
			$allowed = $keep;
		}
		$spared = array();
		if ( $force && array() !== $allowed ) {
			$frozen = array_flip( $this->tm->rows()->lockedTranslationHashes( $allowed, $lang ) );
			$meta   = in_array( TranslationMemory::REVIEW_DRAFT, $maxes, true ) || $spare ? $this->tm->rows()->translationMetaForHashes( $allowed ) : array();
			$keep   = array();
			foreach ( $allowed as $hash ) {
				if ( $spare && ( isset( $frozen[ $hash ] ) || self::byPerson( (array) ( $meta[ $hash ][ $lang ] ?? array() ) ) ) ) {
					$spared[] = (string) $hash;
				} elseif ( isset( $frozen[ $hash ] ) ) {
					$refused[] = Refusal::make( $hash, 'string', $lang, 'translation_locked', $ident );
				} elseif ( TranslationMemory::REVIEW_DRAFT === $maxes[ $hash ] && isset( $meta[ $hash ][ $lang ] ) && TranslationMemory::isApprovedState( (string) $meta[ $hash ][ $lang ]['review'] ) ) {
					// The guard (AiTranslator::payable) would drop it silently: a caller
					// who cannot publish never overwrites a live translation. Said here.
					$refused[] = Refusal::make( $hash, 'string', $lang, 'approve_tier', $ident );
				} else {
					$keep[] = $hash;
				}
			}
			$allowed = $keep;
		}
		$todo = array();
		foreach ( $allowed as $hash ) {
			$source        = (string) $sources[ $hash ];
			$todo[ $hash ] = array( 'max' => $maxes[ $hash ], 'type' => $type, 'chars' => mb_strlen( $source ), 'bytes' => strlen( $source ), 'figure' => Extractor::FIGURE === $this->extractor->verdict( $source ) );
		}
		return array( 'todo' => $todo, 'refused' => $refused ) + ( $spare ? array( 'spared' => $spared ) : array() );
	}

	/**
	 * A translation a person stands behind, which a set re-translation leaves alone: typed by hand (origin human),
	 * or imported and then approved. An unreviewed import (`auto`) is re-translated (DECISIONS 2026-10-05).
	 *
	 * @param array<string,mixed> $row a translationMetaForHashes() row
	 */
	public static function byPerson( array $row ): bool {
		$origin = is_scalar( $row['origin'] ?? null ) ? (string) $row['origin'] : '';
		$review = is_scalar( $row['review'] ?? null ) ? (string) $row['review'] : '';
		return TranslationMemory::ORIGIN_HUMAN === $origin || ( TranslationMemory::ORIGIN_IMPORT === $origin && TranslationMemory::REVIEW_APPROVED === $review );
	}
}
