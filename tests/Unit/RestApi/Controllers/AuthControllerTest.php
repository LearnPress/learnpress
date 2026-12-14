<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi\Controllers;

use Brain\Monkey\Functions;
use LearnPress\RestApi\Controllers\AuthController;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );

/**
 * Unit tests for AuthController token endpoints.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AuthControllerTest extends BrainMonkeyTestCase {

	const SECRET = 'test-secret-key-for-jwt-signing-32b';
	const SITE_URL = 'http://example.test';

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
					private $headers = array();
					public function get_param( $key ) { return $this->params[ $key ] ?? null; }
					public function set_param( $key, $val ) { $this->params[ $key ] = $val; }
					public function get_header( $key ) { return $this->headers[ strtolower( $key ) ] ?? ""; }
					public function set_header( $key, $val ) { $this->headers[ strtolower( $key ) ] = $val; }
				}'
			);
		}
		if ( ! class_exists( 'LP_Debug' ) ) {
			eval( 'class LP_Debug { public static function error_log( $e ) {} }' );
		}
	}

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_hash' )->alias( 'md5' );
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $id ) {
				return (object) array( 'ID' => $id, 'user_pass' => $GLOBALS['lp_test_user_pass'] ?? 'hash' );
			}
		);

		if ( ! defined( 'LP_SECURE_AUTH_KEY' ) ) {
			define( 'LP_SECURE_AUTH_KEY', self::SECRET );
		}

		Functions\when( 'get_bloginfo' )->alias(
			static function ( $show = '' ) {
				return 'url' === $show ? self::SITE_URL : '';
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return $value;
			}
		);
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
	}

	private function make_request( array $params = array(), array $headers = array() ): \WP_REST_Request {
		$request = new \WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}

		return $request;
	}

	private function fake_user( int $id = 42 ): object {
		return (object) array(
			'ID'           => $id,
			'user_login'   => 'testuser',
			'user_email'   => 'test@example.com',
			'display_name' => 'Test User',
		);
	}

	public function test_create_token_success(): void {
		$user = $this->fake_user();
		Functions\when( 'wp_authenticate' )->justReturn( $user );

		$controller = new AuthController();
		$request    = $this->make_request(
			array(
				'username' => 'testuser',
				'password' => 'secret-pass',
			)
		);

		$response = $controller->create_token( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertIsString( $data->data['token'] );
		$this->assertGreaterThan( 0, $data->data['expires_in'] );
		$this->assertLessThanOrEqual( WEEK_IN_SECONDS, $data->data['expires_in'] );
		$this->assertSame( 42, $data->data['user']['id'] );
		$this->assertSame( 'testuser', $data->data['user']['login'] );
		$this->assertSame( 'test@example.com', $data->data['user']['email'] );
		$this->assertSame( 'Test User', $data->data['user']['display_name'] );
	}

	public function test_wrong_password_returns_uniform_401(): void {
		Functions\when( 'wp_authenticate' )->justReturn( new \WP_Error( 'incorrect_password', 'The password is wrong.' ) );

		$controller = new AuthController();
		$response   = $controller->create_token(
			$this->make_request(
				array(
					'username' => 'testuser',
					'password' => 'wrong',
				)
			)
		);

		$this->assertSame( 401, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'error', $data->status );
		$this->assertSame( 'lp_jwt_invalid_credentials', $data->data['code'] );
		// The original WP error message must not leak through.
		$this->assertStringNotContainsString( 'The password is wrong', $data->message );
	}

	public function test_unknown_user_returns_same_error_as_wrong_password(): void {
		$controller = new AuthController();

		Functions\when( 'wp_authenticate' )->justReturn( new \WP_Error( 'invalid_username', 'Unknown username.' ) );
		$unknown_response = $controller->create_token(
			$this->make_request(
				array(
					'username' => 'ghost',
					'password' => 'whatever',
				)
			)
		);

		$unknown_data = $unknown_response->get_data();

		// Same code, same HTTP status, same message shape as a wrong-password failure.
		$this->assertSame( 401, $unknown_response->get_status() );
		$this->assertSame( 'lp_jwt_invalid_credentials', $unknown_data->data['code'] );
		$this->assertSame( 'Invalid username or password.', $unknown_data->message );
	}

	public function test_password_with_special_chars_passed_through_unchanged(): void {
		$captured = null;
		Functions\when( 'wp_authenticate' )->alias(
			static function ( $username, $password ) use ( &$captured ) {
				$captured = $password;

				return (object) array(
					'ID'           => 1,
					'user_login'   => 'u',
					'user_email'   => 'e@x.com',
					'display_name' => 'U',
				);
			}
		);

		$tricky_password = 'p<ss>%ab w0rd  spaces ';
		$controller      = new AuthController();
		$controller->create_token(
			$this->make_request(
				array(
					'username' => 'u',
					'password' => $tricky_password,
				)
			)
		);

		$this->assertSame( $tricky_password, $captured );
	}

	public function test_empty_credentials_return_401(): void {
		$controller = new AuthController();
		$response   = $controller->create_token(
			$this->make_request(
				array(
					'username' => '',
					'password' => '',
				)
			)
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'lp_jwt_invalid_credentials', $response->get_data()->data['code'] );
	}

	public function test_validate_token_success(): void {
		// Issue a real token through the manager.
		Functions\when( 'wp_authenticate' )->justReturn( $this->fake_user( 7 ) );
		$controller = new AuthController();
		$issued     = $controller->create_token(
			$this->make_request(
				array(
					'username' => 'testuser',
					'password' => 'secret',
				)
			)
		);
		$token      = $issued->get_data()->data['token'];

		$request = $this->make_request( array(), array( 'authorization' => 'Bearer ' . $token ) );
		$response = $controller->validate_token( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'success', $data->status );
		$this->assertTrue( $data->data['valid'] );
		$this->assertSame( 7, $data->data['user_id'] );
		$this->assertGreaterThan( time(), $data->data['expires_at'] );
	}

	public function test_validate_invalid_token_returns_401_envelope(): void {
		$controller = new AuthController();
		$request    = $this->make_request( array(), array( 'authorization' => 'Bearer garbage.token.x' ) );
		$response   = $controller->validate_token( $request );

		$this->assertSame( 401, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'error', $data->status );
		$this->assertSame( 'lp_jwt_invalid_token', $data->data['code'] );
	}

	public function test_validate_without_token_returns_401(): void {
		$controller = new AuthController();
		$response   = $controller->validate_token( $this->make_request() );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'lp_jwt_no_token', $response->get_data()->data['code'] );
	}

	public function test_register_routes_registers_both_endpoints(): void {
		$registered = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $namespace, $route, $args ) use ( &$registered ) {
				$registered[] = array( $namespace, $route );
			}
		);

		$controller = new AuthController();
		$controller->register_routes();

		$this->assertContains( array( 'lp/v2', '/auth/token' ), $registered );
		$this->assertContains( array( 'lp/v2', '/auth/token/validate' ), $registered );
	}
}
