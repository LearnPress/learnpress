<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Ajax\SendEmailAjax;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Regression test (incomplete fix of CVE-2026-3226): notification e-mails must not be triggered
 * with the public 'wp_rest' nonce, nor on behalf of another account via the become a teacher form.
 */
class SendEmailUnauthTriggerTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// Valid nonce is "<nonce action>-ok".
		Functions\when( 'wp_create_nonce' )->alias(
			static function ( $action ) {
				return $action . '-ok';
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return $nonce === $action . '-ok' ? 1 : false;
			}
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		// Used by LPBackgroundAjax::handle().
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'wp_validate_auth_cookie' )->justReturn( 5 );
	}

	protected function tearDown(): void {
		$_REQUEST = [];
		$_POST    = [];
		parent::tearDown();
	}

	public static function send_mail_actions(): array {
		$actions = array_filter(
			get_class_methods( SendEmailAjax::class ),
			static function ( $method ) {
				return 0 === strpos( $method, 'send_mail_' );
			}
		);

		return array_map(
			static function ( $action ) {
				return [ $action ];
			},
			array_combine( $actions, $actions )
		);
	}

	/**
	 * @dataProvider send_mail_actions
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_public_wp_rest_nonce_cannot_trigger_email( string $action ): void {
		eval(
			'class LP_Request {
				public static function get_param( $key, $default = "" ) {
					return $_REQUEST[ $key ] ?? $default;
				}
			}'
		);

		$sent = [];
		Functions\when( 'wp_send_json' )->alias(
			static function ( $response ) use ( &$sent ) {
				$sent[] = $response;
			}
		);
		// Any handler that runs reads its e-mail classes or params through these.
		Functions\expect( 'apply_filters' )->never();
		Functions\expect( 'current_user_can' )->never();

		$_REQUEST = [
			'lp-load-ajax' => $action,
			'nonce'        => 'wp_rest-ok',
			'params'       => [ '28', '12', '4' ],
			'data'         => json_encode( [ 'lp_action_nonce' => 'wp_rest-ok' ] ),
		];
		SendEmailAjax::catch_lp_ajax();

		$this->assertCount( 1, $sent );
		$this->assertInstanceOf( \LearnPress\Helpers\Response::class, $sent[0] );
		$this->assertStringContainsString( 'session has expired', $sent[0]->message );
	}

	public static function become_teacher_emails(): array {
		return [
			'other account'           => [ 'victim@lab.test', false ],
			'own account'             => [ 'me@lab.test', true ],
			'own account, other case' => [ 'Me@Lab.test', true ],
		];
	}

	/**
	 * @dataProvider become_teacher_emails
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_become_teacher_only_for_current_user( string $email, bool $allowed ): void {
		eval(
			'class LP_Helper {
				public static function sanitize_params_submitted( $value ) {
					return $value;
				}
			}
			class LP_Settings {
				public static function url_handle_lp_ajax(): string {
					return "https://lp.test/lp-ajax-handle";
				}
			}'
		);
		require_once dirname( __DIR__, 3 ) . '/inc/class-lp-forms-handler.php';

		$updated = [];
		$result  = null;
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'email_exists' )->justReturn( 4 );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) [ 'user_email' => 'me@lab.test' ] );
		Functions\when( 'get_user_by' )->justReturn( (object) [ 'ID' => 4 ] );
		Functions\when( 'learn_press_get_message' )->returnArg();
		Functions\when( 'update_user_meta' )->alias(
			static function ( $user_id ) use ( &$updated ) {
				$updated[] = $user_id;
			}
		);
		Functions\when( 'learn_press_maybe_send_json' )->alias(
			static function ( $data ) use ( &$result ) {
				$result = $data;
			}
		);

		$_POST = [
			'bat_name'  => 'x',
			'bat_email' => $email,
		];
		\LP_Forms_Handler::process_become_teacher();

		$this->assertSame( $allowed ? 'success' : 'error', $result['result'] );
		$this->assertSame( $allowed ? [ 4 ] : [], $updated );
		$this->assertSame( $allowed ? 1 : 0, did_action( 'learn-press/become-a-teacher-sent' ) );
	}
}
