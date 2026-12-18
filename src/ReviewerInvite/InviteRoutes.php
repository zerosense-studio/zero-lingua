<?php
/**
 * REST routes (`manage_options`) for listing, creating and revoking magic reviewer invite links.
 *
 * @package ZeroLingua
 */

declare(strict_types=1);

namespace ZeroLingua\ReviewerInvite;

final class InviteRoutes {

	private static bool $hooked = false;

	public function __construct( private readonly ReviewerInvite $invites ) {}

	public function register(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public static function resetHookState(): void {
		self::$hooked = false;
	}

	public function routes(): void {
		$ns      = 'zero-lingua/v1';
		$can_cfg = static fn(): bool => current_user_can( 'manage_options' );

		register_rest_route(
			$ns,
			'/reviewer-invites',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'listInvites' ),
					'permission_callback' => $can_cfg,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'createInvite' ),
					'permission_callback' => $can_cfg,
					'args'                => array(
						'allow_ai'   => array( 'type' => 'boolean', 'default' => false ),
						'label'      => array( 'type' => 'string', 'default' => '' ),
						'email'      => array( 'type' => 'string', 'default' => '' ),
						'languages'  => array(
							'required' => true,
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
						),
						'target_url' => array( 'type' => 'string', 'default' => '' ),
						'targetUrl'  => array( 'type' => 'string', 'default' => '' ),
						'days'       => array( 'type' => 'integer', 'default' => ReviewerInvite::DEFAULT_DAYS ),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/reviewer-invites/(?P<id>[a-z0-9]+)/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'revokeInvite' ),
				'permission_callback' => $can_cfg,
			)
		);
	}

	public function listInvites(): \WP_REST_Response {
		return rest_ensure_response( array( 'invites' => $this->invites->listInvites() ) );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function createInvite( $request ) {
		$res = $this->invites->createInvite(
			array(
				'allow_ai'   => $request->get_param( 'allow_ai' ),
				'label'      => $request->get_param( 'label' ),
				'email'      => $request->get_param( 'email' ),
				'languages'  => $request->get_param( 'languages' ),
				'target_url' => $request->get_param( 'target_url' ) ?: $request->get_param( 'targetUrl' ),
				'days'       => $request->get_param( 'days' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return rest_ensure_response( $res + array( 'invites' => $this->invites->listInvites() ) );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revokeInvite( $request ) {
		$raw_id = $request->get_param( 'id' );
		$res    = $this->invites->revokeInvite( is_scalar( $raw_id ) ? (string) $raw_id : '' );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}
}
