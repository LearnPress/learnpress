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

namespace LearnPress\REST\Controllers;

use Exception;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Models\CourseModel;
use LearnPress\Models\UserModel;
use LearnPress\REST\AbstractRestController;
use LearnPress\REST\Mappers\CourseMapper;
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
					'id' => array(
						'description'       => esc_html__( 'Course ID.', 'learnpress' ),
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Args for the list endpoint: collection params + filters.
	 *
	 * @return array
	 */
	public function get_items_args(): array {
		$params = $this->get_collection_params();

		$params['orderby']['enum'] = array( 'date', 'title', 'price', 'popular' );

		$params['category']   = array(
			'description' => esc_html__( 'Filter by course category term id(s), comma-separated.', 'learnpress' ),
			'type'        => 'string',
			'default'     => '',
		);
		$params['tag']        = array(
			'description' => esc_html__( 'Filter by course tag term id(s), comma-separated.', 'learnpress' ),
			'type'        => 'string',
			'default'     => '',
		);
		$params['instructor'] = array(
			'description'       => esc_html__( 'Filter by instructor (author) id.', 'learnpress' ),
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		);
		$params['lang']       = array(
			'description' => esc_html__( 'Language code for multilingual sites (Polylang/WPML).', 'learnpress' ),
			'type'        => 'string',
			'default'     => '',
		);

		return $params;
	}

	/**
	 * GET /courses — list published courses.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 * @throws Exception
	 */
	public function get_courses( $request ) {
		$page = max( 1, (int) $request->get_param( 'page' ) );
		// Out-of-range values are rejected by the route schema (minimum/maximum) with a 400; clamp for direct calls.
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );

		$search     = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$order      = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'asc' : 'desc';
		$orderby    = (string) $request->get_param( 'orderby' );
		$instructor = absint( $request->get_param( 'instructor' ) );
		$lang       = sanitize_key( (string) $request->get_param( 'lang' ) );
		$term_ids   = $this->parse_id_list( (string) $request->get_param( 'category' ) );
		$tag_ids    = $this->parse_id_list( (string) $request->get_param( 'tag' ) );

		// Map v2 params explicitly to the filter. Unknown params are never forwarded.
		$filter              = new CourseJsonFilter();
		$filter->post_status = array( 'publish' );
		$filter->page        = $page;
		$filter->limit       = $per_page;
		if ( '' !== $search ) {
			$filter->post_title = $search;
		}
		if ( ! empty( $term_ids ) ) {
			$filter->term_ids = $term_ids;
		}
		if ( ! empty( $tag_ids ) ) {
			$filter->tag_ids = $tag_ids;
		}
		if ( $instructor ) {
			$filter->post_author = $instructor;
		}
		$this->map_ordering( $filter, $orderby, $order );

		// Whitelisted params for the multilingual/filter hook (Polylang reads pll-current-lang).
		$hook_params = array(
			'page'             => $page,
			'per_page'         => $per_page,
			'search'           => $search,
			'order'            => $order,
			'orderby'          => $orderby,
			'category'         => implode( ',', $term_ids ),
			'tag'              => implode( ',', $tag_ids ),
			'instructor'       => $instructor,
			'lang'             => $lang,
			'pll-current-lang' => $lang,
		);

		/**
		 * Let integrations (Polylang/WPML) adjust the filter, e.g. by language.
		 *
		 * @param CourseJsonFilter $filter
		 * @param array $hook_params whitelisted, sanitized v2 params
		 */
		do_action( 'learn-press/services/courses/handle_params_for_query_list_courses', $filter, $hook_params );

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

		return $this->response_list( $items, 'courses', $total_rows, $page, $per_page );
	}

	/**
	 * GET /course/{id} — single published course detail.
	 * Draft/non-existent courses are 404 for everyone, including admins.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_REST_Response
	 */
	public function get_course_detail( $request ) {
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

		return $this->response_success(
			array( 'course' => CourseMapper::detail( $course, $user ) )
		);
	}

	/**
	 * Map v2 orderby/order to the filter ordering understood by CourseService.
	 *
	 * @param CourseJsonFilter $filter
	 * @param string $orderby
	 * @param string $order asc|desc
	 */
	private function map_ordering( CourseJsonFilter $filter, string $orderby, string $order ) {
		switch ( $orderby ) {
			case 'title':
				$filter->order_by = 'asc' === $order ? 'post_title' : 'post_title_desc';
				break;
			case 'price':
				$filter->order_by = 'asc' === $order ? 'price_low' : 'price';
				break;
			case 'popular':
				$filter->order_by = 'popular';
				break;
			case 'date':
			default:
				$filter->order_by = 'post_date_gmt';
				$filter->order    = strtoupper( $order );
				break;
		}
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
