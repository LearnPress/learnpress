<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Admin\Notifications;

use Brain\Monkey\Functions;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Admin\Notifications\AdminNotificationsTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Admin notifications screen: permission and query arguments.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AdminNotificationsTemplateTest extends BrainMonkeyTestCase {

	private $service;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->returnArg( 1 );

		$this->service = Mockery::mock( NotificationService::class );
		$prop          = new ReflectionProperty( NotificationService::class, 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $this->service );
	}

	public function test_non_administrator_gets_nothing_and_no_query(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		$this->service->shouldNotReceive( 'get_page' );

		$response = AdminNotificationsTemplate::render_html_notifications( array() );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( '', AdminNotificationsTemplate::instance()->html_content() );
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

		$response = AdminNotificationsTemplate::render_html_notifications(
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
