<?php
/**
 * A request value as TEXT: '' for anything that is not a scalar (for a list, the members that are).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Core;

final class RequestText {

	/**
	 * A REST request param as text.
	 *
	 * @param \WP_REST_Request $request Anything with get_param().
	 */
	public static function param( $request, string $key ): string {
		return self::text( $request->get_param( $key ) );
	}

	/** A slot's name as it is stored: whoever asks the permission reads the name the write will use, never the raw one. */
	public static function slot( mixed $value ): string {
		return sanitize_text_field( self::text( $value ) );
	}

	/**
	 * A REST request param that is a LIST, as the text members of it: a member that is
	 * itself an array (`hashes[0][]=x` passes an untyped-items `array` arg) is dropped.
	 *
	 * @param \WP_REST_Request $request Anything with get_param().
	 * @return string[]
	 */
	public static function params( $request, string $key ): array {
		$out = array();
		foreach ( (array) $request->get_param( $key ) as $member ) {
			if ( is_scalar( $member ) ) {
				$out[] = (string) $member;
			}
		}
		return $out;
	}

	/** A query-string value (`$_GET`) as text, unslashed. */
	public static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- returns raw text; every caller sanitizes or validates it against a fixed shape.
		return wp_unslash( self::text( $_GET[ $key ] ?? null ) );
	}

	/**
	 * @param mixed $value
	 */
	public static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
