<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Notification\UserNotificationsTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * User notifications list (Profile, wp-admin, Course Builder): permission and query arguments.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class UserNotificationsTemplateTest extends BrainMonkeyTestCase {

	private $service;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Profile', false ) ) {
			eval(
				'class LP_Profile {
					public static function instance( $user_id = 0 ) { return new self(); }
					public function get_tab_link( $tab = false ) { return "https://example.com/?view=notifications"; }
				}'
			);
		}

		Functions\when( 'sanitize_text_field' )->returnArg( 1 );

		$this->service = Mockery::mock( NotificationService::class );
		$prop          = new ReflectionProperty( NotificationService::class, 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $this->service );
	}

	public function test_guest_gets_error_and_no_query_and_non_administrator_gets_no_shell(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		$this->service->shouldNotReceive( 'get_page' );

		$response = UserNotificationsTemplate::render_html_notifications( array() );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( '', UserNotificationsTemplate::instance()->html_content() );
	}

	public function test_course_builder_layout_has_the_tab_header_and_nothing_for_non_administrators(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		ob_start();
		UserNotificationsTemplate::instance()->course_builder_layout();
		$this->assertSame( '', ob_get_clean() );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);

		ob_start();
		UserNotificationsTemplate::instance()->course_builder_layout();
		$html = ob_get_clean();

		$this->assertStringContainsString( '<div class="cb-tab-header"><h2 class="lp-cb-tab__title">Notifications</h2></div>', $html );
		$this->assertStringContainsString( 'lp-profile-notifications', $html );
		$this->assertLessThan( strpos( $html, 'lp-profile-notifications' ), strpos( $html, 'cb-tab-header' ) );
	}

	public function test_profile_screen_needs_login_only_and_prints_no_heading(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->assertSame( '', UserNotificationsTemplate::instance()->html_content( UserNotificationsTemplate::PROFILE_SCREEN ) );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);

		$html = UserNotificationsTemplate::instance()->html_content( UserNotificationsTemplate::PROFILE_SCREEN );

		$this->assertStringContainsString( 'lp-profile-notifications', $html );
		$this->assertStringContainsString( 'render_html_notifications', $html );
		$this->assertStringContainsString( 'profile', $html );
		$this->assertStringNotContainsString( '<h2', $html );
	}

	public function test_administrator_query_args_are_whitelisted(): void {
		$this->assert_course_query( '30', 30, '' );
	}

	public function test_course_field_with_text_searches_by_name_not_by_id(): void {
		$this->assert_course_query( ' PHP 101 ', 0, 'PHP 101' );
	}

	public function test_course_field_with_digits_only_is_the_exact_course_id(): void {
		$this->assert_course_query( '15', 15, '' );
	}

	/**
	 * @dataProvider provider_no_course_filter
	 */
	public function test_course_filter_is_for_administrators_on_admin_screens_only( bool $is_admin, string $screen ): void {
		Functions\when( 'current_user_can' )->justReturn( $is_admin );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'admin_url' )->returnArg( 1 );
		$this->service->shouldReceive( 'get_page' )->once()->with(
			7,
			array(
				'type'     => '',
				'status'   => '',
				'per_page' => 20,
				'paged'    => 1,
			)
		)->andThrow( new \Exception( 'stop after the query args' ) );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$response = UserNotificationsTemplate::render_html_notifications(
			array(
				'noti_course' => '30',
				'noti_screen' => $screen,
			)
		);

		$this->assertSame( 'stop after the query args', $response->message );
	}

	public static function provider_no_course_filter(): array {
		return array(
			'student, wp-admin screen'      => array( false, '' ),
			'administrator, profile screen' => array( true, UserNotificationsTemplate::PROFILE_SCREEN ),
		);
	}

	public function test_course_field_zero_filters_nothing(): void {
		$this->assert_course_query( '0', 0, '' );
	}

	/**
	 * Render with `noti_course` = $raw and check the query handed to the service.
	 *
	 * @param string $raw      Value sent by the course field (picked ID or typed text).
	 * @param int    $course   Expected exact course ID, 0 for none.
	 * @param string $searched Expected course name text, '' for none.
	 */
	private function assert_course_query( string $raw, int $course, string $searched ): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'admin_url' )->returnArg( 1 );
		$this->service->shouldReceive( 'get_page' )->once()->with(
			7,
			array(
				'type'          => 'course_enrolled',
				'status'        => '',
				'per_page'      => 20,
				'paged'         => 1,
				'course_id'     => $course,
				'course_search' => $searched,
			)
		)->andThrow( new \Exception( 'stop after the query args' ) );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		$response = UserNotificationsTemplate::render_html_notifications(
			array(
				'noti_type'     => 'course_enrolled',
				'noti_status'   => 'bogus',
				'noti_per_page' => 999,
				'noti_course'   => $raw,
				'paged'         => -4,
			)
		);

		$this->assertSame( 'stop after the query args', $response->message );
	}
}
