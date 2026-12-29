<?php
/**
 * Class CoursesController
 *
 * Read-only course endpoints for REST API v2:
 * - GET /lp/v2/courses          list published courses
 * - GET /lp/v2/course/{id}      course detail
 *
 * Only published courses are exposed — for everyone, including admins.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\RestApi\Controllers;

use Exception;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Models\CourseModel;
use LearnPress\Models\UserModel;
use LearnPress\RestApi\AbstractRestController;
use LearnPress\RestApi\Mappers\CourseMapper;
use LearnPress\Services\CourseService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit();

class CoursesController extends AbstractRestController {
	/**
	 * @var string
	 */
	protected $rest_base = 'course';

	/**
	 * Register routes.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . 's',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => $this->safe_callback( array( $this, 'get_courses' ) ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => $this->get_items_args(),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => $this->safe_callback( array( $this, 'get_course_detail' ) ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array(
					'id'       => array(
						'description'       => esc_html__( 'Course ID.', 'learnpress' ),
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					// Not sanitized: compared with the password as it is saved.
					'password' => array(
						'description' => esc_html__( 'Password of the course, if it is password protected.', 'learnpress' ),
						'type'        => 'string',
					),
				),
			)
		);
	}

	/**
	 * Args for the list endpoint. Names match CourseService::handle_params_for_query_list_courses.
	 *
	 * @return array
	 */
	public function get_items_args(): array {
		$params = $this->get_collection_params();

		$string = static function ( string $description ): array {
			return array(
				'description' => $description,
				'type'        => 'string',
				'default'     => '',
			);
		};

		/**
		 * Args of GET /courses.
		 *
		 * @param array $args
		 */
		return apply_filters(
			'learn-press/rest-v2/courses/args',
			array_merge(
				$params,
				array(
					'order'        => array(
						'description' => esc_html__( 'Sort order. Only applies to date sorting; use price_low for cheapest first.', 'learnpress' ),
						'type'        => 'string',
						'default'     => 'desc',
						'enum'        => array( 'asc', 'desc' ),
					),
					'order_by'     => array(
						'description' => esc_html__( 'Sort by field.', 'learnpress' ),
						'type'        => 'string',
						'default'     => 'post_date_gmt',
						'enum'        => array( 'post_date', 'post_date_gmt', 'post_title', 'post_title_desc', 'price', 'price_low', 'popular' ),
					),
					'c_search'     => $string( esc_html__( 'Search in course title.', 'learnpress' ) ),
					'term_id'      => $string( esc_html__( 'Filter by course category term id(s), comma-separated.', 'learnpress' ) ),
					'tag_id'       => $string( esc_html__( 'Filter by course tag term id(s), comma-separated.', 'learnpress' ) ),
					'c_author'     => array(
						'description'       => esc_html__( 'Filter by instructor (author) id.', 'learnpress' ),
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'c_authors'    => $string( esc_html__( 'Filter by instructor (author) id(s), comma-separated.', 'learnpress' ) ),
					'c_level'      => $string( esc_html__( 'Filter by course level(s), comma-separated.', 'learnpress' ) ),
					'c_type'       => $string( esc_html__( 'Filter by course type: online, offline.', 'learnpress' ) ),
					'c_type_price' => $string( esc_html__( 'Filter by price type: free, paid.', 'learnpress' ) ),
					'on_sale'      => $string( esc_html__( 'Only courses on sale.', 'learnpress' ) ),
					'on_feature'   => $string( esc_html__( 'Only featured courses.', 'learnpress' ) ),
					'sort_by'      => $string( esc_html__( 'Frontend filter: on_sale, on_free, on_paid, on_feature.', 'learnpress' ) ),
					'lang'         => $string( esc_html__( 'Language code for multilingual sites (Polylang/WPML).', 'learnpress' ) ),
				)
			)
		);
	}

	/**
	 * GET /courses — list published courses.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 * @throws Exception
	 */
	public function get_courses( WP_REST_Request $request ): WP_REST_Response {
		// Whitelist: c_status, c_fields, c_only_fields, ... are never forwarded.
		$params = array();
		foreach ( array( 'c_search', 'c_level', 'c_type', 'c_type_price', 'on_sale', 'on_feature', 'sort_by' ) as $key ) {
			$params[ $key ] = sanitize_text_field( (string) $request->get_param( $key ) );
		}

		foreach ( array( 'term_id', 'tag_id', 'c_authors' ) as $key ) {
			$params[ $key ] = implode( ',', $this->parse_id_list( (string) $request->get_param( $key ) ) );
		}

		// Out-of-range values are rejected by the route schema with a 400; clamp for direct calls.
		$page                       = max( 1, (int) $request->get_param( 'paged' ) );
		$limit                      = min( 100, max( 1, (int) $request->get_param( 'limit' ) ) );
		$params['paged']            = $page;
		$params['limit']            = $limit;
		$params['c_author']         = absint( $request->get_param( 'c_author' ) );
		$params['order_by']         = sanitize_key( (string) $request->get_param( 'order_by' ) );
		$params['order']            = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';
		$params['lang']             = sanitize_key( (string) $request->get_param( 'lang' ) );
		$params['pll-current-lang'] = $params['lang']; // Read by Polylang.

		$filter = new CourseJsonFilter();
		CourseService::handle_params_for_query_list_courses( $filter, $params );

		// The read-only contract is not negotiable: force publish after all hooks.
		$filter->post_status = array( 'publish' );

		$total_rows = 0;
		$rows       = CourseService::get_list_courses( $filter, $total_rows );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$course_id = is_object( $row ) ? absint( $row->ID ?? 0 ) : absint( $row );
			if ( ! $course_id ) {
				continue;
			}

			$course = CourseModel::find( $course_id, true );
			if ( $course instanceof CourseModel ) {
				$items[] = CourseMapper::summary( $course );
			}
		}

		return $this->response_list( $items, 'courses', $total_rows, $page, $limit );
	}

	/**
	 * GET /course/{id} — single published course detail.
	 * Draft/non-existent courses are 404 for everyone, including admins.
	 * Course has password: without param password its content is empty, wrong password is 403.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 */
	public function get_course_detail( WP_REST_Request $request ): WP_REST_Response {
		$id     = absint( $request->get_param( 'id' ) );
		$course = $id ? CourseModel::find( $id, true ) : false;

		if ( ! $course instanceof CourseModel || 'publish' !== $course->get_status() ) {
			return $this->response_error(
				'rest_course_not_found',
				esc_html__( 'Course not found.', 'learnpress' ),
				404
			);
		}

		$user_id = absint( get_current_user_id() );
		$user    = null;
		if ( $user_id ) {
			$user_model = UserModel::find( $user_id, true );
			if ( $user_model instanceof UserModel ) {
				$user = $user_model;
			}
		}

		$password = (string) $request->get_param( 'password' );
		if ( '' === $password ) {
			return $this->response_success(
				array( 'course' => CourseMapper::detail( $course, $user ) )
			);
		}

		$post_password = (string) get_post_field( 'post_password', $id, 'raw' );
		if ( '' !== $post_password && ! hash_equals( $post_password, $password ) ) {
			return $this->response_error(
				'rest_course_incorrect_password',
				esc_html__( 'Incorrect course password.', 'learnpress' ),
				403
			);
		}

		// Unlock only this course, only while its detail is built.
		$unlock = static function ( $required, $post ) use ( $id ) {
			return $required && absint( $post->ID ?? 0 ) !== $id;
		};
		add_filter( 'post_password_required', $unlock, 10, 2 );
		try {
			$detail = CourseMapper::detail( $course, $user );
		} finally {
			remove_filter( 'post_password_required', $unlock );
		}

		return $this->response_success( array( 'course' => $detail ) );
	}

	/**
	 * Parse a comma-separated id list into unique positive ints.
	 *
	 * @param string $raw
	 *
	 * @return array
	 */
	private function parse_id_list( string $raw ): array {
		if ( '' === trim( $raw ) ) {
			return array();
		}

		$ids = array_map( 'absint', explode( ',', $raw ) );

		return array_values( array_filter( array_unique( $ids ) ) );
	}
}
