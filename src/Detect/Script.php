<?php
/**
 * The first layer of language detection: the alphabet. Where a script, or a letter inventory inside a shared
 * one, belongs to one language, that is the answer; Latin and the rest go to the n-gram layer.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

final class Script {

	/** Scripts that name one language. */
	private const OWN = array(
		'Hangul'    => 'ko',
		'Greek'     => 'el',
		'Armenian'  => 'hy',
		'Georgian'  => 'ka',
		'Thai'      => 'th',
		'Lao'       => 'lo',
		'Khmer'     => 'km',
		'Myanmar'   => 'my',
		'Sinhala'   => 'si',
		'Tibetan'   => 'bo',
		'Tamil'     => 'ta',
		'Telugu'    => 'te',
		'Kannada'   => 'kn',
		'Malayalam' => 'ml',
		'Gujarati'  => 'gu',
		'Gurmukhi'  => 'pa',
		'Oriya'     => 'or',
		'Thaana'    => 'dv',
	);

	/** Letters inside a shared script that only one language writes. Checked in order. */
	private const INVENTORY = array(
		'Cyrillic' => array(
			'uk' => '/[їєґЇЄҐ]/u',
			'be' => '/[ўЎ]/u',
			'sr' => '/[ђћџЂЋЏ]/u',
			'mk' => '/[ѓќѕЃЌЅ]/u',
			'kk' => '/[әғқөұүһӘҒҚӨҰҮҺ]/u',
		),
		'Arabic'   => array(
			'ur' => '/[ٹڈںے]/u',
			'fa' => '/[پچژگ]/u',
		),
	);

	/** Scripts a letter is counted in; anything else is left to the n-gram layer as Latin/other. */
	private const COUNTED = array( 'Latin', 'Cyrillic', 'Arabic', 'Hebrew', 'Devanagari', 'Bengali', 'Ethiopic', 'Han', 'Hiragana', 'Katakana' );

	/**
	 * Letters per script.
	 *
	 * @return array<string,int>
	 */
	public static function letters( string $text ): array {
		$out = array();
		foreach ( array_merge( array_keys( self::OWN ), self::COUNTED ) as $script ) {
			$n = preg_match_all( '/(?=\p{L})\p{' . $script . '}/u', $text );
			if ( is_int( $n ) && $n > 0 ) {
				$out[ $script ] = $n;
			}
		}
		arsort( $out );
		return $out;
	}

	/**
	 * The language the script alone decides, or null to ask the n-gram layer.
	 *
	 * @param array<string,int>|null $letters letters() of $text, when already counted
	 */
	public static function decide( string $text, ?array $letters = null ): ?string {
		$letters ??= self::letters( $text );
		if ( array() === $letters ) {
			return null;
		}
		$top = (string) array_key_first( $letters );
		if ( isset( self::OWN[ $top ] ) ) {
			return self::OWN[ $top ];
		}
		$kana = ( $letters['Hiragana'] ?? 0 ) + ( $letters['Katakana'] ?? 0 );
		if ( 'Hiragana' === $top || 'Katakana' === $top || ( 'Han' === $top && $kana > 0 ) ) {
			return 'ja';
		}
		if ( 'Han' === $top ) {
			return 'zh';
		}
		foreach ( self::INVENTORY[ $top ] ?? array() as $lang => $pattern ) {
			if ( 1 === preg_match( $pattern, $text ) ) {
				return $lang;
			}
		}
		return null;
	}

	/** Letters of any script, for the «too little text» floors. */
	public static function letterCount( string $text ): int {
		$n = preg_match_all( '/\p{L}/u', $text );
		return is_int( $n ) ? $n : 0;
	}

	/**
	 * True when the dominant script writes words with no spaces (the CJK floor).
	 *
	 * @param array<string,int> $letters
	 */
	public static function isLogographic( array $letters ): bool {
		$top = (string) array_key_first( $letters );
		return in_array( $top, array( 'Han', 'Hiragana', 'Katakana' ), true );
	}
}
