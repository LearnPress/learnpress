<?php

namespace LearnPress\Ajax\MiniApp;

use Exception;
use LearnPress\Ajax\AbstractAjax;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppQueryService;
use LearnPress\Services\MiniApp\MiniAppService;
use LP_Request;
use LP_REST_Response;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Data of Mini Apps for their viewers. It only reads.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppRunAjax extends AbstractAjax {
	/**
	 * @var string[]
	 */
	protected static $actions = array( 'mini_app_query' );

	/**
	 * Run a query of an app.
	 *
	 * data: { app_id, draft?, query_id, filters? }
	 *
	 * @return void
	 */
	public function mini_app_query() {
		$response = new LP_REST_Response();

		try {
			$params  = json_decode( (string) LP_Request::get_param( 'data', '', 'trim', 'post' ), true );
			$params  = is_array( $params ) ? $params : array();
			$user_id = get_current_user_id();
			$service = MiniAppService::instance();
			$app     = MiniAppModel::find( absint( $params['app_id'] ?? 0 ) );
			$draft   = ! empty( $params['draft'] );

			// The same message for all cases, so it does not tell which apps exist.
			$can_run = $app && ( $draft
				? $service->is_enabled() && $service->is_manager( $user_id )
				: $service->can_open( $app, $user_id ) );
			if ( ! $can_run ) {
				throw new Exception( __( 'You do not have permission to open this Mini App.', 'learnpress' ) );
			}

			$query_id = $params['query_id'] ?? '';
			$filters  = $params['filters'] ?? array();
			if ( ! is_string( $query_id ) || ! is_array( $filters ) ) {
				throw new Exception( __( 'Invalid request!', 'learnpress' ) );
			}

			$response->data   = array(
				'rows' => MiniAppQueryService::instance()->run(
					$draft ? $app->payload : $app->published_payload,
					$query_id,
					$filters,
					$user_id
				),
			);
			$response->status = 'success';
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		wp_send_json( $response );
	}
}
