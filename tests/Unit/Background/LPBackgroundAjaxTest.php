<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Background;

use Brain\Monkey\Functions;
use LearnPress\Ajax\LoadContentViaAjax;
use LearnPress\Ajax\SendEmailAjax;
use LearnPress\Background\LPBackgroundAjax;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for LPBackgroundAjax::handle().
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
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	/**
	 * Capture the args passed to wp_remote_post.
	 *
	 * @return array [ url, args ]
	 */
	private function dispatch( array $data_send, string $ajax_class = '' ): array {
		$captured = [];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured = [ $url, $args ];
			}
		);

		LPBackgroundAjax::handle( $data_send, [], $ajax_class );

		return $captured;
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
