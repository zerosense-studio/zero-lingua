<?php
/**
 * Resolves a language to a bundled SVG flag (flag-icons set), including subdivisions like Catalonia (es-ct)
 * that have no emoji. Works on every OS, unlike emoji country flags (which don't render on Windows).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Lang;

use ZeroLingua\Core\Hooks;

final class Flag {

	/** Subdivision codes whose flag comes from the language code, never the parent country in the locale (e.g. gl_ES → es-ga). */
	private const SUBDIVISIONS = array(
		'ca' => 'es-ct',
		'eu' => 'es-pv',
		'gl' => 'es-ga',
	);

	/** Language code → default flag region when the locale names no region (or no bundled SVG exists for it). */
	private const MAP = array(
		'en'    => 'gb',
		'pt-br' => 'br',
		'zh'    => 'cn',
		'ja'    => 'jp',
		'ko'    => 'kr',
		'el'    => 'gr',
		'sv'    => 'se',
		'da'    => 'dk',
		'he'    => 'il',
		'ar'    => 'sa',
		'uk'    => 'ua',
	);

	public static function region( string $code, string $locale = '' ): string {
		$code = strtolower( $code );
		if ( isset( self::SUBDIVISIONS[ $code ] ) ) {
			return self::SUBDIVISIONS[ $code ];
		}
		if ( '' !== $locale && preg_match( '/_([A-Za-z]{2})$/', $locale, $m ) ) {
			$reg = strtolower( $m[1] );
			if ( is_file( dirname( __DIR__, 2 ) . '/assets/flags/' . $reg . '.svg' ) ) {
				return $reg;
			}
		}
		if ( isset( self::MAP[ $code ] ) ) {
			return self::MAP[ $code ];
		}
		return $code;
	}

	/**
	 * Full region/country name for display (the panel's "English · United Kingdom" subtitle), translatable,
	 * falling back to the upper-cased code.
	 */
	public static function regionName( string $code, string $locale = '' ): string {
		// The locale's own suffix wins here, unlike region(): MAP gives `en` the British
		// flag, but `en_US` must read «United States», and the locale selector tells
		// `en_*` regions apart.
		$region = '';
		if ( '' !== $locale && preg_match( '/_([A-Za-z]{2})$/', $locale, $m ) ) {
			$region = strtolower( $m[1] );
		}
		if ( '' === $region ) {
			$region = self::region( $code, $locale );
		}
		return match ( $region ) {
			'gb'    => __( 'United Kingdom', 'zero-lingua' ),
			'us'    => __( 'United States', 'zero-lingua' ),
			'es'    => __( 'Spain', 'zero-lingua' ),
			'es-ct' => __( 'Catalonia', 'zero-lingua' ),
			'es-pv' => __( 'Basque Country', 'zero-lingua' ),
			'es-ga' => __( 'Galicia', 'zero-lingua' ),
			'fr'    => __( 'France', 'zero-lingua' ),
			'de'    => __( 'Germany', 'zero-lingua' ),
			'it'    => __( 'Italy', 'zero-lingua' ),
			'pt'    => __( 'Portugal', 'zero-lingua' ),
			'br'    => __( 'Brazil', 'zero-lingua' ),
			'nl'    => __( 'Netherlands', 'zero-lingua' ),
			'pl'    => __( 'Poland', 'zero-lingua' ),
			'ru'    => __( 'Russia', 'zero-lingua' ),
			'se'    => __( 'Sweden', 'zero-lingua' ),
			'dk'    => __( 'Denmark', 'zero-lingua' ),
			'no'    => __( 'Norway', 'zero-lingua' ),
			'fi'    => __( 'Finland', 'zero-lingua' ),
			'gr'    => __( 'Greece', 'zero-lingua' ),
			'tr'    => __( 'Türkiye', 'zero-lingua' ),
			'sa'    => __( 'Saudi Arabia', 'zero-lingua' ),
			'il'    => __( 'Israel', 'zero-lingua' ),
			'cn'    => __( 'China', 'zero-lingua' ),
			'jp'    => __( 'Japan', 'zero-lingua' ),
			'kr'    => __( 'South Korea', 'zero-lingua' ),
			'ua'    => __( 'Ukraine', 'zero-lingua' ),
			default => strtoupper( $region ),
		};
	}

	/** Flag URL. A URL/path override (from the registry's flag field) wins; an emoji override is ignored so we fall back to the bundled SVG. */
	public static function url( string $code, string $locale = '', string $override = '' ): string {
		if ( '' !== $override && ( str_starts_with( $override, 'http' ) || str_starts_with( $override, '/' ) ) ) {
			return $override;
		}
		$region = self::region( $code, $locale );
		$url    = is_file( ZERO_LINGUA_DIR . 'assets/flags/' . $region . '.svg' )
			? ZERO_LINGUA_URL . 'assets/flags/' . $region . '.svg'
			: '';

		/** Filter the flag URL (e.g. to self-host or override per language). */
		$filtered = Hooks::filter( 'zero_lingua/flag_url', $url, $code, $locale );
		return is_scalar( $filtered ) ? (string) $filtered : '';
	}
}
