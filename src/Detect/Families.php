<?php
/**
 * Languages a detector confuses, and the codes one name hides (docs/LANGUAGE-DETECT-DESIGN.md §1).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Detect;

final class Families {

	/** Groups whose members are close enough that n-grams alone do not settle them. */
	private const CLOSE = array(
		array( 'es', 'ca', 'gl', 'pt' ),
		array( 'no', 'nb', 'nn', 'da', 'sv' ),
		array( 'sr', 'hr', 'bs' ),
		array( 'ms', 'id' ),
		array( 'cs', 'sk' ),
		array( 'ru', 'uk', 'be' ),
		array( 'nl', 'af' ),
	);

	/** Detected base code => equivalent codes a site may have enabled. */
	private const EQUIVALENT = array(
		'ms' => array( 'id' ),
		'id' => array( 'ms' ),
		'no' => array( 'nb', 'nn' ),
		'sr' => array( 'bs' ),
		'pt' => array( 'pt-br' ),
	);

	public static function closePair( string $a, string $b ): bool {
		if ( '' === $a || '' === $b || $a === $b ) {
			return false;
		}
		$a = self::base( $a );
		$b = self::base( $b );
		foreach ( self::CLOSE as $group ) {
			if ( in_array( $a, $group, true ) && in_array( $b, $group, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The site's own code for what the detector answered, among its enabled languages; null
	 * when the site has none of them.
	 *
	 * @param list<string> $enabled
	 */
	public static function onSite( string $detected, array $enabled ): ?string {
		foreach ( $enabled as $code ) {
			if ( $code === $detected || self::base( $code ) === $detected ) {
				return $code;
			}
		}
		foreach ( self::EQUIVALENT[ $detected ] ?? array() as $code ) {
			foreach ( $enabled as $site_code ) {
				if ( $site_code === $code || self::base( $site_code ) === $code ) {
					return $site_code;
				}
			}
		}
		return null;
	}

	/** `es_MX` / `pt-br` → `es` / `pt`. */
	public static function base( string $code ): string {
		$parts = preg_split( '/[-_]/', $code );
		return strtolower( is_array( $parts ) ? (string) ( $parts[0] ?? '' ) : $code );
	}
}
