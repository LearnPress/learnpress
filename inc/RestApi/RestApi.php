<?php
/**
 * Class RestApi
 *
 * Bootstrap for REST API v2 (namespace lp/v2). Registers controllers
 * on rest_api_init and normalizes WP core error responses on lp/v2
 * routes into the LearnPress\Helpers\Response envelope.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\RestApi;

use LearnPress\Helpers\Response;
use LearnPress\RestApi\Auth\JwtAuthenticator;
use LearnPress\RestApi\Controllers\AuthController;
use LearnPress\RestApi\Controllers\CoursesController;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit();

class RestApi {
	const NAMESPACE_SLUG = 'lp/v2';

	/**
	 * @var RestApi|null
	 */
	private static $instance = null;

	/**
	 * @return RestApi
	 */
	public static function instance(): RestApi {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_controllers' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'normalize_error_envelope' ), 10, 3 );

		$jwt_authenticator = new JwtAuthenticator();
		$jwt_authenticator->register_hooks();
	}

	/**
	 * Instantiate and register routes of all v2 controllers.
	 */
	public function register_controllers() {
		/**
		 * List of controller class names (must extend AbstractRestController).
		 *
		 * @param array $controllers
		 */
		$controllers = apply_filters(
			'learn-press/rest-v2/controllers',
			array(
				AuthController::class,
				CoursesController::class,
			)
		);

		foreach ( (array) $controllers as $controller_class ) {
			if ( ! class_exists( $controller_class ) ) {
				continue;
			}

			$controller = new $controller_class();
			if ( method_exists( $controller, 'register_routes' ) ) {
				$controller->register_routes();
			}
		}
	}

	/**
	 * Convert WP core error responses on lp/v2 routes into the
	 * { status, message, data: { code, params? } } envelope, keeping
	 * the original HTTP status. Responses that are already envelopes
	 * and responses of other namespaces are returned unchanged.
	 *
	 * @param WP_REST_Response $response
	 * @param object $server
	 * @param object $request
	 *
	 * @return WP_REST_Response
	 */
	public function normalize_error_envelope( $response, $server, $request ) {
		if ( ! $response instanceof WP_REST_Response ) {
			return $response;
		}

		$route = '';
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) ) {
			$route = (string) $request->get_route();
		} elseif ( is_object( $request ) && isset( $request->route ) ) {
			$route = (string) $request->route;
		}

		if ( strpos( $route, '/' . self::NAMESPACE_SLUG ) !== 0 ) {
			return $response;
		}

		if ( ! $this->is_error_response( $response ) ) {
			return $response;
		}

		$data = $response->get_data();

		// Already an envelope (controllers produce these) — do not convert twice.
		if ( is_object( $data ) && isset( $data->status ) && isset( $data->message ) ) {
			return $response;
		}
		if ( is_array( $data ) && isset( $data['status'], $data['message'] ) ) {
			return $response;
		}

		$code    = '';
		$message = '';
		$params  = null;

		if ( is_array( $data ) ) {
			$code    = isset( $data['code'] ) ? (string) $data['code'] : '';
			$message = isset( $data['message'] ) ? (string) $data['message'] : '';
			if ( isset( $data['data'] ) && is_array( $data['data'] ) && isset( $data['data']['params'] ) ) {
				$params = $data['data']['params'];
			}
		}

		$envelope          = new Response();
		$envelope->status  = Response::STATUS_ERROR;
		$envelope->message = $message;
		$envelope_data     = array( 'code' => $code );
		if ( null !== $params ) {
			$envelope_data['params'] = $params;
		}
		$envelope->data = $envelope_data;

		$status = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 500;
		if ( $status < 400 ) {
			$status = 500;
		}

		return new WP_REST_Response( $envelope, $status );
	}

	/**
	 * Whether the response is an error response (is_error flag or error data shape).
	 *
	 * @param WP_REST_Response $response
	 *
	 * @return bool
	 */
	private function is_error_response( WP_REST_Response $response ): bool {
		if ( method_exists( $response, 'is_error' ) && $response->is_error() ) {
			return true;
		}

		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['code'], $data['message'] ) ) {
			return true;
		}

		$status = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;

		return $status >= 400;
	}
}
