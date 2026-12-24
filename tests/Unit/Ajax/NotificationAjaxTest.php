<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Ajax;

use Brain\Monkey\Functions;
use LearnPress\Ajax\NotificationAjax;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationAjax: allow-list, login requirement, session-scoped
 * user identity, mutation responses and error handling.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationAjaxTest extends BrainMonkeyTestCase {

	private $service;
	private $sent;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Request', false ) ) {
			eval(
				'class LP_Request {
					public static array $params = array();
					public static function get_param( string $key, $default = null, $type = "", $method = "" ) {
						return self::$params[ $key ] ?? $default;
					}
				}'
			);
		}
		if ( ! class_exists( 'LP_Helper', false ) ) {
			eval(
				'class LP_Helper {
					public static function json_decode( string $json, bool $assoc = false ) {
						return json_decode( $json, $assoc );
					}
				}'
			);
		}
		if ( ! class_exists( 'LP_REST_Response', false ) ) {
			eval(
				'class LP_REST_Response {
					public $status = "error";
					public $message = "";
					public $data = null;
				}'
			);
		}

		\LP_Request::$params = array();
		$this->sent        = null;

		Functions\when( 'wp_send_json' )->alias(
			function ( $response ) {
				$this->sent = $response;
			}
		);
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wp_check_invalid_utf8' )->returnArg( 1 );

		$this->service = Mockery::mock( NotificationService::class );
		$this->service->shouldReceive( 'is_setting_on' )->andReturn( true )->byDefault();
		$this->set_singleton( NotificationService::class, 'instance', $this->service );
	}

	protected function tearDown(): void {
		unset( $_REQUEST['lp-load-ajax'] );
		\LP_Request::$params = array();
		$this->set_singleton( NotificationService::class, 'instance', null );
		$this->service = null;
		$this->sent    = null;
		parent::tearDown();
	}

	private function set_singleton( string $class_name, string $prop_name, $instance ): void {
		$prop = new ReflectionProperty( $class_name, $prop_name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	private function set_data( $data ): void {
		\LP_Request::$params['data'] = is_array( $data ) ? json_encode( $data ) : $data;
	}

	private function request( string $action, array $data = array() ): void {
		$_REQUEST['lp-load-ajax'] = $action;
		\LP_Request::$params      = array(
			'lp-load-ajax' => $action,
			'nonce'        => 'nonce',
			'data'         => json_encode( $data ),
		);
	}

	public function test_allow_list_contains_exactly_the_public_actions(): void {
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_count' ) );
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_mark_read' ) );
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_mark_unread' ) );
		$this->assertFalse( NotificationAjax::is_action_allowed( 'send_read_state' ) );
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_mark_all_read' ) );
		$this->assertFalse( NotificationAjax::is_action_allowed( 'notification_archive' ) );
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_delete' ) );
		$this->assertTrue( NotificationAjax::is_action_allowed( 'notification_cleanup' ) );

		$this->assertFalse( NotificationAjax::is_action_allowed( 'get_params' ) );
		$this->assertFalse( NotificationAjax::is_action_allowed( 'check_logged_in' ) );
		$this->assertFalse( NotificationAjax::is_action_allowed( 'catch_lp_ajax' ) );
		$this->assertFalse( NotificationAjax::is_action_allowed( 'notification_destroy' ) );
	}

	public function test_guests_get_error_for_every_action(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->service->shouldNotReceive( 'count_inbox', 'mark_read', 'mark_unread', 'mark_all_read', 'delete' );

		$ajax = new NotificationAjax();
		foreach ( array( 'notification_count', 'notification_mark_read', 'notification_mark_unread', 'notification_mark_all_read', 'notification_delete' ) as $action ) {
			$this->set_data( array( 'id' => 100 ) );
			$ajax->{$action}();
			$this->assertSame( 'error', $this->sent->status, $action );
			$this->assertNotEmpty( $this->sent->message, $action );
		}
	}

	public function test_notification_count_returns_session_user_count(): void {
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 10, 'unread' => 5 ) );

		// Forged user_id in the request must be ignored.
		$this->set_data( array( 'user_id' => 999 ) );
		( new NotificationAjax() )->notification_count();

		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 5, $this->sent->data['count'] );
		$this->assertSame( 10, $this->sent->data['total'], 'All tab count' );
		$this->assertSame( 'You have 5 unread notifications', $this->sent->data['message'] );
	}

	public function test_notification_count_message_is_singular_for_one(): void {
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 3, 'unread' => 1 ) );

		( new NotificationAjax() )->notification_count();

		$this->assertSame( 'You have 1 unread notification', $this->sent->data['message'] );
	}

	public function test_notification_count_sends_the_sound_setting(): void {
		$this->service->shouldReceive( 'count_inbox' )->twice()->andReturn( array( 'total' => 3, 'unread' => 1 ) );
		$this->service->shouldReceive( 'is_setting_on' )->twice()->with( 'noti_sound' )->andReturn( true, false );

		$ajax = new NotificationAjax();
		$ajax->notification_count();
		$this->assertTrue( $this->sent->data['sound'] );

		$ajax->notification_count();
		$this->assertFalse( $this->sent->data['sound'] );
	}

	public function test_notification_mark_read_success_and_forged_id(): void {
		$this->service->shouldReceive( 'mark_read' )->once()->with( 7, 100 )->andReturn( true );
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 10, 'unread' => 2 ) );

		$this->set_data(
			array(
				'id'      => 100,
				'user_id' => 999,
			)
		);
		( new NotificationAjax() )->notification_mark_read();

		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 100, $this->sent->data['id'] );
		$this->assertSame( 2, $this->sent->data['count'] );

		// Notification owned by another user: the service rejects it.
		$service2 = Mockery::mock( NotificationService::class );
		$service2->shouldReceive( 'mark_read' )->once()->with( 7, 999 )->andReturn( false );
		$this->set_singleton( NotificationService::class, 'instance', $service2 );

		$this->set_data( array( 'id' => 999 ) );
		( new NotificationAjax() )->notification_mark_read();

		$this->assertSame( 'error', $this->sent->status );
		$this->assertNotEmpty( $this->sent->message );
	}

	public function test_notification_mark_unread_success_and_failure(): void {
		$this->service->shouldReceive( 'mark_unread' )->once()->with( 7, 100 )->andReturn( true );
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 10, 'unread' => 3 ) );
		$this->service->shouldNotReceive( 'mark_read' );

		$this->set_data( array( 'id' => 100 ) );
		( new NotificationAjax() )->notification_mark_unread();
		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 3, $this->sent->data['count'] );

		$this->service->shouldReceive( 'mark_unread' )->once()->with( 7, 999 )->andReturn( false );
		$this->set_data( array( 'id' => 999 ) );
		( new NotificationAjax() )->notification_mark_unread();
		$this->assertSame( 'error', $this->sent->status );
		$this->assertSame( 'Could not mark the notification as unread.', $this->sent->message );
	}

	public function test_notification_mark_read_rejects_missing_or_invalid_id(): void {
		$this->service->shouldNotReceive( 'mark_read' );

		foreach ( array( array(), array( 'id' => 0 ), array( 'id' => -5 ), array( 'id' => 'abc' ) ) as $data ) {
			$this->set_data( $data );
			( new NotificationAjax() )->notification_mark_read();
			$this->assertSame( 'error', $this->sent->status );
		}

		// Malformed JSON data.
		$this->set_data( '{invalid' );
		( new NotificationAjax() )->notification_mark_read();
		$this->assertSame( 'error', $this->sent->status );
	}

	public function test_notification_mark_all_read_marks_everything(): void {
		$this->service->shouldReceive( 'mark_all_read' )->once()->with( 7 )->andReturn( 4 );

		$this->set_data( array() );
		( new NotificationAjax() )->notification_mark_all_read();

		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 4, $this->sent->data['marked'] );
		$this->assertSame( 0, $this->sent->data['count'] );
	}

	public function test_notification_delete_success_and_failure(): void {
		$this->service->shouldReceive( 'delete' )->once()->with( 7, 100 )->andReturn( true );
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 10, 'unread' => 1 ) );

		$this->set_data( array( 'id' => 100 ) );
		( new NotificationAjax() )->notification_delete();

		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 100, $this->sent->data['id'] );
		$this->assertSame( 1, $this->sent->data['count'] );

		$service2 = Mockery::mock( NotificationService::class );
		$service2->shouldReceive( 'delete' )->once()->with( 7, 999 )->andReturn( false );
		$this->set_singleton( NotificationService::class, 'instance', $service2 );

		$this->set_data( array( 'id' => 999 ) );
		( new NotificationAjax() )->notification_delete();

		$this->assertSame( 'error', $this->sent->status );
	}

	public function test_cleanup_is_for_administrators_only(): void {
		$this->service->shouldNotReceive( 'delete_read' );
		$this->service->shouldNotReceive( 'delete_all' );
		$this->set_data( array( 'mode' => 'all' ) );

		// Student or instructor.
		$caps = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( &$caps ) {
				$caps[] = $cap;

				return 'administrator' !== $cap;
			}
		);
		( new NotificationAjax() )->notification_cleanup();
		$this->assertSame( 'error', $this->sent->status );
		$this->assertSame( array( 'administrator' ), $caps );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		( new NotificationAjax() )->notification_cleanup();
		$this->assertSame( 'error', $this->sent->status );
	}

	public function test_cleanup_modes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->service->shouldReceive( 'delete_read' )->twice()->andReturn( true, false );
		$this->service->shouldReceive( 'delete_all' )->once();

		foreach ( array( array( 'read', true ), array( 'read', false ), array( 'all', false ) ) as list( $mode, $has_more ) ) {
			$this->set_data( array( 'mode' => $mode ) );
			( new NotificationAjax() )->notification_cleanup();
			$this->assertSame( 'success', $this->sent->status );
			$this->assertSame( array( 'has_more' => $has_more ), $this->sent->data );
		}

		foreach ( array( array(), array( 'mode' => 'everything' ) ) as $data ) {
			$this->set_data( $data );
			( new NotificationAjax() )->notification_cleanup();
			$this->assertSame( 'error', $this->sent->status );
		}
	}

	public function test_service_exceptions_return_error_not_throw(): void {
		$this->service->shouldReceive( 'count_inbox' )->once()->andThrow( new \Exception( 'DB down' ) );

		( new NotificationAjax() )->notification_count();

		$this->assertSame( 'error', $this->sent->status );
		$this->assertSame( 'DB down', $this->sent->message );
	}

	public function test_catch_lp_ajax_dispatches_allowed_action(): void {
		$this->service->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn( array( 'total' => 10, 'unread' => 3 ) );

		$this->request( 'notification_count', array( 'id' => 5 ) );
		NotificationAjax::catch_lp_ajax();

		$this->assertSame( 'success', $this->sent->status );
		$this->assertSame( 3, $this->sent->data['count'] );
	}

	public function test_catch_lp_ajax_ignores_action_not_in_allow_list(): void {
		$this->service->shouldNotReceive( 'count_inbox' );

		$this->request( 'get_params' );
		NotificationAjax::catch_lp_ajax();

		$this->assertNull( $this->sent );
	}
}
