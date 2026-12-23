<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi\Auth;

use Brain\Monkey\Functions;
use LearnPress\RestApi\Auth\JwtManager;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use LearnPress\Vendor\Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );

/**
 * Unit tests for LearnPress\RestApi\Auth\JwtManager.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class JwtManagerTest extends BrainMonkeyTestCase {

	const SECRET = 'test-secret-key-for-jwt-signing-32b';
	const SITE_URL = 'http://example.test';

	/**
	 * Define the secret constant. Called per-test (not in setUp) so the
	 * missing-secret test can skip it. Safe because tests run in separate processes.
	 */
	private function define_secret(): void {
		if ( ! defined( 'LP_SECURE_AUTH_KEY' ) ) {
			define( 'LP_SECURE_AUTH_KEY', self::SECRET );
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

	public function test_generate_token_decode_round_trip(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$token   = $manager->generate_token( 42 )['token'];

		$this->assertIsString( $token );

		$payload = $manager->decode( $token );

		$this->assertNotInstanceOf( \WP_Error::class, $payload );
		$this->assertSame( self::SITE_URL, $payload->iss );
		$this->assertSame( 42, (int) $payload->data->user->id );
		$this->assertGreaterThan( time(), $payload->exp );
		$this->assertSame( $payload->iat + WEEK_IN_SECONDS, $payload->exp );
	}

	public function test_decode_rejects_token_after_password_change(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$token   = $manager->generate_token( 42 )['token'];

		$GLOBALS['lp_test_user_pass'] = 'new-hash';
		$result                       = $manager->decode( $token );
		unset( $GLOBALS['lp_test_user_pass'] );

		$this->assertSame( 'lp_jwt_revoked', $result->get_error_code() );
	}

	public function test_decode_expired_token_returns_401(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$expired = JWT::encode(
			[
				'iss'  => self::SITE_URL,
				'iat'  => time() - WEEK_IN_SECONDS - 100,
				'nbf'  => time() - WEEK_IN_SECONDS - 100,
				'exp'  => time() - 50,
				'data' => [ 'user' => [ 'id' => 42 ] ],
			],
			self::SECRET,
			'HS256'
		);

		$result = $manager->decode( $expired );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lp_jwt_expired', $result->get_error_code() );
	}

	public function test_decode_tampered_token_returns_401(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$token   = $manager->generate_token( 42 )['token'];

		// Tamper with the payload section but keep structure valid.
		$parts    = explode( '.', $token );
		$payload  = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
		$payload['data']['user']['id'] = 99;
		$parts[1] = rtrim( strtr( base64_encode( (string) json_encode( $payload ) ), '+/', '-_' ), '=' );
		$tampered = implode( '.', $parts );

		$result = $manager->decode( $tampered );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lp_jwt_invalid_signature', $result->get_error_code() );
	}

	public function test_decode_wrong_iss_returns_401(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$token   = JWT::encode(
			[
				'iss'  => 'http://evil.test',
				'iat'  => time(),
				'nbf'  => time(),
				'exp'  => time() + 3600,
				'data' => [ 'user' => [ 'id' => 42 ] ],
			],
			self::SECRET,
			'HS256'
		);

		$result = $manager->decode( $token );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lp_jwt_bad_iss', $result->get_error_code() );
	}

	public function test_decode_garbage_token_returns_401(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$result  = $manager->decode( 'not-a-jwt' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'lp_jwt_invalid_token', $result->get_error_code() );
	}

	public function test_v1_signed_token_decodes(): void {
		$this->define_secret();
		$this->stub_user_meta();
		// Simulate a token signed by v1 with identical claims and HS256.
		$v1_token = JWT::encode(
			[
				'iss'  => self::SITE_URL,
				'iat'  => time(),
				'nbf'  => time(),
				'exp'  => time() + WEEK_IN_SECONDS,
				'data' => [ 'user' => [ 'id' => '7' ] ],
			],
			self::SECRET,
			'HS256'
		);

		$manager = new JwtManager();
		$payload = $manager->decode( $v1_token );

		$this->assertNotInstanceOf( \WP_Error::class, $payload );
		$this->assertSame( 7, (int) $payload->data->user->id );
	}

	public function test_generate_token_filter_can_change_expire(): void {
		$this->define_secret();
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'learn-press/rest-v2/jwt/expire' === $hook ) {
					return time() + 60;
				}

				return $value;
			}
		);

		$manager = new JwtManager();
		$payload = $manager->decode( $manager->generate_token( 42 )['token'] );

		$this->assertNotInstanceOf( \WP_Error::class, $payload );
		$this->assertLessThanOrEqual( time() + 60, $payload->exp );
	}

	public function test_generate_token_returns_token_and_expires_at_matching_exp_claim(): void {
		$this->define_secret();
		$manager = new JwtManager();
		$issued  = $manager->generate_token( 42 );

		$this->assertIsArray( $issued );
		$payload = $manager->decode( $issued['token'] );
		$this->assertNotInstanceOf( \WP_Error::class, $payload );
		$this->assertSame( (int) $payload->exp, $issued['expires_at'] );
		$this->assertSame( 42, (int) $payload->data->user->id );
	}

	public function test_generate_token_expires_at_follows_expire_filter(): void {
		$this->define_secret();
		$expire = time() + 120;
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $expire ) {
				return 'learn-press/rest-v2/jwt/expire' === $hook ? $expire : $value;
			}
		);

		$issued = ( new JwtManager() )->generate_token( 42 );

		$this->assertSame( $expire, $issued['expires_at'] );
	}

	public function test_generate_token_missing_secret_returns_not_configured_error(): void {
		// No LP_SECURE_AUTH_KEY / SECURE_AUTH_KEY defined in this process.
		$issued = ( new JwtManager() )->generate_token( 42 );

		$this->assertInstanceOf( \WP_Error::class, $issued );
		$this->assertSame( 'lp_jwt_not_configured', $issued->get_error_code() );
	}

	public function test_missing_secret_returns_not_configured_error(): void {
		// No LP_SECURE_AUTH_KEY / SECURE_AUTH_KEY defined in this process.
		$manager = new JwtManager();

		$issued = $manager->generate_token( 42 );
		$this->assertInstanceOf( \WP_Error::class, $issued );
		$this->assertSame( 'lp_jwt_not_configured', $issued->get_error_code() );

		$decoded = $manager->decode( 'any.token.here' );
		$this->assertInstanceOf( \WP_Error::class, $decoded );
		$this->assertSame( 'lp_jwt_not_configured', $decoded->get_error_code() );
	}

	public static function weak_secrets(): array {
		return array(
			'too short'          => array( str_repeat( 'a', 31 ) ),
			'sample phrase'      => array( 'put your unique phrase here' ),
			'translated phrase'  => array( 'translated sample phrase longer than 32 bytes' ),
		);
	}

	/**
	 * @dataProvider weak_secrets
	 */
	#[DataProvider( 'weak_secrets' )]
	public function test_weak_secret_returns_not_configured_error( string $secret ): void {
		define( 'LP_SECURE_AUTH_KEY', $secret );
		Functions\when( '__' )->alias(
			static function ( $text ) {
				return 'put your unique phrase here' === $text ? 'translated sample phrase longer than 32 bytes' : $text;
			}
		);
		$manager = new JwtManager();

		$this->assertSame( 'lp_jwt_not_configured', $manager->generate_token( 42 )->get_error_code() );
		$this->assertSame( 'lp_jwt_not_configured', $manager->decode( 'any.token.here' )->get_error_code() );
	}

	/**
	 * Keep user meta in memory.
	 */
	private function stub_user_meta(): void {
		$GLOBALS['lp_test_meta'] = array();
		Functions\when( 'get_user_meta' )->alias(
			static function ( $user_id, $key ) {
				return $GLOBALS['lp_test_meta'][ $user_id ][ $key ] ?? '';
			}
		);
		Functions\when( 'update_user_meta' )->alias(
			static function ( $user_id, $key, $value ) {
				$GLOBALS['lp_test_meta'][ $user_id ][ $key ] = $value;
				return true;
			}
		);
	}

	private function payload_without_pwd( int $issued_at ): object {
		return (object) array(
			'iat'  => $issued_at,
			'data' => (object) array( 'user' => (object) array( 'id' => 42 ) ),
		);
	}

	public function test_set_password_revokes_token_without_pwd_claim(): void {
		$this->stub_user_meta();
		$old_token = $this->payload_without_pwd( time() - 60 );
		$this->assertFalse( JwtManager::is_revoked( $old_token ) );

		JwtManager::on_set_password( 'new-password', 42 );

		$this->assertTrue( JwtManager::is_revoked( $old_token ) );
		$this->assertFalse( JwtManager::is_revoked( $this->payload_without_pwd( time() + 60 ) ) );
	}

	public function test_profile_update_revokes_only_when_password_changed(): void {
		$this->stub_user_meta();
		$old_token = $this->payload_without_pwd( time() - 60 );

		JwtManager::on_profile_update( 42, (object) array( 'user_pass' => 'hash' ) );
		$this->assertFalse( JwtManager::is_revoked( $old_token ) );

		JwtManager::on_profile_update( 42, (object) array( 'user_pass' => 'old-hash' ) );
		$this->assertTrue( JwtManager::is_revoked( $old_token ) );
	}
}
