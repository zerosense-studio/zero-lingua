<?php
/**
 * Deterministic zero-cost translation quality and risk heuristics (`0` SQL, `0` HTTP).
 * Scores translations `0..100` (`high` >= 60, `medium` 30..59, `low` < 30) to order «To Review».
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

final class QualityRisk {

	/**
	 * Assess risk of a translation against its source text and do-not-translate glossary terms.
	 *
	 * @param string[] $dnt_terms Do-not-translate terms.
	 * @return array{risk:int,level:string,reasons:list<string>}
	 */
	public static function assess( string $source, string $translation, string $target_lang, array $dnt_terms = array() ): array {
		if ( '' === trim( $source ) || '' === trim( $translation ) ) {
			return array(
				'risk'    => 0,
				'level'   => 'low',
				'reasons' => array(),
			);
		}

		$src_plain = self::plainText( $source );
		$tr_plain  = self::plainText( $translation );
		$score     = 0;
		$reasons   = array();

		if ( self::missingNumbers( $src_plain, $tr_plain ) ) {
			$score    += 45;
			$reasons[] = 'Missing number from source';
		}

		$missing_term = self::missingDntTerm( $src_plain, $tr_plain, $dnt_terms );
		if ( '' !== $missing_term ) {
			$score    += 40;
			$reasons[] = 'Missing glossary term: ' . $missing_term;
		}

		if ( self::isUntranslatedCopy( $src_plain, $tr_plain, $target_lang, $dnt_terms ) ) {
			$score    += 50;
			$reasons[] = 'Identical to source text';
		}

		$length_reason = self::lengthAnomaly( $src_plain, $tr_plain );
		if ( 'expanded' === $length_reason ) {
			$score    += 30;
			$reasons[] = 'Length expansion may overflow UI';
		} elseif ( 'truncated' === $length_reason ) {
			$score    += 35;
			$reasons[] = 'Translation looks truncated';
		}

		if ( self::hasPunctuationOrArtifactIssue( $source, $translation, $src_plain, $tr_plain ) ) {
			$score    += 25;
			$reasons[] = 'Unbalanced punctuation or placeholder artifact';
		}

		$risk = min( 100, max( 0, $score ) );
		return array(
			'risk'    => $risk,
			'level'   => self::levelFor( $risk ),
			'reasons' => $reasons,
		);
	}

	public static function levelFor( int $risk ): string {
		if ( $risk >= 60 ) {
			return 'high';
		}
		return $risk >= 30 ? 'medium' : 'low';
	}

	/**
	 * Blend deterministic assessment with an AI quality review score (`0..100`) and note.
	 *
	 * @param array{risk:int,level:string,reasons:list<string>} $heuristic
	 * @return array{risk:int,level:string,note:string}
	 */
	public static function blend( array $heuristic, int $ai_risk, string $ai_note = '' ): array {
		$clamped = min( 100, max( 0, $ai_risk ) );
		$risk    = min( 100, max( $clamped, (int) round( ( $clamped * 2 + $heuristic['risk'] ) / 3 ) ) );
		$note    = trim( (string) preg_replace( '/\s+/u', ' ', $ai_note ) );
		if ( '' !== $note && mb_strlen( $note ) > 200 ) {
			$note = rtrim( mb_substr( $note, 0, 199 ) ) . '…';
		}
		if ( '' === $note ) {
			$note = implode( '; ', $heuristic['reasons'] );
		}
		return array(
			'risk'  => $risk,
			'level' => self::levelFor( $risk ),
			'note'  => $note,
		);
	}

	/**
	 * Sort score map highest-risk first so «To Review» / «To Approve» surfaces riskiest rows on top.
	 *
	 * @param array<string,array{risk:int,level:string,note:string}> $scores
	 * @return array<string,array{risk:int,level:string,note:string}>
	 */
	public static function sortScores( array $scores ): array {
		uksort(
			$scores,
			static function ( $a, $b ) use ( $scores ): int {
				$cmp = ( $scores[ $b ]['risk'] ?? 0 ) <=> ( $scores[ $a ]['risk'] ?? 0 );
				return 0 !== $cmp ? $cmp : strcmp( (string) $a, (string) $b );
			}
		);
		return $scores;
	}

	private static function plainText( string $text ): string {
		$without_tokens = (string) preg_replace( '/\x{27E6}[^\x{27E7}]*\x{27E7}/u', ' ', $text );
		$decoded        = html_entity_decode( strip_tags( $without_tokens ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\p{Z}]+/u', ' ', $decoded ) );
	}

	private static function missingNumbers( string $src_plain, string $tr_plain ): bool {
		$src_nums = self::extractNumbers( $src_plain );
		if ( array() === $src_nums ) {
			return false;
		}
		$tr_nums = array_flip( self::extractNumbers( $tr_plain ) );
		foreach ( $src_nums as $num ) {
			if ( ! isset( $tr_nums[ $num ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return list<string> */
	private static function extractNumbers( string $text ): array {
		$norm = (string) preg_replace( '/(\d)[.,\x{00A0}\x{202F} ](?=\d{3}(?!\d))/u', '$1', $text );
		$norm = (string) preg_replace( '/(\d),(\d)/', '$1.$2', $norm );
		if ( ! preg_match_all( '/\d+(?:\.\d+)?/', $norm, $matches ) ) {
			return array();
		}
		return array_values( array_unique( array_map( static fn( string $n ): string => rtrim( rtrim( $n, '0' ), '.' ) ?: '0', $matches[0] ) ) );
	}

	/** @param string[] $dnt_terms */
	private static function missingDntTerm( string $src_plain, string $tr_plain, array $dnt_terms ): string {
		foreach ( $dnt_terms as $raw ) {
			$term = trim( (string) $raw );
			if ( '' !== $term && self::containsTerm( $src_plain, $term ) && ! self::containsTerm( $tr_plain, $term ) ) {
				return $term;
			}
		}
		return '';
	}

	private static function containsTerm( string $haystack, string $term ): bool {
		return 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu', $haystack );
	}

	/** @param string[] $dnt_terms */
	private static function isUntranslatedCopy( string $src_plain, string $tr_plain, string $target_lang, array $dnt_terms ): bool {
		unset( $target_lang );
		if ( mb_strlen( $src_plain ) < 12 || mb_strtolower( $src_plain ) !== mb_strtolower( $tr_plain ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/\p{L}+[^\p{L}]+\p{L}+/u', $src_plain ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^(?:https?://|//|mailto:|tel:|www\.)#i', $src_plain ) || false !== filter_var( $src_plain, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$lower = mb_strtolower( $src_plain );
		foreach ( $dnt_terms as $term ) {
			if ( mb_strtolower( trim( (string) $term ) ) === $lower ) {
				return false;
			}
		}
		return true;
	}

	private static function lengthAnomaly( string $src_plain, string $tr_plain ): string {
		$src_len = mb_strlen( $src_plain );
		$tr_len  = mb_strlen( $tr_plain );
		if ( $src_len <= 0 || $tr_len <= 0 ) {
			return '';
		}
		$ratio = $tr_len / $src_len;
		if ( $src_len >= 4 && $src_len <= 50 && $ratio > 1.8 ) {
			return 'expanded';
		}
		if ( $src_len >= 60 && $ratio < 0.3 ) {
			return 'truncated';
		}
		return '';
	}

	private static function hasPunctuationOrArtifactIssue( string $raw_src, string $raw_tr, string $src_plain, string $tr_plain ): bool {
		foreach ( array( array( '(', ')' ), array( '[', ']' ), array( '{', '}' ), array( '«', '»' ), array( '“', '”' ) ) as $pair ) {
			if ( substr_count( $src_plain, $pair[0] ) === substr_count( $src_plain, $pair[1] )
				&& substr_count( $tr_plain, $pair[0] ) !== substr_count( $tr_plain, $pair[1] ) ) {
				return true;
			}
		}
		if ( 0 === substr_count( $src_plain, '"' ) % 2 && 1 === substr_count( $tr_plain, '"' ) % 2 ) {
			return true;
		}
		if ( substr_count( $raw_tr, "\u{27E6}" ) !== substr_count( $raw_tr, "\u{27E7}" )
			|| substr_count( $raw_src, "\u{27E6}" ) !== substr_count( $raw_tr, "\u{27E6}" ) ) {
			return true;
		}
		if ( self::placeholderTokens( $raw_src ) !== self::placeholderTokens( $raw_tr ) ) {
			return true;
		}
		$artifact_re = '/&amp;(?:amp|lt|gt|quot|apos|nbsp|#\d+|#x[0-9a-f]+);|&#(?:x[0-9a-f]+|\d+)(?![0-9a-f;])|\[\[(?:TODO|UNTRANSLATED)\]\]/i';
		return 1 === preg_match( $artifact_re, $raw_tr ) && 1 !== preg_match( $artifact_re, $raw_src );
	}

	/** @return list<string> */
	private static function placeholderTokens( string $text ): array {
		if ( ! preg_match_all( '/%(?:\d+\$)?[sdfoxbc]|%%[a-z0-9_]+%%|\{\{[^{}]+\}\}/i', $text, $matches ) ) {
			return array();
		}
		$tokens = $matches[0];
		sort( $tokens );
		return $tokens;
	}
}
