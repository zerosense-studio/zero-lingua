<?php
/**
 * Stateless Streamable HTTP MCP server (`/wp-json/zero-lingua/v1/mcp`, Tier 1). Loaded only when `!
 * RequestKind::frontRead() && SiteOptions::mcpRemote()` is true.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\McpRemote;

use ZeroLingua\Abilities\Abilities;
use ZeroLingua\Admin\SettingsTabs;
use ZeroLingua\AI\AiSettings;
use ZeroLingua\Core\SiteOptions;
use ZeroLingua\License\License;
use ZeroLingua\Routing\HomeUrl;
use ZeroLingua\Security\Authz;
use ZeroLingua\Security\RateLimit;

final class Server {

	public const ROUTE_NAMESPACE = 'zero-lingua/v1';
	public const ROUTE           = '/mcp';

	/** Supported MCP Streamable HTTP protocol versions, newest first. */
	public const PROTOCOL_VERSIONS = array(
		'2025-11-25',
		'2025-06-18',
		'2025-03-26',
		'2024-11-05',
	);

	private const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '::1' );
	private const MAX_BODY_BYTES = 1048576; // 1 MiB ceiling on JSON-RPC request payloads.

	public function __construct( private readonly License $license ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		( new OAuth( $this->license ) )->register();
	}

	public function routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle' ),
					'permission_callback' => array( $this, 'canAccess' ),
				),
				array(
					'methods'             => array( 'GET', 'DELETE' ),
					'callback'            => array( $this, 'methodNotAllowed' ),
					'permission_callback' => array( $this, 'canAccess' ),
				),
			)
		);
		add_filter( 'rest_pre_serve_request', array( $this, 'serveEmptyAccepted' ), 10, 4 );
		add_filter( 'rest_post_dispatch', array( $this, 'forceAllowPost' ), 20, 3 );
	}

	/**
	 * Defense-in-depth gate: opt-in, HTTPS (or loopback home_url), Origin CSRF check,
	 * Pro license BEFORE capability checks (no role probing), authenticated translator, rate limit.
	 *
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public function canAccess( $request ) {
		if ( ! SiteOptions::mcpRemote() ) {
			return new \WP_Error( 'mcp_remote_disabled', __( 'Remote MCP is disabled on this site.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		if ( ! self::isSecure() ) {
			return new \WP_Error( 'https_required', __( 'Remote MCP requires HTTPS.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'Authentication required.', 'zero-lingua' ), array( 'status' => 401 ) );
		}
		$origin = trim( (string) $request->get_header( 'origin' ) );
		// Origin CSRF protection guards cookie auth; OAuth Bearer tokens are never sent implicitly by browsers.
		if ( '' !== $origin && null === OAuth::activeScope() && ! self::originAllowed( $origin ) ) {
			return new \WP_Error( 'origin_not_allowed', __( 'Origin not allowed.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		if ( ! $this->license->unlocked() ) {
			return new \WP_Error(
				'license_required',
				/* translators: %1$s: where the license is entered, such as «Open console → settings → license & privacy»; %2$s: its address */
				sprintf( __( 'The MCP surface is part of Zerø Lingua Pro. Activate a license in %1$s (%2$s); the free manual tooling keeps working without one.', 'zero-lingua' ), SettingsTabs::path( 'license' ), SettingsTabs::url( 'license' ) ),
				array( 'status' => 403 )
			);
		}
		if ( ! Authz::translator() ) {
			return new \WP_Error( 'rest_forbidden', __( 'You do not have permission to use Zerø Lingua MCP.', 'zero-lingua' ), array( 'status' => 403 ) );
		}
		$rate = RateLimit::check( 'mcp' );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		return true;
	}

	/** HTTPS required; loopback exception reads home_url() only, never $_SERVER['HTTP_HOST']. */
	public static function isSecure(): bool {
		if ( is_ssl() ) {
			return true;
		}
		$host = trim( strtolower( (string) wp_parse_url( HomeUrl::identity(), PHP_URL_HOST ) ), '[]' );
		return in_array( $host, self::LOOPBACK_HOSTS, true );
	}

	/** Strict scheme://host[:port] match against home_url() to prevent browser CSRF and DNS rebinding. */
	public static function originAllowed( string $origin ): bool {
		$parsed = wp_parse_url( $origin );
		$home   = wp_parse_url( HomeUrl::identity() );
		if ( ! is_array( $parsed ) || ! is_array( $home ) ) {
			return false;
		}
		if ( ( isset( $parsed['path'] ) && '' !== $parsed['path'] ) || isset( $parsed['query'] ) || isset( $parsed['fragment'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}
		$o_scheme = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
		$h_scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
		$o_host   = strtolower( (string) ( $parsed['host'] ?? '' ) );
		$h_host   = strtolower( (string) ( $home['host'] ?? '' ) );
		if ( '' === $o_scheme || '' === $o_host || $o_scheme !== $h_scheme || $o_host !== $h_host ) {
			return false;
		}
		$o_port = (int) ( $parsed['port'] ?? ( 'https' === $o_scheme ? 443 : ( 'http' === $o_scheme ? 80 : 0 ) ) );
		$h_port = (int) ( $home['port'] ?? ( 'https' === $h_scheme ? 443 : ( 'http' === $h_scheme ? 80 : 0 ) ) );
		return $o_port > 0 && $o_port === $h_port;
	}

	/** Stateless Streamable HTTP: no persistent SSE stream or session teardown. */
	public function methodNotAllowed(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'code'    => 'method_not_allowed',
				'message' => __( 'Use POST for stateless MCP requests.', 'zero-lingua' ),
			),
			405,
			array(
				'Allow'         => 'POST',
				'Cache-Control' => 'no-store',
			)
		);
	}

	/**
	 * Keep `Allow: POST` on 405 responses after core's rest_send_allow_header() (priority 10).
	 *
	 * @param mixed            $result
	 * @param mixed            $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function forceAllowPost( $result, $server, $request ) {
		unset( $server );
		if ( $result instanceof \WP_REST_Response && 405 === $result->get_status() && self::ROUTE_NAMESPACE . self::ROUTE === ltrim( (string) $request->get_route(), '/' ) ) {
			$result->header( 'Allow', 'POST', true );
		}
		return $result;
	}

	/**
	 * Send an empty body for HTTP 202 notification responses instead of JSON-encoding `null`.
	 *
	 * @param mixed            $served
	 * @param mixed            $result
	 * @param \WP_REST_Request $request
	 * @param mixed            $server
	 * @return mixed
	 */
	public function serveEmptyAccepted( $served, $result, $request, $server ) {
		unset( $server );
		if ( ! $served && self::ROUTE_NAMESPACE . self::ROUTE === ltrim( (string) $request->get_route(), '/' ) && $result instanceof \WP_REST_Response && 202 === $result->get_status() && null === $result->get_data() ) {
			return true;
		}
		return $served;
	}

	/**
	 * Handle one JSON-RPC 2.0 MCP request over Streamable HTTP.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function handle( $request ): \WP_REST_Response {
		$ver          = self::negotiateVersion( (string) $request->get_header( 'mcp-protocol-version' ) );
		$content_type = trim( (string) $request->get_header( 'content-type' ) );
		if ( ! str_starts_with( strtolower( $content_type ), 'application/json' ) ) {
			return $this->jsonRpcError( null, -32600, 'Content-Type must be application/json', $ver, 415 );
		}
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return $this->jsonRpcError( null, -32600, 'Payload too large', $ver, 413 );
		}
		$msg = json_decode( $raw, true, 32 );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return $this->jsonRpcError( null, -32700, 'Parse error', $ver );
		}
		if ( ! is_array( $msg ) || array_is_list( $msg ) ) {
			return $this->jsonRpcError( null, -32600, 'Invalid Request', $ver );
		}
		$has_id = array_key_exists( 'id', $msg );
		$id     = $has_id ? $msg['id'] : null;
		if ( $has_id && null !== $id && ! is_string( $id ) && ! is_int( $id ) ) {
			return $this->jsonRpcError( null, -32600, 'Invalid Request', $ver );
		}
		if ( '2.0' !== ( $msg['jsonrpc'] ?? null ) || ! is_string( $msg['method'] ?? null ) || '' === $msg['method'] ) {
			return $this->jsonRpcError( $id, -32600, 'Invalid Request', $ver );
		}
		if ( ! $has_id ) {
			return new \WP_REST_Response(
				null,
				202,
				array(
					'Cache-Control'        => 'no-store',
					'MCP-Protocol-Version' => $ver,
				)
			);
		}
		$params = $msg['params'] ?? array();
		if ( ! is_array( $params ) || ( array() !== $params && array_is_list( $params ) ) ) {
			return $this->jsonRpcError( $id, -32602, 'Invalid params', $ver );
		}

		return match ( $msg['method'] ) {
			'initialize' => $this->handleInitialize( $id, $params ),
			'ping'       => $this->jsonRpcResult( $id, new \stdClass(), $ver ),
			'tools/list' => $this->jsonRpcResult( $id, array( 'tools' => $this->listTools() ), $ver ),
			'tools/call' => $this->handleToolCall( $id, $params, $ver ),
			default      => $this->jsonRpcError( $id, -32601, 'Method not found', $ver ),
		};
	}

	/**
	 * @param string|int|null     $id
	 * @param array<string,mixed> $params
	 */
	private function handleInitialize( $id, array $params ): \WP_REST_Response {
		$requested = is_string( $params['protocolVersion'] ?? null ) ? $params['protocolVersion'] : '';
		$ver       = self::negotiateVersion( $requested );
		return $this->jsonRpcResult(
			$id,
			array(
				'protocolVersion' => $ver,
				'capabilities'    => array(
					'tools' => array( 'listChanged' => false ),
				),
				'serverInfo'      => array(
					'name'    => 'zero-lingua',
					'version' => defined( 'ZERO_LINGUA_VERSION' ) ? (string) constant( 'ZERO_LINGUA_VERSION' ) : '0.0.0',
				),
			),
			$ver
		);
	}

	/** @return list<array<string,mixed>> */
	private function listTools(): array {
		$tools = array();
		foreach ( Abilities::tools() as $tool ) {
			if ( ! Abilities::allowed( $tool['name'], $this->license ) || ! self::scopeAllowsTool( $tool ) ) {
				continue;
			}
			$ann  = (array) ( $tool['annotations'] ?? array() );
			$item = array(
				'name'        => $tool['name'],
				'title'       => $tool['title'],
				'description' => $tool['description'],
				'inputSchema' => $tool['input'] ?? array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'annotations' => array(
					'readOnlyHint'    => ! empty( $ann['readonly'] ),
					'destructiveHint' => ! empty( $ann['destructive'] ),
					'idempotentHint'  => ! empty( $ann['idempotent'] ),
					'openWorldHint'   => false,
				),
			);
			if ( isset( $tool['output'] ) ) {
				$item['outputSchema'] = $tool['output'];
			}
			$tools[] = $item;
		}
		return $tools;
	}

	/**
	 * @param string|int|null     $id
	 * @param array<string,mixed> $params
	 */
	private function handleToolCall( $id, array $params, string $ver ): \WP_REST_Response {
		$name = $params['name'] ?? null;
		if ( ! is_string( $name ) || '' === $name ) {
			return $this->jsonRpcError( $id, -32602, 'Invalid params', $ver );
		}
		$arguments = $params['arguments'] ?? array();
		if ( ! is_array( $arguments ) || ( array() !== $arguments && array_is_list( $arguments ) ) ) {
			return $this->jsonRpcError( $id, -32602, 'Invalid params', $ver );
		}

		$found = null;
		foreach ( Abilities::tools() as $tool ) {
			if ( $tool['name'] === $name ) {
				$found = $tool;
				break;
			}
		}
		if ( null === $found ) {
			return $this->jsonRpcError( $id, -32602, 'Unknown tool', $ver );
		}
		if ( ! self::scopeAllowsTool( $found ) ) {
			/* translators: %s: the OAuth scope the tool needs, such as zl:translate */
			$why = sprintf( __( 'This connection was authorized without %s. Reconnect the app and allow it on the consent screen to use this tool.', 'zero-lingua' ), (string) ( $found['scope'] ?? '' ) );
			return $this->jsonRpcResult( $id, self::toolError( new \WP_Error( 'insufficient_scope', $why ) ), $ver );
		}
		if ( ! Abilities::allowed( $found['name'], $this->license ) ) {
			if ( 'translate_set' === $found['name'] && Authz::canAi() && ! ( new AiSettings() )->hasKey() ) {
				return $this->jsonRpcResult(
					$id,
					self::toolError( new \WP_Error( 'no_ai_provider', __( 'No AI provider is configured on this site. Translate the strings directly yourself and save them with save_translations instead.', 'zero-lingua' ) ) ),
					$ver
				);
			}
			return $this->jsonRpcResult(
				$id,
				self::toolError( new \WP_Error( 'rest_forbidden', __( 'You do not have permission to run this tool.', 'zero-lingua' ) ) ),
				$ver
			);
		}
		if ( isset( $found['input'] ) && function_exists( 'rest_validate_value_from_schema' ) ) {
			$valid = rest_validate_value_from_schema( $arguments, $found['input'], 'arguments' );
			if ( is_wp_error( $valid ) ) {
				return $this->jsonRpcError( $id, -32602, 'Invalid params', $ver );
			}
		}

		OAuth::setInToolCall( true );
		try {
			$out = Abilities::run( $found, $arguments );
		} finally {
			OAuth::setInToolCall( false );
		}
		if ( is_wp_error( $out ) ) {
			return $this->jsonRpcResult( $id, self::toolError( $out ), $ver );
		}
		$encoded = wp_json_encode( $out );
		$result  = array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => false === $encoded ? '{}' : $encoded,
				),
			),
			'isError' => false,
		);
		if ( is_array( $out ) || is_object( $out ) ) {
			$result['structuredContent'] = $out;
		}
		return $this->jsonRpcResult( $id, $result, $ver );
	}

	/**
	 * Fail-closed OAuth scope check: an OAuth token runs a tool only when it holds the tool's declared
	 * `scope` (tools.json); a tool without one never runs. No scope implies another (L27841).
	 *
	 * @param array<string,mixed> $tool
	 */
	public static function scopeAllowsTool( array $tool ): bool {
		$active = OAuth::activeScope();
		$scope  = is_scalar( $tool['scope'] ?? null ) ? (string) $tool['scope'] : '';
		return null === $active || in_array( $scope, array_diff( $active, array( '' ) ), true );
	}

	private static function negotiateVersion( string $requested ): string {
		$requested = trim( $requested );
		return in_array( $requested, self::PROTOCOL_VERSIONS, true ) ? $requested : self::PROTOCOL_VERSIONS[0];
	}

	/** @return array{content:list<array{type:string,text:string}>,isError:true} */
	private static function toolError( \WP_Error $error ): array {
		$code = trim( (string) $error->get_error_code() );
		$msg  = trim( wp_strip_all_tags( (string) $error->get_error_message() ) );
		if ( '' === $msg ) {
			$msg = __( 'Request failed.', 'zero-lingua' );
		}
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => '' !== $code ? $code . ': ' . $msg : $msg,
				),
			),
			'isError' => true,
		);
	}

	/**
	 * @param string|int|null $id
	 * @param mixed           $result
	 */
	private function jsonRpcResult( $id, $result, string $ver ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			200,
			self::jsonHeaders( $ver )
		);
	}

	/** @param string|int|null $id */
	private function jsonRpcError( $id, int $code, string $message, string $ver, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => array(
					'code'    => $code,
					'message' => $message,
				),
			),
			$status,
			self::jsonHeaders( $ver )
		);
	}

	/** @return array<string,string> */
	private static function jsonHeaders( string $ver ): array {
		return array(
			'Content-Type'         => 'application/json; charset=utf-8',
			'Cache-Control'        => 'no-store',
			'MCP-Protocol-Version' => $ver,
		);
	}
}
