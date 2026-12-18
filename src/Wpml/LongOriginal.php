<?php
/**
 * Detects an imported WPML translation that still carries a long verbatim span of its original
 * text (Paellas 13-10 «Barcelona y provincia», Marco 13-10). Pure: no WordPress, no store.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Detect\Families;

final class LongOriginal {

	/** Minimum consecutive matching words and alphabetic letters for a span to count. */
	public const MIN_WORDS   = 6;
	public const MIN_LETTERS = 35;

	/** Minimum lowercase words of 3+ letters (after the span's first word) to separate prose from proper nouns. */
	private const MIN_PROSE_WORDS = 2;

	/** Cap per 3-word seed so repetitive inputs stay linear. */
	private const MAX_SEED_HITS = 32;

	/** Tokens replaced by a hard break so literals never count as untranslated prose. */
	private const BREAK_RE = '/\x{27E6}\d+\x{27E7}|\{\{.*?\}\}|\{[^{}]*\}|%%[^%\s]+%%|\[\/?[a-zA-Z_][a-zA-Z0-9_:-]*(?:[^\]]*)?\]|(?:https?:\/\/|mailto:|tel:|www\.)\S+|\b[\w.%+-]+@[\w.-]+\.[a-z]{2,}\b|\b[a-z0-9-]+(?:\.[a-z0-9-]+)+\/\S*|(?<![\p{L}\d])#[a-zA-Z_][a-zA-Z0-9_]*|(?<![\p{L}\d])(?:\p{L}+[._:-]?\d[\p{L}\d._:-]*|\d+[._:-]?\p{L}[\p{L}\d._:-]*)/isu';

	/** Whether two language codes share the same base language (`es` and `es-MX`, `en` and `en-GB`). */
	public static function sameLanguage( string $source_lang, string $target_lang ): bool {
		return '' !== $source_lang && '' !== $target_lang && Families::base( $source_lang ) === Families::base( $target_lang );
	}

	/** Whether a translation distinct from its source keeps a long verbatim prose span of the source. */
	public static function has( string $source, string $target ): bool {
		return '' !== self::span( $source, $target );
	}

	/** Returns the first qualifying verbatim span (in source words), or '' when none qualifies. */
	public static function span( string $source, string $target ): string {
		if ( $source === $target || strlen( $source ) < self::MIN_LETTERS || strlen( $target ) < self::MIN_LETTERS ) {
			return '';
		}
		[ $src_raw, $src_low, $src_len ] = self::tokenize( $source );
		[ , $tgt_low ]                   = self::tokenize( $target );
		$n                               = count( $src_low );
		$m                               = count( $tgt_low );
		if ( $n < self::MIN_WORDS || $m < self::MIN_WORDS ) {
			return '';
		}
		$index = array();
		for ( $i = 0; $i <= $n - 3; ++$i ) {
			if ( "\0" === $src_low[ $i ] || "\0" === $src_low[ $i + 1 ] || "\0" === $src_low[ $i + 2 ] ) {
				continue;
			}
			$key = $src_low[ $i ] . "\x1f" . $src_low[ $i + 1 ] . "\x1f" . $src_low[ $i + 2 ];
			if ( count( $index[ $key ] ?? array() ) < self::MAX_SEED_HITS ) {
				$index[ $key ][] = $i;
			}
		}
		for ( $j = 0; $j <= $m - 3; ++$j ) {
			if ( "\0" === $tgt_low[ $j ] || "\0" === $tgt_low[ $j + 1 ] || "\0" === $tgt_low[ $j + 2 ] ) {
				continue;
			}
			$key = $tgt_low[ $j ] . "\x1f" . $tgt_low[ $j + 1 ] . "\x1f" . $tgt_low[ $j + 2 ];
			if ( ! isset( $index[ $key ] ) ) {
				continue;
			}
			foreach ( $index[ $key ] as $i ) {
				if ( $i > 0 && $j > 0 && "\0" !== $src_low[ $i - 1 ] && $src_low[ $i - 1 ] === $tgt_low[ $j - 1 ] ) {
					continue;
				}
				$len = 3;
				while ( $i + $len < $n && $j + $len < $m && "\0" !== $src_low[ $i + $len ] && $src_low[ $i + $len ] === $tgt_low[ $j + $len ] ) {
					++$len;
				}
				if ( $len >= self::MIN_WORDS && self::qualifies( $src_raw, $src_len, $i, $len ) ) {
					return implode( ' ', array_slice( $src_raw, $i, $len ) );
				}
			}
		}
		return '';
	}

	/**
	 * Strips tags, replaces non-prose tokens with hard breaks, and extracts words with their letter counts.
	 *
	 * @return array{0:list<string>,1:list<string>,2:list<int>} [raw words, lowercased words or "\0", letter counts]
	 */
	private static function tokenize( string $text ): array {
		$plain = (string) preg_replace( '/<[^>]+>/', ' ', $text );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain = (string) preg_replace( self::BREAK_RE, " \0 ", $plain );
		preg_match_all( "/\x00|[\p{L}]+(?:['’·-][\p{L}]+)*/u", $plain, $m );
		$raw  = array();
		$low  = array();
		$lens = array();
		foreach ( $m[0] as $tok ) {
			if ( "\0" === $tok ) {
				if ( array() !== $low && "\0" !== end( $low ) ) {
					$raw[]  = "\0";
					$low[]  = "\0";
					$lens[] = 0;
				}
				continue;
			}
			$raw[]  = $tok;
			$low[]  = mb_strtolower( $tok, 'UTF-8' );
			$lens[] = mb_strlen( (string) preg_replace( "/['’·-]/u", '', $tok ), 'UTF-8' );
		}
		return array( $raw, $low, $lens );
	}

	/**
	 * Checks letter count and rejects Title-Case / ALL-CAPS proper-noun runs (brands, institutions, addresses).
	 *
	 * @param list<string> $raw
	 * @param list<int>    $lens
	 */
	private static function qualifies( array $raw, array $lens, int $start, int $len ): bool {
		$letters = 0;
		$long    = 0;
		$lower   = 0;
		for ( $k = 0; $k < $len; ++$k ) {
			$w        = $raw[ $start + $k ];
			$l        = $lens[ $start + $k ];
			$letters += $l;
			if ( $k > 0 && $l >= 3 ) {
				++$long;
				if ( 1 !== preg_match( '/^\p{Lu}/u', $w ) ) {
					++$lower;
				}
			}
		}
		return $letters >= self::MIN_LETTERS && $lower >= self::MIN_PROSE_WORDS && $lower * 2 >= $long;
	}
}
