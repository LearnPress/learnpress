<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi;

use Brain\Monkey\Functions;
use LearnPress\Models\UserModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionClass;

/**
 * Avatar sent as base64, with or without the data URI prefix, must be decoded to the original bytes.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class UploadAvatarTest extends BrainMonkeyTestCase {

	/**
	 * @dataProvider data_prefixes
	 */
	public function test_upload_avatar_decodes_file( string $prefix, bool $is_valid ): void {
		// phpcs:disable Squiz.PHP.Eval.Discouraged
		if ( ! class_exists( 'WP_REST_Controller', false ) ) {
			eval( 'class WP_REST_Controller {}' );
		}
		eval(
			'class LP_WP_Filesystem {
				public static $written = null;
				public static function instance() { return new self(); }
				public function is_dir() { return true; }
				public function is_writable() { return true; }
				public function unlink() { return true; }
				public function put_contents( $file, $data ) { self::$written = $data; return false; }
			}'
		);
		// phpcs:enable
		require_once LP_INC_PATH . 'abstracts/abstract-rest-controller.php';
		require_once LP_INC_PATH . 'Models/class-lp-rest-response.php';
		require_once LP_INC_PATH . 'rest-api/v1/frontend/class-lp-rest-profile-controller.php';

		Functions\when( 'rest_ensure_response' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_cache_get' )->justReturn( new UserModel() );
		Functions\when( 'learn_press_user_profile_picture_upload_dir' )->justReturn( array( 'path' => '/tmp' ) );
		Functions\when( 'wp_max_upload_size' )->justReturn( 0 );
		Functions\when( 'wp_tempnam' )->justReturn( '/not-exists/avatar.tmp' );

		$bytes   = "\xFF\xD8\xFF\xE0 image";
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->with( 'file' )->andReturn( $prefix . base64_encode( $bytes ) );

		$controller = ( new ReflectionClass( 'LP_REST_Profile_Controller' ) )->newInstanceWithoutConstructor();
		$controller->upload_avatar( $request );

		$this->assertSame( $is_valid ? $bytes : null, \LP_WP_Filesystem::$written );
	}

	public static function data_prefixes(): array {
		return array(
			'no prefix' => array( '', true ),
			'png'       => array( 'data:image/png;base64,', true ),
			'jpeg'      => array( 'data:image/jpeg;base64,', true ),
			'jpg'       => array( 'data:image/jpg;base64,', true ),
			'svg'       => array( 'data:image/svg+xml;base64,', false ),
		);
	}
}
