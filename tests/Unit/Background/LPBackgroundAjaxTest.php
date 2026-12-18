<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Background;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\Ajax\AbstractAjax;
use LearnPress\Ajax\LoadContentViaAjax;
use LearnPress\Ajax\SendEmailAjax;
use LearnPress\Background\LPBackgroundAjax;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for LPBackgroundAjax::handle() and flush().
 */
class LPBackgroundAjaxTest extends BrainMonkeyTestCase {

	/**
	 * Value of filter 'learn-press/background-ajax/use-socket'. Off by default: tests capture wp_remote_post.
	 *
	 * @var bool
	 */
	private $use_socket = false;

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
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		// Once defined by a stub, it exists for the rest of the run, so every test must stub it.
		Functions\when( 'litespeed_finish_request' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_bloginfo' )->justReturn( '6.9' );
		Functions\when( 'home_url' )->justReturn( 'https://lp.test/' );
		Filters\expectApplied( 'learn-press/background-ajax/use-socket' )->andReturnUsing(
			function () {
				return $this->use_socket;
			}
		);
	}

	/**
	 * Call a protected static method of LPBackgroundAjax.
	 *
	 * @param string $method
	 * @param array  $args
	 *
	 * @return mixed
	 */
	private function call_protected( string $method, array $args ) {
		return \Closure::bind(
			static function () use ( $method, $args ) {
				return LPBackgroundAjax::$method( ...$args );
			},
			null,
			LPBackgroundAjax::class
		)();
	}

	/**
	 * Run $callback with error_log written to a temp file, return what was logged.
	 *
	 * @param callable $callback
	 *
	 * @return string
	 */
	private function capture_error_log( callable $callback ): string {
		$log = tempnam( sys_get_temp_dir(), 'lpbg' );
		$old = ini_set( 'error_log', $log );
		$callback();
		ini_set( 'error_log', (string) $old );
		$logged = (string) file_get_contents( $log );
		unlink( $log );

		return $logged;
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

	public function test_handle_marks_request_as_background_and_caller_cannot_unset_it() {
		[ $url, $args ] = $this->dispatch(
			[
				'lp-load-ajax'                 => 'some_action',
				AbstractAjax::FIELD_BACKGROUND => 0,
			]
		);

		$this->assertSame( 1, $args['body'][ AbstractAjax::FIELD_BACKGROUND ] );
	}

	public function test_build_socket_request_same_data_as_wp_remote_post() {
		$request = $this->call_protected(
			'build_socket_request',
			[
				'lp.test:8443',
				'/sub/lp-ajax-handle?lang=vi',
				[
					'body'    => [
						'lp-load-ajax' => 'a',
						'data'         => '{"t":"Tiếng Việt"}',
					],
					'cookies' => [
						'wordpress_logged_in_x' => 'admin|123|tok',
						'evil'                  => "x\r\nX-Injected: 1",
						"bad\nname"             => 'v',
					],
					'headers' => [
						'Referer' => 'https://lp.test/lp-ajax-handle',
						'X-Bad'   => "a\r\nX-Injected: 2",
					],
				],
			]
		);

		[ $head, $body ] = explode( "\r\n\r\n", $request, 2 );
		$this->assertSame( 'lp-load-ajax=a&data=%7B%22t%22%3A%22Ti%E1%BA%BFng+Vi%E1%BB%87t%22%7D', $body );
		$this->assertStringStartsWith( "POST /sub/lp-ajax-handle?lang=vi HTTP/1.1\r\n", $head );
		$this->assertStringContainsString( "Host: lp.test:8443\r\n", $head );
		$this->assertStringContainsString( 'Content-Length: ' . strlen( $body ) . "\r\n", $head );
		$this->assertStringContainsString( "Cookie: wordpress_logged_in_x=admin|123|tok\r\n", $head );
		$this->assertStringContainsString( "Referer: https://lp.test/lp-ajax-handle\r\n", $head );
		$this->assertStringEndsWith( 'Connection: close', $head );
		$this->assertStringNotContainsString( 'X-Injected', $request );
		$this->assertStringNotContainsString( 'X-Bad', $request );
	}

	public function test_send_via_socket_writes_request_and_does_not_call_wp_remote_post() {
		$this->use_socket = true;
		$captured         = $this->capture_remote_post();
		$server           = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		$this->assertNotFalse( $server, $errstr );
		$address = stream_socket_get_name( $server, false );
		$url     = 'http://' . $address . '/lp-ajax-handle?lang=vi';

		$start = microtime( true );
		$this->call_protected( 'send', [ $url, [ 'body' => [ 'lp-load-ajax' => 'a' ] ] ] );
		$elapsed = microtime( true ) - $start;

		$conn     = stream_socket_accept( $server, 1 );
		$received = (string) stream_get_contents( $conn );
		fclose( $conn );
		fclose( $server );

		$this->assertCount( 0, $captured );
		$this->assertStringStartsWith( "POST /lp-ajax-handle?lang=vi HTTP/1.1\r\n", $received );
		// Not the default port: kept in the Host header.
		$this->assertStringContainsString( "\r\nHost: {$address}\r\n", $received );
		$this->assertStringEndsWith( "\r\n\r\nlp-load-ajax=a", $received );
		// The server never answered: send() did not wait for a response.
		$this->assertLessThan( 0.5, $elapsed );
	}

	public function test_send_falls_back_to_wp_remote_post_when_socket_fails() {
		$this->use_socket = true;
		$captured         = $this->capture_remote_post();
		// Free port, nothing listens: connection refused.
		$server = stream_socket_server( 'tcp://127.0.0.1:0' );
		$url    = 'http://' . stream_socket_get_name( $server, false ) . '/lp-ajax-handle';
		fclose( $server );

		$logged = $this->capture_error_log(
			function () use ( $url ) {
				$this->call_protected( 'send', [ $url, [ 'body' => [ 'lp-load-ajax' => 'a' ] ] ] );
			}
		);

		$this->assertCount( 1, $captured );
		$this->assertStringContainsString( 'LPBackgroundAjax: socket to ' . $url . ' failed', $logged );
	}

	public function test_send_blocking_request_uses_wp_remote_post() {
		$this->use_socket = true;
		$captured         = $this->capture_remote_post();

		$this->call_protected( 'send', [ 'http://127.0.0.1:9/lp-ajax-handle', [ 'blocking' => true ] ] );

		$this->assertCount( 1, $captured );
	}
}
