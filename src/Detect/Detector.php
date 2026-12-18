<?php
/**
 * Which language a piece of content is written in, the pure part (docs/LANGUAGE-DETECT-DESIGN.md): texts in, a
 * verdict out.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

final class Detector {

	public const NONE     = 'none';
	public const POSSIBLE = 'possible';
	public const PROBABLE = 'probable';
	public const HIGH     = 'high';

	/** Chunk ceiling in bytes, keeping per-chunk scoring bounded and balanced for mixed-language detection. */
	private const CHUNK_BYTES = 900;

	/** @var \Closure(string):array{scores:array<string,float>,reliable:bool} text → scores and engine reliability */
	private \Closure $ngrams;

	/**
	 * @param callable(string):array{scores:array<string,float>,reliable:bool}|null $ngrams the n-gram engine; NgramEngine by default
	 */
	public function __construct( ?callable $ngrams = null ) {
		$this->ngrams = null !== $ngrams ? \Closure::fromCallable( $ngrams ) : NgramEngine::callable();
	}

	/**
	 * @param list<string> $texts the sample: already stripped of markup, placeholders, URLs
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool}}
	 */
	public function detect( array $texts ): array {
		$counted = array(
			'weights'  => array(), // language => letters of the chunks it won
			'margin'   => 0.0,     // letters × the chunk's relative score margin
			'reliable' => 0,       // letters of chunks the engine called reliable
			'letters'  => 0,
			'engines'  => array(),
			'close'    => false,   // a chunk's runner-up is a close neighbour of its winner
		);
		foreach ( self::chunks( $texts ) as $chunk ) {
			$letters = Script::letterCount( $chunk );
			if ( 0 === $letters ) {
				continue;
			}
			$counted['letters'] += $letters;
			$script              = Script::decide( $chunk );
			if ( null !== $script ) {
				// An alphabet that names one language leaves no doubt to measure.
				$counted['weights'][ $script ] = ( $counted['weights'][ $script ] ?? 0 ) + $letters;
				$counted['margin']            += $letters;
				$counted['reliable']          += $letters;
				$counted['engines']['script']  = true;
				continue;
			}
			$judged = ( $this->ngrams )( $chunk );
			$scores = $judged['scores'];
			if ( array() === $scores ) {
				continue;
			}
			arsort( $scores );
			$values                      = array_values( $scores );
			$lang                        = (string) array_key_first( $scores );
			$counted['weights'][ $lang ] = ( $counted['weights'][ $lang ] ?? 0 ) + $letters;
			$counted['margin']          += $letters * ( $values[0] > 0 ? ( $values[0] - (float) ( $values[1] ?? 0.0 ) ) / $values[0] : 0.0 );
			$counted['reliable']        += $judged['reliable'] ? $letters : 0;
			$counted['engines']['ngram'] = true;
			// Close-family check: a Catalan text whose runner-ups include French, Italian,
			// Romanian and Spanish is still a Catalan-or-Spanish question.
			foreach ( array_slice( array_keys( $scores ), 1, 4 ) as $runner_up ) {
				$counted['close'] = $counted['close'] || Families::closePair( $lang, (string) $runner_up );
			}
		}
		$letters = max( 1, $counted['letters'] );
		return self::verdict(
			$counted['weights'],
			$counted['letters'],
			self::wordCount( $texts ),
			self::logographic( $texts ),
			round( $counted['margin'] / $letters, 4 ),
			round( $counted['reliable'] / $letters, 4 ),
			array_keys( $counted['engines'] ),
			false,
			$counted['close']
		);
	}

	/**
	 * The level from what was counted. Pure, so the thresholds can be read and tested.
	 *
	 * @param array<string,int> $weights  language => letters of the chunks it won
	 * @param float             $margin   letters-weighted relative score margin, 0..1
	 * @param float             $reliable share of letters in chunks the engine called reliable
	 * @param list<string>      $engines
	 * @param bool              $close_seen the engine's runner-up was a close neighbour of its winner somewhere
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool}}
	 */
	public static function verdict( array $weights, int $letters, int $words, bool $logographic, float $margin, float $reliable, array $engines, bool $second_opinion_agrees = false, bool $close_seen = false ): array {
		arsort( $weights );
		$langs  = array_keys( $weights );
		$top    = (string) ( $langs[0] ?? '' );
		$second = (string) ( $langs[1] ?? '' );
		$sum    = max( 1, array_sum( $weights ) );
		$shares = array_map( static fn( int $w ): float => round( $w / $sum, 4 ), $weights );
		$agree  = (float) ( $shares[ $top ] ?? 0.0 );
		$mixed  = '' !== $second && ( $shares[ $second ] ?? 0.0 ) > 0.25;

		$out = array(
			'language'  => $top,
			'second'    => $second,
			'level'     => self::NONE,
			'margin'    => $margin,
			'letters'   => $letters,
			'agreement' => $agree,
			'reliable'  => $reliable,
			'mixed'     => $mixed,
			'engines'   => $second_opinion_agrees ? array_values( array_unique( array_merge( $engines, array( 'second' ) ) ) ) : $engines,
			'shares'    => $shares,
			// What the level was decided from, so a second opinion can decide it again.
			'counted'   => array(
				'weights'     => $weights,
				'words'       => $words,
				'logographic' => $logographic,
				'close'       => $close_seen,
			),
		);
		$too_little = $logographic ? $letters < 10 : ( $letters < 60 || $words < 8 );
		if ( '' === $top || $too_little || $mixed ) {
			return $out;
		}
		// Close when two chunk winners are neighbours, or when the engine's own runner-up
		// in some chunk was (Spanish text whose second guess was Portuguese). An English
		// description whose second guess was Catalan is not close.
		$close = $close_seen || ( '' !== $second && Families::closePair( $top, $second ) );
		if ( $letters >= 250 && $margin >= 0.30 && $agree >= 0.90 && $second_opinion_agrees ) {
			$out['level'] = self::HIGH;
		} elseif ( $letters >= 120 && $margin >= 0.20 && $agree >= 0.85 && ( $reliable >= 0.5 || $margin >= 0.30 ) && ( ! $close || $second_opinion_agrees ) ) {
			$out['level'] = self::PROBABLE;
		} elseif ( $margin >= 0.10 && $agree >= 0.70 ) {
			$out['level'] = self::POSSIBLE;
		}
		return $out;
	}

	/**
	 * The same verdict with a second, independent engine agreeing on its language (the site's own profile,
	 * Detect\SiteProfile, or the AI).
	 *
	 * @param array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool}} $result detect() or verdict()
	 * @return array{language:string,second:string,level:string,margin:float,letters:int,agreement:float,reliable:float,mixed:bool,engines:list<string>,shares:array<string,float>,counted:array{weights:array<string,int>,words:int,logographic:bool,close:bool}}
	 */
	public static function withSecondOpinion( array $result ): array {
		$counted = $result['counted'];
		return self::verdict(
			$counted['weights'],
			$result['letters'],
			$counted['words'],
			$counted['logographic'],
			$result['margin'],
			$result['reliable'],
			array_values( array_diff( $result['engines'], array( 'second' ) ) ),
			true,
			$counted['close']
		);
	}

	/**
	 * Texts cut into chunks of at most CHUNK_BYTES, on whitespace, never inside a character.
	 *
	 * @param list<string> $texts
	 * @return list<string>
	 */
	public static function chunks( array $texts ): array {
		$out     = array();
		$current = '';
		foreach ( $texts as $text ) {
			foreach ( preg_split( '/\s+/u', trim( (string) $text ) ) ?: array() as $word ) {
				if ( '' === $word ) {
					continue;
				}
				if ( strlen( $current ) + strlen( $word ) + 1 > self::CHUNK_BYTES && '' !== $current ) {
					$out[]   = $current;
					$current = '';
				}
				$current = '' === $current ? $word : $current . ' ' . $word;
			}
			$current .= '' === $current ? '' : ' ';
		}
		$current = trim( $current );
		if ( '' !== $current ) {
			$out[] = $current;
		}
		return $out;
	}

	/** @param list<string> $texts */
	private static function wordCount( array $texts ): int {
		$n = preg_match_all( '/\p{L}+/u', implode( ' ', $texts ) );
		return is_int( $n ) ? $n : 0;
	}

	/** @param list<string> $texts */
	private static function logographic( array $texts ): bool {
		return Script::isLogographic( Script::letters( implode( ' ', $texts ) ) );
	}
}
