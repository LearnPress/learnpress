<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Models\UserModel;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;
use ReflectionMethod;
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

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		// Frontend, not an administrator: "View All" goes to the Profile tab.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );

		// Rows without the core IDs are rendered through the add-on filter: content = payload.
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value, $message = null ) {
				return 'learn-press/notification/render' === $hook && ! $value
					? $message->get_payload_data() + array( 'title' => 'Title' )
					: $value;
			}
		);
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
		return NotificationService::item_from_row(
			array(
				'id'              => $id,
				'notification_id' => $notification_id,
				'user_id'         => 7,
				'read_at'         => $unread ? null : '2026-12-02 10:00:00',
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'payload'         => '{"user_id":7}',
			)
		);
	}

	public function test_list_callback_is_added_to_allow_list(): void {
		$callbacks = $this->template()->allow_callback( array( 'Existing:render' ) );

		$this->assertSame(
			array(
				'Existing:render',
				'LearnPress\TemplateHooks\Notification\NotificationTemplate:html_list_notifications',
			),
			$callbacks
		);
	}

	public function test_admin_bar_bell_is_not_added_outside_wp_admin(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		$bar = Mockery::mock();
		$bar->shouldNotReceive( 'add_node' );

		$this->template()->add_admin_bar_bell( $bar );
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
		// Whitespace between attributes is template formatting only.
		$flat = preg_replace( '/\s+/', ' ', $html );
		$this->assertStringContainsString( 'class="lp-notifications__mark-all lp-button lp-tooltip" data-tip="Mark all as read" data-pos="bottom"', $flat );
		$this->assertStringContainsString( 'class="lp-notifications__refresh lp-button lp-tooltip" data-tip="Refresh" data-pos="bottom"', $flat );
		$this->assertStringContainsString( 'lp-icon-refresh', $html );
		$this->assertStringNotContainsString( 'lp-notifications__empty', $html );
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

	private function view_all_url(): string {
		$method = new ReflectionMethod( NotificationTemplate::class, 'get_view_all_url' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( $this->template() );
	}

	public function test_view_all_goes_to_the_admin_page_for_an_administrator_inside_wp_admin(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->returnArg( 1 );

		$this->assertSame( 'admin.php?page=learn-press-notifications', $this->view_all_url() );
	}

	public function test_view_all_goes_to_the_notifications_tab_for_an_administrator_in_course_builder(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_query_var' )->justReturn( 1 );
		Functions\when( 'home_url' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		// Own process (see class attributes): the stub does not leak into other tests.
		eval( 'class LP_Settings { public static function get_option( $key, $default = "" ) { return $default; } }' );

		$this->assertStringEndsWith( 'notifications/', $this->view_all_url() );
		$this->assertStringContainsString( 'course-builder', $this->view_all_url() );
	}

	public function test_view_all_goes_to_the_notifications_tab_for_an_instructor_in_course_builder(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return UserModel::ROLE_INSTRUCTOR === $cap;
			}
		);
		Functions\when( 'get_query_var' )->justReturn( 1 );
		Functions\when( 'home_url' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		eval( 'class LP_Settings { public static function get_option( $key, $default = "" ) { return $default; } }' );

		$this->assertStringEndsWith( 'course-builder/notifications/', $this->view_all_url() );
	}

	/**
	 * @dataProvider provider_view_all_profile
	 */
	public function test_view_all_goes_to_the_profile_everywhere_else( bool $is_admin, bool $is_administrator ): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_admin' )->justReturn( $is_admin );
		Functions\when( 'current_user_can' )->justReturn( $is_administrator );
		Functions\when( 'admin_url' )->returnArg( 1 );

		// No LP_Profile in tests -> '' (the Profile branch), never the admin page.
		$this->assertSame( '', $this->view_all_url() );
	}

	public static function provider_view_all_profile(): array {
		return array(
			'frontend, administrator'     => array( false, true ),
			'frontend, student'           => array( false, false ),
			'wp-admin, not administrator' => array( true, false ),
		);
	}

	public function test_dropdown_without_footer_when_view_all_url_unavailable(): void {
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
		$this->assertStringContainsString( 'data-recipient-id="60"', $response->content );
		$this->assertStringContainsString( 'lp-notification-item--unread', $response->content );
		// Both read toggles render on every item (CSS picks one), each with a left lp-tooltip; no delete in the bell.
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__mark-read lp-button lp-tooltip' ) );
		$this->assertSame( 2, substr_count( $response->content, 'lp-notification-item__mark-unread lp-button lp-tooltip' ) );
		$this->assertStringNotContainsString( 'lp-notification-item__delete', $response->content );
		$this->assertStringContainsString( 'data-tip="Mark as unread" data-pos="left" aria-label', $response->content );
	}

	public function test_item_layout_image_title_desc_time_in_one_link_actions_outside(): void {
		$item = NotificationService::item_from_row(
			array(
				'id'              => 1,
				'notification_id' => 10,
				'user_id'         => 7,
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'payload'         => '{"version":1,"title":"T x","description":"D more","image":"https://example.com/c.jpg","url":"https://example.com/c/"}',
			)
		);
		$no_url = $this->make_item( 2, 20 );

		// Whitespace between tags and attributes is template formatting only.
		$html = preg_replace( array( '/>\s+</', '/\s+(?=class=|data-)/' ), array( '><', ' ' ), NotificationTemplate::html_items( array( $item, $no_url ) ) );

		$this->assertStringContainsString(
			'<a class="lp-notification-item__main" href="https://example.com/c/">'
			. '<div class="lp-notification-item__thumb"><img src="https://example.com/c.jpg" alt="" width="40" height="40" loading="lazy" /></div>'
			. '<div class="lp-notification-item__info" title="D more"><div class="lp-notification-item__title">T x</div>'
			. '<div class="lp-notification-item__desc">D more</div>'
			. '<time class="lp-notification-item__time" datetime="2026-12-02 09:00:00">5 minutes ago</time></div></a>'
			. '<div class="lp-notification-item__actions">',
			$html
		);
		$this->assertSame( 1, substr_count( $html, '<a class="lp-notification-item__main"' ), 'only the item link' );
		// Controls are <a href="#" role="button"> (themes do not restyle them as buttons).
		$this->assertSame( 4, substr_count( $html, '<a href="#" role="button" class="lp-notification-item__' ) );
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

	public function test_item_content_per_type_from_ids_with_fallbacks(): void {
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => (object) array( 'display_name' => "Student #{$id}" ) );
		Functions\when( 'admin_url' )->returnArg( 1 );
		$course = Mockery::mock( 'overload:' . CourseModel::class );
		$course->shouldReceive( 'get_title' )->andReturn( 'PHP & <b>MySQL</b>' );
		$course->shouldReceive( 'get_permalink' )->andReturn( 'https://example.com/courses/php-mysql/' );
		$this->service->shouldReceive( 'get_avatar' )->andReturnUsing( static fn( $id ) => "https://example.com/avatar/{$id}.png" );
		$course->shouldReceive( 'find' )->andReturn( $course, false );
		$message = new NotificationMessageModel(
			array(
				'type'    => 'course_finished',
				'payload' => '{"user_id":7,"course_id":30}',
			)
		);

		$display         = NotificationTemplate::get_item_content( $message, 42 );
		$this->assertSame( 'Student Completed Course', $display['title'] );
		$this->assertSame( 'Student #7 has completed course: PHP &amp; &lt;b&gt;MySQL&lt;/b&gt;', $display['description'] );
		$this->assertSame( 'https://example.com/courses/php-mysql/', $display['url'] );
		$this->assertSame( 'https://example.com/avatar/7.png', $display['image'] );

		// Deleted course: fallback name, no link.
		$display         = NotificationTemplate::get_item_content( $message, 42 );
		$this->assertSame( 'Student #7 has completed course: #30', $display['description'] );
		$this->assertSame( '', $display['url'] );

		// Enrolled by an admin: addressed to the student.
		$manual  = new NotificationMessageModel(
			array(
				'type'    => 'course_enrolled',
				'payload' => '{"user_id":7,"course_id":30,"is_manual":true}',
			)
		);
		$display = NotificationTemplate::get_item_content( $manual, 7 );
		$this->assertSame( 'Course Enrolled', $display['title'] );
		$this->assertSame( 'You have been enrolled in course: #30', $display['description'] );

		// One order message: a user of the order sees their profile order; guest buyer has no avatar.
		$order_mock = Mockery::mock();
		$order_mock->shouldReceive( 'get_users' )->andReturn( array( '8' ) );
		$order_mock->shouldReceive( 'get_order_number' )->andReturn( '#0050' );
		$order_mock->shouldReceive( 'get_view_order_url' )->andReturnUsing( static fn( $id ) => "https://example.com/profile/u{$id}/order-details/50/" );
		Functions\when( 'learn_press_get_order' )->justReturn( $order_mock );
		$order = new NotificationMessageModel(
			array(
				'type'    => 'order_completed',
				'payload' => '{"user_id":0,"order_id":50}',
			)
		);
		$display = NotificationTemplate::get_item_content( $order, 8 );
		$this->assertSame( 'Your order #0050 has been completed.', $display['title'] );
		$this->assertSame( 'https://example.com/profile/u8/order-details/50/', $display['url'] );
		$this->assertSame( '', $display['image'] );

		// Same message for an administrator (not a user of the order): the order edit screen.
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.com/wp-admin/' . $path );
		$display = NotificationTemplate::get_item_content( $order, 1 );
		$this->assertSame( 'Order #0050 has been completed.', $display['title'] );
		$this->assertSame( 'https://example.com/wp-admin/post.php?post=50&action=edit', $display['url'] );

		// Unknown type or old-format row: nothing to show.
		$this->assertNull( NotificationTemplate::html_item_type_course_action( new NotificationMessageModel( array( 'type' => 'course_enrolled', 'payload' => '{"a":1}' ) ) ) );
	}

	public function test_row_nothing_renders_still_shows_so_it_can_be_marked(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );
		$item = NotificationService::item_from_row(
			array(
				'id'              => 4,
				'notification_id' => 40,
				'user_id'         => 7,
				'created_at'      => '2026-12-02 09:00:00',
				'type'            => 'course_enrolled',
				'payload'         => '{"version":1,"title":"Old format"}',
			)
		);

		$html = NotificationTemplate::html_items( array( $item ) );

		$this->assertStringContainsString( 'data-recipient-id="4"', $html );
		$this->assertStringContainsString( 'Course Enrolled', $html );
		$this->assertStringContainsString( 'lp-notification-item__mark-read', $html );
	}
}
