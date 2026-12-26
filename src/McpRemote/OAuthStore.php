<?php
/**
 * OAuth 2.1 storage for the remote MCP server (`Persisted::MCP_OAUTH`, not autoloaded).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\McpRemote;

use ZeroLingua\Core\Lock;
use ZeroLingua\Core\Persisted;
use ZeroLingua\Security\PublicHttp;
use ZeroLingua\Security\Authz;
use ZeroLingua\Store\MemoryState;

final class OAuthStore {

	public const CODE_TTL           = 120;     // 2 minutes to redeem authorization code
	public const CODE_REPLAY_TTL    = 300;     // 5 minutes tombstone retention for code replay detection
	public const ACCESS_TTL         = 3600;    // 1 hour
	public const REFRESH_TTL        = 2592000; // 30 days
	public const DCR_UNAUTH_TTL     = 86400;   // 24 hours for unapproved DCR clients
	public const CIMD_TTL           = 600;     // 10 minutes positive cache
	public const CIMD_NEG_TTL       = 90;      // 90 seconds negative cache for failed CIMD fetches
	public const LAST_USED_THROTTLE = 300;     // Write last_used_at at most every 5 min
	public const MAX_CLIENTS        = 20;
	public const MAX_GRANTS         = 50;
	public const MAX_CODES          = 100;
	public const MAX_CIMD_BYTES     = 16384;   // 16 KiB hard ceiling on CIMD response
	private const LOCK_STEM         = 'mcp_oauth';
	private const MAX_RETIRED       = 20;
	private const MAX_CIMD_CACHE    = 30;
	private const LOOPBACK_HOSTS    = array( 'localhost', '127.0.0.1', '::1' );
	private const RATE_WINDOWS      = array( 'reg' => 3600, 'tok' => 300, 'rev' => 300, 'cimd' => 300 );

	/** @var array<string,true|\WP_Error> Per-request memo of IP rate verdicts by bucket. */
	private static array $ip_rate_verdicts = array();

	/** Forget memoised per-request IP rate verdicts (all, or one bucket). */
	public static function forgetIpRate( ?string $bucket = null ): void {
		if ( null === $bucket ) {
			self::$ip_rate_verdicts = array();
			return;
		}
		unset( self::$ip_rate_verdicts[ $bucket ], self::$ip_rate_verdicts[ $bucket . '_global' ] );
	}

	/** @return array{clients:array<string,array<string,mixed>>,codes:array<string,array<string,mixed>>,grants:array<string,array<string,mixed>>} */
	private function read(): array {
		$raw = get_option( Persisted::MCP_OAUTH, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'clients' => is_array( $raw['clients'] ?? null ) ? $raw['clients'] : array(),
			'codes'   => is_array( $raw['codes'] ?? null ) ? $raw['codes'] : array(),
			'grants'  => is_array( $raw['grants'] ?? null ) ? $raw['grants'] : array(),
		);
	}

	/** @param array<string,array<string,mixed>> $rows */
	private static function atCapacity( array $rows, int $uid, int $total, int $per_user ): bool {
		return count( $rows ) >= $total || count( array_filter( $rows, static fn( array $row ): bool => self::num( $row['user_id'] ?? 0 ) === $uid ) ) >= $per_user;
	}

	/** @param array{clients:array<string,array<string,mixed>>,codes:array<string,array<string,mixed>>,grants:array<string,array<string,mixed>>} $data */
	private static function prune( array &$data ): void {
		$now             = time();
		$data['clients'] = self::pruneClients( $data['clients'], $now );
		$data['codes']   = array_filter( $data['codes'], static fn( array $c ): bool => self::num( $c['expires_at'] ?? 0 ) >= $now );
		$data['grants']  = array_filter( $data['grants'], static fn( array $g ): bool => self::num( $g['refresh_expires'] ?? 0 ) >= $now );
	}

	/**
	 * Atomic read-modify-write under `Core\Lock`, clearing the options cache before reading.
	 * Fail-closed: returns `$fallback` without mutating if the lock cannot be acquired.
	 *
	 * @template T
	 * @param callable(array{clients:array<string,array<string,mixed>>,codes:array<string,array<string,mixed>>,grants:array<string,array<string,mixed>>}):array{0:array{clients:array<string,array<string,mixed>>,codes:array<string,array<string,mixed>>,grants:array<string,array<string,mixed>>}|null,1:T} $fn
	 * @param T $fallback
	 * @return T
	 */
	private function mutate( callable $fn, mixed $fallback, int $wait = 5 ) {
		$result = $fallback;
		$locked = Lock::run(
			self::LOCK_STEM,
			function () use ( $fn, &$result ): void {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( Persisted::MCP_OAUTH, 'options' );
					wp_cache_delete( 'notoptions', 'options' ); // core notes a failed read there as «no such row»
				}
				$data = $this->read();
				if ( MemoryState::readFailed() ) {
					return; // unread is not empty: writing now would drop every connection
				}
				$raw = $data;
				self::prune( $data );
				list( $next, $out ) = $fn( $data );
				if ( null !== $next && $next !== $raw && ! update_option( Persisted::MCP_OAUTH, $next, false ) ) {
					return;
				}
				$result = $out;
			},
			$wait,
			30
		);
		return $locked ? $result : $fallback;
	}

	/**
	 * @param array<string,array<string,mixed>> $clients
	 * @return array<string,array<string,mixed>>
	 */
	private static function pruneClients( array $clients, int $now ): array {
		return array_filter(
			$clients,
			static fn( array $c ): bool => ! empty( $c['authorized'] ) || ( self::num( $c['created_at'] ?? 0 ) + self::DCR_UNAUTH_TTL ) >= $now
		);
	}

	private static function opaqueToken( int $bytes = 32 ): string {
		return bin2hex( random_bytes( max( 1, $bytes ) ) );
	}

	public static function hashToken( string $token ): string {
		return hash( 'sha256', $token );
	}

	/** Validate a redirect URI: HTTPS (no userinfo, fragment or backslash) or RFC 8252 loopback HTTP. */
	public static function isValidRedirectUri( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2048 || str_contains( $uri, '#' ) || str_contains( $uri, '\\' ) || 1 === preg_match( '/[\x00-\x20\x7f]/', $uri ) ) {
			return false;
		}
		$p = wp_parse_url( $uri );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) $p['scheme'] );
		$host   = trim( strtolower( (string) $p['host'] ), '[]' );
		return 'https' === $scheme ? '' !== $host : ( 'http' === $scheme && in_array( $host, self::LOOPBACK_HOSTS, true ) );
	}

	/** Validate a CIMD URL before DNS/HTTP: HTTPS:443, non-empty path, no `#`/`\`, public non-own host. */
	public static function isValidCimdUrl( string $url ): bool {
		if ( '' === $url || strlen( $url ) > 2048 || str_contains( $url, '#' ) || str_contains( $url, '\\' ) || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return false;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || 'https' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		if ( isset( $p['port'] ) && 443 !== (int) $p['port'] ) {
			return false;
		}
		$path = (string) ( $p['path'] ?? '' );
		if ( '' === $path || '/' === $path || 1 === preg_match( '#(^|/)\.\.?(/|$)#', $path ) ) {
			return false;
		}
		$raw_host = strtolower( (string) ( $p['host'] ?? '' ) );
		if ( '' === $raw_host || str_ends_with( $raw_host, '.' ) || str_starts_with( $raw_host, '.' ) || str_contains( $raw_host, '..' ) ) {
			return false;
		}
		$host = trim( $raw_host, '[]' );
		return PublicHttp::validHost( $host );
	}

	/**
	 * Register a dynamic OAuth client (RFC 7591) inside the bounded 20-client FIFO ring.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>|\WP_Error
	 */
	public function registerClient( array $payload ) {
		$uris = self::validateUriList( $payload['redirect_uris'] ?? null );
		if ( null === $uris ) {
			return new \WP_Error( 'invalid_redirect_uri', __( 'Invalid redirect_uris: use HTTPS or loopback HTTP.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$host = self::hostOf( $uris[0] );
		$name = self::cleanName( is_string( $payload['client_name'] ?? null ) ? $payload['client_name'] : '', $host );
		$cid  = 'zl_dcr_' . self::opaqueToken( 16 );
		$busy = new \WP_Error( 'server_error', __( 'OAuth store is temporarily busy. Please retry.', 'zero-lingua' ), array( 'status' => 503 ) );
		return $this->mutate(
			static function ( array $data ) use ( $cid, $name, $host, $uris ): array {
				$now = time();
				while ( count( $data['clients'] ) >= self::MAX_CLIENTS ) {
					$evict = self::oldestUnauthorizedClientKey( $data['clients'] );
					if ( null === $evict ) {
						return array( null, new \WP_Error( 'zl_rate_limited', __( 'All client slots are in use.', 'zero-lingua' ), array( 'status' => 429 ) ) );
					}
					unset( $data['clients'][ $evict ] );
				}
				$data['clients'][ $cid ] = array(
					'client_id'     => $cid,
					'client_name'   => $name,
					'client_host'   => $host,
					'redirect_uris' => $uris,
					'created_at'    => $now,
					'authorized'    => false,
				);
				return array(
					$data,
					array(
						'client_id'                  => $cid,
						'client_name'                => $name,
						'redirect_uris'              => $uris,
						'grant_types'                => array( 'authorization_code', 'refresh_token' ),
						'response_types'             => array( 'code' ),
						'token_endpoint_auth_method' => 'none',
					),
				);
			},
			$busy
		);
	}

	/**
	 * Resolve a client_id from the DCR ring or via SSRF-safe CIMD fetch (rate-limited, positive+negative cache).
	 *
	 * @return array{client_id:string,client_name:string,client_host:string,redirect_uris:list<string>}|null
	 */
	public function resolveClient( string $client_id ): ?array {
		$data = $this->read();
		if ( isset( $data['clients'][ $client_id ] ) ) {
			$c = $data['clients'][ $client_id ];
			if ( empty( $c['authorized'] ) && ( self::num( $c['created_at'] ?? 0 ) + self::DCR_UNAUTH_TTL ) < time() ) {
				return null;
			}
			$uris = array();
			foreach ( is_array( $c['redirect_uris'] ?? null ) ? $c['redirect_uris'] : array() as $u ) {
				$uris[] = self::str( $u );
			}
			return array(
				'client_id'     => self::str( $c['client_id'] ?? '' ),
				'client_name'   => self::str( $c['client_name'] ?? '' ),
				'client_host'   => isset( $c['client_host'] ) ? self::str( $c['client_host'] ) : self::hostOf( $uris[0] ?? '' ),
				'redirect_uris' => $uris,
			);
		}
		if ( ! self::isValidCimdUrl( $client_id ) ) {
			return null;
		}
		$cache_key = self::hashToken( $client_id );
		$cache     = get_transient( Persisted::MCP_CIMD_CACHE );
		$cache     = is_array( $cache ) ? $cache : array();
		$now       = time();
		if ( isset( $cache[ $cache_key ] ) && is_array( $cache[ $cache_key ] ) && self::num( $cache[ $cache_key ]['exp'] ?? 0 ) >= $now ) {
			$cached_doc = $cache[ $cache_key ]['doc'] ?? null;
			if ( ! is_array( $cached_doc ) ) {
				return null;
			}
			$cached_uris = array();
			foreach ( is_array( $cached_doc['redirect_uris'] ?? null ) ? $cached_doc['redirect_uris'] : array() as $u ) {
				$cached_uris[] = self::str( $u );
			}
			return array(
				'client_id'     => self::str( $cached_doc['client_id'] ?? '' ),
				'client_name'   => self::str( $cached_doc['client_name'] ?? '' ),
				'client_host'   => self::str( $cached_doc['client_host'] ?? '' ),
				'redirect_uris' => $cached_uris,
			);
		}
		if ( is_wp_error( self::checkIpRate( 'cimd', 20, 300, false ) ) ) {
			return null;
		}
		$host = self::hostOf( $client_id );
		$res  = PublicHttp::request(
			$client_id,
			array(
				'timeout'             => 5,
				'limit_response_size' => self::MAX_CIMD_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		$ct_hdr = wp_remote_retrieve_header( $res, 'content-type' );
		$ct     = strtolower( trim( is_string( $ct_hdr ) ? $ct_hdr : '' ) );
		if ( ! str_starts_with( $ct, 'application/json' ) ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( '' === $body || strlen( $body ) > self::MAX_CIMD_BYTES ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		$doc = json_decode( $body, true, 16 );
		if ( ! is_array( $doc ) || ! is_string( $doc['client_id'] ?? null ) || ! hash_equals( $client_id, $doc['client_id'] ) ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		if ( isset( $doc['token_endpoint_auth_method'] ) && 'none' !== $doc['token_endpoint_auth_method'] ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		$uris = self::validateUriList( $doc['redirect_uris'] ?? null );
		if ( null === $uris ) {
			self::storeCimdCache( $cache, $cache_key, null, $now + self::CIMD_NEG_TTL );
			return null;
		}
		$client = array(
			'client_id'     => $client_id,
			'client_name'   => self::cleanName( is_string( $doc['client_name'] ?? null ) ? $doc['client_name'] : '', $host ),
			'client_host'   => $host,
			'redirect_uris' => $uris,
		);
		self::storeCimdCache( $cache, $cache_key, $client, $now + self::CIMD_TTL );
		return $client;
	}

	/**
	 * @param array<string,mixed>                                                                     $cache
	 * @param array{client_id:string,client_name:string,client_host:string,redirect_uris:list<string>}|null $doc
	 */
	private static function storeCimdCache( array $cache, string $key, ?array $doc, int $exp ): void {
		$now           = time();
		$cache         = array_filter( $cache, static fn( $e ): bool => is_array( $e ) && (int) ( $e['exp'] ?? 0 ) >= $now );
		$cache[ $key ] = array( 'doc' => $doc, 'exp' => $exp );
		if ( count( $cache ) > self::MAX_CIMD_CACHE ) {
			$cache = array_slice( $cache, -self::MAX_CIMD_CACHE, null, true );
		}
		set_transient( Persisted::MCP_CIMD_CACHE, $cache, self::CIMD_TTL );
	}

	/** Issue a short-lived single-use authorization code bound to PKCE S256 and client parameters. */
	public function issueCode( string $client_id, string $client_name, string $client_host, string $redirect_uri, string $code_challenge, int $user_id, string $scope, string $resource ): string {
		$code = self::opaqueToken( 32 );
		$hash = self::hashToken( $code );
		return $this->mutate(
			static function ( array $data ) use ( $code, $hash, $client_id, $client_name, $client_host, $redirect_uri, $code_challenge, $user_id, $scope, $resource ): array {
				if ( self::atCapacity( $data['codes'], $user_id, self::MAX_CODES, 20 ) ) {
					return array( null, '' );
				}
				$data['codes'][ $hash ] = array(
					'client_id'      => $client_id,
					'client_name'    => $client_name,
					'client_host'    => $client_host,
					'redirect_uri'   => $redirect_uri,
					'code_challenge' => $code_challenge,
					'user_id'        => $user_id,
					'scope'          => $scope,
					'resource'       => $resource,
					'expires_at'     => time() + self::CODE_TTL,
					'used_family'    => '',
				);
				return array( $data, $code );
			},
			''
		);
	}

	/**
	 * Redeem an authorization code with PKCE S256 under lock. Replay revokes the whole token family;
	 * any parameter mismatch immediately burns the code.
	 *
	 * @param callable(int,string=):bool $user_valid
	 * @return array{access_token:string,token_type:string,expires_in:int,refresh_token:string,scope:string,family_id:string}|null
	 */
	public function exchangeCode( string $code, string $client_id, string $redirect_uri, string $code_verifier, string $resource, callable $user_valid, string $default_resource = '' ): ?array {
		if ( '' === $code || 1 !== preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $code_verifier ) ) {
			return null;
		}
		$hash = self::hashToken( $code );
		return $this->mutate(
			static function ( array $data ) use ( $hash, $client_id, $redirect_uri, $code_verifier, $resource, $user_valid, $default_resource ): array {
				$row = $data['codes'][ $hash ] ?? null;
				if ( ! is_array( $row ) ) {
					return array( null, null );
				}
				$used_family = self::str( $row['used_family'] ?? '' );
				if ( '' !== $used_family ) {
					unset( $data['grants'][ $used_family ] );
					return array( $data, null );
				}
				$now = time();
				if ( self::num( $row['expires_at'] ?? 0 ) < $now ) {
					unset( $data['codes'][ $hash ] );
					return array( $data, null );
				}
				$bound    = self::str( $row['resource'] ?? '' );
				$expected = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636 PKCE S256.
				$uid      = self::num( $row['user_id'] ?? 0 );
				$scope    = self::str( $row['scope'] ?? null, 'zl:read' );
				$res_ok   = '' === $bound || '' === $resource || hash_equals( $bound, $resource );
				if ( ! hash_equals( self::str( $row['client_id'] ?? '' ), $client_id )
					|| ! hash_equals( self::str( $row['redirect_uri'] ?? '' ), $redirect_uri )
					|| ! $res_ok
					|| ! hash_equals( self::str( $row['code_challenge'] ?? '' ), $expected )
					|| $uid <= 0
					|| ! $user_valid( $uid, $scope )
					|| self::atCapacity( $data['grants'], $uid, self::MAX_GRANTS, 10 ) ) {
					unset( $data['codes'][ $hash ] );
					return array( $data, null );
				}
				$family_id = self::opaqueToken( 12 );
				$access    = self::opaqueToken( 32 );
				$refresh   = self::opaqueToken( 32 );
				$grant_res = '' !== $bound ? $bound : ( '' !== $resource ? $resource : $default_resource );

				$data['codes'][ $hash ]['used_family'] = $family_id;
				$data['codes'][ $hash ]['expires_at']  = $now + self::CODE_REPLAY_TTL;
				if ( isset( $data['clients'][ $client_id ] ) ) {
					$data['clients'][ $client_id ]['authorized'] = true;
				}
				$data['grants'][ $family_id ] = array(
					'id'                => $family_id,
					'client_id'         => $client_id,
					'client_name'       => self::str( $row['client_name'] ?? '' ),
					'client_host'       => self::str( $row['client_host'] ?? '' ),
					'user_id'           => $uid,
					'scope'             => $scope,
					'resource'          => $grant_res,
					'access_hash'       => self::hashToken( $access ),
					'access_expires'    => $now + self::ACCESS_TTL,
					'refresh_hash'      => self::hashToken( $refresh ),
					'refresh_expires'   => $now + self::REFRESH_TTL,
					'retired_refreshes' => array(),
					'created_at'        => $now,
					'last_used_at'      => $now,
				);
				return array( $data, self::tokenPayload( $access, $refresh, $scope, $family_id ) );
			},
			null
		);
	}

	/**
	 * Verify an opaque access token; throttled `last_used_at` writes run under lock without resurrecting revoked grants.
	 *
	 * @return array{id:string,user_id:int,scope:string,client_id:string,client_name:string,resource:string}|null
	 */
	public function verifyAccessToken( string $token ): ?array {
		if ( '' === $token ) {
			return null;
		}
		$hash = self::hashToken( $token );
		$data = $this->read();
		$now  = time();
		foreach ( $data['grants'] as $fid => $grant ) {
			if ( ! is_string( $grant['access_hash'] ?? null ) || ! hash_equals( $grant['access_hash'], $hash ) ) {
				continue;
			}
			if ( self::num( $grant['access_expires'] ?? 0 ) < $now || self::num( $grant['refresh_expires'] ?? 0 ) < $now ) {
				return null;
			}
			if ( $now - self::num( $grant['last_used_at'] ?? 0 ) >= self::LAST_USED_THROTTLE ) {
				$still_live = $this->mutate(
					static function ( array $fresh ) use ( $fid, $hash, $now ): array {
						$cur = $fresh['grants'][ $fid ] ?? null;
						if ( ! is_array( $cur ) || ! is_string( $cur['access_hash'] ?? null ) || ! hash_equals( $cur['access_hash'], $hash ) ) {
							return array( null, false );
						}
						$fresh['grants'][ $fid ]['last_used_at'] = $now;
						return array( $fresh, true );
					},
					true,
					0
				);
				if ( ! $still_live ) {
					return null;
				}
			}
			return array(
				'id'          => (string) $fid,
				'user_id'     => self::num( $grant['user_id'] ?? 0 ),
				'scope'       => self::str( $grant['scope'] ?? null, 'zl:read' ),
				'client_id'   => self::str( $grant['client_id'] ?? '' ),
				'client_name' => self::str( $grant['client_name'] ?? '' ),
				'resource'    => self::str( $grant['resource'] ?? '' ),
			);
		}
		return null;
	}

	/**
	 * Rotate a refresh token under lock. Requires `client_id`, verifies audience `resource`, and revokes
	 * the entire family if a retired refresh token is reused.
	 *
	 * @param callable(int,string=):bool $user_valid
	 * @return array{access_token:string,token_type:string,expires_in:int,refresh_token:string,scope:string,family_id:string}|null
	 */
	public function rotateRefreshToken( string $refresh_token, string $client_id, callable $user_valid, string $expected_resource = '' ): ?array {
		if ( '' === $refresh_token || '' === $client_id ) {
			return null;
		}
		$hash = self::hashToken( $refresh_token );
		return $this->mutate(
			static function ( array $data ) use ( $hash, $client_id, $user_valid, $expected_resource ): array {
				$now = time();
				foreach ( $data['grants'] as $fid => $grant ) {
					if ( self::matchesHashList( (array) ( $grant['retired_refreshes'] ?? array() ), $hash ) ) {
						unset( $data['grants'][ $fid ] );
						return array( $data, null );
					}
				}
				foreach ( $data['grants'] as $fid => $grant ) {
					if ( ! is_string( $grant['refresh_hash'] ?? null ) || ! hash_equals( $grant['refresh_hash'], $hash ) ) {
						continue;
					}
					if ( ! hash_equals( self::str( $grant['client_id'] ?? '' ), $client_id ) ) {
						return array( null, null );
					}
					$grant_res = self::str( $grant['resource'] ?? '' );
					if ( '' !== $expected_resource && '' !== $grant_res && ! hash_equals( $expected_resource, $grant_res ) ) {
						return array( null, null );
					}
					$uid   = self::num( $grant['user_id'] ?? 0 );
					$scope = self::str( $grant['scope'] ?? null, 'zl:read' );
					if ( self::num( $grant['refresh_expires'] ?? 0 ) < $now || $uid <= 0 || ! $user_valid( $uid, $scope ) ) {
						unset( $data['grants'][ $fid ] );
						return array( $data, null );
					}
					$retired   = array_values( array_filter( (array) ( $grant['retired_refreshes'] ?? array() ), 'is_string' ) );
					$retired[] = $grant['refresh_hash'];
					$access    = self::opaqueToken( 32 );
					$refresh   = self::opaqueToken( 32 );

					$data['grants'][ $fid ]['retired_refreshes'] = array_slice( $retired, -self::MAX_RETIRED );
					$data['grants'][ $fid ]['access_hash']       = self::hashToken( $access );
					$data['grants'][ $fid ]['access_expires']    = $now + self::ACCESS_TTL;
					$data['grants'][ $fid ]['refresh_hash']      = self::hashToken( $refresh );
					$data['grants'][ $fid ]['refresh_expires']   = $now + self::REFRESH_TTL;
					$data['grants'][ $fid ]['last_used_at']      = $now;
					return array( $data, self::tokenPayload( $access, $refresh, $scope, (string) $fid ) );
				}
				return array( null, null );
			},
			null
		);
	}

	/**
	 * Revoke a grant family by access or refresh token under lock (RFC 7009).
	 *
	 * @return 'revoked'|'not_found'|'locked'
	 */
	public function revokeByToken( string $token ): string {
		if ( '' === $token ) {
			return 'not_found';
		}
		$hash = self::hashToken( $token );
		$out  = $this->mutate(
			static function ( array $data ) use ( $hash ): array {
				foreach ( $data['grants'] as $fid => $grant ) {
					$matched = ( is_string( $grant['access_hash'] ?? null ) && hash_equals( $grant['access_hash'], $hash ) )
						|| ( is_string( $grant['refresh_hash'] ?? null ) && hash_equals( $grant['refresh_hash'], $hash ) )
						|| self::matchesHashList( (array) ( $grant['retired_refreshes'] ?? array() ), $hash );
					if ( $matched ) {
						unset( $data['grants'][ $fid ] );
						return array( $data, 'revoked' );
					}
				}
				return array( null, 'not_found' );
			},
			'locked'
		);
		return in_array( $out, array( 'revoked', 'not_found' ), true ) ? $out : 'locked';
	}

	private static function canManageAllGrants( int $actor_user_id, bool $is_admin ): bool {
		if ( ! $is_admin ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return current_user_can( 'manage_network_options' )
				|| ( function_exists( 'is_super_admin' ) && is_super_admin( $actor_user_id ) );
		}
		return true;
	}

	/** @return 'revoked'|'forbidden'|'not_found'|'locked' */
	public function revokeById( string $family_id, int $actor_user_id, bool $is_admin ): string {
		$all_grants = self::canManageAllGrants( $actor_user_id, $is_admin );
		$status     = $this->mutate(
			static function ( array $data ) use ( $family_id, $actor_user_id, $all_grants ): array {
				$grant = $data['grants'][ $family_id ] ?? null;
				if ( ! is_array( $grant ) ) {
					return array( null, 'not_found' );
				}
				if ( ! $all_grants && self::num( $grant['user_id'] ?? 0 ) !== $actor_user_id ) {
					return array( null, 'forbidden' );
				}
				unset( $data['grants'][ $family_id ] );
				return array( $data, 'revoked' );
			},
			'locked'
		);
		return in_array( $status, array( 'revoked', 'forbidden', 'not_found' ), true ) ? $status : 'locked';
	}

	/**
	 * Update the granted scope of an active OAuth grant family in place (tokens are opaque and
	 * read the grant's scope on every request).
	 *
	 * @param callable(int,string):?string $resolve_scope (grant_user_id, current_scope) => normalized scope or null
	 * @return array{status:'updated'|'forbidden'|'not_found'|'invalid_scope'|'locked',scope:string}
	 */
	public function updateScopeById( string $family_id, int $actor_user_id, bool $is_admin, callable $resolve_scope ): array {
		$all_grants = self::canManageAllGrants( $actor_user_id, $is_admin );
		$out        = $this->mutate(
			static function ( array $data ) use ( $family_id, $actor_user_id, $all_grants, $resolve_scope ): array {
				$grant = $data['grants'][ $family_id ] ?? null;
				if ( ! is_array( $grant ) ) {
					return array( null, array( 'status' => 'not_found', 'scope' => '' ) );
				}
				$uid = self::num( $grant['user_id'] ?? 0 );
				if ( ! $all_grants && $uid !== $actor_user_id ) {
					return array( null, array( 'status' => 'forbidden', 'scope' => '' ) );
				}
				$next = $resolve_scope( $uid, self::str( $grant['scope'] ?? null, 'zl:read' ) );
				if ( ! is_string( $next ) || '' === $next ) {
					return array( null, array( 'status' => 'invalid_scope', 'scope' => '' ) );
				}
				$data['grants'][ $family_id ]['scope'] = $next;
				return array( $data, array( 'status' => 'updated', 'scope' => $next ) );
			},
			array( 'status' => 'locked', 'scope' => '' )
		);
		$st = in_array( $out['status'], array( 'updated', 'forbidden', 'not_found', 'invalid_scope' ), true ) ? $out['status'] : 'locked';
		return array( 'status' => $st, 'scope' => $out['scope'] );
	}

	/**
	 * Safe projection of active OAuth connections for Settings → agents (never exposes token hashes).
	 *
	 * @return list<array{id:string,client_name:string,client_host:string,user_login:string,scope:string,can_configure:bool,can_approve:bool,created_at:int,last_used_at:int,expires_at:int}>
	 */
	public function listGrants( int $user_id, bool $is_admin ): array {
		$all_grants = self::canManageAllGrants( $user_id, $is_admin );
		$data       = $this->read();
		$now        = time();
		$out        = array();
		foreach ( $data['grants'] as $fid => $grant ) {
			$uid = self::num( $grant['user_id'] ?? 0 );
			if ( self::num( $grant['refresh_expires'] ?? 0 ) < $now || ( ! $all_grants && $uid !== $user_id ) ) {
				continue;
			}
			$user          = $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( $uid ) : false;
			$login         = $user instanceof \WP_User ? (string) $user->user_login : (string) $uid;
			$can_configure = $is_admin && $uid > 0 && ( function_exists( 'user_can' ) ? user_can( $uid, 'manage_options' ) : true );
			$can_approve   = ( $is_admin || Authz::canApprove() ) && $uid > 0 && Authz::userCanApprove( $uid );
			$out[]         = array(
				'id'            => (string) $fid,
				'client_name'   => self::str( $grant['client_name'] ?? '' ),
				'client_host'   => self::str( $grant['client_host'] ?? '' ),
				'user_login'    => $login,
				'scope'         => self::str( $grant['scope'] ?? null, 'zl:read' ),
				'can_configure' => $can_configure,
				'can_approve'   => $can_approve,
				'created_at'    => self::num( $grant['created_at'] ?? 0 ),
				'last_used_at'  => self::num( $grant['last_used_at'] ?? 0 ),
				'expires_at'    => self::num( $grant['refresh_expires'] ?? 0 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $b['last_used_at'] <=> $a['last_used_at'] );
		return $out;
	}

	/**
	 * Atomic fixed-window IP rate limiter backed by `Persisted::RATE_LIMIT`, memoised per bucket per request.
	 *
	 * @return true|\WP_Error
	 */
	public static function checkIpRate( string $bucket, int $limit, int $window, bool $memoize = true, bool $global = false ) {
		$memo = $global ? $bucket . '_global' : $bucket;
		if ( $memoize && isset( self::$ip_rate_verdicts[ $memo ] ) ) {
			return self::$ip_rate_verdicts[ $memo ];
		}
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return true;
		}
		$ip   = (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- hashed only, never echoed.
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$ip = substr( (string) inet_pton( $ip ), 0, 8 );
		}
		$salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'zl';
		$hash = $global ? 'global' : substr( hash( 'sha256', $ip . '|' . $salt ), 0, 24 );
		$slot = (int) floor( time() / max( 1, $window ) );
		$key  = Persisted::RATE_LIMIT . "mo_{$bucket}_{$hash}_{$slot}";

		/** @var literal-string $options */
		$options = $wpdb->options;
		$wpdb->query( (string) $wpdb->prepare( "INSERT INTO {$options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( (string) $wpdb->prepare( "SELECT option_value FROM {$options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( (string) $wpdb->prepare( "DELETE FROM {$options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_name, '_', -1 ) AS UNSIGNED ) < %d", $wpdb->esc_like( Persisted::RATE_LIMIT . "mo_{$bucket}_{$hash}_" ) . '%', $slot ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$verdict = $count > $limit
			? new \WP_Error( 'zl_rate_limited', __( 'Too many OAuth requests. Please try again later.', 'zero-lingua' ), array( 'status' => 429 ) )
			: true;
		if ( $memoize ) {
			self::$ip_rate_verdicts[ $memo ] = $verdict;
		}
		return $verdict;
	}

	/** Sweep expired `zl_rl_mo_*` rows across all IPs on WordPress's daily `delete_expired_transients`. */
	public static function purgeExpiredRateRows(): int {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return 0;
		}
		/** @var literal-string $options */
		$options = $wpdb->options;
		$now     = time();
		$deleted = 0;
		foreach ( self::RATE_WINDOWS as $bucket => $window ) {
			$slot = (int) floor( $now / $window );
			$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				(string) $wpdb->prepare(
					"DELETE FROM {$options} WHERE option_name LIKE %s AND CAST( SUBSTRING_INDEX( option_name, '_', -1 ) AS UNSIGNED ) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$wpdb->esc_like( Persisted::RATE_LIMIT . "mo_{$bucket}_" ) . '%',
					$slot
				)
			);
			$deleted += max( 0, (int) $rows );
		}
		return $deleted;
	}

	/**
	 * @param mixed $raw
	 * @return list<string>|null
	 */
	private static function validateUriList( $raw ): ?array {
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > 10 ) {
			return null;
		}
		$uris = array();
		foreach ( $raw as $uri ) {
			if ( ! is_string( $uri ) || ! self::isValidRedirectUri( $uri ) ) {
				return null;
			}
			if ( ! in_array( $uri, $uris, true ) ) {
				$uris[] = $uri;
			}
		}
		return $uris;
	}

	/** @return array{access_token:string,token_type:string,expires_in:int,refresh_token:string,scope:string,family_id:string} */
	private static function tokenPayload( string $access, string $refresh, string $scope, string $family_id ): array {
		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scope,
			'family_id'     => $family_id,
		);
	}

	/** @param array<mixed> $hashes */
	private static function matchesHashList( array $hashes, string $target ): bool {
		foreach ( $hashes as $h ) {
			if ( is_string( $h ) && hash_equals( $h, $target ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,array<string,mixed>> $clients */
	private static function oldestUnauthorizedClientKey( array $clients ): ?string {
		$unauth_key = null;
		$unauth_at  = PHP_INT_MAX;
		foreach ( $clients as $cid => $c ) {
			$at = self::num( $c['created_at'] ?? 0 );
			if ( empty( $c['authorized'] ) && $at < $unauth_at ) {
				$unauth_at  = $at;
				$unauth_key = (string) $cid;
			}
		}
		return $unauth_key;
	}

	private static function str( mixed $value, string $default = '' ): string {
		return is_scalar( $value ) ? (string) $value : $default;
	}

	private static function num( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	public static function hostOf( string $url ): string {
		return PublicHttp::hostOf( $url );
	}

	private static function cleanName( string $raw, string $fallback ): string {
		$clean = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $raw ) ) );
		return '' === $clean ? ( '' !== $fallback ? $fallback : 'AI app' ) : substr( $clean, 0, 100 );
	}
}
