<?php
/**
 * A segment's two identities. V: the product's own unit hash over the raw run, tags as bytes (the row the
 * structural layer would serve; never decoded) (L11760, L21741, L22186).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Seam;

use ZeroLingua\Translate\Extractor;
use ZeroLingua\Translate\Hasher;

final class Identity {

	/**
	 * The tag marker used while a run is carried without its tags. `\x1F` (UNIT
	 * SEPARATOR) rather than a printable stand-in because it cannot occur in HTML
	 * text that a browser would render, so no author can collide with it.
	 */
	private const MARK = "\x1F";

	/**
	 * What `wptexturize()` EMITS, and what it emitted it from. Folding is the
	 * inverse; the round trip is what makes the inverse safe (class docblock).
	 */
	private const TEXTURIZED = array(
		"\u{2026}" => '...',
		"\u{2019}" => "'",
		"\u{2018}" => "'",
		"\u{201C}" => '"',
		"\u{201D}" => '"',
		"\u{2033}" => '"',
		"\u{2032}" => "'",
	);

	/**
	 * …and what its dash and times rules EMIT, folded on top of TEXTURIZED for the second
	 * twin only (dashTwin()): an en dash from a spaced ` - `, an em dash from a spaced
	 * ` -- `, a `×` from an `x` between two numbers.
	 */
	private const TEXTURIZED_DASHES = array(
		"\u{2013}" => '-',
		"\u{2014}" => '--',
		"\u{00D7}" => 'x',
	);

	/** The entities wptexturize() writes, in any locale's quotes: the text was printed through it (HtmlSeam::splice()). */
	public const CURLED = '/&#(?:82(?:1[1267]|2[0-2]|30|4[23])|215);|&[lr][sda]quo;/';

	/** …the same two sets as the ENTITIES wptexturize() writes into the bytes, folded over V's raw run (verbatimTwin(), verbatimDashTwin()). */
	private const TEXTURIZED_ENTITIES = array(
		'&#8230;' => '...',
		'&#8217;' => "'",
		'&#8216;' => "'",
		'&#8220;' => '"',
		'&#8221;' => '"',
		'&#8243;' => '"',
		'&#8242;' => "'",
	);

	private const TEXTURIZED_DASH_ENTITIES = array(
		'&#8211;' => '-',
		'&#8212;' => '--',
		'&#215;'  => 'x',
	);

	/** Most wptexturize() round-trip answers kept on one instance. */
	private const TEXTURIZE_MEMO_CAP = 512;

	/** Most marks() answers kept on one instance (repeated cards/nav items). */
	private const MARKS_MEMO_CAP = 512;

	/**
	 * TEXTURIZED_ENTITIES and the quote entities THIS site's wptexturize() writes, read once per
	 * instance off wptexturize() itself (quoteEntities()); null until a run with an entity asks.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $quote_entities = null;

	/** @var array<string,string> folded text => wptexturize() output, per instance. */
	private array $texturized = array();

	/** @var array<string,array{skeleton:string,placeholders:array<int,string>,hash:string,tags:int}|null> */
	private array $marks_memo = array();

	public function __construct(
		private readonly Extractor $extractor,
		private readonly Hasher $hasher
	) {}

	/**
	 * V — the product's identity, over the run's RAW bytes.
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public function verbatim( string $raw ): ?array {
		return $this->extractor->unit( $raw );
	}

	/**
	 * M: interior tags as `⟦n⟧` after the Hasher's own, text decoded. The gate is asked of the
	 * letters alone, which kills icon junk V accepts (`<i class="fab fa-x-twitter">` + «X»).
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string,tags:int}|null
	 */
	public function marks( string $raw ): ?array {
		if ( array_key_exists( $raw, $this->marks_memo ) ) {
			return $this->marks_memo[ $raw ];
		}
		if ( count( $this->marks_memo ) >= self::MARKS_MEMO_CAP ) {
			$this->marks_memo = array();
		}
		return $this->marks_memo[ $raw ] = $this->computeMarks( $raw );
	}

	/** @return array{skeleton:string,placeholders:array<int,string>,hash:string,tags:int}|null */
	private function computeMarks( string $raw ): ?array {
		$tags   = array();
		$marked = str_contains( $raw, '<' )
			? (string) preg_replace_callback(
				'/<[^>]*>/s',
				static function ( array $m ) use ( &$tags ): string {
					$tags[] = $m[0];
					return self::MARK . ( count( $tags ) - 1 ) . self::MARK;
				},
				$raw
			)
			: $raw;
		// The markers are control bytes: nothing an entity can decode to touches them.
		$decoded = str_contains( $marked, '&' )
			? trim( html_entity_decode( $marked, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
			: trim( $marked );
		if ( array() === $tags ) {
			$unit = $this->extractor->unit( $decoded );
			return null === $unit ? null : $unit + array( 'tags' => 0 );
		}
		$plain = (string) preg_replace( '/\x1F\d+\x1F/', '', $decoded );
		if ( null === $this->extractor->unit( $plain ) ) {
			return null;
		}

		[ $skeleton, $placeholders ] = $this->hasher->skeleton( $decoded );
		// AFTER the Hasher's own, so reinject() restores expressions and tags in one
		// pass and placeholderParity() counts both. Numbering them first would make a
		// stored translation's ⟦0⟧ mean different things in two rows.
		$base     = count( $placeholders );
		$skeleton = (string) preg_replace_callback(
			'/\x1F(\d+)\x1F/',
			static function ( array $m ) use ( &$placeholders, $tags, $base ): string {
				$index                  = $base + (int) $m[1];
				$placeholders[ $index ] = $tags[ (int) $m[1] ] ?? '';
				return "\u{27E6}" . $index . "\u{27E7}";
			},
			$skeleton
		);

		return array(
			'skeleton'     => $skeleton,
			'placeholders' => $placeholders,
			'hash'         => $this->hasher->hash( $skeleton ),
			'tags'         => count( $tags ),
		);
	}

	/**
	 * Mask standalone numbers outside `⟦n⟧` in a skeleton that holds at least two 3+ letter words.
	 *
	 * @return array{skeleton:string,nums:array<int,string>}|null
	 */
	public static function maskNumbersInSkeleton( string $skeleton ): ?array {
		if ( false === strpbrk( $skeleton, '0123456789' ) ) {
			return null;
		}
		$has_tokens = str_contains( $skeleton, "\u{27E6}" );
		$plain      = $has_tokens ? (string) preg_replace( '/\x{27E6}\d+\x{27E7}/u', '', $skeleton ) : $skeleton;
		if ( $has_tokens && false === strpbrk( $plain, '0123456789' ) ) {
			return null;
		}
		if ( (int) preg_match_all( '/\p{L}{3,}/u', $plain ) < 2 ) {
			return null;
		}
		$next = 0;
		if ( $has_tokens && preg_match_all( '/\x{27E6}(\d+)\x{27E7}/u', $skeleton, $existing ) ) {
			foreach ( $existing[1] as $idx ) {
				$next = max( $next, (int) $idx + 1 );
			}
		}
		$nums   = array();
		$masked = (string) preg_replace_callback(
			'/(\x{27E6}\d+\x{27E7})|(?<![\p{L}\d])\d+(?:[.,]\d+)*(?![\p{L}\d])/u',
			static function ( array $m ) use ( &$nums, &$next ): string {
				if ( '' !== ( $m[1] ?? '' ) ) {
					return $m[0];
				}
				$idx          = $next++;
				$nums[ $idx ] = $m[0];
				return "\u{27E6}" . $idx . "\u{27E7}";
			},
			$skeleton
		);
		return array() === $nums ? null : array( 'skeleton' => $masked, 'nums' => $nums );
	}

	/**
	 * M_NUM: M's identity with standalone numbers promoted to trailing `⟦n⟧` placeholders.
	 *
	 * @param array{skeleton:string,placeholders:array<int,string>,hash:string,tags?:int} $marks
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string,tags:int}|null
	 */
	public function numericMarks( array $marks ): ?array {
		$masked = self::maskNumbersInSkeleton( (string) $marks['skeleton'] );
		if ( null === $masked ) {
			return null;
		}
		$placeholders = (array) $marks['placeholders'];
		foreach ( $masked['nums'] as $idx => $val ) {
			$placeholders[ $idx ] = $val;
		}
		return array(
			'skeleton'     => $masked['skeleton'],
			'placeholders' => $placeholders,
			'hash'         => $this->hasher->hash( $masked['skeleton'] ),
			'tags'         => (int) ( $marks['tags'] ?? 0 ),
		);
	}

	/**
	 * Rewrite literal numbers in an existing translation to their new `⟦n⟧` tokens; null if ambiguous.
	 *
	 * @param array<int,string> $nums
	 */
	public static function migrateNumericTranslation( string $translation, array $nums, string $target_skeleton ): ?string {
		if ( '' === trim( $translation ) || array() === $nums ) {
			return null;
		}
		$parts = preg_split( '/(\x{27E6}\d+\x{27E7})/u', $translation, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return null;
		}
		foreach ( $nums as $idx => $val ) {
			$pat   = '/(?<![\p{L}\d])' . strtr( preg_quote( $val, '/' ), array( '\\.' => '[.,]', ',' => '[.,]' ) ) . '(?![\p{L}\d])/u';
			$found = false;
			foreach ( $parts as $k => $chunk ) {
				if ( 0 !== $k % 2 ) {
					continue;
				}
				$count = 0;
				$next  = (string) preg_replace( $pat, "\u{27E6}" . $idx . "\u{27E7}", $chunk, 1, $count );
				if ( $count > 0 ) {
					$parts[ $k ] = $next;
					$found       = true;
					break;
				}
			}
			if ( ! $found ) {
				return null;
			}
		}
		$out = implode( '', $parts );
		return Hasher::placeholderParity( $target_skeleton, $out ) ? $out : null;
	}

	/**
	 * An ATTRIBUTE's identity: the decoded value straight through the product's own unit rule.
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public function attribute( string $decoded_value ): ?array {
		return $this->extractor->unit( $decoded_value );
	}

	/**
	 * The `wptexturize` twin of a skeleton, or null: the fold changed nothing, wptexturize()
	 * is not loaded, the round trip failed, or the fold's hash is in $asked (V's twins, asked
	 * first, already tried it; skipping saves the round trip).
	 *
	 * @param string[] $asked
	 */
	public function twin( string $skeleton, array $asked = array() ): ?string {
		return str_contains( $skeleton, "\xE2\x80" ) ? $this->proven( $skeleton, strtr( $skeleton, self::TEXTURIZED ), $asked ) : null;
	}

	/**
	 * The SECOND twin: the dashes and the times folded as well (class docblock), or null —
	 * when the skeleton holds no dash and no `×` (the first twin is all there is), when
	 * the round trip fails, or when V already proved that hash (twin()).
	 *
	 * @param string[] $asked
	 */
	public function dashTwin( string $skeleton, array $asked = array() ): ?string {
		if ( ! str_contains( $skeleton, "\u{2013}" ) && ! str_contains( $skeleton, "\u{2014}" ) && ! str_contains( $skeleton, "\u{00D7}" ) ) {
			return null;
		}
		$first  = str_contains( $skeleton, "\xE2\x80" ) ? strtr( $skeleton, self::TEXTURIZED ) : $skeleton;
		$folded = strtr( $first, self::TEXTURIZED_DASHES );
		return $folded === $first ? null : $this->proven( $skeleton, $folded, $asked );
	}

	/**
	 * V's twin: the raw run with the quote and ellipsis entities wptexturize() wrote folded back, when
	 * wptexturize() turns the fold into these exact bytes (L22186).
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public function verbatimTwin( string $raw ): ?array {
		return str_contains( $raw, '&' ) ? $this->provenRaw( $raw, strtr( $raw, $this->quoteEntities() ) ) : null;
	}

	/**
	 * …and V's SECOND twin: the dashes and the times folded as well (dashTwin()'s rule, over the bytes).
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	public function verbatimDashTwin( string $raw ): ?array {
		if ( ! str_contains( $raw, '&#8211;' ) && ! str_contains( $raw, '&#8212;' ) && ! str_contains( $raw, '&#215;' ) ) {
			return null;
		}
		$first  = strtr( $raw, $this->quoteEntities() );
		$folded = strtr( $first, self::TEXTURIZED_DASH_ENTITIES );
		return $folded === $first ? null : $this->provenRaw( $raw, $folded );
	}

	/**
	 * The entities this site's wptexturize() writes for quotes (they follow the locale: German `&#8222;`, French
	 * `&rsquo;`), folded with the English set. Read off wptexturize() itself (two calls, once per request).
	 *
	 * @return array<string,string>
	 */
	private function quoteEntities(): array {
		if ( null !== $this->quote_entities ) {
			return $this->quote_entities;
		}
		$this->quote_entities = self::TEXTURIZED_ENTITIES;
		if ( ! function_exists( 'wptexturize' ) ) {
			return $this->quote_entities;
		}
		foreach ( array( '"', "'" ) as $quote ) {
			foreach ( explode( 'zlq', wptexturize( $quote . 'zlq' . $quote ), 2 ) as $mark ) {
				if ( 1 === preg_match( '/^(?:&#?[a-zA-Z0-9]+;)+$/', $mark ) && ! isset( $this->quote_entities[ $mark ] ) ) {
					$this->quote_entities[ $mark ] = $quote;
				}
			}
		}
		return $this->quote_entities;
	}

	private function texturize( string $text ): string {
		if ( isset( $this->texturized[ $text ] ) ) {
			return $this->texturized[ $text ];
		}
		if ( count( $this->texturized ) >= self::TEXTURIZE_MEMO_CAP ) {
			$this->texturized = array();
		}
		return $this->texturized[ $text ] = wptexturize( $text );
	}

	/**
	 * $folded's V unit when WordPress turns it back into $raw, byte for byte; null otherwise.
	 *
	 * @return array{skeleton:string,placeholders:array<int,string>,hash:string}|null
	 */
	private function provenRaw( string $raw, string $folded ): ?array {
		if ( $folded === $raw || ! function_exists( 'wptexturize' ) || $this->texturize( $folded ) !== $raw ) {
			return null;
		}
		return $this->extractor->unit( $folded );
	}

	/**
	 * $folded's hash when WordPress turns it back into $skeleton, the text the page showed; null
	 * otherwise, or when that hash is already in $asked, ahead of this twin in the order (twin()).
	 *
	 * @param string[] $asked
	 */
	private function proven( string $skeleton, string $folded, array $asked = array() ): ?string {
		if ( $folded === $skeleton || ! function_exists( 'wptexturize' ) ) {
			return null;
		}
		$hash = $this->hasher->hash( $folded );
		if ( array() !== $asked && in_array( $hash, $asked, true ) ) {
			return null;
		}
		// The proof: wptexturize() must turn the fold back into what the page showed. Decoded,
		// because it emits entities while this identity is decoded text.
		$tx = $this->texturize( $folded );
		return ( str_contains( $tx, '&' ) ? html_entity_decode( $tx, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $tx ) === $skeleton ? $hash : null;
	}

	/**
	 * Every identity the seam gives the texts of $html (verbatim, marked, attribute and twins), or with $visitor
	 * only what visitors wrote (Producer::VISITOR). Used by the sweep and by VisitorContent.
	 *
	 * @return array<string,true>
	 */
	public function hashesIn( string $html, bool $visitor ): array {
		$out      = array();
		$segments = ( new Segmenter() )->segments( $html );
		$own      = $visitor ? array() : HtmlSeam::ownRuns( $segments );
		foreach ( $segments as $segment ) {
			if ( $visitor !== ! empty( $segment['ugc'] ) || HtmlSeam::joinsOwnSentences( $segment, $own ) ) {
				continue;
			}
			if ( 'attr' === $segment['kind'] ) {
				$val   = isset( $segment['value'] ) && is_scalar( $segment['value'] ) ? (string) $segment['value'] : '';
				$units = array( $this->attribute( $val ) );
			} else {
				$m_start = isset( $segment['m_start'] ) && is_numeric( $segment['m_start'] ) ? (int) $segment['m_start'] : 0;
				$m_len   = isset( $segment['m_len'] ) && is_numeric( $segment['m_len'] ) ? (int) $segment['m_len'] : 0;
				$v_start = isset( $segment['v_start'] ) && is_numeric( $segment['v_start'] ) ? (int) $segment['v_start'] : 0;
				$v_len   = isset( $segment['v_len'] ) && is_numeric( $segment['v_len'] ) ? (int) $segment['v_len'] : 0;
				$marks   = $this->marks( substr( $html, $m_start, $m_len ) );
				$units   = array(
					$this->verbatim( substr( $html, $v_start, $v_len ) ),
					$marks,
					null === $marks ? null : $this->numericMarks( $marks ),
				);
			}
			foreach ( $units as $unit ) {
				if ( null === $unit ) {
					continue;
				}
				$out[ (string) $unit['hash'] ] = true;
				foreach ( array( $this->twin( (string) $unit['skeleton'] ), $this->dashTwin( (string) $unit['skeleton'] ) ) as $twin ) {
					if ( null !== $twin ) {
						$out[ $twin ] = true;
					}
				}
			}
		}
		return $out;
	}
}
