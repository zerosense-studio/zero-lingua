<?php
/**
 * Consistency for what should be identical: the arithmetic behind «where else» (L15462). A composed paragraph
 * is one row, so a person carries one correction to other paragraphs, one at a time.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class Consistency {

	/** A fragment needs this many words — one word is a term, and terms are the glossary's. */
	public const MIN_WORDS = 2;

	/** …and this many letters or digits, spaces and punctuation not counted. */
	public const MIN_LETTERS = 7;

	/** More candidates than this for one fragment and none is listed: common language, not a shared phrase. */
	public const CEILING = 12;

	/** A save that rewrote a whole sentence changed every run; only this many are looked for. */
	public const MAX_FRAGMENTS = 4;

	/** A mark token, captured so a split keeps it. */
	private const TOKEN = '/(\{\/?\d+\})/';

	/** One character of stored HTML text: an entity reference, or one UTF-8 character. */
	private const UNIT = '/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);|./su';

	/**
	 * The runs of an inline string, keyed `prev|next` by the marks around each in the source's numbering (`^|{1}`,
	 * `{1}|{/1}`, `{/1}|$`). A translation is renumbered through InlineHtml::renumber() first.
	 *
	 * @param string[]|null $source_tags the source's opening tags (`toMarks()` `tags`); null when $html IS the source
	 * @return array<string,string>|null key => the run's text, as stored; null when the string is not representable as marks
	 */
	public static function pieces( string $html, ?array $source_tags = null ): ?array {
		$marks = InlineHtml::toMarks( $html );
		if ( null === $marks ) {
			return null;
		}
		$map = null;
		if ( null !== $source_tags ) {
			$map = InlineHtml::renumber( $source_tags, $marks['tags'] );
			if ( null === $map ) {
				return null;
			}
		}
		$parts = preg_split( self::TOKEN, $marks['marked'], -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return null;
		}
		$relabel = static function ( string $token ) use ( $map ): ?string {
			if ( 1 !== preg_match( '/^\{(\/?)(\d+)\}$/', $token, $t ) ) {
				return null;
			}
			$n = (int) $t[2];
			if ( null !== $map ) {
				if ( ! isset( $map[ $n - 1 ] ) ) {
					return null;
				}
				$n = (int) $map[ $n - 1 ];
			}
			return '{' . $t[1] . $n . '}';
		};
		$out  = array();
		$prev = '^';
		$last = count( $parts ) - 1;
		for ( $i = 0; $i <= $last; $i += 2 ) {
			$next = '$';
			if ( $i + 1 <= $last ) {
				$next = $relabel( (string) $parts[ $i + 1 ] );
				if ( null === $next ) {
					return null;
				}
			}
			$text = (string) $parts[ $i ];
			if ( '' !== $text ) {
				$out[ $prev . '|' . $next ] = $text;
			}
			$prev = $next;
		}
		return $out;
	}

	/**
	 * A run's text the way a person reads it: entities decoded, runs of ASCII
	 * whitespace squeezed to one space, trimmed (a no-break space inside is kept —
	 * French typography puts one before a colon, and a correction must not eat it).
	 */
	public static function squeeze( string $raw ): string {
		$text = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[ \t\r\n]+/', ' ', $text );
		return (string) preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text );
	}

	/**
	 * The corrections one save made to a composed paragraph: every run whose translation changed, with its source
	 * words.
	 *
	 * @return array<int,array{source:string,before:string,after:string}>
	 */
	public static function corrections( string $source, string $before, string $after ): array {
		$src = InlineHtml::toMarks( $source );
		if ( null === $src || array() === $src['tags'] ) {
			return array(); // not a paragraph with inline structure: not this layer's subject
		}
		$s = self::pieces( $source );
		$b = self::pieces( $before, $src['tags'] );
		$a = self::pieces( $after, $src['tags'] );
		if ( null === $s || null === $b || null === $a ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $s as $key => $raw ) {
			if ( ! isset( $b[ $key ], $a[ $key ] ) ) {
				continue;
			}
			$words = self::squeeze( $raw );
			$old   = self::squeeze( $b[ $key ] );
			$new   = self::squeeze( $a[ $key ] );
			if ( '' === $words || '' === $old || '' === $new || $old === $new ) {
				continue;
			}
			if ( self::hasToken( $words ) || self::hasToken( $old ) || self::hasToken( $new ) ) {
				continue;
			}
			$sig = $words . "\0" . $old . "\0" . $new;
			if ( isset( $seen[ $sig ] ) ) {
				continue;
			}
			$seen[ $sig ] = true;
			$out[]        = array(
				'source' => $words,
				'before' => $old,
				'after'  => $new,
			);
		}
		return $out;
	}

	/** THE FLOOR: at least MIN_WORDS words and MIN_LETTERS letters or digits. */
	public static function passesFloor( string $fragment ): bool {
		$text  = self::squeeze( $fragment );
		$words = preg_match_all( '/[\p{L}\p{N}]+/u', $text );
		if ( false === $words || $words < self::MIN_WORDS ) {
			return false;
		}
		$letters = preg_match_all( '/[\p{L}\p{N}]/u', $text );
		return false !== $letters && $letters >= self::MIN_LETTERS;
	}

	/**
	 * How many times $words occur in the TEXT of an inline string — outside its tags, never across a mark
	 * boundary, entity-decoded, on word boundaries, any run of whitespace matching any other.
	 */
	public static function occurrences( string $html, string $words ): int {
		$pattern = self::pattern( $words );
		$marks   = InlineHtml::toMarks( $html );
		if ( null === $pattern || null === $marks ) {
			return 0;
		}
		$n = 0;
		foreach ( self::segments( $marks['marked'] ) as $segment ) {
			$hits = preg_match_all( $pattern, html_entity_decode( $segment, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$n   += false === $hits ? 0 : $hits;
		}
		return $n;
	}

	/**
	 * The write: every occurrence of $old in the text of an inline translation replaced by $new.
	 * Tags come back as fromMarks() builds them, attributes are never read, and only the replaced
	 * span is re-encoded. Null when $old is absent or a match is off the text's character boundaries.
	 */
	public static function replace( string $html, string $old, string $new ): ?string {
		$pattern = self::pattern( $old );
		$marks   = InlineHtml::toMarks( $html );
		$new     = self::squeeze( $new );
		if ( null === $pattern || null === $marks || '' === $new ) {
			return null;
		}
		$parts = preg_split( self::TOKEN, $marks['marked'], -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return null;
		}
		$encoded = htmlspecialchars( $new, ENT_NOQUOTES, 'UTF-8' );
		$total   = 0;
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue; // a mark token
			}
			$done = self::replaceInSegment( (string) $part, $pattern, $encoded );
			if ( null === $done ) {
				return null;
			}
			$parts[ $i ] = $done[0];
			$total      += $done[1];
		}
		if ( 0 === $total ) {
			return null;
		}
		return InlineHtml::fromMarks( implode( '', $parts ), $marks['tags'] );
	}

	/**
	 * What applying a correction to one row would write, or null: nothing stored, the old words not there exactly
	 * $n times, no change, or a result the row's clamp would refuse.
	 *
	 * @param array{source:string,before:string,after:string} $c
	 */
	public static function proposal( string $source, string $text, int $n, array $c, ?string $order = null ): ?string {
		$text = InlineHtml::withSourceTags( $source, $text, InlineHtml::parseOrder( $order ) ) ?? $text;
		if ( '' === trim( $text ) || self::occurrences( $text, $c['before'] ) !== $n ) {
			return null;
		}
		$proposed = self::replace( $text, $c['before'], $c['after'] );
		if ( null === $proposed || $proposed === $text ) {
			return null;
		}
		$subset = ! InlineHtml::structureSurvives( $source, $text );
		return InlineHtml::structureSurvives( $source, $proposed, $subset ) ? $proposed : null;
	}

	/**
	 * Is the old pieces' sentence worth offering (`recalled`, RestApi\PanelRepaint::composedParagraphs)?
	 * Only when it differs from the composed row under the key's own rule (Hasher::sameIdentity),
	 * not as bytes: the recall carries the block's current attributes.
	 */
	public static function recallOffered( string $recalled, string $current ): bool {
		return '' !== trim( $recalled ) && ! Hasher::sameIdentity( $recalled, $current );
	}

	/**
	 * The source marks a translation no longer carries, by source number — what a save must say (`cleared`) for
	 * the server's clamp to accept a narrower tag list.
	 *
	 * @return int[]|null
	 */
	public static function clearedMarks( string $source, string $translation ): ?array {
		$src = InlineHtml::toMarks( $source );
		$tr  = InlineHtml::toMarks( $translation );
		if ( null === $src || null === $tr ) {
			return null;
		}
		$map = InlineHtml::renumber( $src['tags'], $tr['tags'] );
		if ( null === $map ) {
			return null;
		}
		$all = count( $src['tags'] ) > 0 ? range( 1, count( $src['tags'] ) ) : array();
		return array_values( array_diff( $all, array_map( 'intval', $map ) ) );
	}

	/** The text a reader sees, marks stripped — for a panel line, never for a match. */
	public static function plain( string $html ): string {
		$marks = InlineHtml::toMarks( $html );
		return self::squeeze( null === $marks ? strip_tags( $html ) : Marks::strip( $marks['marked'] ) );
	}

	/**
	 * The longest run of letters or digits in a fragment — the one word a LIKE can look for without meeting an
	 * entity (`it&#039;s` stores an apostrophe that a decoded fragment spells as `'`).
	 */
	public static function likeNeedle( string $fragment ): string {
		if ( ! preg_match_all( '/[\p{L}\p{N}]+/u', self::squeeze( $fragment ), $m ) ) {
			return '';
		}
		$best = '';
		foreach ( $m[0] as $word ) {
			if ( mb_strlen( $word, 'UTF-8' ) > mb_strlen( $best, 'UTF-8' ) ) {
				$best = $word;
			}
		}
		return $best;
	}

	/**
	 * The text segments of a marked string: what lies between its tokens.
	 *
	 * @return string[]
	 */
	private static function segments( string $marked ): array {
		$parts = preg_split( self::TOKEN, $marked );
		return false === $parts ? array() : array_values( array_filter( $parts, static fn( string $p ): bool => '' !== $p ) );
	}

	/** Words → a pattern on word boundaries where any whitespace run matches any other. */
	private static function pattern( string $words ): ?string {
		$words = self::squeeze( $words );
		if ( '' === $words ) {
			return null;
		}
		$split = preg_split( '/[\s\x{00A0}]+/u', $words );
		if ( false === $split ) {
			return null;
		}
		$quoted = array_map( static fn( string $w ): string => preg_quote( $w, '/' ), $split );
		return '/(?<![\p{L}\p{N}])' . implode( '[\s\x{00A0}]+', $quoted ) . '(?![\p{L}\p{N}])/u';
	}

	/**
	 * One text segment with the pattern's matches replaced, the raw bytes around
	 * them untouched.
	 *
	 * @return array{0:string,1:int}|null [segment, replacements]; null when a match does not sit on unit boundaries
	 */
	private static function replaceInSegment( string $raw, string $pattern, string $encoded ): ?array {
		if ( '' === $raw ) {
			return array( $raw, 0 );
		}
		if ( ! preg_match_all( self::UNIT, $raw, $u ) ) {
			return null;
		}
		$units   = $u[0];
		$decoded = '';
		$at      = array(); // byte offset in $decoded => index of the unit starting there
		foreach ( $units as $i => $unit ) {
			$at[ strlen( $decoded ) ] = $i;
			$decoded                 .= html_entity_decode( $unit, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$at[ strlen( $decoded ) ] = count( $units );
		$hits                     = preg_match_all( $pattern, $decoded, $m, PREG_OFFSET_CAPTURE );
		if ( false === $hits ) {
			return null;
		}
		if ( 0 === $hits ) {
			return array( $raw, 0 );
		}
		$out    = '';
		$cursor = 0;
		foreach ( $m[0] as $hit ) {
			$from = $at[ (int) $hit[1] ] ?? null;
			$to   = $at[ (int) $hit[1] + strlen( (string) $hit[0] ) ] ?? null;
			if ( null === $from || null === $to ) {
				return null;
			}
			$out   .= implode( '', array_slice( $units, $cursor, $from - $cursor ) ) . $encoded;
			$cursor = $to;
		}
		$out .= implode( '', array_slice( $units, $cursor ) );
		return array( $out, $hits );
	}

	/** Does this text carry a hasher placeholder? */
	private static function hasToken( string $text ): bool {
		return 1 === preg_match( Hasher::TOKEN_RE, $text );
	}
}
