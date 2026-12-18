<?php
/**
 * The cursor, keyset and opaque (L953, point 9). Keyset: a verb removes what it touches from the set, so an
 * offset would skip; the cursor holds the last unit visited.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Selector;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a SelectorError message travels as JSON in a 400 WP_Error, never as HTML.

final class Cursor {

	/**
	 * @param array<int,int|string> $key   the last unit visited: [kind rank, id] (or [lang index, hash])
	 * @param string                $undo  the run's undo token, '' when the verb has none
	 * @param int                   $spent strings this run has already sent to the engine
	 */
	public function __construct(
		public readonly array $key,
		public readonly string $undo = '',
		public readonly int $spent = 0
	) {}

	public function encode( string $fingerprint, string $secret ): string {
		$body = self::b64( (string) json_encode( array( 'f' => $fingerprint, 'k' => $this->key, 'u' => $this->undo, 'n' => $this->spent ) ) );
		return $body . '.' . self::sign( $body, $secret );
	}

	/** @throws SelectorError zl_selector_cursor_invalid when unreadable, tampered or another run's. */
	public static function decode( string $cursor, string $fingerprint, string $secret ): self {
		$parts = explode( '.', $cursor );
		if ( 2 !== count( $parts ) || ! hash_equals( self::sign( $parts[0], $secret ), $parts[1] ) ) {
			throw new SelectorError( 'zl_selector_cursor_invalid', __( 'This cursor cannot be read — start the action again.', 'zero-lingua' ) );
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true );
		if ( ! is_array( $data ) || ! is_array( $data['k'] ?? null ) || ( $data['f'] ?? '' ) !== $fingerprint ) {
			throw new SelectorError( 'zl_selector_cursor_invalid', __( 'This cursor belongs to another set or another action — start the action again.', 'zero-lingua' ) );
		}
		return new self( array_values( $data['k'] ), (string) ( $data['u'] ?? '' ), max( 0, (int) ( $data['n'] ?? 0 ) ) );
	}

	/**
	 * Does `$key` sort after `$after`? Element by element: ints numerically, strings
	 * bytewise — the order Units reads each scope in.
	 *
	 * @param array<int,int|string>      $key
	 * @param array<int,int|string>|null $after null = the start of the set
	 */
	public static function after( array $key, ?array $after ): bool {
		if ( null === $after ) {
			return true;
		}
		foreach ( $key as $i => $part ) {
			$other = $after[ $i ] ?? null;
			if ( null === $other ) {
				return true;
			}
			$cmp = ( is_int( $part ) && is_int( $other ) ) ? ( $part <=> $other ) : strcmp( (string) $part, (string) $other );
			if ( 0 !== $cmp ) {
				return $cmp > 0;
			}
		}
		return false;
	}

	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	private static function sign( string $body, string $secret ): string {
		return substr( hash_hmac( 'sha256', $body, $secret ), 0, 24 );
	}
}
