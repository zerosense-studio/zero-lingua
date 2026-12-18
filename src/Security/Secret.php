<?php
/**
 * Symmetric encryption for stored secrets (API keys). Uses libsodium with a key derived from the site's auth
 * salt.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\Security;

final class Secret {

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
			return 'v1:' . base64_encode( $nonce . $cipher );
		}
		// Fail closed: without libsodium never persist a reversible base64 "secret".
		// The caller stores the empty result; such a host must supply the key via a
		// ZERO_LINGUA_*_API_KEY constant (see AiSettings). decrypt() still reads `b64:`.
		return '';
	}

	public static function decrypt( string $stored ): string {
		return self::open( $stored );
	}

	/**
	 * The key is derived LAZILY, only on the sodium path: decrypt('') and the
	 * b64:/malformed branches must never touch wp_salt() — the unit suite runs
	 * them without WordPress loaded, and that laziness is load-bearing there.
	 */
	private static function open( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}
		if ( str_starts_with( $stored, 'v1:' ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$raw    = base64_decode( substr( $stored, 3 ), true );
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
			return false === $plain ? '' : $plain;
		}
		if ( str_starts_with( $stored, 'b64:' ) ) {
			return (string) base64_decode( substr( $stored, 4 ), true );
		}
		return '';
	}

	private static function key(): string {
		// The domain tag is CRYPTOGRAPHIC MATERIAL: changing it orphans every stored
		// secret unless a re-encryption migration ships with it (see Upgrader).
		return hash( 'sha256', wp_salt( 'auth' ) . '|zero_lingua', true ); // 32 raw bytes.
	}
}
