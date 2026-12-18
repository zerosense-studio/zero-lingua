<?php
/**
 * Pure-PHP n-gram language classifier (edge-portable, no WordPress calls).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

final class NgramEngine {

	/** Shared scripts where one language stands alone once Script::decide() passed them on. */
	private const SINGLE_SCRIPT = array(
		'Hebrew'   => 'he',
		'Bengali'  => 'bn',
		'Ethiopic' => 'am',
	);

	/** Multi-language scripts mapped to their profile bucket name. */
	private const SCRIPT_BUCKET = array(
		'Latin'      => 'latin',
		'Cyrillic'   => 'cyrillic',
		'Arabic'     => 'arabic',
		'Devanagari' => 'devanagari',
	);

	/** Minimum top normalized score and matched features before calling a chunk reliable. */
	private const MIN_MATCHED = 3;
	private const MIN_SCORE   = 0.10;
	private const MIN_MARGIN  = 0.05;

	/** @var array{langs:list<string>,buckets:array<string,list<int>>,f:array<string,list<int>>}|null */
	private static ?array $data = null;

	/** @var array<string,array<int,true>>|null bucket => (lang_idx => true) */
	private static ?array $bucket_set = null;

	/** @var array<string,true>|null built-in language code lookup */
	private static ?array $known_langs = null;

	/**
	 * Score one chunk of text. Returns the same shape Detector expects: scores descending + reliable.
	 *
	 * @param array<string,array{letters:int,trigrams:array<string,float>}> $site_profiles optional site profiles
	 * @return array{scores:array<string,float>,reliable:bool}
	 */
	public static function score( string $text, array $site_profiles = array() ): array {
		$top_script = self::dominantScript( $text );
		if ( null === $top_script ) {
			return array( 'scores' => array(), 'reliable' => false );
		}
		if ( isset( self::SINGLE_SCRIPT[ $top_script ] ) ) {
			return array(
				'scores'   => array( self::SINGLE_SCRIPT[ $top_script ] => 1.0 ),
				'reliable' => true,
			);
		}
		$bucket = self::SCRIPT_BUCKET[ $top_script ] ?? null;
		if ( null === $bucket ) {
			return array( 'scores' => array(), 'reliable' => false );
		}

		$data     = self::load();
		$allowed  = self::$bucket_set[ $bucket ] ?? array();
		$features = self::extract( $text );
		$total    = count( $features );
		if ( 0 === $total ) {
			return array( 'scores' => array(), 'reliable' => false );
		}

		$table   = $data['f'];
		$langs   = $data['langs'];
		$raw     = array();
		$matched = 0;
		foreach ( $features as $feat => $_ ) {
			$pairs = $table[ $feat ] ?? null;
			if ( null === $pairs ) {
				continue;
			}
			$hit = false;
			for ( $i = 0, $n = count( $pairs ); $i < $n; $i += 2 ) {
				$idx = $pairs[ $i ];
				if ( isset( $allowed[ $idx ] ) ) {
					$raw[ $idx ] = ( $raw[ $idx ] ?? 0 ) + $pairs[ $i + 1 ];
					$hit         = true;
				}
			}
			if ( $hit ) {
				++$matched;
			}
		}

		$scores = array();
		$scale  = 1.0 / ( 100.0 * $total );
		foreach ( $raw as $idx => $sum ) {
			if ( $sum > 0 ) {
				$scores[ $langs[ $idx ] ] = 1.0 - exp( -$sum * $scale * 3.5 );
			}
		}

		// Site-trained profiles cover any enabled language not in the built-in catalog.
		$extra = self::extraProfiles( $site_profiles );
		if ( array() !== $extra ) {
			foreach ( SiteProfile::score( array( $text ), $extra ) as $code => $sim ) {
				if ( $sim > 0.0 ) {
					$scores[ $code ] = max( $scores[ $code ] ?? 0.0, $sim * 0.65 );
					++$matched;
				}
			}
		}

		if ( array() === $scores ) {
			return array( 'scores' => array(), 'reliable' => false );
		}
		arsort( $scores );
		$values   = array_values( $scores );
		$top      = (float) $values[0];
		$second   = (float) ( $values[1] ?? 0.0 );
		$margin   = $top > 0.0 ? ( $top - $second ) / $top : 0.0;
		$reliable = $matched >= self::MIN_MATCHED && $top >= self::MIN_SCORE && $margin >= self::MIN_MARGIN;

		return array(
			'scores'   => $scores,
			'reliable' => $reliable,
		);
	}

	/**
	 * Pure-site classifier: score a chunk strictly against provided SiteProfile maps (for edge
	 * runtimes or tests without built-in profiles).
	 *
	 * @param array<string,array{letters:int,trigrams:array<string,float>}> $profiles
	 * @return array{scores:array<string,float>,reliable:bool}
	 */
	public static function scoreFromProfiles( string $text, array $profiles ): array {
		$scores = SiteProfile::score( array( $text ), $profiles );
		if ( array() === $scores ) {
			return array( 'scores' => array(), 'reliable' => false );
		}
		$values = array_values( $scores );
		$top    = (float) $values[0];
		$second = (float) ( $values[1] ?? 0.0 );
		$margin = $top > 0.0 ? ( $top - $second ) / $top : 0.0;
		return array(
			'scores'   => $scores,
			'reliable' => $top >= 0.15 && $margin >= 0.05,
		);
	}

	/**
	 * A closure ready for Detector::__construct(), optionally carrying site-trained profiles.
	 *
	 * @param callable():array<string,array{letters:int,trigrams:array<string,float>}>|null $profiles
	 * @return \Closure(string):array{scores:array<string,float>,reliable:bool}
	 */
	public static function callable( ?callable $profiles = null ): \Closure {
		return static fn( string $text ): array => self::score( $text, null !== $profiles ? $profiles() : array() );
	}

	/** Whether a language code (base code) is covered by the built-in compact profiles. */
	public static function covers( string $code ): bool {
		self::load();
		$base = Families::base( $code );
		return isset( self::$known_langs[ $base ] ) || in_array( $base, self::SINGLE_SCRIPT, true );
	}

	/**
	 * Extract unique words, boundary 3/4-grams, and non-ASCII character markers from a chunk.
	 *
	 * @return array<string,true>
	 */
	public static function extract( string $text ): array {
		$lower = mb_strtolower( $text, 'UTF-8' );
		$out   = array();
		if ( str_contains( $lower, '¿' ) || str_contains( $lower, '¡' ) ) {
			$out['!¡¿'] = true;
		}
		if ( ! preg_match_all( '/[\p{L}]+(?:[\x{00B7}\'\x{2019}][\p{L}]+)*/u', $lower, $matches ) ) {
			return $out;
		}
		foreach ( $matches[0] as $word ) {
			$chars = mb_str_split( $word, 1, 'UTF-8' );
			$len   = count( $chars );
			if ( 0 === $len ) {
				continue;
			}
			if ( $len <= 6 ) {
				$out[ '=' . $word ] = true;
			}
			$padded = array_merge( array( ' ' ), $chars, array( ' ' ) );
			$plen   = $len + 2;
			for ( $i = 0; $i <= $plen - 3; $i++ ) {
				$out[ $padded[ $i ] . $padded[ $i + 1 ] . $padded[ $i + 2 ] ] = true;
			}
			for ( $i = 0; $i <= $plen - 4; $i++ ) {
				$out[ $padded[ $i ] . $padded[ $i + 1 ] . $padded[ $i + 2 ] . $padded[ $i + 3 ] ] = true;
			}
		}
		return $out;
	}

	/** Fastest path for shared scripts: checks only the 7 scripts NgramEngine handles (Latin first). */
	private static function dominantScript( string $text ): ?string {
		// Fast path: almost all web content is Latin with zero other shared-script letters.
		if ( 0 === preg_match( '/[\p{Cyrillic}\p{Arabic}\p{Hebrew}\p{Devanagari}\p{Bengali}\p{Ethiopic}]/u', $text ) ) {
			return 1 === preg_match( '/\p{Latin}/u', $text ) ? 'Latin' : null;
		}
		$best_script = null;
		$best_count  = 0;
		foreach ( array( 'Latin', 'Cyrillic', 'Arabic', 'Hebrew', 'Devanagari', 'Bengali', 'Ethiopic' ) as $script ) {
			$n = preg_match_all( '/\p{' . $script . '}/u', $text );
			if ( is_int( $n ) && $n > $best_count ) {
				$best_count  = $n;
				$best_script = $script;
			}
		}
		return $best_script;
	}

	/**
	 * Site profiles whose base code is not already covered by the built-in catalog.
	 *
	 * @param array<string,array{letters:int,trigrams:array<string,float>}> $site_profiles
	 * @return array<string,array{letters:int,trigrams:array<string,float>}>
	 */
	private static function extraProfiles( array $site_profiles ): array {
		if ( array() === $site_profiles ) {
			return array();
		}
		$extra = array();
		foreach ( $site_profiles as $code => $profile ) {
			if ( ! self::covers( (string) $code ) ) {
				$extra[ (string) $code ] = $profile;
			}
		}
		return $extra;
	}

	/**
	 * Load and memoize the compact profile table from profiles.json (once per process).
	 *
	 * @return array{langs:list<string>,buckets:array<string,list<int>>,f:array<string,list<int>>}
	 */
	private static function load(): array {
		if ( null !== self::$data ) {
			return self::$data;
		}
		$raw = file_get_contents( __DIR__ . '/profiles.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local read-only profile data, edge-portable without WordPress.
		if ( false === $raw ) {
			throw new \RuntimeException( 'ZeroLingua Detect profiles.json missing or unreadable.' );
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['langs'], $decoded['buckets'], $decoded['f'] ) ) {
			throw new \RuntimeException( 'ZeroLingua Detect profiles.json is invalid.' );
		}
		self::$data        = $decoded;
		self::$known_langs = array_fill_keys( $decoded['langs'], true );
		self::$bucket_set  = array();
		foreach ( $decoded['buckets'] as $bucket => $indices ) {
			self::$bucket_set[ (string) $bucket ] = array_fill_keys( array_map( 'intval', (array) $indices ), true );
		}
		return self::$data;
	}
}
