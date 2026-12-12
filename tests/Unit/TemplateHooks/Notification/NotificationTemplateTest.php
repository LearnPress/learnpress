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
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'lp_skeleton_animation_html' )->justReturn( null );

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
		$this->assertStringContainsString( 'class="lp-notifications__mark-all lp-button lp-tooltip" data-tip="Mark all as read" data-pos="bottom"', $html );
		$this->assertStringContainsString( 'class="lp-notifications__refresh lp-button lp-tooltip" data-tip="Refresh" data-pos="bottom"', $html );
		$this->assertStringContainsString( 'lp-icon-refresh', $html );
		$this->assertStringContainsString( 'lp-notifications__empty', $html );
		$this->assertStringContainsString( 'lp-notifications__loading', $html );
		$this->assertStringContainsString( 'lp-notifications__error', $html );
		$this->assertStringContainsString( 'class="lp-target"', $html );
		$this->assertStringContainsString( 'html_list_notifications', $html );

		// No personal data in cacheable HTML.
		$this->assertStringNotContainsString( 'lp-notification-item', $html );
		$this->assertStringNotContainsString( 'lp-load-ajax-element', $html );
		$this->assertDoesNotMatchRegularExpression( '/\(\d+\)/', $html, 'tab counts are filled by JS' );
		$this->assertStringContainsString( 'class="lp-notifications__tab is-active" role="tab" aria-selected="true" data-filter="all">All <span class="lp-notifications__tab-count" data-count="all"></span>', $html );
		$this->assertStringContainsString( 'data-filter="unread">Unread <span class="lp-notifications__tab-count" data-count="unread"></span>', $html );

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

		// Forged args (user_id, limit) are never forwarded; before_id is cast to int.
		$response = NotificationTemplate::html_list_notifications(
			array(
				'before_id' => '50',
				'user_id'   => 999,
				'limit'     => 500,
			)
		);

		$this->assertTrue( $response->has_more );
		$this->assertSame( 50, $response->next_cursor );
		$this->assertStringContainsString( 'lp-notifications__items', $response->content );
		$this->assertStringContainsString( 'data-recipient-id="60" data-notification-id="600"', $response->content );
		$this->assertStringContainsString( 'lp-notification-item--unread', $response->content );
		// Both read toggles render on every item (CSS picks one), each action has an lp-tooltip.
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__mark-read lp-button lp-tooltip' ) );
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__mark-unread lp-button lp-tooltip' ) );
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__archive lp-button lp-tooltip' ) );
		$this->assertStringContainsString( 'data-tip="Mark as unread" aria-label', $response->content );
		$this->assertStringNotContainsString( 'data-pos=', $response->content );
	}

	public function test_item_layout_image_title_desc_time_in_one_link_actions_outside(): void {
		$item = new NotificationUserModel(
			array(
				'id'              => 1,
				'notification_id' => 10,
				'user_id'         => 7,
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'payload'         => '{"version":1,"title":"T <b>x</b>","description":"D & more","image":"https://example.com/c.jpg","action":{"url":"https://example.com/c/"}}',
			)
		);
		$no_url = $this->make_item( 2, 20 );

		// Whitespace between tags is template formatting only.
		$html = preg_replace( '/>\s+</', '><', NotificationTemplate::html_items( array( $item, $no_url ) ) );

		$this->assertStringContainsString(
			'<a class="lp-notification-item__main" href="https://example.com/c/">'
			. '<div class="lp-notification-item__thumb"><img src="https://example.com/c.jpg" alt="" width="40" height="40" loading="lazy" /></div>'
			. '<div class="lp-notification-item__info"><div class="lp-notification-item__title">T &lt;b&gt;x&lt;/b&gt;</div>'
			. '<div class="lp-notification-item__desc">D &amp; more</div>'
			. '<time class="lp-notification-item__time" datetime="2026-12-02 09:00:00">5 minutes ago</time></div></a>'
			. '<div class="lp-notification-item__actions">',
			$html
		);
		$this->assertSame( 1, substr_count( $html, '<a class="lp-notification-item__main"' ), 'only the item link' );
		// Controls are <a href="#" role="button"> (themes do not restyle them as buttons).
		$this->assertSame( 6, substr_count( $html, '<a href="#" role="button" class="lp-notification-item__' ) );
		$this->assertStringNotContainsString( '<button', $html );
		// No image -> LearnPress logo; no action URL -> div, not a link.
		$this->assertStringContainsString(
			'<div class="lp-notification-item__main"><div class="lp-notification-item__thumb lp-notification-item__thumb--default"><img src="https://example.com/wp-content/plugins/learnpress/assets/images/icon-128x128.png"',
			$html
		);
		$this->assertSame( 2, substr_count( $html, '<li ' ) );
	}

	public function test_dropdown_position_class_defaults_to_bottom_left_and_accepts_param(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$template = $this->template();

		$this->assertStringContainsString( 'lp-notifications__dropdown--bottom-left', $template->html_icon_notification() );
		foreach ( array( 'bottom-right', 'top-left', 'top-right' ) as $position ) {
			$this->assertStringContainsString(
				"lp-notifications__dropdown--{$position}",
				$template->html_icon_notification( array( 'position' => $position ) )
			);
		}

		$invalid = $template->html_icon_notification( array( 'position' => '"><script>' ) );
		$this->assertStringContainsString( 'lp-notifications__dropdown--bottom-left', $invalid );
		$this->assertStringContainsString( 'lp-notifications__dropdown--bottom-left', $template->html_icon_notification( array( 'position' => 'left' ) ), 'old value falls back to default' );
		$this->assertStringNotContainsString( '<script>', $invalid );
	}

	public function test_list_callback_unread_filter_only_unread_and_own_empty_message(): void {
		$this->service->shouldReceive( 'get_list' )
			->once()
			->with( 7, Mockery::on( static fn( array $args ): bool => true === $args['only_unread'] ) )
			->andReturn(
				array(
					'items'       => array(),
					'has_more'    => false,
					'next_cursor' => null,
				)
			);

		$response = NotificationTemplate::html_list_notifications( array( 'filter' => 'unread' ) );
		$this->assertStringContainsString( 'You have no unread notifications.', $response->content );

		$this->service->shouldReceive( 'get_list' )
			->once()
			->with( 7, Mockery::on( static fn( array $args ): bool => false === $args['only_unread'] ) )
			->andReturn(
				array(
					'items'       => array(),
					'has_more'    => false,
					'next_cursor' => null,
				)
			);
		NotificationTemplate::html_list_notifications( array( 'filter' => 'bogus' ) );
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

	public function test_html_items_skips_non_models(): void {
		$html = NotificationTemplate::html_items( array( $this->make_item( 60, 600, true ), 'not-a-model' ) );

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
