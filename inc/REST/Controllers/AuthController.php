<?php
/**
 * Class AuthController
 *
 * JWT token endpoints for REST API v2:
 * - POST /lp/v2/auth/token          issue a token from username/password
 * - POST /lp/v2/auth/token/validate validate a Bearer token
 *
 * @since 4.4.0
 * @version 1.0.0
 */

namespace LearnPress\REST\Controllers;

use LearnPress\REST\AbstractRestController;
use LearnPress\REST\Auth\JwtManager;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit();

class AuthController extends AbstractRestController {
	/**
	 * @var string
	 */
	protected $rest_base = 'auth';

	/**
	 * @var JwtManager
	 */
	private $jwt_manager;

	/**
	 * @param JwtManager|null $jwt_manager
	 */
	public function __construct( JwtManager $jwt_manager = null ) {
		$this->jwt_manager = $jwt_manager ?? new JwtManager();
	}

	/**
	 * Register routes.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/token',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => $this->safe_callback( array( $this, 'create_token' ) ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array(
					'username' => array(
						'description'       => esc_html__( 'The username of the user.', 'learnpress' ),
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_user',
					),
					'password' => array(
						'description' => esc_html__( 'The password of the user. Used as-is, never sanitized.', 'learnpress' ),
						'type'        => 'string',
						'required'    => true,
						// No sanitize_callback: passwords must pass through unchanged.
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/token/validate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => $this->safe_callback( array( $this, 'validate_token' ) ),
				'permission_callback' => array( $this, 'permission_public' ),
			)
		);
	}

	/**
	 * POST /auth/token — issue a JWT for valid credentials.
	 * All credential failures return the same uniform 401 error.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 */
	public function create_token( WP_REST_Request $request ): WP_REST_Response {
		$username = (string) $request->get_param( 'username' );
		// Password is used exactly as submitted — never sanitized or trimmed.
		$password = (string) $request->get_param( 'password' );

		$invalid = function () {
			return $this->response_error(
				'lp_jwt_invalid_credentials',
				esc_html__( 'Invalid username or password.', 'learnpress' ),
				401
			);
		};

		if ( '' === $username || '' === $password ) {
			return $invalid();
		}

		$user = wp_authenticate( $username, $password );
		if ( is_wp_error( $user ) || empty( $user->ID ) ) {
			return $invalid();
		}

		$token = $this->jwt_manager->encode( (int) $user->ID );
		if ( is_wp_error( $token ) ) {
			return $this->response_error(
				$token->get_error_code(),
				$token->get_error_message(),
				500
			);
		}

		$payload    = $this->jwt_manager->decode( $token );
		$expires_in = 0;
		if ( ! is_wp_error( $payload ) && isset( $payload->exp ) ) {
			$expires_in = max( 0, (int) $payload->exp - time() );
		}

		return $this->response_success(
			array(
				'token'      => $token,
				'expires_in' => $expires_in,
				'user'       => array(
					'id'           => (int) $user->ID,
					'login'        => (string) $user->user_login,
					'email'        => (string) $user->user_email,
					'display_name' => (string) $user->display_name,
				),
			),
			esc_html__( 'Token created successfully.', 'learnpress' )
		);
	}

	/**
	 * POST /auth/token/validate — validate the Bearer token of the request.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 */
	public function validate_token( WP_REST_Request $request ): WP_REST_Response {
		$auth_header = (string) $request->get_header( 'authorization' );

		$token = '';
		if ( stripos( $auth_header, 'bearer ' ) === 0 ) {
			$token = trim( substr( $auth_header, 7 ) );
		}

		if ( '' === $token ) {
			return $this->response_error(
				'lp_jwt_no_token',
				esc_html__( 'No Bearer token provided.', 'learnpress' ),
				401
			);
		}

		$payload = $this->jwt_manager->decode( $token );
		if ( is_wp_error( $payload ) ) {
			return $this->response_error(
				$payload->get_error_code(),
				$payload->get_error_message(),
				401
			);
		}

		return $this->response_success(
			array(
				'valid'      => true,
				'user_id'    => (int) $payload->data->user->id,
				'expires_at' => isset( $payload->exp ) ? (int) $payload->exp : 0,
			),
			esc_html__( 'Token is valid.', 'learnpress' )
		);
	}
}
