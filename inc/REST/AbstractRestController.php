<?php
/**
 * Class AbstractRestController
 *
 * Base controller for REST API v2. All responses use the
 * LearnPress\Helpers\Response envelope { status, message, data }
 * with the correct HTTP status code.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\REST;

use Exception;
use LearnPress\Helpers\Response;
use LP_Debug;
use Throwable;
use WP_REST_Controller;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit();

abstract class AbstractRestController extends WP_REST_Controller {
	/**
	 * @var string
	 */
	protected $namespace = 'lp/v2';

	/**
	 * Permission callback for public endpoints.
	 *
	 * @return bool
	 */
	public function permission_public(): bool {
		return true;
	}

	/**
	 * Permission callback for endpoints that require a logged-in user.
	 *
	 * @return bool
	 */
	public function permission_logged_in(): bool {
		return is_user_logged_in();
	}

	/**
	 * Wrap a route callback in try/catch so exceptions become a 500 envelope
	 * and are never leaked to the client.
	 *
	 * @param callable $callback
	 *
	 * @return callable
	 */
	public function safe_callback( callable $callback ): callable {
		return function ( $request ) use ( $callback ) {
			try {
				return call_user_func( $callback, $request );
			} catch ( Throwable $e ) {
				if ( class_exists( 'LP_Debug' ) ) {
					LP_Debug::error_log( $e );
				} else {
					error_log( sprintf( 'LP REST v2: %s FILE: %s LINE: %s', $e->getMessage(), $e->getFile(), $e->getLine() ) );
				}

				return $this->response_error(
					'lp_rest_internal_error',
					esc_html__( 'Internal server error.', 'learnpress' ),
					500
				);
			}
		};
	}

	/**
	 * Success envelope.
	 *
	 * @param mixed $data
	 * @param string $message
	 * @param int $http_status
	 *
	 * @return WP_REST_Response
	 */
	public function response_success( $data, string $message = '', int $http_status = 200 ): WP_REST_Response {
		$response          = new Response();
		$response->status  = Response::STATUS_SUCCESS;
		$response->message = $message;
		$response->data    = $data;

		return new WP_REST_Response( $response, $http_status );
	}

	/**
	 * Error envelope. The error code goes to data->code.
	 *
	 * @param string $code
	 * @param string $message
	 * @param int $http_status
	 *
	 * @return WP_REST_Response
	 */
	public function response_error( string $code, string $message, int $http_status ): WP_REST_Response {
		$response          = new Response();
		$response->status  = Response::STATUS_ERROR;
		$response->message = $message;
		$response->data    = array( 'code' => $code );

		return new WP_REST_Response( $response, $http_status );
	}

	/**
	 * Paginated list envelope: data->{key}, data->total, data->page,
	 * data->per_page, data->total_pages.
	 *
	 * @param array $items
	 * @param string $key key under data holding the items, e.g. 'courses'
	 * @param int $total
	 * @param int $page
	 * @param int $per_page
	 * @param string $message
	 *
	 * @return WP_REST_Response
	 */
	public function response_list( array $items, string $key, int $total, int $page, int $per_page, string $message = '' ): WP_REST_Response {
		$data = array(
			$key          => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
		);

		return $this->response_success( $data, $message );
	}

	/**
	 * Collection params for list endpoints.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		return array(
			'page'     => array(
				'description' => esc_html__( 'Current page.', 'learnpress' ),
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page' => array(
				'description' => esc_html__( 'Items per page (max 100).', 'learnpress' ),
				'type'        => 'integer',
				'default'     => 10,
				'minimum'     => 1,
				'maximum'     => 100,
			),
			'search'   => array(
				'description' => esc_html__( 'Search in course title.', 'learnpress' ),
				'type'        => 'string',
				'default'     => '',
			),
			'order'    => array(
				'description' => esc_html__( 'Sort order.', 'learnpress' ),
				'type'        => 'string',
				'default'     => 'desc',
				'enum'        => array( 'asc', 'desc' ),
			),
			'orderby'  => array(
				'description' => esc_html__( 'Sort by field.', 'learnpress' ),
				'type'        => 'string',
				'default'     => 'date',
			),
		);
	}
}
