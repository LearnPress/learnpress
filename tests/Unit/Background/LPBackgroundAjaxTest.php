<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Background;

use Brain\Monkey\Functions;
use LearnPress\Ajax\LoadContentViaAjax;
use LearnPress\Ajax\SendEmailAjax;
use LearnPress\Background\LPBackgroundAjax;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for LPBackgroundAjax::handle() and flush().
 */
class LPBackgroundAjaxTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Settings', false ) ) {
			eval(
				'class LP_Settings {
					public static function url_handle_lp_ajax(): string {
						return "https://lp.test/lp-ajax-handle";
					}
				}'
			);
		}

		// Stub nonce functions: valid nonce is "<nonce action>-ok".
		Functions\when( 'wp_create_nonce' )->alias(
			static function ( $nonce_action ) {
				return $nonce_action . '-ok';
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'wp_validate_auth_cookie' )->justReturn( 5 );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		// Once defined by a stub, it exists for the rest of the run, so every test must stub it.
		Functions\when( 'litespeed_finish_request' )->justReturn( true );
	}

	protected function tearDown(): void {
		// Reset static state so tests stay isolated (Closure::bind works on PHP 7.4, unlike Reflection on protected props).
		\Closure::bind(
			static function () {
				LPBackgroundAjax::$queue   = [];
				LPBackgroundAjax::$flushed = false;
			},
			null,
			LPBackgroundAjax::class
		)();

		parent::tearDown();
	}

	/**
	 * Stub wp_remote_post and record every call.
	 *
	 * @return \ArrayObject list of [ url, args ]
	 */
	private function capture_remote_post(): \ArrayObject {
		$captured = new \ArrayObject();
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( $captured ) {
				$captured[] = [ $url, $args ];
			}
		);

		return $captured;
	}

	/**
	 * Queue one request then flush it, return the args passed to wp_remote_post.
	 *
	 * @return array [ url, args ]
	 */
	private function dispatch( array $data_send, string $ajax_class = '' ): array {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::handle( $data_send, [], $ajax_class );
		LPBackgroundAjax::flush();

		return $captured[0] ?? [];
	}

	public function test_handle_queues_request_until_shutdown() {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'a' ] );
		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'b' ] );

		$this->assertCount( 0, $captured, 'Nothing is sent during the request.' );
		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', [ LPBackgroundAjax::class, 'flush' ] ) );

		LPBackgroundAjax::flush();

		$this->assertCount( 2, $captured );
		$this->assertSame( 'a', $captured[0][1]['body']['lp-load-ajax'] );
		$this->assertSame( 'b', $captured[1][1]['body']['lp-load-ajax'] );
	}

	public function test_flush_empties_queue() {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'a' ] );
		LPBackgroundAjax::flush();
		LPBackgroundAjax::flush();

		$this->assertCount( 1, $captured );
	}

	public function test_flush_without_queue_sends_nothing() {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::flush();

		$this->assertCount( 0, $captured );
	}

	public function test_flush_finishes_litespeed_request_before_sending() {
		$order = [];
		// fastcgi_finish_request does not exist in CLI, so the LiteSpeed branch runs.
		Functions\when( 'litespeed_finish_request' )->alias(
			static function () use ( &$order ) {
				$order[] = 'finish';
			}
		);
		Functions\when( 'wp_remote_post' )->alias(
			static function () use ( &$order ) {
				$order[] = 'send';
			}
		);

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'a' ] );
		LPBackgroundAjax::flush();

		$this->assertSame( [ 'finish', 'send' ], $order );
	}

	public function test_handle_during_shutdown_before_flush_is_queued_in_order() {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'first' ] );
		do_action( 'shutdown' ); // Shutdown started, flush (PHP_INT_MAX) not run yet.
		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'during' ] );

		$this->assertCount( 0, $captured, 'Not sent before flush, so the response is not delayed.' );

		LPBackgroundAjax::flush();

		$this->assertCount( 2, $captured );
		$this->assertSame( 'first', $captured[0][1]['body']['lp-load-ajax'] );
		$this->assertSame( 'during', $captured[1][1]['body']['lp-load-ajax'] );
	}

	public function test_handle_during_shutdown_with_empty_queue_is_queued() {
		$captured = $this->capture_remote_post();
		do_action( 'shutdown' );

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'late' ] );

		$this->assertCount( 0, $captured );
		// The shutdown action may be skipped now, flush is registered with register_shutdown_function instead.
		$this->assertFalse( has_action( 'shutdown', [ LPBackgroundAjax::class, 'flush' ] ) );

		LPBackgroundAjax::flush();

		$this->assertCount( 1, $captured );
		$this->assertSame( 'late', $captured[0][1]['body']['lp-load-ajax'] );
	}

	public function test_handle_after_flush_sends_immediately() {
		$captured = $this->capture_remote_post();
		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'queued' ] );
		LPBackgroundAjax::flush();

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'after' ] );

		$this->assertCount( 2, $captured );
		$this->assertSame( 'after', $captured[1][1]['body']['lp-load-ajax'] );
	}

	public function test_handle_takes_nonce_when_called_not_when_flushed() {
		$captured = $this->capture_remote_post();

		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'a' ], [], SendEmailAjax::class );
		// User/session changes before shutdown (e.g. logout): queued nonces must not change.
		Functions\when( 'wp_create_nonce' )->justReturn( 'changed' );
		LPBackgroundAjax::flush();

		$this->assertSame( 'wp_rest-ok', $captured[0][1]['body']['nonce'] );
		$data = json_decode( $captured[0][1]['body']['data'], true );
		$this->assertSame( 'lp_send_email_nonce-ok', $data['lp_action_nonce'] );
	}

	public function test_flush_logs_wp_error_and_continues() {
		$captured = $this->capture_remote_post();
		Functions\when( 'is_wp_error' )->justReturn( true );
		$error = new class() {
			public function get_error_message() {
				return 'boom';
			}
		};
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( $captured, $error ) {
				$captured[] = [ $url, $args ];
				return $error;
			}
		);

		$log = tempnam( sys_get_temp_dir(), 'lpbg' );
		$old = ini_set( 'error_log', $log );
		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'a' ] );
		LPBackgroundAjax::handle( [ 'lp-load-ajax' => 'b' ] );
		LPBackgroundAjax::flush();
		ini_set( 'error_log', (string) $old );
		$logged = (string) file_get_contents( $log );
		unlink( $log );

		$this->assertCount( 2, $captured );
		$this->assertStringContainsString( 'LPBackgroundAjax: wp_remote_post to https://lp.test/lp-ajax-handle failed: boom', $logged );
	}

	/**
	 * User of a token (app) has no login cookie, so the background request is a guest.
	 */
	public function test_handle_creates_nonces_for_user_of_login_cookie() {
		$user_id = 5;
		Functions\when( 'get_current_user_id' )->alias(
			static function () use ( &$user_id ) {
				return $user_id;
			}
		);
		Functions\when( 'wp_set_current_user' )->alias(
			static function ( $id ) use ( &$user_id ) {
				$user_id = $id;
			}
		);
		Functions\when( 'wp_validate_auth_cookie' )->justReturn( false );
		Functions\when( 'wp_create_nonce' )->alias(
			static function ( $nonce_action ) use ( &$user_id ) {
				return $nonce_action . '-user-' . $user_id;
			}
		);

		[ $url, $args ] = $this->dispatch( [ 'lp-load-ajax' => 'send_mail_user_enrolled_course' ], SendEmailAjax::class );

		$this->assertSame( 'wp_rest-user-0', $args['body']['nonce'] );
		$this->assertSame( 'lp_send_email_nonce-user-0', json_decode( $args['body']['data'], true )['lp_action_nonce'] );
		$this->assertSame( 5, $user_id, 'Current user is restored.' );
	}

	public function test_handle_posts_to_lp_ajax_url_with_wp_rest_nonce() {
		$_COOKIE['test_cookie'] = 'cookie-value';
		[ $url, $args ]         = $this->dispatch( [ 'lp-load-ajax' => 'send_mail_user_enrolled_course' ] );

		$this->assertSame( 'https://lp.test/lp-ajax-handle', $url );
		$this->assertSame( 'wp_rest-ok', $args['body']['nonce'] );
		$this->assertSame( 'send_mail_user_enrolled_course', $args['body']['lp-load-ajax'] );
		$this->assertFalse( $args['blocking'] );
		$this->assertSame( 0.01, $args['timeout'] );
		$this->assertSame( 'cookie-value', $args['cookies']['test_cookie'] );

		unset( $_COOKIE['test_cookie'] );
	}

	public function test_handle_injects_action_nonce_in_data_for_ajax_class() {
		[ $url, $args ] = $this->dispatch(
			[
				'lp-load-ajax' => 'send_mail_user_enrolled_course',
				'params'       => [ 1, 2, 3 ],
			],
			SendEmailAjax::class
		);

		$data = json_decode( $args['body']['data'], true );
		$this->assertSame( 'lp_send_email_nonce-ok', $data['lp_action_nonce'] );
	}

	public function test_handle_merges_action_nonce_into_existing_data() {
		[ $url, $args ] = $this->dispatch(
			[
				'lp-load-ajax' => 'send_mail_user_enrolled_course',
				'data'         => json_encode( [ 'foo' => 'bar' ] ),
			],
			SendEmailAjax::class
		);

		$data = json_decode( $args['body']['data'], true );
		$this->assertSame( 'bar', $data['foo'] );
		$this->assertSame( 'lp_send_email_nonce-ok', $data['lp_action_nonce'] );
	}

	public function test_handle_class_without_action_nonce_does_not_send_data() {
		[ $url, $args ] = $this->dispatch(
			[ 'lp-load-ajax' => 'load_content_via_ajax' ],
			LoadContentViaAjax::class
		);

		$this->assertArrayNotHasKey( 'data', $args['body'] );
	}

	public function test_handle_without_ajax_class_does_not_send_data() {
		[ $url, $args ] = $this->dispatch( [ 'lp-load-ajax' => 'some_action' ] );

		$this->assertArrayNotHasKey( 'data', $args['body'] );
	}

	public function test_handle_caller_cannot_override_wp_rest_nonce() {
		[ $url, $args ] = $this->dispatch(
			[
				'lp-load-ajax' => 'send_mail_user_enrolled_course',
				'nonce'        => 'forged-nonce',
			],
			SendEmailAjax::class
		);

		// The server-side generated 'wp_rest' nonce always wins.
		$this->assertSame( 'wp_rest-ok', $args['body']['nonce'] );
	}
}
