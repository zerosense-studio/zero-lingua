<?php
/**
 * The site's own languages, learned from its own translations: the second, independent engine
 * (docs/LANGUAGE-DETECT-DESIGN.md §1, layer 3) that `probable` needs in a close pair and `high` always.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

final class SiteProfile {

	/** Below this many letters of a language's text there is nothing reliable to learn. */
	public const MIN_LETTERS = 5000;

	/** Trigrams kept per profile: the most frequent ones carry the language. */
	private const KEEP = 400;

	/**
	 * A profile from texts: trigram => relative frequency, the KEEP most frequent.
	 *
	 * @param list<string> $texts
	 * @return array{letters:int,trigrams:array<string,float>}
	 */
	public static function build( array $texts ): array {
		$counts  = array();
		$letters = 0;
		foreach ( $texts as $text ) {
			$letters += Script::letterCount( $text );
			foreach ( self::trigrams( $text ) as $gram ) {
				$counts[ $gram ] = ( $counts[ $gram ] ?? 0 ) + 1;
			}
		}
		arsort( $counts );
		$counts = array_slice( $counts, 0, self::KEEP, true );
		$total  = max( 1, array_sum( $counts ) );
		return array(
			'letters'  => $letters,
			'trigrams' => array_map( static fn( int $n ): float => $n / $total, $counts ),
		);
	}

	/**
	 * Which of the site's languages a sample reads as, by similarity to each profile.
	 *
	 * @param list<string>                                                 $texts
	 * @param array<string,array{letters:int,trigrams:array<string,float>}> $profiles lang => profile
	 * @return array<string,float> lang => cosine similarity, best first; languages with too little text left out
	 */
	public static function score( array $texts, array $profiles ): array {
		$sample = self::build( $texts )['trigrams'];
		$out    = array();
		foreach ( $profiles as $lang => $profile ) {
			if ( $profile['letters'] < self::MIN_LETTERS || array() === $profile['trigrams'] ) {
				continue;
			}
			$out[ (string) $lang ] = round( self::cosine( $sample, $profile['trigrams'] ), 4 );
		}
		arsort( $out );
		return $out;
	}

	/**
	 * Does the profile agree with the detector's language, clearly enough to count as a second
	 * opinion? The best profile has to be that language and beat the next by MARGIN.
	 *
	 * @param array<string,float> $scores score()
	 */
	public static function agrees( array $scores, string $language, float $margin = 0.05 ): bool {
		$langs = array_keys( $scores );
		if ( ( $langs[0] ?? '' ) !== $language ) {
			return false;
		}
		$values = array_values( $scores );
		return ( $values[0] - (float) ( $values[1] ?? 0.0 ) ) >= $margin;
	}

	/**
	 * agrees(), and only when the profiles could have disagreed: at least two languages were scored, and every
	 * language on the site close to this one (Detect\Families) was among them.
	 *
	 * @param array<string,float> $scores     score()
	 * @param list<string>        $site_codes the site's enabled languages
	 */
	public static function agreesAmong( array $scores, string $language, array $site_codes ): bool {
		if ( count( $scores ) < 2 || ! isset( $scores[ $language ] ) ) {
			return false;
		}
		foreach ( $site_codes as $code ) {
			if ( Families::closePair( $code, $language ) && ! isset( $scores[ $code ] ) ) {
				return false;
			}
		}
		return self::agrees( $scores, $language );
	}

	/**
	 * Lowercase letter trigrams with word boundaries, the classic language-identification unit.
	 *
	 * @return list<string>
	 */
	private static function trigrams( string $text ): array {
		$out = array();
		foreach ( preg_split( '/[^\p{L}]+/u', mb_strtolower( $text, 'UTF-8' ) ) ?: array() as $word ) {
			if ( '' === $word ) {
				continue;
			}
			$chars = mb_str_split( ' ' . $word . ' ', 1, 'UTF-8' );
			for ( $i = 0, $n = count( $chars ) - 2; $i < $n; $i++ ) {
				$out[] = $chars[ $i ] . $chars[ $i + 1 ] . $chars[ $i + 2 ];
			}
		}
		return $out;
	}

	/**
	 * @param array<string,float> $a
	 * @param array<string,float> $b
	 */
	private static function cosine( array $a, array $b ): float {
		$dot = 0.0;
		foreach ( $a as $gram => $weight ) {
			$dot += $weight * ( $b[ $gram ] ?? 0.0 );
		}
		$na = sqrt( array_sum( array_map( static fn( float $w ): float => $w * $w, $a ) ) );
		$nb = sqrt( array_sum( array_map( static fn( float $w ): float => $w * $w, $b ) ) );
		return $na > 0 && $nb > 0 ? $dot / ( $na * $nb ) : 0.0;
	}
}
