<?php
/**
 * Class JwtAuthenticator
 *
 * Authenticates REST requests carrying a Bearer token against lp/v2.
 * Hooks into determine_current_user (priority 25) and surfaces token
 * errors via rest_authentication_errors, only for lp/v2 routes.
 *
 * @since 4.4.0
 * @version 1.0.0
 */

namespace LearnPress\REST\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit();

class JwtAuthenticator {
	const ROUTE_TOKEN = '/lp/v2/auth/token';

	/**
	 * @var JwtManager
	 */
	private $jwt_manager;

	/**
	 * Error captured while decoding a Bearer token, surfaced via
	 * rest_authentication_errors for lp/v2 routes.
	 *
	 * @var WP_Error|null
	 */
	private $jwt_error = null;

	/**
	 * @param JwtManager|null $jwt_manager
	 */
	public function __construct( JwtManager $jwt_manager = null ) {
		$this->jwt_manager = $jwt_manager ?? new JwtManager();
	}

	/**
	 * Register WP hooks.
	 */
	public function register_hooks() {
		add_filter( 'determine_current_user', array( $this, 'determine_current_user' ), 25 );
		add_filter( 'rest_authentication_errors', array( $this, 'rest_authentication_errors' ) );
	}

	/**
	 * Authenticate the user from the Bearer token.
	 *
	 * @param int|false $user_id
	 *
	 * @return int|false
	 */
	public function determine_current_user( $user_id ) {
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		if ( ! $this->is_rest_request() ) {
			return $user_id;
		}

		// The token issue endpoint must stay open so expired-token holders can re-authenticate.
		if ( $this->is_token_route() ) {
			return $user_id;
		}

		$token = $this->get_bearer_token();
		if ( empty( $token ) ) {
			return $user_id;
		}

		$payload = $this->jwt_manager->decode( $token );
		if ( is_wp_error( $payload ) ) {
			$this->jwt_error = $payload;

			return $user_id;
		}

		$id   = absint( $payload->data->user->id );
		$user = get_user_by( 'id', $id );
		if ( ! $user ) {
			$this->jwt_error = new WP_Error(
				'lp_jwt_user_not_found',
				esc_html__( 'The user of the token no longer exists.', 'learnpress' ),
				array( 'status' => 401 )
			);

			return $user_id;
		}

		return $id;
	}

	/**
	 * Surface the stored token error, but only for lp/v2 routes so other
	 * namespaces (lp/v1, wp/v2) and auth methods are not affected.
	 *
	 * @param WP_Error|null|true $errors
	 *
	 * @return WP_Error|null|true
	 */
	public function rest_authentication_errors( $errors ) {
		if ( ! empty( $errors ) ) {
			return $errors;
		}

		if ( is_null( $this->jwt_error ) ) {
			return $errors;
		}

		if ( ! $this->is_lp_v2_route() ) {
			return $errors;
		}

		return $this->jwt_error;
	}

	/**
	 * Whether the current request is a WP REST request.
	 *
	 * @return bool
	 */
	private function is_rest_request(): bool {
		return '' !== $this->get_rest_route();
	}

	/**
	 * Whether the current request targets lp/v2.
	 *
	 * @return bool
	 */
	private function is_lp_v2_route(): bool {
		$route = $this->get_rest_route();

		return strpos( $route, '/lp/v2' ) === 0;
	}

	/**
	 * Whether the current request is the token issue endpoint.
	 *
	 * @return bool
	 */
	private function is_token_route(): bool {
		return self::ROUTE_TOKEN === $this->get_rest_route();
	}

	/**
	 * Resolve the REST route of the current request, supporting both
	 * plain permalinks (?rest_route=/lp/v2/...) and pretty permalinks
	 * (/wp-json/lp/v2/...).
	 *
	 * @return string route with leading slash, e.g. '/lp/v2/courses', or '' when not a REST request
	 */
	private function get_rest_route(): string {
		// Plain permalinks.
		if ( ! empty( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$route = (string) wp_unslash( $_GET['rest_route'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return '/' . ltrim( $route, '/' );
		}

		// Pretty permalinks.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' === $request_uri ) {
			return '';
		}

		$rest_prefix = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
		$pattern     = '#/' . preg_quote( $rest_prefix, '#' ) . '(/[^\?]*)#';
		if ( preg_match( $pattern, $request_uri, $matches ) ) {
			return '/' . trim( $matches[1], '/' );
		}

		return '';
	}

	/**
	 * Extract the Bearer token from the Authorization header.
	 * Returns '' when there is no header or the scheme is not Bearer
	 * (e.g. Basic auth is left to other authentication methods).
	 *
	 * @return string
	 */
	private function get_bearer_token(): string {
		$auth = $this->get_authorization_header();
		if ( '' === $auth ) {
			return '';
		}

		if ( stripos( $auth, 'bearer ' ) !== 0 ) {
			return '';
		}

		return trim( substr( $auth, 7 ) );
	}

	/**
	 * Read the Authorization header with server-dependent fallbacks:
	 * HTTP_AUTHORIZATION → REDIRECT_* → getallheaders().
	 *
	 * @return string
	 */
	private function get_authorization_header(): string {
		$server_keys = array(
			'HTTP_AUTHORIZATION',
			'REDIRECT_HTTP_AUTHORIZATION',
			'REDIRECT_REDIRECT_HTTP_AUTHORIZATION',
		);

		foreach ( $server_keys as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				return trim( (string) wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		if ( function_exists( 'getallheaders' ) ) {
			$headers = getallheaders();
			if ( is_array( $headers ) ) {
				foreach ( $headers as $key => $value ) {
					if ( 'authorization' === strtolower( (string) $key ) ) {
						return trim( (string) $value );
					}
				}
			}
		}

		return '';
	}
}
