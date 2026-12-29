<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: values sent by the user must not be printed in a form as shortcode syntax,
 * otherwise do_shortcode() on the_content executes them inside the Elementor widgets.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class FormRefillShortcodeTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Helper', false ) ) {
			eval(
				'class LP_Helper {
					public static function sanitize_params_submitted( $value ) { return $value; }
					public static function get_link_no_cache( $link ) { return $link; }
				}
				class LearnPress {
					public static function instance() { return new self(); }
					public function checkout() { return $this; }
					public function is_enable_login() { return false; }
				}'
			);
		}

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'learn_press_get_template' )->justReturn( '' );
		Functions\when( 'learn_press_get_current_user' )->justReturn(
			new class() {
				public function get_display_name() {
					return 'Name [lab_probe x=name]';
				}
				public function get_email() {
					return 'user@example.test';
				}
			}
		);
	}

	protected function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	private function render( string $template ): string {
		ob_start();
		include LP_ABSPATH . 'templates/' . $template;

		return (string) ob_get_clean();
	}

	public function test_become_teacher_form_does_not_print_post_values(): void {
		foreach ( [ 'bat_name', 'bat_email', 'bat_phone', 'bat_message' ] as $key ) {
			$_POST[ $key ] = '[lab_probe x=post]';
		}

		$html = $this->render( 'global/become-teacher-form.php' );

		$this->assertStringNotContainsString( 'x=post', $html );
		$this->assertStringNotContainsString( '[', $html );
		$this->assertStringContainsString( 'value="Name &#x5B;lab_probe x=name&#x5D;"', $html );
		$this->assertStringContainsString( 'value="user@example.test"', $html );
	}

	public function test_register_forms_neutralize_refilled_values(): void {
		$_POST['reg_email']    = '[lab_probe x=email]';
		$_POST['reg_username'] = '[lab_probe x=username]';

		foreach ( [ 'global/form-register.php', 'checkout/account-register.php' ] as $template ) {
			$html = $this->render( $template );

			$this->assertStringNotContainsString( '[', $html, $template );
			$this->assertStringContainsString( 'value="&#x5B;lab_probe x=email&#x5D;"', $html, $template );
			$this->assertStringContainsString( 'value="&#x5B;lab_probe x=username&#x5D;"', $html, $template );
		}
	}
}
