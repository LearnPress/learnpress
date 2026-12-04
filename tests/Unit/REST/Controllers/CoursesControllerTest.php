<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\REST\Controllers;

use Brain\Monkey\Functions;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Models\CourseModel;
use LearnPress\REST\Controllers\CoursesController;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CoursesController list endpoint.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CoursesControllerTest extends BrainMonkeyTestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! class_exists( 'WP_REST_Controller' ) ) {
			eval( 'class WP_REST_Controller {}' );
		}
		if ( ! class_exists( 'WP_REST_Server' ) ) {
			eval( 'class WP_REST_Server { const CREATABLE = "POST"; const READABLE = "GET"; }' );
		}
		if ( ! class_exists( 'WP_REST_Response' ) ) {
			eval(
				'class WP_REST_Response {
					public $data;
					public $status;
					public function __construct( $data = null, $status = 200 ) {
						$this->data   = $data;
						$this->status = $status;
					}
					public function get_data() { return $this->data; }
					public function get_status() { return $this->status; }
					public function is_error() { return $this->status >= 400; }
				}'
			);
		}
		if ( ! class_exists( 'WP_REST_Request' ) ) {
			eval(
				'class WP_REST_Request {
					private $params = array();
					public function get_param( $key ) { return $this->params[ $key ] ?? null; }
					public function set_param( $key, $val ) { $this->params[ $key ] = $val; }
					public function get_header( $key ) { return ""; }
				}'
			);
		}
		if ( ! class_exists( 'LP_Debug' ) ) {
			eval( 'class LP_Debug { public static function error_log( $e ) {} }' );
		}
	}

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return trim( (string) $value );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $value ) {
				return strtolower( (string) $value );
			}
		);
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'get_avatar_url' )->justReturn( '' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
	}

	private function make_request( array $params = array() ): \WP_REST_Request {
		$request = new \WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return $request;
	}

	/**
	 * Replace CourseService with an eval'd fake. Mockery overloads cannot
	 * propagate the by-reference $total_rows out-param (func_get_args strips
	 * references), so a real class with the real static signature is eval'd
	 * instead. Safe because tests run in separate processes.
	 */
	private function mock_course_service( array $row_ids, int $total ): void {
		if ( ! class_exists( 'LearnPress\Services\CourseService', false ) ) {
			eval(
				'namespace LearnPress\Services;
				class CourseService {
					public static $rows = [];
					public static $total = 0;
					public static $captured_filter = null;
					public static function get_list_courses( $filter, &$total_rows = 0 ): array {
						self::$captured_filter = $filter;
						$total_rows            = self::$total;

						return self::$rows;
					}
				}'
			);
		}

		\LearnPress\Services\CourseService::$rows  = array_map(
			static function ( $id ) {
				return (object) array( 'ID' => $id );
			},
			$row_ids
		);
		\LearnPress\Services\CourseService::$total = $total;
		\LearnPress\Services\CourseService::$captured_filter = null;

		// CourseModel can only exist as the overload mock in this process (instance
		// mocks would redeclare the class), so find() returns the same mock object
		// and the current id is tracked by reference — the mapper reads values
		// immediately after each find() call, so per-course values stay correct.
		$course_mock = Mockery::mock( 'overload:LearnPress\Models\CourseModel' );
		$current_id  = 0;
		$course_mock->shouldReceive( 'find' )->andReturnUsing(
			static function ( $id ) use ( $course_mock, &$current_id ) {
				$current_id = $id;

				return $course_mock;
			}
		);
		$course_mock->shouldReceive( 'get_id' )->andReturnUsing(
			static function () use ( &$current_id ) {
				return $current_id;
			}
		);
		$course_mock->shouldReceive( 'get_title' )->andReturnUsing(
			static function () use ( &$current_id ) {
				return 'Course ' . $current_id;
			}
		);
		$course_mock->shouldReceive( 'get_status' )->andReturn( 'publish' );
		$course_mock->shouldReceive( 'get_permalink' )->andReturn( 'http://x/' );
		$course_mock->shouldReceive( 'get_image_url' )->andReturn( '' );
		$course_mock->shouldReceive( 'get_short_description' )->andReturn( '' );
		$course_mock->shouldReceive( 'get_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'get_regular_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'get_sale_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'is_free' )->andReturn( true );
		$course_mock->shouldReceive( 'get_duration' )->andReturn( '' );
		$course_mock->shouldReceive( 'count_students' )->andReturn( 0 );
		$course_mock->shouldReceive( 'count_items' )->andReturn( 0 );
		$course_mock->shouldReceive( 'get_categories' )->andReturn( array() );
		$course_mock->shouldReceive( 'get_tags' )->andReturn( array() );
		$course_mock->shouldReceive( 'get_author_model' )->andReturn( null );
		$course_mock->shouldReceive( 'get_meta_value_by_key' )->andReturn( '' );
		$course_mock->post_name = 'course';
	}

	public function test_list_returns_envelope_with_courses(): void {
		$this->mock_course_service( array( 11, 12 ), 2 );

		$controller = new CoursesController();
		$response   = $controller->get_courses(
			$this->make_request(
				array(
					'page'     => 1,
					'per_page' => 10,
				)
			)
		);

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertCount( 2, $data->data['courses'] );
		$this->assertSame( 2, $data->data['total'] );
		$this->assertSame( 1, $data->data['page'] );
		$this->assertSame( 10, $data->data['per_page'] );
		$this->assertSame( 1, $data->data['total_pages'] );
		$this->assertSame( 11, $data->data['courses'][0]['id'] );
		$this->assertSame( 'Course 11', $data->data['courses'][0]['title'] );
	}

	public function test_post_status_always_publish(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'page'     => 1,
					'per_page' => 10,
					'status'   => 'draft', // must be ignored
				)
			)
		);

		$this->assertSame( array( 'publish' ), \LearnPress\Services\CourseService::$captured_filter->post_status );
	}

	public function test_publish_forced_even_after_hook_changes_it(): void {
		$this->mock_course_service( array(), 0 );

		// A hook (or malicious code) tries to widen post_status.
		Functions\when( 'do_action' )->alias(
			static function ( $hook, $filter, $params ) {
				$filter->post_status = array( 'publish', 'draft', 'private' );
			}
		);

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'page'     => 1,
					'per_page' => 10,
				)
			)
		);

		$this->assertSame( array( 'publish' ), \LearnPress\Services\CourseService::$captured_filter->post_status );
	}

	public function test_search_maps_to_post_title(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'search'   => 'php',
				)
			)
		);

		$this->assertSame( 'php', \LearnPress\Services\CourseService::$captured_filter->post_title );
	}

	public function test_category_and_tag_map_to_term_lists(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'category' => '5,7,5,0',
					'tag'      => '9,11',
				)
			)
		);

		$this->assertSame( array( 5, 7 ), \LearnPress\Services\CourseService::$captured_filter->term_ids );
		$this->assertSame( array( 9, 11 ), \LearnPress\Services\CourseService::$captured_filter->tag_ids );
	}

	public function test_instructor_maps_to_post_author(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page'   => 10,
					'instructor' => 33,
				)
			)
		);

		$this->assertSame( 33, \LearnPress\Services\CourseService::$captured_filter->post_author );
	}

	public function test_page_and_per_page_map_to_filter(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'page'     => 3,
					'per_page' => 20,
				)
			)
		);

		$this->assertSame( 3, \LearnPress\Services\CourseService::$captured_filter->page );
		$this->assertSame( 20, \LearnPress\Services\CourseService::$captured_filter->limit );
	}

	public function test_orderby_title_asc_maps_to_post_title(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'title',
					'order'    => 'asc',
				)
			)
		);

		$this->assertSame( 'post_title', \LearnPress\Services\CourseService::$captured_filter->order_by );
	}

	public function test_orderby_title_desc_maps_to_post_title_desc(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'title',
					'order'    => 'desc',
				)
			)
		);

		$this->assertSame( 'post_title_desc', \LearnPress\Services\CourseService::$captured_filter->order_by );
	}

	public function test_orderby_price_maps_by_order(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();

		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'price',
					'order'    => 'asc',
				)
			)
		);
		$this->assertSame( 'price_low', \LearnPress\Services\CourseService::$captured_filter->order_by );

		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'price',
					'order'    => 'desc',
				)
			)
		);
		$this->assertSame( 'price', \LearnPress\Services\CourseService::$captured_filter->order_by );
	}

	public function test_orderby_popular_and_default_date(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();

		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'popular',
				)
			)
		);
		$this->assertSame( 'popular', \LearnPress\Services\CourseService::$captured_filter->order_by );

		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'orderby'  => 'date',
					'order'    => 'asc',
				)
			)
		);
		$this->assertSame( 'post_date_gmt', \LearnPress\Services\CourseService::$captured_filter->order_by );
		$this->assertSame( 'ASC', \LearnPress\Services\CourseService::$captured_filter->order );
	}

	public function test_per_page_schema_limits_1_to_100(): void {
		// WP core validates these before the callback runs: out-of-range → 400 rest_invalid_param.
		$args = ( new CoursesController() )->get_items_args();

		$this->assertSame( 1, $args['per_page']['minimum'] );
		$this->assertSame( 100, $args['per_page']['maximum'] );
	}

	public function test_per_page_out_of_range_is_clamped_on_direct_call(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses( $this->make_request( array( 'per_page' => 101 ) ) );
		$this->assertSame( 100, \LearnPress\Services\CourseService::$captured_filter->limit );

		$controller->get_courses( $this->make_request( array( 'per_page' => 0 ) ) );
		$this->assertSame( 1, \LearnPress\Services\CourseService::$captured_filter->limit );
	}

	public function test_unknown_params_are_not_forwarded_to_filter(): void {
		$this->mock_course_service( array(), 0 );

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page'      => 10,
					'c_fields'      => 'ID',
					'c_only_fields' => 'ID',
					'status'        => 'any',
				)
			)
		);

		// only_fields must never be set from outside input.
		$this->assertFalse( property_exists( \LearnPress\Services\CourseService::$captured_filter, 'only_fields' ) && ! empty( \LearnPress\Services\CourseService::$captured_filter->only_fields ) );
		$this->assertSame( array( 'publish' ), \LearnPress\Services\CourseService::$captured_filter->post_status );
	}

	public function test_hook_params_include_lang_and_pll_current_lang(): void {
		$this->mock_course_service( array(), 0 );

		$captured_params = null;
		Functions\when( 'do_action' )->alias(
			static function ( $hook, $filter, $params ) use ( &$captured_params ) {
				$captured_params = $params;
			}
		);

		$controller = new CoursesController();
		$controller->get_courses(
			$this->make_request(
				array(
					'per_page' => 10,
					'lang'     => 'vi',
				)
			)
		);

		$this->assertSame( 'vi', $captured_params['lang'] );
		$this->assertSame( 'vi', $captured_params['pll-current-lang'] );
	}

	/**
	 * Mock CourseModel::find for detail tests. Returns the overload mock
	 * configured with the given status, or false when $exists is false.
	 *
	 * @return object the course mock for further configuration
	 */
	private function mock_course_find( string $status = 'publish', bool $exists = true ) {
		$course_mock = Mockery::mock( 'overload:LearnPress\Models\CourseModel' );
		$course_mock->shouldReceive( 'find' )->andReturn( $exists ? $course_mock : false );
		$course_mock->shouldReceive( 'get_id' )->andReturn( 101 );
		$course_mock->shouldReceive( 'get_status' )->andReturn( $status );
		$course_mock->shouldReceive( 'get_title' )->andReturn( 'Detail Course' );
		$course_mock->shouldReceive( 'get_permalink' )->andReturn( 'http://x/101' );
		$course_mock->shouldReceive( 'get_image_url' )->andReturn( '' );
		$course_mock->shouldReceive( 'get_short_description' )->andReturn( '' );
		$course_mock->shouldReceive( 'get_description' )->andReturn( 'desc' );
		$course_mock->shouldReceive( 'get_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'get_regular_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'get_sale_price' )->andReturn( 0.0 );
		$course_mock->shouldReceive( 'is_free' )->andReturn( true );
		$course_mock->shouldReceive( 'get_duration' )->andReturn( '' );
		$course_mock->shouldReceive( 'count_students' )->andReturn( 0 );
		$course_mock->shouldReceive( 'count_items' )->andReturn( 0 );
		$course_mock->shouldReceive( 'get_categories' )->andReturn( array() );
		$course_mock->shouldReceive( 'get_tags' )->andReturn( array() );
		$course_mock->shouldReceive( 'get_author_model' )->andReturn( null );
		$course_mock->shouldReceive( 'get_meta_value_by_key' )->andReturn( '' );
		$course_mock->shouldReceive( 'get_section_items' )->andReturn( array() );
		$course_mock->post_name = 'detail-course';

		// UserCourseModel::find → no record, so user_course is the empty shape.
		$user_course_static = Mockery::mock( 'overload:LearnPress\Models\UserItems\UserCourseModel' );
		$user_course_static->shouldReceive( 'find' )->andReturn( false );

		return $course_mock;
	}

	public function test_get_item_published_returns_200_with_course(): void {
		$course = $this->mock_course_find( 'publish' );
		$course->shouldReceive( 'can_enroll' )->andReturn( true );
		$course->shouldReceive( 'can_purchase' )->andReturn( true );

		Functions\when( 'get_current_user_id' )->justReturn( 0 ); // guest

		$controller = new CoursesController();
		$response   = $controller->get_course_detail( $this->make_request( array( 'id' => 101 ) ) );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertSame( 101, $data->data['course']['id'] );
		$this->assertSame( 'Detail Course', $data->data['course']['title'] );
		$this->assertArrayHasKey( 'curriculum', $data->data['course'] );
	}

	public function test_get_item_guest_has_null_user_course(): void {
		$course = $this->mock_course_find( 'publish' );
		$course->shouldReceive( 'can_enroll' )->andReturn( true );
		$course->shouldReceive( 'can_purchase' )->andReturn( true );

		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$controller = new CoursesController();
		$response   = $controller->get_course_detail( $this->make_request( array( 'id' => 101 ) ) );

		$this->assertNull( $response->get_data()->data['course']['user_course'] );
	}

	public function test_get_item_non_existent_returns_404(): void {
		$this->mock_course_find( 'publish', false );

		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		$controller = new CoursesController();
		$response   = $controller->get_course_detail( $this->make_request( array( 'id' => 999 ) ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_course_not_found', $response->get_data()->data['code'] );
	}

	public function test_get_item_draft_returns_404_even_for_admin(): void {
		$this->mock_course_find( 'draft' );

		// Simulate a logged-in admin: even then draft must be 404.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		$user_static = Mockery::mock( 'overload:LearnPress\Models\UserModel' );
		$user_static->shouldReceive( 'find' )->andReturn( false );

		$controller = new CoursesController();
		$response   = $controller->get_course_detail( $this->make_request( array( 'id' => 101 ) ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_course_not_found', $response->get_data()->data['code'] );
	}

	public function test_get_item_logged_in_passes_user_model(): void {
		$course = $this->mock_course_find( 'publish' );
		$course->shouldReceive( 'can_enroll' )->andReturn( true );
		$course->shouldReceive( 'can_purchase' )->andReturn( true );

		Functions\when( 'get_current_user_id' )->justReturn( 42 );

		$user_mock = Mockery::mock( 'overload:LearnPress\Models\UserModel' );
		$user_mock->shouldReceive( 'find' )->andReturn( $user_mock );
		$user_mock->shouldReceive( 'get_id' )->andReturn( 42 );
		$user_mock->shouldReceive( 'get_display_name' )->andReturn( 'Logged In' );

		$controller = new CoursesController();
		$response   = $controller->get_course_detail( $this->make_request( array( 'id' => 101 ) ) );

		$this->assertSame( 200, $response->get_status() );

		// With a UserModel, user_course is the empty object shape (no record),
		// not null like for guests.
		$user_course = $response->get_data()->data['course']['user_course'];
		$this->assertIsArray( $user_course );
		$this->assertFalse( $user_course['enrolled'] );
		$this->assertNull( $user_course['progress'] );
	}

	public function test_curriculum_items_have_user_status_when_logged_in(): void {
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$user_course = Mockery::mock( 'overload:LearnPress\Models\UserItems\UserCourseModel' );
		$user_course->shouldReceive( 'find' )->andReturn( $user_course );
		$user_course->shouldReceive( 'get_item_attend' )->andReturnUsing(
			static function ( $id ) {
				return 1 === $id ? (object) array( 'status' => 'completed', 'graduation' => 'passed' ) : false;
			}
		);

		$items  = array( (object) array( 'item_id' => 1 ), (object) array( 'item_id' => 2 ) );
		$course = Mockery::mock( 'overload:LearnPress\Models\CourseModel' );
		$course->shouldReceive( 'get_id' )->andReturn( 101 );
		$course->shouldReceive( 'count_items' )->andReturn( 2 );
		$course->shouldReceive( 'get_section_items' )->andReturn( array( (object) array( 'items' => $items ) ) );

		$user = Mockery::mock( 'overload:LearnPress\Models\UserModel' );
		$user->shouldReceive( 'get_id' )->andReturn( 42 );

		$method = new \ReflectionMethod( \LearnPress\REST\Mappers\CourseMapper::class, 'map_curriculum' );
		$method->setAccessible( true );

		$logged = $method->invoke( null, $course, $user )['sections'][0]['items'];
		$this->assertSame( 'completed', $logged[0]['user_status'] );
		$this->assertSame( 'passed', $logged[0]['user_graduation'] );
		$this->assertSame( '', $logged[1]['user_status'] );

		$guest = $method->invoke( null, $course, null )['sections'][0]['items'];
		$this->assertArrayNotHasKey( 'user_status', $guest[0] );
	}
}
