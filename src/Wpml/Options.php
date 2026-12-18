<?php
/**
 * What WPML translated in an option, as paths for Frontend\OptionTexts (the `options` step).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Wpml;

use ZeroLingua\Frontend\OptionTexts;

final class Options {

	/** Options another part of this plugin serves already: their texts are not listed again. */
	private const SERVED_ELSEWHERE = '/^(?:blogname|blogdescription|woocommerce_[a-z0-9_\-]+_settings|woocommerce_price_[a-z_]+)$/';

	/** Whether another part of this plugin serves this option (Woo\SettingsText, SiteStrings, PriceFormat). */
	public static function servedElsewhere( string $option ): bool {
		return 1 === preg_match( self::SERVED_ELSEWHERE, $option );
	}

	/**
	 * One multilingual option's copies, read against the option. Pure.
	 *
	 * @param mixed                   $value   the option
	 * @param array<string,mixed>     $copies  language => WPML's copy
	 * @param callable(string):bool   $is_text whether a value is text this plugin translates (Extractor::unit())
	 * @param callable(string):bool   $is_url  whether a value is an address on this site
	 * @return array{paths:array<string,string>,texts:list<array{path:string,lang:string,source:string,text:string}>,by_hand:list<string>}
	 */
	public static function read( string $option, $value, array $copies, callable $is_text, callable $is_url ): array {
		$out = array(
			'paths'   => array(),
			'texts'   => array(),
			'by_hand' => array(),
		);
		foreach ( $copies as $lang => $copy ) {
			foreach ( self::leaves( $copy ) as $path => $translated ) {
				$path   = (string) $path; // a key of digits comes back an int
				$keys   = OptionTexts::keys( $path );
				$source = OptionTexts::dig( $value, $keys );
				if ( $source === $translated ) {
					continue;
				}
				$where = $option . ( '' === $path ? '' : '[' . str_replace( OptionTexts::SEPARATOR, '][', $path ) . ']' ) . ' ' . $lang;
				$listy = array() !== array_filter( $keys, static fn( string $k ): bool => ctype_digit( $k ) );
				if ( $listy || ! is_string( $source ) || ! is_string( $translated ) || '' === trim( $source ) ) {
					$out['by_hand'][] = $where . ': ' . self::shown( $source ) . ' → ' . self::shown( $translated );
					continue;
				}
				if ( $is_url( $source ) ) {
					$out['paths'][ $path ] = OptionTexts::URL;
					continue;
				}
				if ( ! $is_text( $source ) || '' === trim( $translated ) ) {
					$out['by_hand'][] = $where . ': ' . self::shown( $source ) . ' → ' . self::shown( $translated );
					continue;
				}
				$out['paths'][ $path ] = OptionTexts::TEXT;
				$out['texts'][]        = array(
					'path'   => $path,
					'lang'   => (string) $lang,
					'source' => $source,
					'text'   => $translated,
				);
			}
		}
		ksort( $out['paths'] );
		return $out;
	}

	/**
	 * One lowercase token — a slug, an enum value, a key (`full`, `show_on_front-2`): what an
	 * option holds for its code to read, never a text to translate, though it has letters. Pure.
	 */
	public static function isToken( string $value ): bool {
		return 1 === preg_match( '/^[a-z0-9_\-]+$/', trim( $value ) );
	}

	/** Whether a value is an address of this site: absolute on its host, or root-relative. Pure. */
	public static function isAddress( string $value, string $home ): bool {
		$value = trim( $value );
		if ( '' === $value || str_contains( $value, ' ' ) ) {
			return false;
		}
		if ( 1 === preg_match( '#^/(?!/)#', $value ) ) {
			return true;
		}
		$host = (string) wp_parse_url( $home, PHP_URL_HOST );
		$at   = (string) wp_parse_url( $value, PHP_URL_HOST );
		return '' !== $host && 0 === strcasecmp( $host, $at ) && 1 === preg_match( '#^https?://#i', $value );
	}

	/**
	 * Every scalar of a value, path => value; '' for a value that is one scalar.
	 *
	 * @param mixed $value
	 * @return array<string,mixed>
	 */
	private static function leaves( $value, string $path = '' ): array {
		if ( ! is_array( $value ) ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $inner ) {
			$out += self::leaves( $inner, '' === $path ? (string) $key : $path . OptionTexts::SEPARATOR . $key );
		}
		return $out;
	}

	/** @param mixed $value */
	private static function shown( $value ): string {
		if ( null === $value ) {
			return '(none)';
		}
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		return mb_substr( $text, 0, 40 );
	}
}
