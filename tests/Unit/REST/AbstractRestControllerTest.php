<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\REST;

use Brain\Monkey\Functions;
use LearnPress\REST\AbstractRestController;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for AbstractRestController envelope helpers.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AbstractRestControllerTest extends BrainMonkeyTestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! class_exists( 'WP_REST_Controller' ) ) {
			eval( 'class WP_REST_Controller {}' );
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
		if ( ! class_exists( 'LP_Debug' ) ) {
			eval(
				'class LP_Debug {
					public static $last_error = null;
					public static function error_log( $e ) { self::$last_error = $e; }
				}'
			);
		}
	}

	/**
	 * Concrete controller for testing the abstract class.
	 *
	 * @return AbstractRestController
	 */
	private function make_controller(): AbstractRestController {
		return new class() extends AbstractRestController {
			public function register_routes() {}
		};
	}

	public function test_response_success_envelope_shape(): void {
		$controller = $this->make_controller();
		$response   = $controller->response_success( array( 'foo' => 'bar' ), 'ok', 201 );

		$this->assertSame( 201, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertSame( 'ok', $data->message );
		$this->assertSame( array( 'foo' => 'bar' ), $data->data );
	}

	public function test_response_success_defaults(): void {
		$controller = $this->make_controller();
		$response   = $controller->response_success( new \stdClass() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()->message );
	}

	public function test_response_error_envelope_shape(): void {
		$controller = $this->make_controller();
		$response   = $controller->response_error( 'rest_course_not_found', 'Not found.', 404 );

		$this->assertSame( 404, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'error', $data->status );
		$this->assertSame( 'Not found.', $data->message );
		$this->assertSame( 'rest_course_not_found', $data->data['code'] );
	}

	public function test_response_list_envelope_shape(): void {
		$controller = $this->make_controller();
		$items      = array( array( 'id' => 1 ), array( 'id' => 2 ) );
		$response   = $controller->response_list( $items, 'courses', 25, 2, 10 );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertSame( $items, $data->data['courses'] );
		$this->assertSame( 25, $data->data['total'] );
		$this->assertSame( 2, $data->data['page'] );
		$this->assertSame( 10, $data->data['per_page'] );
		$this->assertSame( 3, $data->data['total_pages'] );
	}

	public function test_response_list_zero_per_page_no_division_error(): void {
		$controller = $this->make_controller();
		$response   = $controller->response_list( array(), 'courses', 0, 1, 0 );

		$this->assertSame( 0, $response->get_data()->data['total_pages'] );
	}

	public function test_safe_callback_passes_through_return_value(): void {
		$controller = $this->make_controller();
		$expected   = $controller->response_success( array( 'a' => 1 ) );

		$wrapped = $controller->safe_callback(
			static function ( $request ) use ( $expected ) {
				return $expected;
			}
		);

		$this->assertSame( $expected, $wrapped( null ) );
	}

	public function test_safe_callback_hides_exception_message(): void {
		$controller = $this->make_controller();

		$wrapped = $controller->safe_callback(
			static function ( $request ) {
				throw new \RuntimeException( 'sensitive db password xyz' );
			}
		);

		$response = $wrapped( null );

		$this->assertSame( 500, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'error', $data->status );
		$this->assertSame( 'lp_rest_internal_error', $data->data['code'] );
		$this->assertStringNotContainsString( 'sensitive db password xyz', $data->message );
		$this->assertNotNull( \LP_Debug::$last_error );
	}

	public function test_permission_public_is_true(): void {
		$this->assertTrue( $this->make_controller()->permission_public() );
	}

	public function test_permission_logged_in(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->assertTrue( $this->make_controller()->permission_logged_in() );
	}

	public function test_get_collection_params_shape(): void {
		$params = $this->make_controller()->get_collection_params();

		foreach ( array( 'page', 'per_page', 'search', 'order', 'orderby' ) as $key ) {
			$this->assertArrayHasKey( $key, $params );
		}
		$this->assertSame( 100, $params['per_page']['maximum'] );
	}
}
