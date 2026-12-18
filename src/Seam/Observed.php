<?php
/**
 * The second sighting: a segment becomes a row on its second identical sighting across two
 * source renders, never if a digit run changed (keyed by the digit-masked skeleton, so a
 * counter takes one slot and is tombstoned). Only text the memory lacks is stored; cap 300,
 * a row already in the memory goes first, then the oldest first sighting, at most one per
 * render (L21527, L26653), and a full store is audible.
 * Ownership is the promoting render's guess, corrected later (HtmlSeam::atOwnAddress()). L11760.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Store\Producer;
use ZeroLingua\Store\StringMembership;
use ZeroLingua\Store\TranslationMemory;

final class Observed {

	/** See the class docblock: full means the oldest first sighting goes, one per render. */
	private const CAP = 300;

	/** Long enough that a low-traffic page still gets a second sighting. */
	private const TTL = 30 * DAY_IN_SECONDS;

	/** The value that marks a masked key whose digits moved: refused for good. */
	private const VOLATILE = '-';

	/** @var array<string,string>|null masked skeleton hash => exact hash, or VOLATILE */
	private ?array $seen = null;

	private bool $dirty = false;

	/** First sightings this request lost to the cap: the oldest let go, or a new one turned away. */
	private int $dropped = 0;

	/** Was the store ALREADY at the cap when this request first read it? */
	private bool $was_full = false;

	/** Did the last offer() put anything in (took())? */
	private bool $took = false;

	/** Was every candidate of the last offer() a tombstone's shape (onlyTombstones())? */
	private bool $stones = false;

	public function __construct(
		private readonly TranslationMemory $tm,
		private readonly StringMembership $membership
	) {}

	/**
	 * Offer this render's genuinely-new segments to the memory.
	 *
	 * @param array<int,array{hash:string,skeleton:string}> $candidates
	 * @return string[] The hashes that became rows.
	 */
	public function offer( array $candidates, bool $global, int $post_id ): array {
		$this->took   = false;
		$this->stones = array() !== $candidates;
		if ( empty( $candidates ) ) {
			return array();
		}
		$seen  = $this->store();
		$write = array();
		$here  = array();
		$new   = array();
		foreach ( $candidates as $candidate ) {
			$masked = self::maskedKey( (string) $candidate['skeleton'] );
			// ONE SIGHTING PER RENDER, whatever the page repeats: a line printed in two
			// columns must not be a first and a second sighting inside one request.
			if ( isset( $here[ $masked ] ) ) {
				continue;
			}
			$here[ $masked ] = true;
			$known           = $seen[ $masked ] ?? null;

			if ( self::VOLATILE === $known ) {
				continue;
			}
			$this->stones = false;
			if ( null === $known ) {
				// A first sighting goes in after the loop, once this render's second
				// sightings have left and made their room (see the class docblock).
				$new[ $masked ] = (string) $candidate['hash'];
				continue;
			}
			if ( $known !== (string) $candidate['hash'] ) {
				// Same shape, different digits: a date, a counter, a price that moves.
				$seen[ $masked ] = self::VOLATILE;
				$this->dirty     = true;
				continue;
			}
			$write[] = $candidate;
			unset( $seen[ $masked ] );
			$this->dirty = true;
		}
		// About to overflow: first out goes what is already a row. It is never offered again,
		// so it never drains (a concurrent render wrote its copy back, or a collector took it).
		if ( count( $seen ) + count( $new ) > self::CAP ) {
			$rows        = $this->tm->rows()->seamSourcesForHashes( array_values( array_diff( $seen, array( self::VOLATILE ) ) ) )['sources'];
			$seen        = array_filter( $seen, static fn( string $h ): bool => ! isset( $rows[ $h ] ) );
			$this->dirty = $this->dirty || array() !== $rows;
		}
		$let_go = false;
		foreach ( $new as $masked => $hash ) {
			if ( count( $seen ) >= self::CAP ) {
				// FULL: the entry that has waited longest goes, ONE per render — never a
				// tombstone, never a shape this render shows. The rest of this render's
				// new texts wait for a later one (see the class docblock).
				$oldest = $let_go ? null : ( array_keys( array_diff_key( array_filter( $seen, static fn( string $v ): bool => self::VOLATILE !== $v ), $here ) )[0] ?? null );
				++$this->dropped;
				if ( null === $oldest ) {
					continue;
				}
				$let_go = true;
				unset( $seen[ $oldest ] );
			}
			$seen[ $masked ] = $hash;
			$this->dirty     = true;
			$this->took      = true;
		}
		$this->seen = $seen;

		$promoted = array();
		foreach ( $write as $candidate ) {
			if ( $this->tm->sources()->upsertSource( (string) $candidate['hash'], (string) $candidate['skeleton'], $global, Producer::OBSERVED ) ) {
				$promoted[] = (string) $candidate['hash'];
			}
		}
		if ( ! $global && $post_id > 0 && ! empty( $promoted ) ) {
			$this->membership->attach( $post_id, $promoted );
			// A membership writer forgets what it touched (TranslationMemory::owningPostIds()).
			$this->tm->ownership()->forgetOwners( $promoted );
		}
		$this->took = $this->took || array() !== $promoted;
		return $promoted;
	}

	/** Did the last offer() put anything IN — a first sighting into the store, or a row into the memory? */
	public function took(): bool {
		return $this->took;
	}

	/**
	 * Was every candidate of the last offer() a shape refused for good? A tombstone never leaves the store, so the
	 * same render offers it again and again to the same nothing (HtmlSeam::collect(), Seam\PassMemo; L25007).
	 */
	public function onlyTombstones(): bool {
		return $this->stones;
	}

	/** Persist the candidate store, if this request changed it. */
	public function persist(): void {
		$this->announce();
		if ( ! $this->dirty || null === $this->seen ) {
			return;
		}
		$this->dirty = false;
		if ( empty( $this->seen ) ) {
			delete_transient( Persisted::SEAM_SEEN );
			return;
		}
		set_transient( Persisted::SEAM_SEEN, $this->seen, self::TTL );
	}

	/** SAY THAT THE STORE LET SIGHTINGS GO — the loud half of «full means the oldest goes». */
	private function announce(): void {
		if ( 0 === $this->dropped ) {
			return;
		}
		$dropped       = $this->dropped;
		$this->dropped = 0;
		$volatile      = count( array_filter( (array) $this->seen, static fn( string $v ): bool => self::VOLATILE === $v ) );
		if ( ! $this->was_full ) {
			error_log( sprintf( '[ZeroLingua] The HTML seam\'s candidate store is full (%d entries, %d of them refused-for-good dynamic shapes): %d first sightings were let go this request: the oldest waiting one, so that one new text gets in, and the other new ones, which wait for a later render. See Seam\Observed.', self::CAP, $volatile, $dropped ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$this->was_full = true;
		}
		/**
		 * The HTML seam's candidate store is full and let first sightings go: the oldest one waiting, for one new one
		 * per request, and the other new ones.
		 *
		 * @param int $dropped How many first sightings this request let go.
		 * @param int $cap     The ceiling (Seam\Observed::CAP).
		 * @param int $tombstones How many entries are moving shapes refused for good —
		 *                        the part of the store that will never drain by itself.
		 */
		Hooks::action( 'zero_lingua/seam_store_full', $dropped, self::CAP, $volatile );
	}

	/**
	 * The digit-masked key (`\d+` → `#`): a counter is one candidate slot, and the second
	 * render proves it volatile. Deliberately not a date parser: the digits are the evidence.
	 */
	public static function maskedKey( string $skeleton ): string {
		return md5( (string) preg_replace( '/\d+/', '#', $skeleton ) );
	}

	/** @return array<string,string> */
	private function store(): array {
		if ( null === $this->seen ) {
			$stored         = get_transient( Persisted::SEAM_SEEN );
			$this->seen     = is_array( $stored ) ? array_map( 'strval', $stored ) : array();
			// Read ONCE, when the store is first opened: a request that arrives to an
			// already-full store is not the one that filled it, and must not write the
			// log line again.
			$this->was_full = count( $this->seen ) >= self::CAP;
		}
		return $this->seen;
	}
}
