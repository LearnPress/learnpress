<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionClass;

/**
 * Error responses of frontend REST controllers must not close an output buffer they did not open.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class FrontendOutputBufferTest extends BrainMonkeyTestCase {

	/**
	 * @dataProvider data_callbacks
	 */
	public function test_error_response_keeps_output_buffer_level( string $file, string $class_name, string $method ): void {
		if ( ! class_exists( 'WP_REST_Controller', false ) ) {
			eval( 'class WP_REST_Controller {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		require_once LP_INC_PATH . 'abstracts/abstract-rest-controller.php';
		require_once LP_INC_PATH . 'Models/class-lp-rest-response.php';
		require_once LP_INC_PATH . 'rest-api/v1/frontend/' . $file;
		Functions\when( 'rest_ensure_response' )->returnArg();

		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->andReturn( 0 );
		$request->shouldReceive( 'get_params' )->andReturn( array() );

		$controller = ( new ReflectionClass( $class_name ) )->newInstanceWithoutConstructor();
		$level      = ob_get_level();
		$response   = $controller->$method( $request );
		$level_end  = ob_get_level();
		while ( ob_get_level() < $level ) {
			ob_start();
		}

		$this->assertSame( $level, $level_end );
		$this->assertSame( 'error', $response->status );
		$this->assertNotEmpty( $response->message );
	}

	public static function data_callbacks(): array {
		return array(
			'student statistic'    => array( 'class-lp-rest-profile-controller.php', 'LP_REST_Profile_Controller', 'student_statistics' ),
			'instructor statistic' => array( 'class-lp-rest-profile-controller.php', 'LP_REST_Profile_Controller', 'instructor_statistics' ),
			'courses widget'       => array( 'class-lp-rest-courses-controller.php', 'LP_REST_Courses_Controller', 'courses_widget_by_page' ),
		);
	}
}
