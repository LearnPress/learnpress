<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Notification\UserNotificationsTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Profile notifications tab: the shared AJAX table callback (screen `profile`).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ProfileNotificationsTableTest extends BrainMonkeyTestCase {

	private $service;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Profile', false ) ) {
			eval(
				'class LP_Profile {
					public static function instance( $user_id = 0 ) { return new self(); }
					public function get_tab_link( $tab = false ) { return "https://example.com/?page_id=5&view=notifications"; }
				}'
			);
		}

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value, $url ) {
				return $url . '&' . $key . '=' . $value;
			}
		);
		Functions\when( 'paginate_links' )->justReturn( '<a class="page-numbers">2</a>' );
		Functions\when( 'human_time_diff' )->justReturn( '5 days' );
		Functions\when( 'wp_date' )->justReturn( 'December 2, 2026 9:00 am' );
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );

		$this->service = Mockery::mock( NotificationService::class );
		$course = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_title' )->andReturn( '<b>Student</b>' );
		$course->shouldReceive( 'get_permalink' )->andReturn( 'https://example.com/c' );
		$this->service->shouldReceive( 'find_course' )->andReturn( $course );
		$this->service->shouldReceive( 'get_avatar' )->andReturn( '' );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'John' ) );
		$prop          = new ReflectionProperty( NotificationService::class, 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $this->service );
	}

	private function item(): NotificationUserModel {
		return NotificationService::item_from_row(
			array(
				'id'              => 3,
				'notification_id' => 9,
				'user_id'         => 7,
				'read_at'         => null,
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'payload'         => '{"user_id":8,"course_id":30}',
			)
		);
	}

	public function test_guest_gets_error_and_no_query(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->service->shouldNotReceive( 'get_notifications_by_user' );

		$response = UserNotificationsTemplate::render_html_notifications( array() );

		$this->assertSame( 'error', $response->status );
		$this->assertStringContainsString( 'learn-press-message error', $response->content );
	}

	public function test_table_whitelists_args_and_escapes_rows(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->service->shouldReceive( 'get_notifications_by_user' )->once()->with(
			7,
			array(
				'type'          => 'course_finished',
				'status'        => '',
				'per_page'      => 20,
				'paged'         => 1,
				'course_id'     => 0,
				'course_search' => '',
			)
		)->andReturn(
			array(
				'items' => array( $this->item() ),
				'total' => 24,
			)
		);

		$html = UserNotificationsTemplate::render_html_notifications(
			array(
				'noti_status'   => 'bogus',
				'noti_type'     => 'course_finished',
				'noti_per_page' => 999,
				'paged'         => -4,
			)
		)->content;

		$this->assertStringContainsString( 'lp-form-filter lp-user-notifications__filter', $html );
		$this->assertStringContainsString( '<strong>1-1</strong>', $html );
		$this->assertStringContainsString( 'lp-list-table lp-user-notifications__table', $html );
		$this->assertStringContainsString( 'class="lp-user-notifications__check-all"', $html );
		$this->assertStringContainsString( 'data-notification-id="9"', $html );
		$this->assertStringContainsString( 'December 2, 2026 9:00 am', $html );
		$this->assertStringContainsString( 'Student Enrolled', $html );
		$this->assertStringNotContainsString( '<b>Student</b>', $html );
		$this->assertStringContainsString( 'page-numbers', $html );
	}

	public function test_empty_result_prints_message_and_no_table(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->service->shouldReceive( 'get_notifications_by_user' )->andReturn(
			array(
				'items' => array(),
				'total' => 0,
			)
		);

		$html = UserNotificationsTemplate::render_html_notifications( array() )->content;

		$this->assertStringContainsString( 'learn-press-message info', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}
}
