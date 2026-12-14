<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi\Auth;

use Brain\Monkey\Functions;
use LearnPress\RestApi\Auth\JwtAuthenticator;
use LearnPress\RestApi\Auth\JwtManager;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );

/**
 * Unit tests for JwtAuthenticator.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class JwtAuthenticatorTest extends BrainMonkeyTestCase {

	const SECRET = 'test-secret-key-for-jwt-signing-32b';
	const SITE_URL = 'http://example.test';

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

		$_GET     = array();
		$_REQUEST = array();
		$_SERVER = array();

		// Minimal LP_Request stub: reads $_GET like the real class (sanitize 'text' ≈ trim).
		if ( ! class_exists( 'LP_Request' ) ) {
			eval(
				'class LP_Request {
					public static function get_param( $key, $default_value = "", $sanitize_type = "text", $method = "" ) {
						$values = "get" === $method ? $_GET : $_REQUEST;
						return isset( $values[ $key ] ) ? trim( (string) $values[ $key ] ) : $default_value;
					}
				}'
			);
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
		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) {
				return $value;
			}
		);
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
	}

	protected function tearDown(): void {
		$_GET     = array();
		$_REQUEST = array();
		$_SERVER = array();
		parent::tearDown();
	}

	private function make_authenticator(): JwtAuthenticator {
		return new JwtAuthenticator( new JwtManager() );
	}

	private function valid_token( int $user_id = 42 ): string {
		return ( new JwtManager() )->generate_token( $user_id )['token'];
	}

	private function expired_token( int $user_id = 42 ): string {
		return \LearnPress\Vendor\Firebase\JWT\JWT::encode(
			[
				'iss'  => self::SITE_URL,
				'iat'  => time() - 90000,
				'nbf'  => time() - 90000,
				'exp'  => time() - 100,
				'data' => [ 'user' => [ 'id' => $user_id ] ],
			],
			self::SECRET,
			'HS256'
		);
	}

	private function stub_existing_user( int $id ): void {
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $value ) use ( $id ) {
				return (int) $value === $id ? (object) [ 'ID' => $id ] : false;
			}
		);
	}

	private function use_pretty_permalink( string $path ): void {
		$_SERVER['REQUEST_URI'] = '/wp-json' . $path;
	}

	public function test_valid_bearer_token_authenticates_user(): void {
		$this->stub_existing_user( 42 );
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth   = $this->make_authenticator();
		$result = $auth->determine_current_user( false );

		$this->assertSame( 42, $result );
	}

	public function test_existing_user_is_not_overridden(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth = $this->make_authenticator();

		$this->assertSame( 7, $auth->determine_current_user( 7 ) );
	}

	public function test_invalid_token_stores_error_and_returns_false(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer garbage.token.here';

		$auth   = $this->make_authenticator();
		$result = $auth->determine_current_user( false );

		$this->assertFalse( $result );

		// Error surfaces on lp/v2 via rest_authentication_errors.
		$errors = $auth->rest_authentication_errors( null );
		$this->assertInstanceOf( \WP_Error::class, $errors );
		$this->assertSame( 'lp_jwt_invalid_token', $errors->get_error_code() );
	}

	public function test_expired_token_surfaces_401_error(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->expired_token();

		$auth = $this->make_authenticator();
		$auth->determine_current_user( false );

		$errors = $auth->rest_authentication_errors( null );
		$this->assertInstanceOf( \WP_Error::class, $errors );
		$this->assertSame( 'lp_jwt_expired', $errors->get_error_code() );
	}

	public function test_deleted_user_returns_error(): void {
		// No user exists in the stubbed backend.
		Functions\when( 'get_user_by' )->justReturn( false );
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth   = $this->make_authenticator();
		$result = $auth->determine_current_user( false );

		$this->assertFalse( $result );

		$errors = $auth->rest_authentication_errors( null );
		$this->assertInstanceOf( \WP_Error::class, $errors );
		$this->assertSame( 'lp_jwt_user_not_found', $errors->get_error_code() );
	}

	public function test_basic_auth_header_is_ignored(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode( 'user:pass' );

		$auth = $this->make_authenticator();

		$this->assertFalse( $auth->determine_current_user( false ) );
		// No JWT error stored — Basic auth is for other methods to handle.
		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}

	public function test_no_authorization_header_does_nothing(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );

		$auth = $this->make_authenticator();

		$this->assertFalse( $auth->determine_current_user( false ) );
		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}

	public function test_token_route_is_skipped(): void {
		$this->use_pretty_permalink( '/lp/v2/auth/token' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->expired_token();

		$auth = $this->make_authenticator();

		$this->assertFalse( $auth->determine_current_user( false ) );
		// The expired token must NOT produce an error on the token issue endpoint.
		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}

	public function test_validate_route_is_not_skipped(): void {
		$this->use_pretty_permalink( '/lp/v2/auth/token/validate' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->expired_token();

		$auth = $this->make_authenticator();
		$auth->determine_current_user( false );

		$errors = $auth->rest_authentication_errors( null );
		$this->assertInstanceOf( \WP_Error::class, $errors );
	}

	public function test_plain_permalink_route_detection(): void {
		$this->stub_existing_user( 42 );
		// Authenticator reads rest_route without a method, so LP_Request falls back to $_REQUEST.
		$_REQUEST['rest_route']          = '/lp/v2/courses';
		$_SERVER['HTTP_AUTHORIZATION']   = 'Bearer ' . $this->valid_token( 42 );

		$auth = $this->make_authenticator();

		$this->assertSame( 42, $auth->determine_current_user( false ) );
	}

	public function test_redirect_http_authorization_fallback(): void {
		$this->stub_existing_user( 42 );
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth = $this->make_authenticator();

		$this->assertSame( 42, $auth->determine_current_user( false ) );
	}

	public function test_redirect_redirect_http_authorization_fallback(): void {
		$this->stub_existing_user( 42 );
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth = $this->make_authenticator();

		$this->assertSame( 42, $auth->determine_current_user( false ) );
	}

	public function test_http_authorization_wins_over_redirect(): void {
		$this->stub_existing_user( 42 );
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION']          = 'Bearer ' . $this->valid_token( 42 );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer garbage.token.x';

		$auth = $this->make_authenticator();

		$this->assertSame( 42, $auth->determine_current_user( false ) );
	}

	public function test_error_not_surfaced_for_non_lp_v2_routes(): void {
		$this->use_pretty_permalink( '/wp/v2/posts' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer garbage.token.x';

		$auth = $this->make_authenticator();
		$auth->determine_current_user( false );

		// Token was decoded (error stored) but must not block wp/v2.
		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}

	public function test_error_not_surfaced_for_lp_v1_routes(): void {
		$this->use_pretty_permalink( '/lp/v1/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer garbage.token.x';

		$auth = $this->make_authenticator();
		$auth->determine_current_user( false );

		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}

	public function test_existing_errors_are_not_overridden(): void {
		$this->use_pretty_permalink( '/lp/v2/courses' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer garbage.token.x';

		$auth = $this->make_authenticator();
		$auth->determine_current_user( false );

		$existing = new \WP_Error( 'other_error', 'Other auth failed.' );
		$this->assertSame( $existing, $auth->rest_authentication_errors( $existing ) );
	}

	public function test_non_rest_request_does_nothing(): void {
		$_SERVER['REQUEST_URI']        = '/some-page/';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->valid_token( 42 );

		$auth = $this->make_authenticator();

		$this->assertFalse( $auth->determine_current_user( false ) );
		$this->assertNull( $auth->rest_authentication_errors( null ) );
	}
}
