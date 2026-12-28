<?php

namespace LearnPress\Services\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppReportDB;
use LearnPress\Helpers\Singleton;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserModel;
use LP_Course_DB;
use LP_Course_Filter;

defined( 'ABSPATH' ) || exit;

/**
 * Run the queries of Mini Apps with the data the viewer can see.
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
	 * @param int    $user_id  The viewer.
	 *
	 * @return array Rows.
	 * @throws Exception
	 */
	public function run( array $payload, string $query_id, array $filters, int $user_id ): array {
		$queries = array_column( $payload['queries'] ?? array(), null, 'id' );
		if ( ! isset( $queries[ $query_id ] ) ) {
			throw new Exception( __( 'This data does not exist in the Mini App.', 'learnpress' ) );
		}

		$page = min( MiniAppPayload::MAX_PAGE, max( 1, absint( $filters[ MiniAppPayload::USER_FILTER_PAGE ] ?? 1 ) ) );
		unset( $filters[ MiniAppPayload::USER_FILTER_PAGE ] );

		$query = MiniAppPayload::apply_user_filters( $queries[ $query_id ], $filters );
		$rows  = MiniAppReportDB::getInstance()->get_rows( $query, $this->get_scope( $user_id ), $page );

		return in_array( 'progress', $query['dimensions'], true ) ? $this->add_progress( $rows ) : $rows;
	}

	/**
	 * Rows a viewer can see: administrators all, instructors their courses, others their own.
	 *
	 * @param int $user_id
	 *
	 * @return array See MiniAppReportDB::get_rows()
	 * @throws Exception
	 */
	public function get_scope( int $user_id ): array {
		if ( $user_id <= 0 ) {
			throw new Exception( __( 'You do not have permission to view this data.', 'learnpress' ) );
		}

		if ( user_can( $user_id, 'manage_options' ) ) {
			return array( 'type' => MiniAppReportDB::SCOPE_ALL );
		}

		if ( user_can( $user_id, UserModel::ROLE_INSTRUCTOR ) ) {
			return array(
				'type'       => MiniAppReportDB::SCOPE_COURSES,
				'course_ids' => $this->get_course_ids( $user_id ),
			);
		}

		return array(
			'type'    => MiniAppReportDB::SCOPE_USER,
			'user_id' => $user_id,
		);
	}

	/**
	 * Courses the instructor sees in the Course Builder, including courses shared by the Co-Instructor add-on.
	 *
	 * @param int $user_id
	 *
	 * @return int[]
	 * @throws Exception
	 */
	protected function get_course_ids( int $user_id ): array {
		$filter                  = new LP_Course_Filter();
		$filter->only_fields     = array( 'p.ID' );
		$filter->post_status     = array( 'publish', 'future', 'private', 'draft', 'pending' );
		$filter->post_author     = $user_id;
		$filter->limit           = -1;
		$filter->run_query_count = false;
		$filter                  = apply_filters( 'lp/course-builder/courses/query/filter', $filter, array() );
		$rows                    = LP_Course_DB::getInstance()->get_courses( $filter );

		return is_array( $rows ) ? array_map( 'absint', array_column( $rows, 'ID' ) ) : array();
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
