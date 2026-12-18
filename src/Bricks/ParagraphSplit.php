<?php
/**
 * THE SPLIT: the carry that makes a Bricks rich text by paragraph lose nothing (DECISIONS L25569).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Bricks;

use ZeroLingua\Core\Persisted;
use ZeroLingua\Store\TranslationMemory;
use ZeroLingua\Translate\ClassicContent;
use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\TranslationWrite;

final class ParagraphSplit {

	/** Bumped only by a change that makes the past need splitting again. */
	public const VERSION = 1;

	/** Is the split still owed? Read once, in the pass: no other request asks (no option read per page). */
	private ?bool $owed = null;

	public function __construct( private readonly TranslationMemory $tm, private readonly Extractor $extractor ) {}

	/** Has the split run to the end of a pass? */
	public static function settled(): bool {
		$stored = get_option( Persisted::BRICKS_SPLIT, 0 );
		return self::VERSION === ( is_numeric( $stored ) ? (int) $stored : 0 );
	}

	public function settle(): void {
		if ( true === $this->owed || ( null === $this->owed && ! self::settled() ) ) {
			update_option( Persisted::BRICKS_SPLIT, self::VERSION, false );
		}
	}

	/**
	 * Split every rich text of one flat tree, as Bricks stores one.
	 *
	 * @param array<int|string,mixed> $nodes
	 * @return int translations written
	 */
	public function carry( array $nodes ): int {
		$this->owed ??= ! self::settled();
		if ( ! $this->owed ) {
			return 0;
		}
		$refused = Frontier::refusedIn( $nodes );
		$written = 0;
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ( is_scalar( $node['id'] ?? null ) && isset( $refused[ (string) $node['id'] ] ) ) || GlobalElements::rendersInPlaceOf( $node ) ) {
				continue;
			}
			$element = is_string( $node['name'] ?? null ) ? $node['name'] : '';
			foreach ( Frontier::stringsIn( $node ) as $found ) {
				if ( Frontier::isHtml( $element, $found['path'] ) ) {
					$written += $this->split( Frontier::pieces( $element, $found['path'], $found['value'] ), $found['value'] );
				}
			}
		}
		return $written;
	}

	/**
	 * One rich text: its pieces, and the whole value they were cut from.
	 *
	 * @param list<string> $pieces
	 */
	public function split( array $pieces, string $value ): int {
		$whole = $this->extractor->unit( $value );
		$units = array_map( fn( string $piece ): ?array => $this->extractor->unit( $piece ), $pieces );
		if ( null === $whole || array() === $units || ( 1 === count( $units ) && ( $units[0]['hash'] ?? '' ) === $whole['hash'] ) ) {
			return 0; // nothing was cut: the row is the same
		}
		$hashes = array_values( array_filter( array_map( static fn( ?array $u ): string => (string) ( $u['hash'] ?? '' ), $units ) ) );
		if ( array() !== $this->tm->sources()->lockedAmong( array( $whole['hash'] ), '' ) ) {
			$this->tm->sources()->setLocked( $hashes, true ); // «serve the original»: each paragraph was
		}
		$written = 0;
		$already = $this->tm->rows()->translationsForHashes( $hashes );
		foreach ( $this->tm->rows()->translationsForHashes( array( $whole['hash'] ) )[ $whole['hash'] ] ?? array() as $lang => $text ) {
			$text = (string) $text;
			$cut  = array_map( static fn( array $span ): string => substr( $text, $span[0], $span[1] ), ClassicContent::spans( $text ) );
			if ( count( $cut ) !== count( $units ) || array() !== array_filter( $hashes, static fn( string $h ): bool => isset( $already[ $h ][ $lang ] ) ) ) {
				continue; // cut differently, or a paragraph already has a hand on it
			}
			$row = $this->tm->rows()->rowsForUndo( array( $whole['hash'] ), (string) $lang )[ $whole['hash'] ] ?? null;
			foreach ( $units as $i => $unit ) {
				if ( null === $unit || null === $row || null !== TranslationWrite::guardText( TranslationWrite::verdicts( (string) $unit['skeleton'], $cut[ $i ] ) ) ) {
					continue;
				}
				if ( $this->tm->writer()->setTranslation( $unit['hash'], (string) $lang, $cut[ $i ], $row['origin'], $row['review'], $row['ai_model'], null, TranslationMemory::WRITE_IF_ABSENT ) ) {
					++$written;
					if ( $row['locked'] ) {
						$this->tm->writer()->setTranslationLocked( $unit['hash'], (string) $lang, true );
					}
				}
			}
		}
		return $written;
	}
}
