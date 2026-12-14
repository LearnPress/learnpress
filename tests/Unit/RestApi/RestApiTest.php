<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\RestApi\RestApi;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for RestApi: controller registration and rest_post_dispatch
 * error-envelope normalization.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class RestApiTest extends BrainMonkeyTestCase {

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
					private $error_flag = false;
					public function __construct( $data = null, $status = 200 ) {
						$this->data   = $data;
						$this->status = $status;
					}
					public function get_data() { return $this->data; }
					public function get_status() { return $this->status; }
					public function is_error() { return $this->error_flag || $this->status >= 400; }
					public function set_error_flag( $flag ) { $this->error_flag = $flag; }
				}'
			);
		}
	}

	protected function setUp(): void {
		parent::setUp();

		// Reset the singleton between tests.
		$ref = new \ReflectionProperty( RestApi::class, 'instance' );
		$ref->setAccessible( true );
		$ref->setValue( null, null );
	}

	private function make_request( string $route ) {
		return new class( $route ) {
			private $route;
			public function __construct( string $route ) {
				$this->route = $route;
			}
			public function get_route(): string {
				return $this->route;
			}
		};
	}

	private function make_response( $data, int $status ) {
		return new \WP_REST_Response( $data, $status );
	}

	private function get_api(): RestApi {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );

		return RestApi::instance();
	}

	public function test_instance_registers_hooks(): void {
		Functions\expect( 'add_action' )
			->once()
			->with( 'rest_api_init', \Mockery::type( 'array' ) );
		Functions\expect( 'add_filter' )
			->once()
			->with( 'rest_post_dispatch', \Mockery::type( 'array' ), 10, 3 );

		RestApi::instance();
	}

	public function test_register_controllers_calls_register_routes(): void {
		$api = $this->get_api();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return array( \FakeV2Controller::class );
			}
		);

		// Define a fake controller class in this process.
		if ( ! class_exists( 'FakeV2Controller', false ) ) {
			eval( 'class FakeV2Controller { public static $registered = 0; public function register_routes() { self::$registered++; } }' );
		}
		\FakeV2Controller::$registered = 0;

		$api->register_controllers();

		$this->assertSame( 1, \FakeV2Controller::$registered );
	}

	public function test_register_controllers_skips_missing_class(): void {
		$api = $this->get_api();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return array( 'No_Such_V2_Controller_Class' );
			}
		);

		// Should not throw.
		$api->register_controllers();
		$this->assertTrue( true );
	}

	public function test_lp_v2_error_response_becomes_envelope(): void {
		$api = $this->get_api();

		// Shape of a WP core error: array with code/message/data.
		$core_error_data = array(
			'code'    => 'rest_invalid_param',
			'message' => 'Invalid parameter(s): per_page',
			'data'    => array(
				'status' => 400,
				'params' => array( 'per_page' => 'per_page must be less than or equal to 100' ),
			),
		);

		$response = $this->make_response( $core_error_data, 400 );
		$result   = $api->normalize_error_envelope( $response, null, $this->make_request( '/lp/v2/courses' ) );

		$this->assertSame( 400, $result->get_status() );

		$data = $result->get_data();
		$this->assertSame( 'error', $data->status );
		$this->assertSame( 'Invalid parameter(s): per_page', $data->message );
		$this->assertSame( 'rest_invalid_param', $data->data['code'] );
		$this->assertSame(
			array( 'per_page' => 'per_page must be less than or equal to 100' ),
			$data->data['params']
		);
	}

	public function test_lp_v2_404_no_route_becomes_envelope(): void {
		$api = $this->get_api();

		$response = $this->make_response(
			array(
				'code'    => 'rest_no_route',
				'message' => 'No route was found matching the URL and request method.',
				'data'    => array( 'status' => 404 ),
			),
			404
		);

		$result = $api->normalize_error_envelope( $response, null, $this->make_request( '/lp/v2/nope' ) );

		$this->assertSame( 404, $result->get_status() );
		$this->assertSame( 'error', $result->get_data()->status );
		$this->assertSame( 'rest_no_route', $result->get_data()->data['code'] );
		$this->assertArrayNotHasKey( 'params', $result->get_data()->data );
	}

	public function test_other_namespace_response_unchanged(): void {
		$api = $this->get_api();

		foreach ( array( '/lp/v1/courses', '/wp/v2/posts' ) as $route ) {
			$response = $this->make_response(
				array(
					'code'    => 'rest_forbidden',
					'message' => 'Sorry.',
					'data'    => array( 'status' => 403 ),
				),
				403
			);

			$result = $api->normalize_error_envelope( $response, null, $this->make_request( $route ) );

			$this->assertSame( $response, $result, "Route $route should be unchanged" );
		}
	}

	public function test_existing_envelope_not_converted_twice(): void {
		$api = $this->get_api();

		$envelope          = new \LearnPress\Helpers\Response();
		$envelope->status  = 'error';
		$envelope->message = 'Not found.';
		$envelope->data    = array( 'code' => 'rest_course_not_found' );

		$response = $this->make_response( $envelope, 404 );
		$result   = $api->normalize_error_envelope( $response, null, $this->make_request( '/lp/v2/course/1' ) );

		$this->assertSame( $response, $result );
	}

	public function test_lp_v2_success_response_unchanged(): void {
		$api = $this->get_api();

		$envelope          = new \LearnPress\Helpers\Response();
		$envelope->status  = 'success';
		$envelope->message = '';
		$envelope->data    = array( 'courses' => array() );

		$response = $this->make_response( $envelope, 200 );
		$result   = $api->normalize_error_envelope( $response, null, $this->make_request( '/lp/v2/courses' ) );

		$this->assertSame( $response, $result );
	}
}
