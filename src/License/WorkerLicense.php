<?php
/**
 * Client for our own licence server (deploy/updates-worker/licenses.js), the 1.0 way of selling. Built by
 * License only while ZERO_LINGUA_LICENSE_WORKER names the server; off, nothing loads.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\License;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Security\Secret;

final class WorkerLicense {

	private string $pubkey;

	public function __construct( private readonly string $url ) {
		$pub          = defined( 'ZERO_LINGUA_LICENSE_PUBKEY' ) ? (string) constant( 'ZERO_LINGUA_LICENSE_PUBKEY' ) : '';
		$filtered     = Hooks::filter( 'zero_lingua/license_pubkey', $pub );
		$this->pubkey = trim( is_scalar( $filtered ) ? (string) $filtered : '' );
	}

	/** Without a key to verify with, no answer can be trusted: licensing reads as unconfigured. */
	public function ready(): bool {
		return '' !== $this->pubkey && function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	/**
	 * License::activate() here. A key this site stored for another URL (a clone, a move) is released
	 * there first, as the SureCart path does, so the one activation follows the site.
	 *
	 * @param array<string,mixed>                 $stored The licence option as it is.
	 * @param callable(array<string,mixed>): void $store  Writes the licence option.
	 * @return array{success:bool,status?:string,message?:string}
	 */
	public function activate( string $key, array $stored, string $stored_key, callable $store ): array {
		$site       = HomeUrl::identity();
		$prev_site  = is_scalar( $stored['site'] ?? null ) ? (string) $stored['site'] : '';
		$moved_from = '';
		if ( '' !== $prev_site && $prev_site !== $site && $stored_key === $key ) {
			$rel = $this->ask( 'release', $key, $prev_site );
			if ( is_array( $rel ) && 'released' === ( is_scalar( $rel['status'] ?? null ) ? (string) $rel['status'] : '' ) ) {
				$moved_from = $prev_site;
				$store( array() );
			}
		}
		$res    = $this->ask( 'activate', $key, $site );
		$status = null === $res ? null : ( is_scalar( $res['status'] ?? null ) ? (string) $res['status'] : '' );
		$fail   = match ( $status ) {
			'active'  => '',
			null      => __( 'Unexpected license server response.', 'zero-lingua' ),
			'taken'   => $this->takenMessage( $res ),
			'revoked' => __( 'That license is not active.', 'zero-lingua' ),
			default   => __( 'That license key was not found.', 'zero-lingua' ),
		};
		if ( '' !== $fail ) {
			return array( 'success' => false, 'message' => $fail );
		}
		$store( array( 'key' => Secret::encrypt( $key ), 'site' => $site, 'status' => 'active', 'expires' => '', 'confirmed_at' => time() ) );
		if ( '' === $moved_from ) {
			return array( 'success' => true, 'status' => 'active' );
		}
		/* translators: %s: URL of the site that previously held this license's seat. */
		return array( 'success' => true, 'status' => 'active', 'message' => sprintf( __( 'License activated — its seat moved here from %s.', 'zero-lingua' ), $moved_from ) );
	}

	/** 'active' or 'invalid' for this site; null when there is no answer to trust. */
	public function validate( string $key ): ?string {
		$data = $this->ask( 'validate', $key, HomeUrl::identity() );
		return null === $data ? null : ( 'active' === ( is_scalar( $data['status'] ?? null ) ? (string) $data['status'] : '' ) ? 'active' : 'invalid' );
	}

	/** Frees the activation of $site. Nothing to free (no key, no site) is a success. */
	public function release( string $key, string $site ): bool {
		return '' === $key || '' === $site || null !== $this->ask( 'release', $key, $site );
	}

	/** @param array<string,mixed> $res */
	private function takenMessage( array $res ): string {
		$max = is_numeric( $res['max_sites'] ?? null ) ? (int) $res['max_sites'] : 0;
		if ( $max > 1 ) {
			/* translators: %d: number of sites this license may be activated on. */
			return sprintf( __( 'This license is already active on all %d of its sites. Deactivate one of them first, or buy another license.', 'zero-lingua' ), $max );
		}
		$held = trim( is_scalar( $res['held_by'] ?? null ) ? (string) $res['held_by'] : '' );
		if ( '' !== $held ) {
			/* translators: %s: site where this one-site license is currently active. */
			return sprintf( __( 'This license covers one site and is already active on %s. Deactivate it there first, or buy a license for this site.', 'zero-lingua' ), $held );
		}
		return __( 'This license covers one site and is already active on another. Deactivate it there first, or buy a license for this site.', 'zero-lingua' );
	}

	/**
	 * POST /license/{action}; the signed payload, or null (network, HTTP error, bad signature, wrong nonce).
	 *
	 * @return array<string,mixed>|null
	 */
	private function ask( string $action, string $key, string $site ): ?array {
		if ( ! $this->ready() ) {
			return null;
		}
		$nonce    = bin2hex( random_bytes( 16 ) );
		$response = wp_remote_request(
			$this->url . '/license/' . $action,
			array(
				'method'      => 'POST',
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'        => (string) wp_json_encode( array( 'key' => $key, 'site' => $site, 'nonce' => $nonce ) ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$payload = is_array( $body ) && is_string( $body['payload'] ?? null ) ? $body['payload'] : '';
		$sig     = base64_decode( is_array( $body ) ? (string) ( $body['signature'] ?? '' ) : '', true );
		$pub     = base64_decode( $this->pubkey, true );
		if ( '' === $payload || false === $sig || false === $pub
			|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub )
			|| ! sodium_crypto_sign_verify_detached( $sig, $payload, $pub ) ) {
			error_log( '[ZeroLingua] The licence server answered without a valid signature; the answer was ignored.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}
		$data = json_decode( $payload, true );
		return is_array( $data ) && ( $data['nonce'] ?? '' ) === $nonce ? $data : null;
	}
}
