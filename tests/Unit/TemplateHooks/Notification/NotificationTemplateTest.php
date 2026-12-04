<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;
use ReflectionProperty;

/**
 * Unit tests for NotificationTemplate: allow-list, cache-safe shells,
 * owner-scoped list callback, item markup and badge cap.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationTemplateTest extends BrainMonkeyTestCase {

	private $service;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'human_time_diff' )->justReturn( '5 minutes' );
		Functions\when( 'current_time' )->justReturn( 1764600000 );

		$this->service = Mockery::mock( NotificationService::class );
		$this->set_singleton( NotificationService::class, 'instance', $this->service );
	}

	protected function tearDown(): void {
		$this->set_singleton( NotificationService::class, 'instance', null );
		$this->service = null;
		parent::tearDown();
	}

	private function set_singleton( string $class_name, string $prop_name, $instance ): void {
		$prop = new ReflectionProperty( $class_name, $prop_name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	private function template(): NotificationTemplate {
		return ( new ReflectionClass( NotificationTemplate::class ) )->newInstanceWithoutConstructor();
	}

	private function make_item( int $id, int $notification_id, bool $unread = true ): NotificationUserModel {
		return new NotificationUserModel(
			array(
				'id'              => $id,
				'notification_id' => $notification_id,
				'user_id'         => 7,
				'read_at'         => $unread ? null : '2026-12-02 10:00:00',
				'archived_at'     => null,
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'content_html'    => '<div class="lp-notification-item__inner">Item ' . $id . '</div>',
			)
		);
	}

	public function test_list_callback_is_added_to_allow_list(): void {
		$callbacks = $this->template()->allow_callback( array( 'Existing:render' ) );

		$this->assertSame(
			array( 'Existing:render', 'LearnPress\TemplateHooks\Notification\NotificationTemplate:html_list_notifications' ),
			$callbacks
		);
	}

	public function test_icon_renders_nothing_for_guests(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$this->assertSame( '', $this->template()->html_icon_notification() );
	}

	public function test_icon_shell_is_cache_safe_and_instances_are_unique(): void {
		$template = $this->template();
		$html     = $template->html_icon_notification();
		$html2    = $template->html_icon_notification();

		$this->assertStringContainsString( 'lp-notifications__bell', $html );
		$this->assertStringContainsString( 'lp-icon-bell-o', $html );
		$this->assertStringContainsString( 'lp-notifications__badge" hidden', $html );
		$this->assertStringContainsString( 'aria-expanded="false"', $html );
		$this->assertStringContainsString( 'aria-haspopup="true"', $html );
		$this->assertStringContainsString( 'lp-notifications__dropdown', $html );
		$this->assertStringContainsString( 'lp-notifications__mark-all', $html );
		$this->assertStringContainsString( 'lp-notifications__empty', $html );
		$this->assertStringContainsString( 'lp-notifications__loading', $html );
		$this->assertStringContainsString( 'lp-notifications__error', $html );
		$this->assertStringContainsString( 'data-callback="LearnPress\TemplateHooks\Notification\NotificationTemplate:html_list_notifications"', $html );

		// No personal data in cacheable HTML.
		$this->assertStringNotContainsString( 'lp-notification-item', $html );
		$this->assertStringNotContainsString( 'lp-load-ajax-element', $html );
		$this->assertStringNotContainsString( 'count', $html );

		// Multiple bells on one page get unique instance identifiers.
		preg_match( '/data-notification-instance="([^"]+)"/', $html, $m1 );
		preg_match( '/data-notification-instance="([^"]+)"/', $html2, $m2 );
		$this->assertNotEmpty( $m1[1] );
		$this->assertNotSame( $m1[1], $m2[1] );
	}

	public function test_dropdown_without_footer_when_profile_url_unavailable(): void {
		// No LP_Profile/LP_Settings classes in tests -> graceful '' URL.
		$html = $this->template()->html_icon_notification();

		$this->assertStringNotContainsString( 'lp-notifications__view-all', $html );
		$this->assertStringNotContainsString( 'lp-notifications__footer', $html );
	}

	public function test_list_callback_rejects_guests(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->service->shouldNotReceive( 'get_list' );

		$response = NotificationTemplate::html_list_notifications( array( 'user_id' => 7 ) );

		$this->assertSame( 'error', $response->status );
		$this->assertStringContainsString( 'learn-press-message error', $response->content );
	}

	public function test_list_callback_scopes_to_session_user_and_returns_cursor_metadata(): void {
		$this->service->shouldReceive( 'get_list' )
			->once()
			->with(
				7,
				Mockery::on(
					static fn( array $args ): bool => 50 === $args['before_id'] && 20 === $args['limit']
				)
			)
			->andReturn(
				array(
					'items'       => array( $this->make_item( 60, 600, true ), $this->make_item( 50, 500, false ) ),
					'has_more'    => true,
					'next_cursor' => 50,
				)
			);

		// Forged args (user_id) are never forwarded; before_id is cast to int.
		$response = NotificationTemplate::html_list_notifications(
			array(
				'before_id' => '50',
				'user_id'   => 999,
			)
		);

		$this->assertTrue( $response->has_more );
		$this->assertSame( 50, $response->next_cursor );
		$this->assertStringContainsString( 'lp-notifications__items', $response->content );
		$this->assertStringContainsString( 'data-recipient-id="60" data-notification-id="600"', $response->content );
		$this->assertStringContainsString( 'lp-notification-item--unread', $response->content );
		// Item 50 is read -> no mark-read button, archive button still present.
		$this->assertSame( 1, substr_count( $response->content, 'lp-notification-item__mark-read' ) );
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__archive' ) );
	}

	public function test_list_callback_empty_inbox_and_service_error(): void {
		$this->service->shouldReceive( 'get_list' )->once()->andReturn(
			array(
				'items'       => array(),
				'has_more'    => false,
				'next_cursor' => null,
			)
		);

		$response = NotificationTemplate::html_list_notifications( array() );
		$this->assertStringContainsString( 'learn-press-message info', $response->content );
		$this->assertFalse( $response->has_more );
		$this->assertNull( $response->next_cursor );

		$service2 = Mockery::mock( NotificationService::class );
		$service2->shouldReceive( 'get_list' )->once()->andThrow( new \Exception( 'DB down' ) );
		$this->set_singleton( NotificationService::class, 'instance', $service2 );

		$response = NotificationTemplate::html_list_notifications( array() );
		$this->assertSame( 'error', $response->status );
		$this->assertSame( 'DB down', $response->message );
		$this->assertStringContainsString( 'learn-press-message error', $response->content );
	}

	public function test_html_items_escapes_meta_and_keeps_snapshot_html(): void {
		$item = $this->make_item( 60, 600, true );
		$html = NotificationTemplate::html_items( array( $item, 'not-a-model' ) );

		$this->assertStringContainsString( '<div class="lp-notification-item__inner">Item 60</div>', $html );
		$this->assertStringContainsString( 'datetime="2026-12-02 09:00:00"', $html );
		$this->assertStringContainsString( '5 minutes ago', $html );
		$this->assertSame( 1, substr_count( $html, '<li ' ) );
	}

	public function test_badge_label_caps_at_99(): void {
		$this->assertSame( '0', NotificationTemplate::badge_label( 0 ) );
		$this->assertSame( '5', NotificationTemplate::badge_label( 5 ) );
		$this->assertSame( '99', NotificationTemplate::badge_label( 99 ) );
		$this->assertSame( '99+', NotificationTemplate::badge_label( 100 ) );
		$this->assertSame( '99+', NotificationTemplate::badge_label( 1500 ) );
	}
}
