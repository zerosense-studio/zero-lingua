<?php
/**
 * One-click licence connect handshake (Settings -> License «Connect license»): starts a signed
 * single-use 15-minute state and completes activation on the `admin-post.php` return callback.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\License;

use ZeroLingua\Core\Hooks;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Routing\HomeUrl;

final class LicenseConnect {

	public const ACTION = 'zero_lingua_license_connect';
	public const TTL    = 15 * MINUTE_IN_SECONDS;

	/** Configured 1-click portal base URL, or '' until the connect portal switch is enabled. */
	public static function portalUrl(): string {
		$raw = defined( 'ZERO_LINGUA_LICENSE_CONNECT_PORTAL' ) ? (string) constant( 'ZERO_LINGUA_LICENSE_CONNECT_PORTAL' ) : '';
		return rtrim( trim( $raw ), '/' );
	}

	/** True only when a connect portal URL or custom `zero_lingua/license_connect_url` filter is wired. */
	public static function available(): bool {
		return '' !== self::portalUrl() || ( function_exists( 'has_filter' ) && (bool) has_filter( 'zero_lingua/license_connect_url' ) );
	}

	/** @var (\Closure(string,int):void)|null */
	private ?\Closure $redirector;

	/**
	 * @param (callable(string,int):void)|null $redirector Test seam replacing `wp_safe_redirect() + exit`.
	 */
	public function __construct( private readonly License $license, ?callable $redirector = null ) {
		$this->redirector = null === $redirector ? null : \Closure::fromCallable( $redirector );
	}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleCallback' ) );
	}

	/**
	 * Generate a single-use connect state and return the portal redirect URL.
	 *
	 * @return array{connectUrl:string}
	 */
	public function start( bool $from_admin = false ): array {
		$token  = bin2hex( random_bytes( 24 ) );
		$portal = self::portalUrl();
		if ( '' === $portal ) {
			$portal = $this->license->workerUrl();
		}
		$portal = rtrim( $portal, '/' );
		update_option(
			Persisted::LICENSE_CONNECT_STATE,
			array(
				'hash'       => hash( 'sha256', $token ),
				'user_id'    => get_current_user_id(),
				'expires_at' => time() + self::TTL,
				'from_admin' => $from_admin,
				'portal'     => $portal,
			),
			false
		);

		$site     = HomeUrl::identity();
		$name     = trim( wp_strip_all_tags( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) );
		$query    = http_build_query(
			array(
				'site_url'   => $site,
				'site_name'  => $name,
				'return_url' => admin_url( 'admin-post.php?action=' . self::ACTION ),
				'state'      => $token,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$filtered = Hooks::filter( 'zero_lingua/license_connect_url', $portal . '/license/connect?' . $query, $site );
		$url      = is_scalar( $filtered ) ? (string) $filtered : '';
		return array( 'connectUrl' => $url );
	}

	/** `admin_post_zero_lingua_license_connect` entry point. */
	public function handleCallback(): void {
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 ) {
			if ( null !== $this->redirector ) {
				( $this->redirector )( self::redirectUrl( false, false ), 403 );
				return;
			}
			wp_die( esc_html__( 'You are not allowed to manage licenses.', 'zero-lingua' ), 403 );
		}
		$res = $this->complete( self::readRequestParams() );
		if ( null !== $this->redirector ) {
			( $this->redirector )( $res['redirect'], 302 );
			return;
		}
		wp_safe_redirect( $res['redirect'] );
		exit;
	}

	/**
	 * Verify single-use state, burn it immediately, activate key, and return outcome + redirect target.
	 *
	 * @param array{state?:string,code?:string,key?:string,from_admin?:bool} $input
	 * @return array{ok:bool,error:string,redirect:string}
	 */
	public function complete( array $input ): array {
		$user_id = get_current_user_id();
		if ( ! current_user_can( 'manage_options' ) || $user_id <= 0 ) {
			return array( 'ok' => false, 'error' => 'forbidden', 'redirect' => self::redirectUrl( false, false ) );
		}
		$stored     = get_option( Persisted::LICENSE_CONNECT_STATE );
		$from_admin = ! empty( $input['from_admin'] ) || ( is_array( $stored ) && ! empty( $stored['from_admin'] ) );
		if ( ! is_array( $stored ) ) {
			return array( 'ok' => false, 'error' => 'missing_state', 'redirect' => self::redirectUrl( false, $from_admin ) );
		}

		$state       = trim( (string) ( $input['state'] ?? '' ) );
		$stored_hash = (string) ( $stored['hash'] ?? '' );
		$stored_uid  = (int) ( $stored['user_id'] ?? 0 );
		$expires_at  = (int) ( $stored['expires_at'] ?? 0 );
		$expired     = $expires_at < time();
		$hash_ok     = '' !== $stored_hash && '' !== $state && hash_equals( $stored_hash, hash( 'sha256', $state ) );
		$user_ok     = $stored_uid > 0 && $stored_uid === $user_id;

		// Burn the token only when expired or matched by `state` (prevents cross-origin DoS via cookies).
		if ( $expired || $hash_ok ) {
			delete_option( Persisted::LICENSE_CONNECT_STATE );
		}
		if ( $expired ) {
			return array( 'ok' => false, 'error' => 'expired_state', 'redirect' => self::redirectUrl( false, $from_admin ) );
		}
		if ( ! $user_ok || ! $hash_ok ) {
			return array( 'ok' => false, 'error' => 'invalid_state', 'redirect' => self::redirectUrl( false, $from_admin ) );
		}

		$code = trim( (string) ( $input['code'] ?? '' ) );
		$key  = trim( (string) ( $input['key'] ?? '' ) );
		if ( '' !== $code ) {
			$portal = rtrim( (string) ( $stored['portal'] ?? self::portalUrl() ), '/' );
			$key    = $this->exchangeCode( $portal, $code, $state );
		}
		if ( '' === $key ) {
			return array( 'ok' => false, 'error' => 'missing_key', 'redirect' => self::redirectUrl( false, $from_admin ) );
		}
		$act = $this->license->activate( $key );
		$ok  = ! empty( $act['success'] );
		return array(
			'ok'       => $ok,
			'error'    => $ok ? '' : 'activation_failed',
			'redirect' => self::redirectUrl( $ok, $from_admin ),
		);
	}

	/** Exchange a short-lived GET authorization code for the license key over HTTPS backchannel. */
	private function exchangeCode( string $portal, string $code, string $state ): string {
		if ( 1 !== preg_match( '#^https://#i', $portal ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $code ) ) {
			return '';
		}
		$res = wp_remote_post(
			$portal . '/license/connect-exchange',
			array(
				'timeout'            => 15,
				'redirection'        => 0,
				'reject_unsafe_urls' => true,
				'headers'            => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'               => (string) wp_json_encode( array( 'code' => $code, 'state' => $state, 'site' => HomeUrl::identity() ) ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return '';
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) && is_string( $data['key'] ?? null ) ? trim( $data['key'] ) : '';
	}

	public static function redirectUrl( bool $ok, bool $from_admin ): string {
		$flag = $ok ? '1' : '0';
		if ( $from_admin ) {
			return admin_url( 'admin.php?page=zero-lingua&zl_license_connected=' . $flag );
		}
		return HomeUrl::root() . '?zero-lingua&zl_settings=license&zl_license_connected=' . $flag;
	}

	/** @return array{state:string,code:string,key:string,from_admin:bool} */
	private static function readRequestParams(): array {
		// phpcs:disable WordPress.Security.NonceVerification -- verified via cryptographic single-use `state` hash + user ID + 15m TTL.
		$raw_state = isset( $_POST['state'] ) && is_string( $_POST['state'] )
			? sanitize_text_field( (string) wp_unslash( $_POST['state'] ) )
			: ( isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['state'] ) ) : '' );
		$raw_code  = isset( $_GET['code'] ) && is_string( $_GET['code'] )
			? sanitize_text_field( (string) wp_unslash( $_GET['code'] ) )
			: ( isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['code'] ) ) : '' );
		$raw_key   = isset( $_POST['key'] ) && is_string( $_POST['key'] )
			? sanitize_text_field( (string) wp_unslash( $_POST['key'] ) )
			: '';
		$from_adm  = ! empty( $_GET['from_admin'] ) || ! empty( $_POST['from_admin'] );
		// phpcs:enable WordPress.Security.NonceVerification
		return array(
			'state'      => trim( $raw_state ),
			'code'       => trim( $raw_code ),
			'key'        => trim( $raw_key ),
			'from_admin' => $from_adm,
		);
	}
}
