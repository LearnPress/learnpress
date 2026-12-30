<?php

namespace LearnPress\Services\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppReportDB;
use LearnPress\Helpers\Singleton;
use LearnPress\Models\UserItems\UserCourseModel;

defined( 'ABSPATH' ) || exit;

/**
 * Run the queries of Mini Apps. Every viewer gets the same data as an administrator:
 * callers must check with MiniAppService::can_open() that the user can open the app.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppQueryService {
	use Singleton;

	public function init() {
	}

	/**
	 * @param array  $payload  Payload from the database, never from the request.
	 * @param string $query_id
	 * @param array  $filters  Values chosen by the viewer, and the page.
	 *
	 * @return array Rows.
	 * @throws Exception
	 */
	public function run( array $payload, string $query_id, array $filters ): array {
		$queries = array_column( $payload['queries'] ?? array(), null, 'id' );
		if ( ! isset( $queries[ $query_id ] ) ) {
			throw new Exception( __( 'This data does not exist in the Mini App.', 'learnpress' ) );
		}

		$page = min( MiniAppPayload::MAX_PAGE, max( 1, absint( $filters[ MiniAppPayload::USER_FILTER_PAGE ] ?? 1 ) ) );
		unset( $filters[ MiniAppPayload::USER_FILTER_PAGE ] );

		$query = MiniAppPayload::apply_user_filters( $queries[ $query_id ], $filters );
		$rows  = MiniAppReportDB::getInstance()->get_rows( $query, $page );

		return in_array( 'progress', $query['dimensions'], true ) ? $this->add_progress( $rows ) : $rows;
	}

	/**
	 * Same progress as the Students screen.
	 *
	 * @param array $rows
	 *
	 * @return array
	 */
	protected function add_progress( array $rows ): array {
		foreach ( $rows as $key => $row ) {
			$user_course     = UserCourseModel::find( (int) $row['_user_id'], (int) $row['_course_id'], true );
			$result          = $user_course ? $user_course->calculate_course_results() : array();
			$row['progress'] = (float) ( $result['result'] ?? 0 );
			unset( $row['_user_id'], $row['_course_id'] );
			$rows[ $key ] = $row;
		}

		return $rows;
	}
}
