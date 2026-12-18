<?php
/**
 * Paired marks (L4223): a paragraph's runs composed into one marked string for the human and the machine
 * («This one carries {1}a link{/1}»), worked on as a sentence and split back into its rows.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class Marks {

	/**
	 * An opening or closing mark: `{1}` / `{/1}`. DIGITS ONLY, and that is what keeps this readable next to prose:
	 * `{name}` is an Etch expression and must stay one, `{1}` is a mark.
	 */
	private const TAG_RE = '/\{(\/?)(\d+)\}/';

	/** Is this marked string well formed? Balanced, properly nested, and each index opened at most once. */
	public static function valid( string $marked ): bool {
		if ( ! preg_match_all( self::TAG_RE, $marked, $m, PREG_SET_ORDER ) ) {
			// No marks at all is well formed: a paragraph with no inline structure is
			// one run, and this rail has nothing to say about it.
			return ! str_contains( $marked, '{' ) || 0 === preg_match( '/\{\/?\d/', $marked );
		}
		$stack = array();
		$seen  = array();
		foreach ( $m as $tag ) {
			$closing = '' !== $tag[1];
			$index   = (int) $tag[2];
			if ( ! $closing ) {
				if ( isset( $seen[ $index ] ) ) {
					return false; // the same index opened twice: two runs claiming one mark
				}
				$seen[ $index ] = true;
				$stack[]        = $index;
				continue;
			}
			if ( array() === $stack || array_pop( $stack ) !== $index ) {
				return false; // closed in the wrong order, or never opened
			}
		}
		return array() === $stack;
	}

	/**
	 * The marks a string carries, as a SORTED MULTISET. Sorted, so that a translation is free to REORDER them —
	 * German puts things elsewhere and that is the translator doing their job.
	 *
	 * @return string[]
	 */
	public static function marksOf( string $marked ): array {
		preg_match_all( self::TAG_RE, $marked, $m );
		$out = $m[0];
		sort( $out );
		return $out;
	}

	/** The same string with its marks removed — the prose a reader sees. */
	public static function strip( string $marked ): string {
		return (string) preg_replace( self::TAG_RE, '', $marked );
	}

	/**
	 * May $translated stand in for $source? True when the source has no marks; else well formed
	 * with the same marks, asked both ways. Same shape as MetaTemplateTranslator::variablesSurvive().
	 */
	public static function survive( string $source, string $translated ): bool {
		$want = self::marksOf( $source );
		if ( array() === $want ) {
			return true;
		}
		if ( ! self::valid( $translated ) ) {
			return false;
		}
		return $want === self::marksOf( $translated );
	}

	/**
	 * The runs a marked string describes, in reading order: index `null` for prose between marks. Null when
	 * malformed, so a caller never writes half a paragraph.
	 *
	 * @return array<int,array{index:?int,text:string}>|null
	 */
	public static function runs( string $marked ): ?array {
		if ( ! self::valid( $marked ) ) {
			return null;
		}
		$out   = array();
		$open  = null;
		$last  = 0;
		$depth = 0;
		if ( preg_match_all( self::TAG_RE, $marked, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m as $tag ) {
				$whole   = (string) $tag[0][0];
				$at      = (int) $tag[0][1];
				$closing = '' !== (string) $tag[1][0];
				$index   = (int) $tag[2][0];
				$text    = substr( $marked, $last, $at - $last );
				if ( '' !== $text ) {
					$out[] = array( 'index' => $open, 'text' => $text );
				}
				$last = $at + strlen( $whole );
				if ( $closing ) {
					--$depth;
					$open = null;
					continue;
				}
				++$depth;
				if ( $depth > 1 ) {
					return null; // nested: not representable as rows
				}
				$open = $index;
			}
		}
		$tail = substr( $marked, $last );
		if ( '' !== $tail ) {
			$out[] = array( 'index' => null, 'text' => $tail );
		}
		return $out;
	}

	/**
	 * Split a marked string back into its rows, never by position: a marked run goes to the row that owns its
	 * mark, the prose runs to the plain rows in order.
	 *
	 * @param array<int,array{hash:string,index?:int|null}> $rows In document order.
	 * @return array<string,string>|null hash => text
	 */
	public static function split( string $source, string $translated, array $rows ): ?array {
		if ( ! self::survive( $source, $translated ) ) {
			return null;
		}
		$runs = self::runs( $translated );
		if ( null === $runs ) {
			return null;
		}
		$by_index = array();
		$plain    = array();
		foreach ( $rows as $row ) {
			$hash  = (string) ( $row['hash'] ?? '' );
			$index = $row['index'] ?? null;
			if ( '' === $hash ) {
				return null;
			}
			if ( null === $index ) {
				$plain[] = $hash;
				continue;
			}
			$index = (int) $index;
			if ( isset( $by_index[ $index ] ) ) {
				return null; // two rows claiming one mark
			}
			$by_index[ $index ] = $hash;
		}

		$out       = array();
		$plain_run = array();
		foreach ( $runs as $run ) {
			if ( null === $run['index'] ) {
				$plain_run[] = (string) $run['text'];
				continue;
			}
			$index = (int) $run['index'];
			if ( ! isset( $by_index[ $index ] ) ) {
				return null; // a mark the rows do not know
			}
			$out[ $by_index[ $index ] ] = (string) $run['text'];
		}
		if ( count( $plain_run ) !== count( $plain ) ) {
			return null; // prose runs merged or split: no row for the result
		}
		foreach ( $plain as $i => $hash ) {
			$out[ $hash ] = $plain_run[ $i ];
		}
		// EVERY ROW ANSWERED, or none. A partial map is how one row keeps its old
		// text while its neighbours change, which reads as a half-translated
		// paragraph nobody can explain.
		if ( count( $out ) !== count( $rows ) ) {
			return null;
		}
		// IN THE ROWS' OWN ORDER, not in the order the translation happened to put the
		// marks in. The map is read by people and written into a store; a paragraph
		// whose German moved the link should not come back with its rows shuffled.
		$ordered = array();
		foreach ( $rows as $row ) {
			$ordered[ $row['hash'] ] = $out[ $row['hash'] ];
		}
		return $ordered;
	}
}
