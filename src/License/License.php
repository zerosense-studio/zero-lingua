<?php
/**
 * License client for the paid tier (AI generation), straight to SureCart's public licensing API with a
 * shippable public token (`ZERO_LINGUA_SURECART_TOKEN`; empty = locked).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\License;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Security\Secret;

final class License {

	private const OPTION        = Persisted::LICENSE;        // { key:<encrypted>, activation, site, status, expires, confirmed_at }
	private const CACHE         = Persisted::LICENSE_STATE;   // transient: { url, state } — status bound to the site it was validated for
	private const TTL           = 12 * HOUR_IN_SECONDS;
	private const OUTAGE_TTL    = HOUR_IN_SECONDS;
	private const OFFLINE_GRACE = 14 * DAY_IN_SECONDS;

	/** The background revalidation knownStatus() arms on a cache miss. */
	public const EVENT = Persisted::LICENSE_REVALIDATE;

	public function register(): void {
		add_action( self::EVENT, array( $this, 'revalidate' ) );
	}

	/** SureCart API base. Overridable (test mode) via constant/filter. */
	public function server(): string {
		$url = defined( 'ZERO_LINGUA_LICENSE_SERVER' ) ? (string) constant( 'ZERO_LINGUA_LICENSE_SERVER' ) : 'https://api.surecart.com';
		return rtrim( self::str( Hooks::filter( 'zero_lingua/license_server', $url ) ), '/' );
	}

	/** SureCart public token (pt_…). Empty = unconfigured = AI locked (fail-closed). */
	public function token(): string {
		$t = defined( 'ZERO_LINGUA_SURECART_TOKEN' ) ? (string) constant( 'ZERO_LINGUA_SURECART_TOKEN' ) : '';
		return self::str( Hooks::filter( 'zero_lingua/surecart_token', $t ) );
	}

	/** The decrypted license key, or '' if none stored. */
	public function key(): string {
		return Secret::decrypt( self::str( $this->all()['key'] ?? '' ) );
	}

	public function hasKey(): bool {
		return '' !== $this->key();
	}

	/** Configured once the build carries a SureCart public token. */
	public function isConfigured(): bool {
		$worker = $this->worker();
		return null !== $worker ? $worker->ready() : '' !== $this->token();
	}

	/** Configured Worker base URL, or '' when using SureCart. */
	public function workerUrl(): string {
		$url = defined( 'ZERO_LINGUA_LICENSE_WORKER' ) ? (string) constant( 'ZERO_LINGUA_LICENSE_WORKER' ) : '';
		return rtrim( trim( self::str( Hooks::filter( 'zero_lingua/license_worker', $url ) ) ), '/' );
	}

	/** Whether $url targets the configured license server (SureCart or our Worker). */
	public function ownsEndpoint( string $url ): bool {
		$w = $this->workerUrl();
		$s = $this->server();
		return str_contains( $url, 'surecart.com' ) || ( '' !== $s && str_starts_with( $url, $s . '/' ) ) || ( '' !== $w && str_starts_with( $url, $w . '/' ) );
	}

	/** Our own licence server when its switch is on, else null (SureCart). */
	private function worker(): ?WorkerLicense {
		$url = $this->workerUrl();
		return '' === $url ? null : new WorkerLicense( $url );
	}

	/** True only for a confirmed-active license — the gate Pro/paid features check. */
	public function isActive(): bool {
		return 'active' === $this->status();
	}

	/**
	 * Whether AI generation is unlocked. Fail-closed: locked unless the license is active;
	 * everything else stays usable when locked. bin/build.sh stripped the dev/CI
	 * override from this release build: here the license is the only door.
	 */
	public function unlocked(): bool {
		return $this->unlockedWhen( $this->isActive() );
	}

	/**
	 * unlocked() over knownStatus(): what a page render may ask without waiting on
	 * SureCart. The server-side gates (AiTranslator, the MCP routes) keep unlocked().
	 */
	public function knownUnlocked(): bool {
		return $this->unlockedWhen( 'active' === $this->knownStatus() );
	}

	private function unlockedWhen( bool $active ): bool {
		return $active;
	}

	/**
	 * One of: 'unconfigured' (no token), 'inactive' (no key), 'active', 'expired',
	 * 'invalid'. Cached for self::TTL so normal loads never hit the network.
	 */
	public function status(): string {
		if ( ! $this->isConfigured() ) {
			return 'unconfigured';
		}
		if ( ! $this->hasKey() ) {
			return 'inactive';
		}
		// The cache is bound to the URL it was validated for, so a cloned database does
		// not inherit unlocked AI. HomeUrl::identity(), not home_url(): status() runs in
		// the builder on translated pages, where home_url varies.
		$cached = $this->cachedState();
		if ( null !== $cached ) {
			return $cached;
		}
		[ $state, $confirmed ] = $this->remoteValidate();
		set_transient( self::CACHE, array( 'url' => HomeUrl::identity(), 'state' => $state ), $confirmed ? self::TTL : self::OUTAGE_TTL );
		return $state;
	}

	/**
	 * status() without SureCart, for a page render: the cached state while it is this site's, else the last
	 * confirmed state, arming one background revalidation (self::EVENT).
	 */
	public function knownStatus(): string {
		if ( ! $this->isConfigured() ) {
			return 'unconfigured';
		}
		if ( ! $this->hasKey() ) {
			return 'inactive';
		}
		$cached = $this->cachedState();
		if ( null !== $cached ) {
			return $cached;
		}
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time(), self::EVENT );
		}
		return $this->lastKnownStatus();
	}

	/** The event knownStatus() arms: status() in a request nobody is waiting on, which fills the cache. */
	public function revalidate(): void {
		$this->status();
	}

	/** The cached state, when the cache is this site's; null on a miss. */
	private function cachedState(): ?string {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && HomeUrl::identity() === ( $cached['url'] ?? '' )
			&& is_string( $cached['state'] ?? null ) && '' !== $cached['state'] ) {
			return $cached['state'];
		}
		return null;
	}

	/** Expiry date string SureCart returned (may be '' for a lifetime license). */
	public function expires(): string {
		return self::str( $this->all()['expires'] ?? '' );
	}

	/**
	 * Resolve the key to a SureCart license, claim a seat (create an activation), and persist on success.
	 *
	 * @return array{success:bool,status?:string,message?:string}
	 */
	public function activate( string $key ): array {
		$key = trim( $key );
		if ( '' === $key ) {
			return array( 'success' => false, 'message' => __( 'Enter a license key.', 'zero-lingua' ) );
		}
		if ( null !== $this->worker() ) {
			$all       = $this->all();
			$prev      = '' !== self::str( $all['site'] ?? '' ) ? $all : $this->rawAll();
			$prev_key  = Secret::decrypt( self::str( $prev['key'] ?? '' ) );
			$prev_site = self::str( $prev['site'] ?? '' );
			$res       = $this->worker()->activate( $key, $prev, $prev_key, fn( array $data ) => $this->store( $data ) );
			if ( ! empty( $res['success'] ) && '' !== $prev_key && $prev_key !== $key && '' !== $prev_site ) {
				$this->worker()->release( $prev_key, $prev_site );
			}
			return $res;
		}

		$license = $this->api( 'GET', 'v1/public/licenses/' . rawurlencode( $key ) );
		if ( ! $license['ok'] ) {
			$msg = '' !== $license['message'] ? $license['message'] : __( 'That license key was not found.', 'zero-lingua' );
			return array( 'success' => false, 'message' => $msg );
		}
		// SureCart's `status` means «in use», not «entitled»: an unactivated license reads
		// 'inactive', so only terminal states are refused (mapStatus() would merge them).
		// An unknown status passes: the activation POST fails for a dead license anyway.
		// 'inactive' is safe because SureCart creates no license before payment.
		$sc_status = strtolower( trim( self::str( $license['data']['status'] ?? '' ) ) );
		if ( in_array( $sc_status, array( 'revoked', 'expired', 'canceled', 'cancelled' ), true ) ) {
			return array( 'success' => false, 'message' => __( 'That license is not active.', 'zero-lingua' ) );
		}

		// Release a seat this site may already hold (re-activation, or a cloned copy of
		// another site's) so activating never consumes two; a move is announced. Keep local
		// state until SureCart confirms, except on 404 (the seat is already gone).
		$prev       = self::str( $this->all()['activation'] ?? ( $this->rawAll()['activation'] ?? '' ) );
		$moved_from = '';
		if ( '' !== $prev ) {
			$current = $this->api( 'GET', 'v1/public/activations/' . rawurlencode( $prev ) );
			$fp      = self::str( $current['data']['fingerprint'] ?? '' );
			if ( $current['ok'] && '' !== $fp && HomeUrl::identity() !== $fp ) {
				$moved_from = $fp;
			}
			$released = $this->api( 'DELETE', 'v1/public/activations/' . rawurlencode( $prev ) );
			if ( ! $released['ok'] && 404 !== $released['code'] ) {
				$msg = '' !== $released['message'] ? $released['message'] : __( 'Could not release this site’s previous activation.', 'zero-lingua' );
				return array( 'success' => false, 'message' => $msg );
			}
			// A confirmed release means the stored key no longer proves entitlement.
			// Clear it before claiming the replacement seat, so a failed POST cannot
			// leave AI unlocked against a deleted activation.
			$this->store( array() );
		}

		$activation = $this->api(
			'POST',
			'v1/public/activations',
			array(
				'activation' => array(
					'license'     => self::str( $license['data']['id'] ?? '' ),
					// The activation fingerprint. HomeUrl::identity() is home_url() with our own
					// filter parked and every other filter (SSL forcing, domain mapping)
					// honoured, so existing activations keep matching.
					'fingerprint' => HomeUrl::identity(),
					'name'        => (string) get_bloginfo( 'name' ),
				),
			)
		);
		$activation_id = self::str( $activation['data']['id'] ?? '' );
		if ( ! $activation['ok'] || '' === $activation_id ) {
			// Most commonly the activation_limit (seat count) is full — show SureCart's message.
			$msg = '' !== $activation['message'] ? $activation['message'] : __( 'Could not activate this site.', 'zero-lingua' );
			return array( 'success' => false, 'message' => $msg );
		}

		$this->store(
			array(
				'key'          => Secret::encrypt( $key ),
				'activation'   => $activation_id,
				'site'         => HomeUrl::identity(),
				'status'       => 'active',
				'expires'      => self::str( $license['data']['expires_at'] ?? '' ),
				'confirmed_at' => time(),
			)
		);
		$result = array( 'success' => true, 'status' => 'active' );
		if ( '' !== $moved_from ) {
			/* translators: %s: URL of the site that previously held this license's seat. */
			$result['message'] = sprintf( __( 'License activated — its seat moved here from %s.', 'zero-lingua' ), $moved_from );
		}
		return $result;
	}

	/**
	 * Release this site's seat in SureCart and clear the stored key regardless of the response (so a user can
	 * always remove a key locally; an orphaned seat is recoverable from the SureCart dashboard).
	 *
	 * @return array{success:bool,message?:string}
	 */
	public function deactivate(): array {
		$all        = $this->all();
		$cleared    = ! empty( $all['from_network'] ) ? array( 'network_opted_out' => true ) : array();
		if ( null !== $this->worker() ) {
			$ok = $this->worker()->release( $this->key(), self::str( $all['site'] ?? '' ) );
			$this->store( $cleared );
			return array( 'success' => $ok, 'message' => $ok ? '' : __( 'Unexpected license server response.', 'zero-lingua' ) );
		}
		$id  = self::str( $all['activation'] ?? '' );
		$res = array( 'success' => true );
		if ( '' !== $id ) {
			$del = $this->api( 'DELETE', 'v1/public/activations/' . rawurlencode( $id ) );
			$res = array( 'success' => $del['ok'], 'message' => $del['message'] );
		}
		$this->store( $cleared );
		return $res;
	}

	/** Force a fresh server check on the next status() call. */
	public function flush(): void {
		delete_transient( self::CACHE );
	}

	/** @return array{0:string,1:bool} [state, confirmed-by-server] */
	private function remoteValidate(): array {
		$stored = $this->all();
		if ( ! empty( $stored['from_network'] ) && '' === self::str( $stored['site'] ?? '' ) && '' === self::str( $stored['activation'] ?? '' ) ) {
			$claimed = $this->activate( $this->key() );
			if ( ! empty( $claimed['success'] ) ) {
				$raw = $this->rawAll();
				if ( array() !== $raw ) {
					$raw['from_network'] = true;
					update_option( self::OPTION, $raw );
				}
				return array( 'active', true );
			}
			return array( 'invalid', false );
		}
		if ( null !== $this->worker() ) {
			// Unknown, revoked or held by another site is definitive, as a SureCart 404 is.
			$state = $this->worker()->validate( $this->key() );
			if ( null === $state ) {
				return array( $this->lastKnownStatus(), false );
			}
			$this->persistStatus( $state );
			return array( $state, true );
		}
		$stored        = $this->all();
		$activation_id = self::str( $stored['activation'] ?? '' );
		if ( '' === $activation_id ) {
			$this->persistStatus( 'invalid' );
			return array( 'invalid', true );
		}

		$activation = $this->api( 'GET', 'v1/public/activations/' . rawurlencode( $activation_id ) );
		if ( ! $activation['ok'] ) {
			// A missing activation is definitive: this site no longer holds a seat.
			if ( 404 === $activation['code'] ) {
				$this->persistStatus( 'invalid' );
				return array( 'invalid', true );
			}
			return array( $this->lastKnownStatus(), false );
		}

		$res = $this->api( 'GET', 'v1/public/licenses/' . rawurlencode( $this->key() ) );
		if ( ! $res['ok'] ) {
			// 404 is definitive: the license no longer exists (deleted / refunded).
			// Last-known-good must not resurrect it.
			if ( 404 === $res['code'] ) {
				$this->persistStatus( 'invalid' );
				return array( 'invalid', true );
			}
			return array( $this->lastKnownStatus(), false );
		}
		// A valid key is not a seat: confirm the activation is ours for this license.
		// Fingerprint via HomeUrl::identity(): a mismatch persists 'invalid' (durable), so
		// a language-varying home would lock out a paying customer.
		if ( self::str( $activation['data']['id'] ?? '' ) !== $activation_id
			|| self::str( $activation['data']['license'] ?? '' ) !== self::str( $res['data']['id'] ?? '' )
			|| self::str( $activation['data']['fingerprint'] ?? '' ) !== HomeUrl::identity() ) {
			$this->persistStatus( 'invalid' );
			return array( 'invalid', true );
		}
		$state = $this->mapStatus( self::str( $res['data']['status'] ?? '' ) );
		// Persist every confirmed answer so "last known good" tracks reality —
		// otherwise the status stored at activation ('active') would live forever and
		// a later transport error would resurrect a since expired/revoked license.
		$this->persistStatus( $state, self::str( $res['data']['expires_at'] ?? '' ) );
		return array( $state, true );
	}

	/** Keep a confirmed state for this site within OFFLINE_GRACE, never across clones or forever. */
	private function lastKnownStatus(): string {
		$all  = $this->all();
		$last = self::str( $all['status'] ?? '' );
		if ( '' === $last ) {
			return 'invalid';
		}
		$site = self::str( $all['site'] ?? '' );
		if ( '' !== $site && self::normSite( $site ) !== self::normSite( HomeUrl::identity() ) ) {
			return 'invalid';
		}
		if ( 'active' === $last ) {
			$confirmed = is_numeric( $all['confirmed_at'] ?? null ) ? (int) $all['confirmed_at'] : 0;
			if ( $confirmed <= 0 ) {
				// Legacy 0.15.0 rows lack confirmed_at: start the grace clock once without breaking on day one.
				$raw = $this->rawAll();
				if ( '' !== self::str( $raw['key'] ?? '' ) ) {
					$raw['confirmed_at'] = time();
					update_option( self::OPTION, $raw );
				}
			} elseif ( time() - $confirmed > self::OFFLINE_GRACE ) {
				return 'invalid';
			}
		}
		return $last;
	}

	/** host[:port]/path, lower case, no scheme, query or trailing slash — matches the Worker. */
	private static function normSite( string $url ): string {
		$url = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', trim( $url ) );
		$url = (string) preg_replace( '/[?#].*$/', '', $url );
		return strtolower( rtrim( $url, '/' ) );
	}

	/** Stamp the stored license with the latest confirmed status (+ expiry). */
	private function persistStatus( string $status, ?string $expires = null ): void {
		$all = $this->rawAll();
		if ( empty( $all ) || '' === self::str( $all['key'] ?? '' ) ) {
			return; // Nothing stored on this site (deactivated or network-inherited) — nothing to stamp.
		}
		$all['status']       = $status;
		$all['confirmed_at'] = time();
		if ( 'active' === $status ) {
			$all['site'] = HomeUrl::identity();
		}
		if ( null !== $expires ) {
			$all['expires'] = $expires;
		}
		update_option( self::OPTION, $all );
	}

	/** Map SureCart's license status onto ours (the enum is unpublished; assembled from their SDK, API reference and docs). */
	private function mapStatus( string $sc ): string {
		switch ( $sc ) {
			case 'active':
				return 'active';
			case 'expired':
				return 'expired';
			case 'revoked':
			case 'inactive':
			case 'canceled':
			case 'cancelled':
				return 'invalid';
			default:
				if ( '' !== $sc ) {
					error_log( sprintf( '[ZeroLingua] Unrecognised SureCart license status %s — treating the license as invalid. If this is a live customer, map it in License::mapStatus().', wp_json_encode( $sc ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				return 'invalid';
		}
	}

	/**
	 * One HTTP call to SureCart's public API with the bearer (public) token.
	 *
	 * @param array<string,mixed>|null $body JSON-encoded when present.
	 * @return array{ok:bool,code:int,data:array<string,mixed>,message:string}
	 */
	private function api( string $method, string $route, ?array $body = null ): array {
		$miss = array( 'ok' => false, 'code' => 0, 'data' => array(), 'message' => '' );
		if ( ! $this->isConfigured() ) {
			$miss['message'] = __( 'Licensing is not configured.', 'zero-lingua' );
			return $miss;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->token(),
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body );
		}
		$response = wp_remote_request( $this->server() . '/' . $route, $args );
		if ( is_wp_error( $response ) ) {
			$miss['message'] = $response->get_error_message();
			return $miss;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		$ok   = $code >= 200 && $code < 300;
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'data'    => $data,
			'message' => $ok ? '' : $this->errorMessage( $data ),
		);
	}

	/**
	 * Best-effort human message out of a SureCart error body.
	 *
	 * @param array<string,mixed> $data
	 */
	private function errorMessage( array $data ): string {
		// SureCart's useful sentence is in `validation_errors` (an over-limit 422 says
		// «Failed to save activation»): the seat limit gets our own translated wording,
		// with the number from the response.
		$errors   = isset( $data['validation_errors'] ) && is_array( $data['validation_errors'] ) ? $data['validation_errors'] : array();
		$fallback = '';
		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$kind = (string) ( $error['type'] ?? '' ) . '|' . (string) ( $error['code'] ?? '' );
			if ( str_contains( $kind, 'exceeds_activation_limit' ) ) {
				$limit = (int) ( $error['options']['limit'] ?? 0 );
				// One license per site is what this product sells, so a limit of 1 is
				// the ordinary case and needs its own sentence: "its 1 allowed sites"
				// is not something to show a customer, and there is no tier to move up
				// to — the way out is a second license, not a bigger one.
				if ( 1 === $limit ) {
					return __( 'This license covers one site and is already active on another. Deactivate it there first, or buy a license for this site.', 'zero-lingua' );
				}
				if ( $limit > 1 ) {
					/* translators: %d: number of sites this license may be activated on. */
					return sprintf( __( 'This license is already active on all %d of its sites. Deactivate one of them first, or buy another license.', 'zero-lingua' ), $limit );
				}
				return __( 'This license is already active on every site it allows. Deactivate one of them first, or buy another license.', 'zero-lingua' );
			}
			if ( '' === $fallback && isset( $error['message'] ) && is_string( $error['message'] ) ) {
				$fallback = $error['message'];
			}
		}
		if ( '' !== $fallback ) {
			return $fallback;
		}
		if ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
			return $data['message'];
		}
		if ( is_array( $data['error'] ?? null ) && isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
			return $data['error']['message'];
		}
		return __( 'Unexpected license server response.', 'zero-lingua' );
	}

	private static function str( mixed $v ): string {
		return is_scalar( $v ) ? (string) $v : '';
	}

	public function isFromNetwork(): bool {
		return ! empty( $this->all()['from_network'] );
	}

	/** @return array<string,mixed> */
	private function rawAll(): array {
		$v = get_option( self::OPTION );
		return is_array( $v ) ? $v : array();
	}

	/** @return array<string,mixed> */
	private function all(): array {
		$raw = $this->rawAll();
		return function_exists( 'is_multisite' ) && is_multisite() && class_exists( \ZeroLingua\Multisite\Network::class )
			? \ZeroLingua\Multisite\Network::inheritedLicense( $raw )
			: $raw;
	}

	/** @param array<string,mixed> $data */
	private function store( array $data ): void {
		update_option( self::OPTION, $data );
		$this->flush();
	}
}
