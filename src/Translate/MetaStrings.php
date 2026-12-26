<?php
/**
 * What a raw meta blob contributes, and what each string is called, for posts and terms alike.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Frontend\DynamicFields;

final class MetaStrings {

	/**
	 * Every translatable string a meta blob holds, as hash => {path, skeleton}: the panel wants the
	 * path, a collector the skeleton, and one walk keeps them from disagreeing.
	 *
	 * @param array<string,mixed> $meta the shape get_post_meta( $id ) / get_term_meta( $id ) returns
	 * @return array<string,array{path:string,skeleton:string}>
	 */
	public static function from( array $meta, Extractor $extractor ): array {
		$out = array();
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( '' === $key || str_starts_with( $key, '_' ) || DynamicFields::isNoTextMeta( 'meta', $key ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				self::walk( is_string( $value ) ? maybe_unserialize( $value ) : $value, $key, $extractor, $out );
			}
		}
		return $out;
	}

	/**
	 * Every path each hash is read from, in reading order: the slot axis needs every place («Bagger» in
	 * `singular_name` and `plural_name`). It is from() asked per top-level key, so the two cannot disagree.
	 *
	 * @param array<string,mixed> $meta the shape get_post_meta( $id ) / get_term_meta( $id ) returns
	 * @return array<string,string[]>
	 */
	public static function slots( array $meta, Extractor $extractor ): array {
		$out = array();
		foreach ( $meta as $key => $values ) {
			foreach ( self::from( array( (string) $key => $values ), $extractor ) as $hash => $found ) {
				$hash = (string) $hash;
				$path = (string) $found['path'];
				if ( ! isset( $out[ $hash ] ) ) {
					$out[ $hash ] = array();
				}
				if ( ! in_array( $path, $out[ $hash ], true ) ) {
					$out[ $hash ][] = $path;
				}
			}
		}
		return $out;
	}

	/**
	 * One value, however nested, into hash => path.
	 *
	 * @param mixed                                              $value
	 * @param array<string,array{path:string,skeleton:string}>   $out
	 */
	private static function walk( $value, string $path, Extractor $extractor, array &$out ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $inner ) {
				if ( is_string( $key ) && str_starts_with( $key, '_' ) ) {
					continue;
				}
				self::walk( $inner, $path . '.' . $key, $extractor, $out );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}
		if ( ! (bool) Hooks::filter( 'zero_lingua/translatable_field', true, $path, $value, 'meta' ) ) {
			return;
		}
		$unit = $extractor->unit( $value );
		if ( $unit && ! isset( $out[ (string) $unit['hash'] ] ) ) {
			$out[ (string) $unit['hash'] ] = array(
				'path'     => $path,
				'skeleton' => (string) $unit['skeleton'],
			);
		}
	}
}
