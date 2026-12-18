<?php
/**
 * REST routes for the Settings → License tab: POST /license/activate { key } and POST /license/deactivate. No
 * GET: the panel boots from cfg.license and refreshes from these responses. All gated by `manage_options`.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\License;

final class LicenseRoutes {

	private LicenseConnect $connect;

	public function __construct( private readonly License $license, ?LicenseConnect $connect = null ) {
		$this->connect = $connect ?? new LicenseConnect( $this->license );
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		$this->connect->register();
	}

	public function routes(): void {
		$ns      = 'zero-lingua/v1';
		$can_cfg = static fn() => current_user_can( 'manage_options' );

		register_rest_route(
			$ns,
			'/license/activate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'activate' ),
				'permission_callback' => $can_cfg,
				'args'                => array( 'key' => array( 'required' => true, 'type' => 'string' ) ),
			)
		);
		register_rest_route(
			$ns,
			'/license/deactivate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'deactivate' ),
				'permission_callback' => $can_cfg,
			)
		);
		register_rest_route(
			$ns,
			'/license/connect-start',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'connectStart' ),
				'permission_callback' => $can_cfg,
				'args'                => array(
					'fromAdmin' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function connectStart( $request ) {
		if ( ! LicenseConnect::available() ) {
			return new \WP_Error( 'zl_connect_unavailable', __( 'Enter a license key.', 'zero-lingua' ), array( 'status' => 404 ) );
		}
		$referer    = (string) $request->get_header( 'referer' );
		$from_admin = (bool) $request->get_param( 'fromAdmin' ) || str_contains( $referer, '/wp-admin/' );
		return rest_ensure_response( $this->connect->start( $from_admin ) );
	}

	/** @param \WP_REST_Request $request */
	public function activate( $request ): \WP_REST_Response {
		$raw_key = $request->get_param( 'key' );
		$res     = $this->license->activate( is_scalar( $raw_key ) ? (string) $raw_key : '' );
		return rest_ensure_response( $this->snapshot() + array( 'result' => $res ) );
	}

	public function deactivate(): \WP_REST_Response {
		$res = $this->license->deactivate();
		return rest_ensure_response( $this->snapshot() + array( 'result' => $res ) );
	}

	/**
	 * Status the panel renders. Never includes the key — only whether one is set
	 * and the masked tail, so the key can't be read back out of the API.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		$key      = $this->license->key();
		$from_net = $this->license->isFromNetwork();
		$hide_key = $from_net && ! current_user_can( 'manage_network_options' );
		return array(
			'configured'       => $this->license->isConfigured(),
			'connectAvailable' => LicenseConnect::available(),
			'status'           => $this->license->status(),
			'active'           => $this->license->isActive(),
			'unlocked'         => $this->license->unlocked(),
			'hasKey'           => '' !== $key,
			'maskedKey'        => ( '' !== $key && ! $hide_key ) ? str_repeat( '•', max( 0, strlen( $key ) - 4 ) ) . substr( $key, -4 ) : '',
			'fromNetwork'      => $from_net,
			'expires'          => $this->license->expires(),
		);
	}
}
