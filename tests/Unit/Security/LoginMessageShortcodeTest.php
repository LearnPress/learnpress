<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Helpers\Template;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use LP_Forms_Handler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use WP_Error;

/**
 * Regression: the login error contains the submitted username, it must not be printed
 * as shortcode syntax, otherwise do_shortcode() on the_content executes it inside the Elementor widgets.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class LoginMessageShortcodeTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Helper', false ) ) {
			eval(
				'class LP_Helper {
					public static function sanitize_params_submitted( $value ) { return $value; }
				}
				class LP_Request {
					public static function verify_nonce( $action ) { return true; }
					public static function get_string( $key ) { return ""; }
				}'
			);
		}

		Functions\when( 'wp_kses_post' )->returnArg();
		require_once LP_ABSPATH . 'inc/class-lp-forms-handler.php';
	}

	protected function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	public function test_login_error_is_printed_without_shortcode_brackets(): void {
		$_POST['username'] = '[audio src=x.mp3]';
		$_POST['password'] = 'wrong';

		$stored = [];
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( true );
		Functions\when( 'wp_signon' )->alias(
			static function ( $credentials ) {
				return new WP_Error( 'invalid_username', "The username <strong>{$credentials['user_login']}</strong> is not registered on this site." );
			}
		);
		Functions\when( 'learn_press_set_message' )->alias(
			static function ( $data ) use ( &$stored ) {
				$stored = $data;
			}
		);

		LP_Forms_Handler::process_login();

		$this->assertSame( 'error', $stored['status'] );
		// Printed by learn_press_show_message().
		$html = Template::print_message( $stored['content'], $stored['status'], false );
		$this->assertStringContainsString( 'The username <strong>&#x5B;audio src=x.mp3&#x5D;</strong> is not registered on this site.', $html );
	}

	public function test_print_message_neutralizes_shortcode_brackets(): void {
		$message = '<strong>[audio src=x.mp3]</strong>';
		$html    = Template::print_message( $message, 'error', false );

		$this->assertStringContainsString( '<strong>&#x5B;audio src=x.mp3&#x5D;</strong>', $html );
		$this->assertStringNotContainsString( '[', $html );

		ob_start();
		Template::print_message( $message, 'error' );
		$this->assertSame( $html, ob_get_clean() );
	}
}
