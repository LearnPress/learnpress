<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Jwt;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use LP\Firebase\JWT\JWT;

/**
 * LP_Jwt_Public must take the route from the path, so the query string can not make a private route public.
 *
 * Run in separate processes: LP_Request is stubbed by eval.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class LPJwtPublicTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		eval(
			'class LP_Request {
				public static function get_param( $key, $default_value = "", $sanitize_type = "text", $method = "" ) {
					return $_REQUEST[ $key ] ?? $default_value;
				}
			}'
		);
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		require_once LP_INC_PATH . 'jwt/includes/class-jwt-public.php';
	}

	/**
	 * @dataProvider data_routes
	 */
	public function test_determine_current_user_basic_auth( string $uri, array $request, bool $is_rejected ): void {
		$_SERVER['REQUEST_URI']        = $uri;
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic c3ViMTpwYXNz';
		$_REQUEST                      = $request;

		$public = new \LP_Jwt_Public( 'learnpress', 'v1' );

		$this->assertFalse( $public->determine_current_user( false ) );
		$this->assertSame( $is_rejected, $public->rest_pre_dispatch( null ) instanceof \WP_Error );
	}

	/**
	 * Tokens signed with a public or weak key must not log anyone in.
	 *
	 * @dataProvider data_secrets
	 */
	public function test_token_is_accepted_only_with_safe_secret( array $constants, bool $is_accepted ): void {
		foreach ( glob( LP_INC_PATH . 'jwt/includes/php-jwt/*.php' ) as $file ) {
			require_once $file;
		}
		Functions\when( 'get_bloginfo' )->justReturn( 'http://example.test' );
		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_user_by' )->justReturn( (object) [ 'ID' => 1, 'user_pass' => 'hash' ] );
		Functions\when( 'wp_authenticate' )->justReturn( new \WP_Error( 'incorrect_password', 'Wrong password' ) );

		// The class is created at plugin load, before translations.
		$public = new \LP_Jwt_Public( 'learnpress', 'v1' );

		foreach ( $constants as $name => $value ) {
			define( $name, $value );
		}
		Functions\when( '__' )->alias(
			static function ( $text ) {
				return 'put your unique phrase here' === $text ? 'translated sample phrase longer than 32 bytes' : $text;
			}
		);

		$payload = [
			'iss'  => 'http://example.test',
			'iat'  => time(),
			'nbf'  => time(),
			'exp'  => time() + 600,
			'data' => [ 'user' => [ 'id' => 1 ] ],
		];

		$_SERVER['REQUEST_URI']        = '/wp-json/wp/v2/users/me?context=edit';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . JWT::encode( $payload, $constants['LP_SECURE_AUTH_KEY'] ?? $constants['SECURE_AUTH_KEY'] );
		$_REQUEST                      = [];

		$this->assertSame( $is_accepted ? 1 : false, $public->determine_current_user( false ) );

		// With a safe key, generate_token() goes on to check the credentials.
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->andReturn( 'admin' );
		$this->assertSame(
			$is_accepted ? '[lp_jwt_auth] incorrect_password' : 'lp_jwt_auth_bad_config',
			$public->generate_token( $request )->get_error_code()
		);
	}

	public static function data_secrets(): array {
		$safe  = 'test-secret-key-for-jwt-signing-32b';
		$other = 'sample phrase in a language which is not the site language';

		return [
			'sample phrase'                    => [ [ 'SECURE_AUTH_KEY' => 'put your unique phrase here' ], false ],
			'translated phrase'                => [ [ 'SECURE_AUTH_KEY' => 'translated sample phrase longer than 32 bytes' ], false ],
			'phrase in other language'         => [ [ 'AUTH_KEY' => $other, 'SECURE_AUTH_KEY' => $other ], false ],
			'too short'                        => [ [ 'SECURE_AUTH_KEY' => str_repeat( 'a', 31 ) ], false ],
			'safe key'                         => [ [ 'AUTH_KEY' => $other, 'SECURE_AUTH_KEY' => $safe ], true ],
			'safe LP key, sample WP key'       => [ [ 'LP_SECURE_AUTH_KEY' => $safe, 'SECURE_AUTH_KEY' => 'put your unique phrase here' ], true ],
		];
	}

	public static function data_routes(): array {
		$checkout = '/wp-json/learnpress/v1/checkout';

		return [
			'private'                      => [ $checkout, [], true ],
			'private, public in query'     => [ $checkout . '?x=/courses', [], true ],
			'private, token in query'      => [ $checkout . '?x=/wp-json/learnpress/v1/token', [], true ],
			'private, encoded path'        => [ '/%77p-json/%6cearnpress/v1/checkout?x=/wp-json/learnpress/v1/courses', [], true ],
			'private, uppercase'           => [ '/wp-json/LearnPress/v1/Checkout', [], true ],
			'private, plain permalink'     => [ '/?rest_route=/learnpress/v1/checkout', [ 'rest_route' => '/learnpress/v1/checkout' ], true ],
			'private, route sent by body'  => [ '/wp-json/learnpress/v1/courses', [ 'rest_route' => '/learnpress/v1/checkout' ], true ],
			'private, looks like a public' => [ '/wp-json/learnpress/v1/courses-x', [], true ],
			'public courses'               => [ '/wp-json/learnpress/v1/courses?page=2', [], false ],
			'public course'                => [ '/sub/wp-json/learnpress/v1/courses/15/', [], false ],
			'public reset password'        => [ '/wp-json/learnpress/v1/users/reset-password', [], false ],
			'token'                        => [ '/wp-json/learnpress/v1/token', [], false ],
			'other namespace'              => [ '/wp-json/wp/v2/posts', [], false ],
			'not REST'                     => [ '/courses/?x=/wp-json/learnpress/v1/checkout', [], false ],
		];
	}
}
