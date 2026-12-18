<?php
/**
 * Does the row still hold the text a person was shown? The rule /approve-string and /save-translations share
 * (L25339): a write the panel bases on what it painted is refused when somebody rewrote the row since.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Translate;

use ZeroLingua\Store\TranslationMemory;

final class SeenText {

	/**
	 * `bound`: the stored text when it still holds `$seen` (an approval binds to those bytes);
	 * `changed`: what the panel would show now when it does not; both null when there is nothing
	 * to protect (no row, empty, or approved unless `$approved_too`). Line endings are forgiven, and
	 * moved inline tags are compared as the panel was sent them (`$in_order`).
	 *
	 * @param array{text:string,review:string}|null $row
	 * @param callable():?string                    $in_order
	 * @return array{bound:?string,changed:?string}
	 */
	public static function check( ?array $row, string $seen, callable $in_order, bool $approved_too = false ): array {
		if ( null === $row || '' === $row['text'] || ( ! $approved_too && TranslationMemory::REVIEW_APPROVED === $row['review'] ) ) {
			return array( 'bound' => null, 'changed' => null );
		}
		$shown = $row['text'];
		if ( ! self::same( $seen, $shown ) ) {
			$shown = $in_order() ?? $shown;
		}
		return self::same( $seen, $shown )
			? array( 'bound' => $row['text'], 'changed' => null )
			: array( 'bound' => null, 'changed' => $shown );
	}

	/** The refusal a client paints the card again from: 409 with the text the row holds now. */
	public static function changedError( string $now ): \WP_Error {
		return new \WP_Error(
			'zl_approve_changed',
			__( 'This translation changed since you opened it. Read the new text, then approve it again.', 'zero-lingua' ),
			array(
				'status' => 409,
				'text'   => $now,
			)
		);
	}

	private static function same( string $a, string $b ): bool {
		return str_replace( array( "\r\n", "\r" ), "\n", $a ) === str_replace( array( "\r\n", "\r" ), "\n", $b );
	}
}
