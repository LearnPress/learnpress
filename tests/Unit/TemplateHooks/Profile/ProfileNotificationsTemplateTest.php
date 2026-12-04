<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Profile;

use Brain\Monkey\Functions;
use LearnPress\TemplateHooks\Profile\ProfileNotificationsTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

if ( ! class_exists( 'LP_Profile', false ) ) {
	eval(
		'class LP_Profile {
			public static $instance;
			public $user;
			public $user_current;
			public static function instance() { return self::$instance; }
			public function get_user() { return $this->user; }
			public function get_user_current() { return $this->user_current; }
			public function get_tab_link( $tab = false, $with_section = false ) {
				return "https://example.com/profile/u/" . $tab . "/";
			}
		}'
	);
}

/**
 * Unit tests for ProfileNotificationsTemplate: owner-only access and tab shell.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ProfileNotificationsTemplateTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);
		\LP_Profile::$instance = new \LP_Profile();
	}

	private function user( int $id ) {
		return new class( $id ) {
			private int $id;

			public function __construct( int $id ) {
				$this->id = $id;
			}

			public function get_id(): int {
				return $this->id;
			}
		};
	}

	private function template(): ProfileNotificationsTemplate {
		return ( new ReflectionClass( ProfileNotificationsTemplate::class ) )->newInstanceWithoutConstructor();
	}

	private function base_tabs(): array {
		return array(
			'courses'       => array( 'title' => 'Courses' ),
			'notifications' => array( 'title' => 'Notifications' ),
		);
	}

	public function test_owner_keeps_notifications_tab(): void {
		$tabs = $this->template()->display_profile_tab( $this->base_tabs(), $this->user( 7 ), $this->user( 7 ) );

		$this->assertArrayHasKey( 'notifications', $tabs );
	}

	public function test_non_owner_and_guest_lose_notifications_tab(): void {
		$template = $this->template();

		// Viewing someone else's profile.
		$this->assertArrayNotHasKey(
			'notifications',
			$template->display_profile_tab( $this->base_tabs(), $this->user( 8 ), $this->user( 7 ) )
		);

		// Guest (id 0) on own-id profile object.
		$this->assertArrayNotHasKey(
			'notifications',
			$template->display_profile_tab( $this->base_tabs(), $this->user( 7 ), $this->user( 0 ) )
		);

		// Malformed args must not remove the key nor throw.
		$tabs = $template->display_profile_tab( $this->base_tabs(), null, $this->user( 7 ) );
		$this->assertArrayNotHasKey( 'notifications', $tabs );
	}

	public function test_can_view_checks_owner_identity_and_valid_objects(): void {
		$this->assertTrue( ProfileNotificationsTemplate::can_view_profile_notifications( $this->user( 7 ), $this->user( 7 ) ) );
		$this->assertFalse( ProfileNotificationsTemplate::can_view_profile_notifications( $this->user( 7 ), $this->user( 8 ) ) );
		$this->assertFalse( ProfileNotificationsTemplate::can_view_profile_notifications( $this->user( 7 ), $this->user( 0 ) ) );
		$this->assertFalse( ProfileNotificationsTemplate::can_view_profile_notifications( $this->user( 7 ), new \stdClass() ) );
		$this->assertFalse( ProfileNotificationsTemplate::can_view_profile_notifications( 7, 7 ) );
	}

	public function test_tab_content_is_empty_for_non_owner(): void {
		\LP_Profile::$instance->user         = $this->user( 8 );
		\LP_Profile::$instance->user_current = $this->user( 7 );

		$this->assertSame( '', ProfileNotificationsTemplate::tab_content() );
	}

	public function test_tab_content_loads_first_page_immediately_for_owner(): void {
		\LP_Profile::$instance->user         = $this->user( 7 );
		\LP_Profile::$instance->user_current = $this->user( 7 );

		$html = ProfileNotificationsTemplate::tab_content();

		$this->assertStringContainsString( 'lp-profile-notifications', $html );
		$this->assertStringContainsString( 'lp-notifications__mark-all lp-button lp-tooltip', $html );
		$this->assertStringContainsString( 'lp-notifications__refresh lp-button lp-tooltip', $html );
		// Immediate load via the shared loader (not lazy first-open like the dropdown).
		$this->assertStringContainsString( 'lp-load-ajax-element', $html );
		$this->assertStringContainsString( 'lp-target', $html );
		$this->assertStringContainsString( 'html_list_notifications', $html );
		$this->assertStringContainsString( 'NotificationTemplate', $html );
	}
}
