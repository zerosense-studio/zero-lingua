<?php
/**
 * Minimal OAuth 2.1 authorization layer for the remote MCP server (`src/McpRemote/`).
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\McpRemote;

use ZeroLingua\Core\SiteOptions;
use ZeroLingua\License\License;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;

final class OAuth {

	public const SCOPE_CONFIGURE = 'zl:configure';
	public const SCOPE_APPROVE   = 'zl:approve';
	public const SCOPES          = array( 'zl:read', 'zl:translate', self::SCOPE_CONFIGURE, self::SCOPE_APPROVE );
	public const ADMIN_PAGE = 'zl-mcp-oauth';
	public const ADMIN_ACT  = 'zl_mcp_oauth_decide';

	private const MAX_REGISTER_BYTES = 16384;

	/** @var list<string>|null Active OAuth scopes for the current request (null when not OAuth Bearer). */
	private static ?array $active_scopes = null;

	private static bool $in_tool_call = false;

	/** Re-entrancy guard: third-party map_meta_cap / option filters can call wp_get_current_user() mid-resolution. */
	private static bool $resolving = false;

	private OAuthStore $store;

	public function __construct( private readonly License $license, ?OAuthStore $store = null ) {
		$this->store = $store ?? new OAuthStore();
	}

	public function register(): void {
		add_filter( 'determine_current_user', array( $this, 'determineCurrentUser' ), 25 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// Priority PHP_INT_MAX survives third-party rest_pre_dispatch filters (e.g. ACF returning null at 10).
		add_filter( 'rest_pre_dispatch', array( $this, 'guardBearerRoute' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guardBearerRoute' ), 1, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'addWwwAuthenticate' ), 10, 3 );
		add_action( 'admin_menu', array( $this, 'registerConsentPage' ) );
		add_action( 'load-admin_page_' . self::ADMIN_PAGE, array( $this, 'sendConsentHeaders' ) );
		add_action( 'admin_post_' . self::ADMIN_ACT, array( $this, 'handleConsentPost' ) );
		add_action(
			'delete_expired_transients',
			static function (): void {
				OAuthStore::purgeExpiredRateRows();
			},
			10,
			0
		);
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- prefix check only.
		if ( str_starts_with( $path, '/.well-known/oauth-' ) ) {
			self::registerWellKnown();
		}
	}

	/** Hook `/.well-known/oauth-*` discovery without loading the rest of `McpRemote` on normal visits. */
	public static function registerWellKnown(): void {
		add_action( 'init', array( self::class, 'serveWellKnown' ), 1 );
	}

	public static function setInToolCall( bool $in ): void {
		self::$in_tool_call = $in;
	}

	/** @return list<string>|null */
	public static function activeScope(): ?array {
		return self::$active_scopes;
	}

	public static function resetRequestState(): void {
		self::$active_scopes = null;
		self::$in_tool_call  = false;
		self::$resolving     = false;
		OAuthStore::forgetIpRate();
	}

	public static function resourceUrl(): string {
		return rtrim( esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . Server::ROUTE ) ), '/' );
	}

	/** @return array<string,mixed> */
	public static function protectedResourceMetadata(): array {
		$resource = self::resourceUrl();
		return array(
			'resource'                 => $resource,
			'authorization_servers'    => array( $resource ),
			'scopes_supported'         => self::SCOPES,
			'bearer_methods_supported' => array( 'header' ),
		);
	}

	/** @return array<string,mixed> */
	public static function authorizationServerMetadata(): array {
		return array(
			'issuer'                                => self::resourceUrl(),
			'authorization_endpoint'                => admin_url( 'admin.php?page=' . self::ADMIN_PAGE ),
			'token_endpoint'                        => esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . '/mcp/oauth-token' ) ),
			'registration_endpoint'                 => esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . '/mcp/oauth-register' ) ),
			'revocation_endpoint'                   => esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . '/mcp/oauth-revoke' ) ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                      => self::SCOPES,
			'client_id_metadata_document_supported' => true,
		);
	}

	/**
	 * OIDC Discovery 1.0 superset for `openid-configuration` routes: adds the three required OIDC
	 * provider fields (`jwks_uri`, `subject_types_supported`, `id_token_signing_alg_values_supported`)
	 * so MCP SDK clients parse the path-appended fallback when Apache blocks root `/.well-known/*`.
	 *
	 * @return array<string,mixed>
	 */
	public static function oidcMetadata(): array {
		return self::authorizationServerMetadata() + array(
			'jwks_uri'                              => esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . '/mcp/oauth-jwks' ) ),
			'subject_types_supported'               => array( 'public' ),
			'id_token_signing_alg_values_supported' => array( 'RS256' ),
		);
	}

	/** @return array<string,mixed>|null Matching well-known payload, or null when path is unrelated. */
	public static function wellKnownPayload( string $path ): ?array {
		if ( ! SiteOptions::mcpRemote() || ! Server::isSecure() ) {
			return null;
		}
		$clean    = rtrim( $path, '/' );
		$res_path = rtrim( (string) wp_parse_url( self::resourceUrl(), PHP_URL_PATH ), '/' );
		if ( '/.well-known/oauth-protected-resource' === $clean || '/.well-known/oauth-protected-resource' . $res_path === $clean ) {
			return self::protectedResourceMetadata();
		}
		if ( '/.well-known/oauth-authorization-server' === $clean
			|| '/.well-known/oauth-authorization-server' . $res_path === $clean ) {
			return self::authorizationServerMetadata();
		}
		if ( '/.well-known/openid-configuration' === $clean
			|| '/.well-known/openid-configuration' . $res_path === $clean ) {
			return self::oidcMetadata();
		}
		return null;
	}

	public static function serveWellKnown(): void {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- method check only.
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}
		$payload = self::wellKnownPayload( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- fixed path match.
		if ( null === $payload ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		if ( 'GET' === $method ) {
			echo (string) wp_json_encode( $payload ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response.
		}
		exit;
	}

	public function routes(): void {
		$ns = Server::ROUTE_NAMESPACE;
		// Public OAuth 2.1 endpoints (RFC 9728, 8414, 7591, 7009): intentionally unauthenticated;
		// each gate enforces opt-in, HTTPS and IP rate limit (DCR also enforces Pro license).
		$public = array(
			'/mcp/oauth-protected-resource'                => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( self::protectedResourceMetadata(), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			'/mcp/oauth-authorization-server'              => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( self::authorizationServerMetadata(), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			// Path-appended discovery routes (OIDC Discovery 1.0 / MCP OAuth fallback): reach WP even when Apache blocks root `/.well-known/*`.
			'/mcp/\.well-known/openid-configuration'       => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( self::oidcMetadata(), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			'/mcp/\.well-known/oauth-authorization-server' => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( self::authorizationServerMetadata(), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			'/mcp/\.well-known/oauth-protected-resource'   => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( self::protectedResourceMetadata(), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			'/mcp/oauth-jwks'                              => array( 'GET', static fn(): \WP_REST_Response => new \WP_REST_Response( array( 'keys' => array() ), 200, array( 'Cache-Control' => 'no-store' ) ), array( $this, 'publicMetadataGate' ) ),
			'/mcp/oauth-register'                          => array( 'POST', array( $this, 'handleRegister' ), array( $this, 'publicRegisterGate' ) ),
			'/mcp/oauth-token'                             => array( 'POST', array( $this, 'handleToken' ), fn() => $this->publicIpGate( 'tok', 60, 300 ) ),
			'/mcp/oauth-revoke'                            => array( 'POST', array( $this, 'handleRevoke' ), fn() => $this->publicIpGate( 'rev', 60, 300 ) ),
		);
		foreach ( $public as $route => list( $method, $cb, $perm ) ) {
			register_rest_route(
				$ns,
				$route,
				array(
					'methods'             => $method,
					'callback'            => $cb,
					'permission_callback' => $perm,
				)
			);
		}
		register_rest_route(
			$ns,
			'/mcp-connections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'listConnections' ),
				'permission_callback' => static fn(): bool => Authz::translator(),
			)
		);
		register_rest_route(
			$ns,
			'/mcp-connections/(?P<id>[a-f0-9]{16,32})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revokeConnection' ),
				'permission_callback' => static fn() => Authz::translator() ? RateLimit::check( 'write' ) : false,
			)
		);
		// POST alias for shared Apache hosts (e.g. ModSecurity / Limit) that block HTTP DELETE with 403.
		register_rest_route(
			$ns,
			'/mcp-connections/(?P<id>[a-f0-9]{16,32})/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'revokeConnection' ),
				'permission_callback' => static fn() => Authz::translator() ? RateLimit::check( 'write' ) : false,
			)
		);
		register_rest_route(
			$ns,
			'/mcp-connections/(?P<id>[a-f0-9]{16,32})/scope',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'updateConnectionScope' ),
				'permission_callback' => array( $this, 'canUpdateScope' ),
			)
		);
		register_rest_route(
			$ns,
			'/mcp/auth-probe',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handleAuthProbe' ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			)
		);
	}

	/**
	 * Defense-in-depth: an OAuth Bearer session may only dispatch `/zero-lingua/v1/mcp`
	 * (or internal `/zero-lingua/v1/mcp/*` sub-requests from Server::handleToolCall()).
	 *
	 * @param mixed            $result
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function guardBearerRoute( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || null === self::$active_scopes ) {
			return $result;
		}
		$route = '/' . ltrim( (string) $request->get_route(), '/' );
		$mcp   = '/' . Server::ROUTE_NAMESPACE . Server::ROUTE;
		if ( $mcp === $route || ( self::$in_tool_call && str_starts_with( $route, $mcp . '/' ) ) ) {
			return $result;
		}
		return new \WP_Error( 'rest_forbidden', __( 'OAuth MCP tokens are restricted to the MCP endpoint.', 'zero-lingua' ), array( 'status' => 403 ) );
	}

	/**
	 * Attach RFC 9728 `WWW-Authenticate` header on HTTP 401 responses from `/zero-lingua/v1/mcp`.
	 *
	 * @param mixed            $result
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function addWwwAuthenticate( $result, $server, $request ) {
		unset( $server );
		if ( $result instanceof \WP_REST_Response && 401 === $result->get_status() && Server::ROUTE_NAMESPACE . Server::ROUTE === ltrim( (string) $request->get_route(), '/' ) ) {
			$meta = esc_url_raw( rest_url( Server::ROUTE_NAMESPACE . '/mcp/oauth-protected-resource' ) );
			$hdr  = 'Bearer resource_metadata="' . $meta . '", scope="zl:read zl:translate"';
			if ( '' !== self::authorizationHeader() ) {
				$hdr .= ', error="invalid_token"';
			}
			$result->header( 'WWW-Authenticate', $hdr, true );
		}
		return $result;
	}

	/** @return true|\WP_Error */
	public function publicMetadataGate() {
		if ( ! SiteOptions::mcpRemote() ) {
			return new \WP_Error( 'mcp_remote_disabled', __( 'Remote MCP is disabled on this site.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		if ( ! Server::isSecure() ) {
			return new \WP_Error( 'https_required', __( 'Remote MCP requires HTTPS.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** @return true|\WP_Error */
	public function publicRegisterGate() {
		$base = $this->publicMetadataGate();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		if ( ! $this->license->knownUnlocked() ) {
			return new \WP_Error( 'license_required', __( 'Remote MCP requires an active Zerø Lingua Pro license.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		$ip = OAuthStore::checkIpRate( 'reg', 10, 3600 );
		return is_wp_error( $ip ) ? $ip : OAuthStore::checkIpRate( 'reg', 60, 3600, global: true );
	}

	/** @return true|\WP_Error */
	private function publicIpGate( string $bucket, int $limit, int $window ) {
		$base = $this->publicMetadataGate();
		return is_wp_error( $base ) ? $base : OAuthStore::checkIpRate( $bucket, $limit, $window );
	}

	/** @param \WP_REST_Request $request */
	public function handleRegister( $request ): \WP_REST_Response {
		$ct = strtolower( trim( (string) $request->get_header( 'content-type' ) ) );
		if ( ! str_starts_with( $ct, 'application/json' ) ) {
			return self::oauthError( 'invalid_client_metadata', 'Content-Type must be application/json.', 415 );
		}
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_REGISTER_BYTES ) {
			return self::oauthError( 'invalid_client_metadata', 'Registration payload too large.', 413 );
		}
		$body = json_decode( $raw, true, 16 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $body ) || array_is_list( $body ) ) {
			return self::oauthError( 'invalid_client_metadata', 'Malformed JSON body.' );
		}
		if ( isset( $body['token_endpoint_auth_method'] ) && 'none' !== $body['token_endpoint_auth_method'] ) {
			return self::oauthError( 'invalid_client_metadata', 'Only public PKCE clients (token_endpoint_auth_method=none) are supported.' );
		}
		$registered = $this->store->registerClient( $body );
		if ( is_wp_error( $registered ) ) {
			$status = is_array( $registered->get_error_data() ) ? (int) ( $registered->get_error_data()['status'] ?? 400 ) : 400;
			return self::oauthError( (string) $registered->get_error_code(), (string) $registered->get_error_message(), $status );
		}
		return new \WP_REST_Response( $registered, 201, array( 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' ) );
	}

	/** @param \WP_REST_Request $request */
	public function handleToken( $request ): \WP_REST_Response {
		$params     = self::requestParams( $request );
		$grant_type = is_string( $params['grant_type'] ?? null ) ? $params['grant_type'] : '';
		if ( ! in_array( $grant_type, array( 'authorization_code', 'refresh_token' ), true ) ) {
			return self::oauthError( 'unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.' );
		}
		if ( ! $this->license->unlocked() ) {
			return self::oauthError( 'invalid_grant', 'An active Zerø Lingua Pro license is required.' );
		}
		$resource = is_string( $params['resource'] ?? null ) ? rtrim( trim( $params['resource'] ), '/' ) : '';
		if ( '' !== $resource && ! hash_equals( self::resourceUrl(), $resource ) ) {
			return self::oauthError( 'invalid_target', 'Resource does not match this MCP endpoint.' );
		}
		$user_check = static function ( int $uid, string $scope = '' ): bool {
			if ( ! self::userCanTranslate( $uid ) ) {
				return false;
			}
			$scopes = explode( ' ', $scope );
			if ( in_array( self::SCOPE_CONFIGURE, $scopes, true ) && ! user_can( $uid, 'manage_options' ) ) {
				return false;
			}
			if ( in_array( self::SCOPE_APPROVE, $scopes, true ) && ! Authz::userCanApprove( $uid ) ) {
				return false;
			}
			return true;
		};
		if ( 'authorization_code' === $grant_type ) {
			$issued = $this->store->exchangeCode(
				is_string( $params['code'] ?? null ) ? $params['code'] : '',
				is_string( $params['client_id'] ?? null ) ? $params['client_id'] : '',
				is_string( $params['redirect_uri'] ?? null ) ? $params['redirect_uri'] : '',
				is_string( $params['code_verifier'] ?? null ) ? $params['code_verifier'] : '',
				$resource,
				$user_check,
				self::resourceUrl()
			);
		} else {
			$issued = $this->store->rotateRefreshToken(
				is_string( $params['refresh_token'] ?? null ) ? $params['refresh_token'] : '',
				is_string( $params['client_id'] ?? null ) ? $params['client_id'] : '',
				$user_check,
				self::resourceUrl()
			);
		}
		if ( null === $issued ) {
			return self::oauthError( 'invalid_grant', 'Invalid, expired or already used grant.' );
		}
		unset( $issued['family_id'] );
		return new \WP_REST_Response( $issued, 200, array( 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' ) );
	}

	/** @param \WP_REST_Request $request */
	public function handleRevoke( $request ): \WP_REST_Response {
		$params = self::requestParams( $request );
		$token  = is_string( $params['token'] ?? null ) ? trim( $params['token'] ) : '';
		if ( '' !== $token && 'locked' === $this->store->revokeByToken( $token ) ) {
			return self::oauthError( 'temporarily_unavailable', 'OAuth store is temporarily busy. Please retry.', 503 );
		}
		return new \WP_REST_Response( array( 'revoked' => true ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Live scope editing requires a browser cookie session + valid wp_rest nonce (L27887).
	 *
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error|false
	 */
	public function canUpdateScope( $request ) {
		if ( ! Authz::translator() ) {
			return false;
		}
		$nonce = trim( self::str( $request->get_header( 'X-WP-Nonce' ) ?: $request->get_param( '_wpnonce' ) ) );
		if ( ( function_exists( 'did_action' ) && did_action( 'application_password_did_authenticate' ) > 0 )
			|| '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( $nonce, 'wp_rest' )
			|| ( function_exists( 'wp_validate_auth_cookie' ) && (int) wp_validate_auth_cookie( '', 'logged_in' ) !== get_current_user_id() ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Editing connection permissions requires a signed-in browser session.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		return RateLimit::check( 'write' );
	}

	public function listConnections(): \WP_REST_Response {
		return new \WP_REST_Response(
			array( 'connections' => $this->store->listGrants( get_current_user_id(), current_user_can( 'manage_options' ) ) ),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revokeConnection( $request ) {
		$res = $this->store->revokeById( self::str( $request->get_param( 'id' ) ), get_current_user_id(), current_user_can( 'manage_options' ) );
		if ( 'forbidden' === $res ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot revoke another user’s connection.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		if ( 'not_found' === $res ) {
			return new \WP_Error( 'not_found', __( 'Connection not found.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		if ( 'locked' === $res ) {
			return new \WP_Error( 'server_error', __( 'OAuth store is temporarily busy. Please retry.', 'zero-lingua' ), array( 'status' => 503 ) );
		}
		return new \WP_REST_Response( array( 'revoked' => true ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Update an active OAuth connection's scopes live (no revoke/re-authorize needed).
	 * Clamps `zl:configure` and `zl:approve` against both the grant owner's and the actor's capabilities.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function updateConnectionScope( $request ) {
		$id         = self::str( $request->get_param( 'id' ) );
		$body       = self::requestParams( $request );
		$tier       = self::str( $body['tier'] ?? $request->get_param( 'tier' ) ?? '' );
		$configure  = ! empty( $body['configure'] );
		$approve    = ! empty( $body['approve'] );
		$is_admin   = current_user_can( 'manage_options' );
		$actor_appr = $is_admin || Authz::canApprove();
		if ( ! in_array( $tier, array( 'read', 'translate' ), true ) ) {
			return new \WP_Error( 'invalid_scope', __( 'Invalid permission level.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		$res = $this->store->updateScopeById(
			$id,
			get_current_user_id(),
			$is_admin,
			static function ( int $grant_uid ) use ( $tier, $configure, $approve, $is_admin, $actor_appr ): ?string {
				if ( $grant_uid <= 0 ) {
					return null;
				}
				$parts = 'translate' === $tier ? array( 'zl:read', 'zl:translate' ) : array( 'zl:read' );
				$owner_admin = function_exists( 'user_can' ) ? user_can( $grant_uid, 'manage_options' ) : $is_admin;
				if ( $configure && $is_admin && $owner_admin ) {
					$parts[] = self::SCOPE_CONFIGURE;
				}
				if ( $approve && $actor_appr && Authz::userCanApprove( $grant_uid ) ) {
					$parts[] = self::SCOPE_APPROVE;
				}
				return implode( ' ', array_values( array_intersect( self::SCOPES, $parts ) ) );
			}
		);
		if ( 'forbidden' === $res['status'] ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot modify another user’s connection.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		if ( 'not_found' === $res['status'] ) {
			return new \WP_Error( 'not_found', __( 'Connection not found.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		if ( 'invalid_scope' === $res['status'] ) {
			return new \WP_Error( 'invalid_scope', __( 'Invalid permission level.', 'zero-lingua' ), array( 'status' => 400 ) );
		}
		if ( 'locked' === $res['status'] ) {
			return new \WP_Error( 'server_error', __( 'OAuth store is temporarily busy. Please retry.', 'zero-lingua' ), array( 'status' => 503 ) );
		}
		return new \WP_REST_Response( array( 'id' => $id, 'scope' => $res['scope'] ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Self-diagnostic for Settings → Agents & CLI: verifies whether the web server (Apache/Nginx/proxy)
	 * passes the `Authorization` HTTP header through to PHP.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function handleAuthProbe( $request ): \WP_REST_Response {
		$probe = self::str( $request->get_param( 'probe' ) );
		$valid = 1 === preg_match( '/^zl-probe-[a-f0-9]{16,64}$/', $probe );
		$hdr   = self::authorizationHeader();
		$ok    = $valid && '' !== $hdr && hash_equals( 'Bearer ' . $probe, $hdr );
		$srv   = is_string( $_SERVER['SERVER_SOFTWARE'] ?? null ) ? sanitize_text_field( (string) $_SERVER['SERVER_SOFTWARE'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- diagnostic label only.
		return new \WP_REST_Response(
			array(
				'ok'     => $ok,
				'apache' => str_contains( strtolower( $srv ), 'apache' ),
			),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * Authenticate Bearer tokens STRICTLY on `/zero-lingua/v1/mcp` (never wp-admin, wp/v2, plain /index.php
	 * without rest_route, or extra query params), checking license, translator rights and audience resource.
	 *
	 * @param int|false $user_id
	 * @return int|false
	 */
	public function determineCurrentUser( $user_id ) {
		if ( self::$resolving ) {
			return $user_id;
		}
		self::$resolving = true;
		try {
			self::$active_scopes = null;
			if ( ! empty( $user_id ) || ! SiteOptions::mcpRemote() || ! Server::isSecure() || is_admin() ) {
				return $user_id;
			}
			$hdr = self::authorizationHeader();
			if ( '' === $hdr || 1 !== preg_match( '/^Bearer\s+([a-f0-9]{64})$/i', $hdr, $m ) ) {
				return $user_id;
			}
			if ( ! self::isExactMcpEndpointRequest() || ! $this->license->knownUnlocked() ) {
				return $user_id;
			}
			$grant = $this->store->verifyAccessToken( $m[1] );
			if ( null === $grant ) {
				return $user_id;
			}
			if ( '' !== $grant['resource'] && ! hash_equals( self::resourceUrl(), $grant['resource'] ) ) {
				return $user_id;
			}
			if ( ! self::userCanTranslate( $grant['user_id'] ) ) {
				return $user_id;
			}
			self::$active_scopes = array_values( array_filter( explode( ' ', $grant['scope'] ) ) );
			return $grant['user_id'];
		} finally {
			self::$resolving = false;
		}
	}

	/** @return array<string,string> Security headers for the wp-admin OAuth consent screen. */
	public static function consentHeaders(): array {
		return array(
			'X-Frame-Options'         => 'DENY',
			'Content-Security-Policy' => "frame-ancestors 'none'",
			'Cache-Control'           => 'no-store',
			'Pragma'                  => 'no-cache',
			'Referrer-Policy'         => 'no-referrer',
		);
	}

	/** @return array<string,string> Security headers before redirecting with `?code=`. */
	public static function redirectHeaders(): array {
		return array(
			'Cache-Control'   => 'no-store',
			'Pragma'          => 'no-cache',
			'Referrer-Policy' => 'no-referrer',
		);
	}

	public function sendConsentHeaders(): void {
		if ( ! headers_sent() ) {
			foreach ( self::consentHeaders() as $k => $v ) {
				header( $k . ': ' . $v );
			}
		}
		// Keep the OAuth consent screen free of unrelated wp-admin notices (ours or other plugins').
		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueueConsentStyle' ) );
	}

	/** Scoped editorial styling for the wp-admin OAuth consent card (0 B everywhere else). */
	public static function enqueueConsentStyle(): void {
		$css = '.zloauth{--surface:#FBF9F3;--ink:#1B1813;--on-ink:#F4F0E8;--fg:#46443c;--fg-muted:#787368;--line:#E4DDCE;--clay:#6E3050;max-inline-size:540px;margin:28px auto;padding:32px 32px 24px;background:var(--surface);border:1px solid var(--line);border-radius:14px;box-shadow:0 1px 2px rgba(120,110,95,.06);font-family:"Outfit",-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:var(--fg);-webkit-font-smoothing:antialiased}'
			. '.zloauth *,.zloauth *::before,.zloauth *::after{box-sizing:border-box}'
			. '.zloauth__brand{display:flex;align-items:center;gap:10px;margin-block-end:20px}'
			. '.zloauth__seal{display:inline-flex;align-items:center;justify-content:center;inline-size:28px;block-size:28px;border-radius:7px;background:var(--clay);color:#FFF8FB;font-size:14px;font-weight:500;flex:none}'
			. '.zloauth__brand-name{font-size:14px;font-weight:500;color:var(--ink)}'
			. '.zloauth__title{margin:0 0 6px;padding:0;font-size:22px;font-weight:500;color:var(--ink);letter-spacing:-.015em;line-height:1.25}'
			. '.zloauth__lead{margin:0 0 24px;font-size:14px;line-height:1.5;color:var(--fg)}'
			. '.zloauth__host{display:inline-block;padding:1px 6px;border-radius:5px;background:rgba(27,24,19,.06);font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:12.5px;color:var(--ink)}'
			. '.zloauth__err{margin:0;padding:12px 14px;border-inline-start:3px solid var(--clay);background:rgba(110,48,80,.08);border-radius:0 8px 8px 0;font-size:13.5px;color:var(--ink)}'
			. '.zloauth__section{margin:0;padding:0;border:0;min-inline-size:0}'
			. '.zloauth__label{display:block;margin-block-end:8px;padding:0;font-size:11.5px;font-weight:600;text-transform:uppercase;letter-spacing:.06em;color:var(--fg-muted)}'
			. '.zloauth__tiers{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}'
			. '.zloauth__tier{position:relative;display:grid;gap:4px;align-content:start;padding:13px 14px 14px;border:1px solid var(--line);border-radius:10px;background:color-mix(in srgb,#fff 45%,transparent);cursor:pointer;transition:border-color .12s,background-color .12s}'
			. '.zloauth__tier:hover{background:#fff;border-color:color-mix(in srgb,var(--ink) 28%,var(--line))}'
			. '.zloauth__tier:has(:checked){background:#fff;border-color:var(--ink);box-shadow:0 0 0 1px var(--ink)}'
			. '.zloauth__tier:has(:focus-visible){outline:2px solid var(--clay);outline-offset:2px}'
			. '.zloauth__tier input{position:absolute;inline-size:1px;block-size:1px;margin:-1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}'
			. '.zloauth__tier-top{display:flex;align-items:center;justify-content:space-between;gap:8px}'
			. '.zloauth__tier-name{font-size:14px;font-weight:500;color:var(--ink)}'
			. '.zloauth__dot{flex:none;inline-size:14px;block-size:14px;border-radius:50%;border:1.5px solid #c5beaf;transition:border-color .12s,box-shadow .12s}'
			. '.zloauth__tier:has(:checked) .zloauth__dot{border-color:var(--ink);box-shadow:inset 0 0 0 2.5px #fff,inset 0 0 0 7px var(--ink)}'
			. '.zloauth__desc{display:block;font-size:12.5px;line-height:1.45;color:var(--fg-muted)}'
			. '.zloauth__desc::first-letter{text-transform:uppercase}'
			. '.zloauth__note{margin:10px 0 0;font-size:12px;line-height:1.45;color:var(--fg-muted)}'
			. '.zloauth__addon{display:flex;align-items:flex-start;gap:12px;margin-block-start:20px;padding-block-start:18px;border-block-start:1px solid var(--line);cursor:pointer}'
			. '.zloauth__sw{position:relative;flex:none;inline-size:34px;block-size:20px;margin-block-start:1px}'
			. '.zloauth__sw input{position:absolute;inset:0;margin:0;inline-size:100%;block-size:100%;opacity:0;cursor:pointer;z-index:1}'
			. '.zloauth__sw-track{position:absolute;inset:0;border-radius:999px;background:color-mix(in srgb,var(--ink) 18%,var(--surface));transition:background-color .15s}'
			. '.zloauth__sw-track::after{content:"";position:absolute;inset-block-start:2px;inset-inline-start:2px;inline-size:16px;block-size:16px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.2);transition:transform .15s}'
			. '.zloauth__sw input:checked+.zloauth__sw-track{background:var(--ink)}'
			. '.zloauth__sw input:checked+.zloauth__sw-track::after{transform:translateX(14px)}'
			. '.zloauth__sw input:focus-visible+.zloauth__sw-track{outline:2px solid var(--clay);outline-offset:2px}'
			. '.zloauth__addon-head{display:flex;align-items:center;gap:8px;margin-block-end:2px}'
			. '.zloauth__tag{font-size:11px;font-weight:500;padding:1px 7px;border-radius:999px;border:1px solid var(--line);color:var(--fg-muted)}'
			. '.zloauth__acts{display:flex;align-items:center;gap:10px;margin:24px 0 20px}'
			. '.zloauth__btn{display:inline-flex;align-items:center;justify-content:center;min-block-size:40px;padding:0 20px;border-radius:8px;font:inherit;font-size:14px;font-weight:500;cursor:pointer;transition:opacity .12s,border-color .12s}'
			. '.zloauth__btn--primary{border:1px solid var(--ink);background:var(--ink);color:var(--on-ink)}'
			. '.zloauth__btn--primary:hover{opacity:.9}'
			. '.zloauth__btn--ghost{border:1px solid var(--line);background:transparent;color:var(--fg)}'
			. '.zloauth__btn--ghost:hover{border-color:color-mix(in srgb,var(--ink) 35%,var(--line));color:var(--ink)}'
			. '.zloauth__foot{padding-block-start:16px;border-block-start:1px solid var(--line);font-size:12px;line-height:1.55;color:var(--fg-muted)}'
			. '.zloauth__foot p{margin:0 0 4px}.zloauth__foot p:last-child{margin:0}'
			. '.zloauth__foot strong{color:var(--fg);font-weight:500}'
			. '.zloauth__uri{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:11.5px;word-break:break-all;color:var(--fg)}';
		wp_register_style( 'zl-oauth', false, array(), ZERO_LINGUA_VERSION );
		wp_add_inline_style( 'zl-oauth', $css );
		wp_enqueue_style( 'zl-oauth' );
	}

	/** Hidden wp-admin consent screen (WP redirects unauthenticated users through wp-login.php). */
	public function registerConsentPage(): void {
		add_submenu_page( '', __( 'Authorize AI app', 'zero-lingua' ), __( 'Authorize AI app', 'zero-lingua' ), 'read', self::ADMIN_PAGE, array( $this, 'renderConsentPage' ) );
	}

	/**
	 * Validate authorization request parameters (shared by GET consent screen and POST decision handler).
	 *
	 * @param array<string,mixed> $raw
	 * @return array{client:array{client_id:string,client_name:string,client_host:string,redirect_uris:list<string>},redirect_uri:string,code_challenge:string,resource:string,scope:string,state:string}|\WP_Error
	 */
	public function validateAuthorizeParams( array $raw ) {
		$base = $this->publicMetadataGate();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		if ( ! $this->license->unlocked() ) {
			return new \WP_Error( 'license_required', __( 'Remote MCP requires an active Zerø Lingua Pro license.', 'zero-lingua' ) );
		}
		if ( ! Authz::translator() ) {
			return new \WP_Error( 'rest_forbidden', __( 'Your account does not have permission to translate on this site.', 'zero-lingua' ) );
		}
		if ( 'code' !== self::str( $raw['response_type'] ?? '' ) ) {
			return new \WP_Error( 'unsupported_response_type', __( 'Only response_type=code is supported.', 'zero-lingua' ) );
		}
		$client_id = trim( self::str( $raw['client_id'] ?? '' ) );
		$client    = '' !== $client_id ? $this->store->resolveClient( $client_id ) : null;
		if ( null === $client ) {
			return new \WP_Error( 'invalid_client', __( 'Unknown or invalid OAuth client.', 'zero-lingua' ) );
		}
		$redirect_uri = self::str( $raw['redirect_uri'] ?? '' );
		if ( '' === $redirect_uri || ! in_array( $redirect_uri, $client['redirect_uris'], true ) ) {
			return new \WP_Error( 'invalid_redirect_uri', __( 'The redirect_uri does not match this client’s registered URIs.', 'zero-lingua' ) );
		}
		$challenge = self::str( $raw['code_challenge'] ?? '' );
		if ( 'S256' !== self::str( $raw['code_challenge_method'] ?? '' ) || 1 !== preg_match( '/^[A-Za-z0-9\-_]{43,128}$/', $challenge ) ) {
			return new \WP_Error( 'invalid_request', __( 'PKCE with code_challenge_method=S256 and a valid code_challenge is required.', 'zero-lingua' ) );
		}
		$resource = rtrim( trim( self::str( $raw['resource'] ?? '' ) ), '/' );
		if ( '' !== $resource && ! hash_equals( self::resourceUrl(), $resource ) ) {
			return new \WP_Error( 'invalid_target', __( 'Requested resource does not match this site’s MCP endpoint.', 'zero-lingua' ) );
		}
		$scope = self::normalizeScope( trim( self::str( $raw['scope'] ?? '' ) ) );
		if ( null === $scope ) {
			return new \WP_Error( 'invalid_scope', __( 'Unsupported OAuth scope requested.', 'zero-lingua' ) );
		}
		$state = self::str( $raw['state'] ?? '' );
		if ( strlen( $state ) > 512 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $state ) ) {
			return new \WP_Error( 'invalid_request', __( 'Invalid state parameter.', 'zero-lingua' ) );
		}
		return array(
			'client'         => $client,
			'redirect_uri'   => $redirect_uri,
			'code_challenge' => $challenge,
			'resource'       => $resource,
			'scope'          => $scope,
			'state'          => $state,
		);
	}

	public function renderConsentPage(): void {
		$raw   = array_map( static fn( $v ): string => is_string( $v ) ? wp_unslash( $v ) : '', $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth GET authorization request.
		$valid = $this->validateAuthorizeParams( $raw );
		echo '<div class="wrap"><div class="zloauth">';
		echo '<div class="zloauth__brand"><span class="zloauth__seal" aria-hidden="true">ø</span><span class="zloauth__brand-name">Zerø Lingua</span></div>';
		if ( is_wp_error( $valid ) ) {
			echo '<h2 class="zloauth__title">' . esc_html__( 'Authorize AI app', 'zero-lingua' ) . '</h2>';
			echo '<p class="zloauth__err" role="alert">' . esc_html( $valid->get_error_message() ) . '</p></div></div>';
			return;
		}
		$user          = wp_get_current_user();
		$client        = $valid['client'];
		$redirect_host = OAuthStore::hostOf( $valid['redirect_uri'] );
		$ask_translate = str_contains( $valid['scope'], 'zl:translate' );
		/* translators: %s: client application name, such as Claude */
		echo '<h2 class="zloauth__title">' . esc_html( sprintf( __( 'Authorize %s', 'zero-lingua' ), $client['client_name'] ) ) . '</h2>';
		echo '<p class="zloauth__lead">' . wp_kses(
			sprintf(
				/* translators: %1$s: client application name, %2$s: redirect host. */
				__( '%1$s (%2$s) wants to connect to Zerø Lingua on this site.', 'zero-lingua' ),
				'<strong>' . esc_html( $client['client_name'] ) . '</strong>',
				'<span class="zloauth__host">' . esc_html( $redirect_host ) . '</span>'
			),
			array( 'strong' => array(), 'span' => array( 'class' => array() ) )
		) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ADMIN_ACT, '_zl_oauth_nonce' );
		$hidden = array(
			'action'                => self::ADMIN_ACT,
			'response_type'         => 'code',
			'client_id'             => $client['client_id'],
			'redirect_uri'          => $valid['redirect_uri'],
			'code_challenge'        => $valid['code_challenge'],
			'code_challenge_method' => 'S256',
			'resource'              => $valid['resource'],
			'state'                 => $valid['state'],
		);
		foreach ( $hidden as $name => $val ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '">';
		}
		echo '<fieldset class="zloauth__section"><legend class="zloauth__label">' . esc_html__( 'Permissions', 'zero-lingua' ) . '</legend>';
		echo '<div class="zloauth__tiers">';
		echo '<label class="zloauth__tier"><input type="radio" name="scope" value="zl:read"' . ( $ask_translate ? '' : ' checked' ) . '><span class="zloauth__tier-top"><span class="zloauth__tier-name">' . esc_html__( 'Read only', 'zero-lingua' ) . '</span><span class="zloauth__dot" aria-hidden="true"></span></span><span class="zloauth__desc">' . esc_html__( 'check translation status, lists and strings.', 'zero-lingua' ) . '</span></label>';
		echo '<label class="zloauth__tier"><input type="radio" name="scope" value="zl:read zl:translate"' . ( $ask_translate ? ' checked' : '' ) . '><span class="zloauth__tier-top"><span class="zloauth__tier-name">' . esc_html__( 'Read and translate', 'zero-lingua' ) . '</span><span class="zloauth__dot" aria-hidden="true"></span></span><span class="zloauth__desc">' . esc_html__( 'also save draft translations and queue AI translations.', 'zero-lingua' ) . '</span></label>';
		echo '</div>';
		$can_approve = Authz::canApprove();
		echo '<p class="zloauth__note">' . esc_html( $can_approve ? __( '«Keep original» stays in the panel.', 'zero-lingua' ) : __( 'Approving and «keep original» stay in the panel.', 'zero-lingua' ) ) . '</p></fieldset>';
		if ( current_user_can( 'manage_options' ) ) { // opt-in switch on the left, off whatever the app asked (L27841)
			echo '<label class="zloauth__addon"><span class="zloauth__sw"><input type="checkbox" role="switch" name="configure" value="1"><span class="zloauth__sw-track" aria-hidden="true"></span></span><span><span class="zloauth__addon-head"><span class="zloauth__tier-name">' . esc_html__( 'Adjust writing style', 'zero-lingua' ) . '</span><span class="zloauth__tag">' . esc_html__( 'Optional', 'zero-lingua' ) . '</span></span><span class="zloauth__desc">' . esc_html__( 'update the site brief, the tone of each language and the glossary for future translations.', 'zero-lingua' ) . '</span></span></label>';
		}
		if ( $can_approve ) { // opt-in switch, off whatever the app asked; approval publishes live within WordPress capabilities
			echo '<label class="zloauth__addon"><span class="zloauth__sw"><input type="checkbox" role="switch" name="approve" value="1"><span class="zloauth__sw-track" aria-hidden="true"></span></span><span><span class="zloauth__addon-head"><span class="zloauth__tier-name">' . esc_html__( 'Approve and publish translations', 'zero-lingua' ) . '</span><span class="zloauth__tag">' . esc_html__( 'Optional', 'zero-lingua' ) . '</span></span><span class="zloauth__desc">' . esc_html__( 'sign off draft translations so they go live for visitors, within your WordPress publishing permissions.', 'zero-lingua' ) . '</span></span></label>';
		}
		echo '<div class="zloauth__acts">';
		echo '<button type="submit" name="decision" value="approve" class="zloauth__btn zloauth__btn--primary">' . esc_html__( 'Authorize', 'zero-lingua' ) . '</button>';
		echo '<button type="submit" name="decision" value="deny" class="zloauth__btn zloauth__btn--ghost">' . esc_html__( 'Cancel', 'zero-lingua' ) . '</button>';
		echo '</div></form><div class="zloauth__foot">';
		echo '<p>' . wp_kses(
			sprintf(
				/* translators: %s: WordPress username. */
				__( 'Signed in as %s. The app acts only with your permissions.', 'zero-lingua' ),
				'<strong>' . esc_html( $user->user_login ) . '</strong>'
			),
			array( 'strong' => array() )
		) . '</p>';
		echo '<p>' . wp_kses(
			sprintf(
				/* translators: %s: exact OAuth redirect URI where the authorization code will be sent. */
				__( 'Redirect URL: %s', 'zero-lingua' ),
				'<span class="zloauth__uri">' . esc_html( $valid['redirect_uri'] ) . '</span>'
			),
			array( 'span' => array( 'class' => array() ) )
		) . '</p>';
		echo '</div></div></div>';
	}

	public function handleConsentPost(): void {
		check_admin_referer( self::ADMIN_ACT, '_zl_oauth_nonce' );
		$raw   = array_map( static fn( $v ): string => is_string( $v ) ? wp_unslash( $v ) : '', $_POST );
		$valid = $this->validateAuthorizeParams( $raw );
		if ( is_wp_error( $valid ) ) {
			wp_die( esc_html( $valid->get_error_message() ), esc_html__( 'Authorization error', 'zero-lingua' ), array( 'response' => 400 ) );
		}
		$redirect = $valid['redirect_uri'];
		$query    = '' !== $valid['state'] ? array( 'state' => $valid['state'] ) : array();
		if ( 'approve' !== (string) ( $raw['decision'] ?? '' ) ) {
			$query['error'] = 'access_denied';
		} else {
			$c    = $valid['client'];
			$code = $this->store->issueCode( $c['client_id'], $c['client_name'], OAuthStore::hostOf( $redirect ), $redirect, $valid['code_challenge'], get_current_user_id(), self::grantedScope( $valid['scope'], ! empty( $raw['configure'] ), ! empty( $raw['approve'] ) ), $valid['resource'] );
			if ( '' === $code ) {
				wp_die( esc_html__( 'OAuth store is temporarily busy. Please retry.', 'zero-lingua' ), esc_html__( 'Authorization error', 'zero-lingua' ), array( 'response' => 503 ) );
			}
			$query['code'] = $code;
		}
		if ( ! headers_sent() ) {
			foreach ( self::redirectHeaders() as $k => $v ) {
				header( $k . ': ' . $v );
			}
		}
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $query ), $redirect ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External redirect_uri verified byte-for-byte against registered client URIs.
		exit;
	}

	/** Strictly check that the incoming HTTP request targets `/zero-lingua/v1/mcp` and nothing else. */
	public static function isExactMcpEndpointRequest(): bool {
		if ( isset( $_POST['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing isolation guard.
			return false;
		}
		$target    = '/' . Server::ROUTE_NAMESPACE . Server::ROUTE;
		$req_path  = rtrim( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- exact path comparison.
		$resource  = self::resourceUrl();
		$mcp_path  = rtrim( (string) wp_parse_url( $resource, PHP_URL_PATH ), '/' );
		$mcp_query = (string) wp_parse_url( $resource, PHP_URL_QUERY );
		$home_path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing check only.
			if ( array( 'rest_route' ) !== array_keys( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- forbid extra GET params.
				return false;
			}
			$route   = is_string( $_GET['rest_route'] ) ? rtrim( wp_unslash( $_GET['rest_route'] ), '/' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact comparison.
			$allowed = array( $home_path, $home_path . '/index.php' );
			if ( '' === $mcp_query && '' !== $mcp_path ) {
				$allowed[] = $mcp_path;
			}
			return $target === $route && in_array( $req_path, $allowed, true );
		}
		if ( array() !== $_GET || '' !== $mcp_query ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- forbid extra GET params and plain-permalink bypass.
			return false;
		}
		if ( '' === self::str( get_option( 'permalink_structure', '/%postname%/' ) ) ) {
			return false;
		}
		$prefix = '/' . trim( rest_get_url_prefix(), '/' ) . $target;
		return '' !== $mcp_path && str_ends_with( $mcp_path, $prefix ) && $req_path === $mcp_path;
	}

	private static function authorizationHeader(): string {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				return trim( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- matched by bearer regex.
			}
		}
		foreach ( array( 'apache_request_headers', 'getallheaders' ) as $fn ) {
			if ( function_exists( $fn ) ) {
				foreach ( (array) $fn() as $k => $v ) {
					if ( 'authorization' === strtolower( (string) $k ) && is_string( $v ) && '' !== trim( $v ) ) {
						return trim( $v );
					}
				}
			}
		}
		return '';
	}

	private static function normalizeScope( string $raw ): ?string {
		if ( '' === $raw ) {
			return 'zl:read zl:translate';
		}
		$parts = array_values( array_unique( array_filter( (array) preg_split( '/\s+/', $raw ) ) ) );
		if ( array() === $parts ) {
			return 'zl:read zl:translate';
		}
		foreach ( $parts as $s ) {
			if ( ! in_array( $s, self::SCOPES, true ) ) {
				return null;
			}
		}
		return implode( ' ', array_values( array_intersect( self::SCOPES, $parts ) ) );
	}

	/**
	 * What the consent grants: the radio's scope, plus opt-in switches (zl:configure for admins,
	 * zl:approve for users who can publish) only when explicitly ticked on the consent screen.
	 */
	public static function grantedScope( string $scope, bool $configure, bool $approve = false ): string {
		$parts = array_diff( explode( ' ', $scope ), array( self::SCOPE_CONFIGURE, self::SCOPE_APPROVE ) );
		if ( $configure && current_user_can( 'manage_options' ) ) {
			$parts[] = self::SCOPE_CONFIGURE;
		}
		if ( $approve && Authz::canApprove() ) {
			$parts[] = self::SCOPE_APPROVE;
		}
		return implode( ' ', array_values( array_intersect( self::SCOPES, $parts ) ) );
	}

	private static function userCanTranslate( int $user_id ): bool {
		if ( $user_id <= 0 || ( function_exists( 'get_userdata' ) && ! ( get_userdata( $user_id ) instanceof \WP_User ) ) ) {
			return false;
		}
		return function_exists( 'user_can' ) ? ( user_can( $user_id, 'edit_posts' ) || user_can( $user_id, Authz::TRANSLATE ) ) : Authz::translator();
	}

	/**
	 * Read parameters from JSON or POST form body (never URL query strings).
	 *
	 * @param \WP_REST_Request $request
	 * @return array<string,mixed>
	 */
	private static function requestParams( $request ): array {
		$ct = strtolower( trim( (string) $request->get_header( 'content-type' ) ) );
		if ( str_starts_with( $ct, 'application/json' ) ) {
			$decoded = json_decode( (string) $request->get_body(), true, 16 );
			return is_array( $decoded ) ? $decoded : array();
		}
		$params = $request->get_body_params();
		if ( is_array( $params ) && array() !== $params ) {
			return $params;
		}
		$parsed = array();
		parse_str( (string) $request->get_body(), $parsed );
		/** @var array<string,mixed> $parsed */
		return $parsed;
	}

	private static function str( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function oauthError( string $code, string $description, int $status = 400 ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'error'             => $code,
				'error_description' => $description,
			),
			$status,
			array( 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache' )
		);
	}
}
