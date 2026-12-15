<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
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
			public static $instance_args = array();
			public static function instance( $user_id = 0 ) { self::$instance_args[] = $user_id; return self::$instance; }
			public function get_user() { return $this->user; }
			public function get_user_current() { return $this->user_current; }
			public function get_tab_link( $tab = false, $with_section = false ) {
				return "https://example.com/profile/u/" . $tab . "/";
			}
		}'
	);
}

/**
 * Conditional asset tests: notification JS/CSS are enqueued only when a bell
 * or the private tab actually renders, and lpAJAXG loads before notification JS.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationAssetsTest extends BrainMonkeyTestCase {

	/** @var array<int, string> */
	private array $enqueued_styles = array();

	/** @var array<int, string> */
	private array $enqueued_scripts = array();

	protected function setUp(): void {
		parent::setUp();

		// Frontend, not an administrator: "View All" goes to the Profile tab.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->enqueued_styles  = array();
		$this->enqueued_scripts = array();

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);
		Functions\when( 'wp_enqueue_style' )->alias(
			function ( $handle ) {
				$this->enqueued_styles[] = $handle;
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( $handle ) {
				$this->enqueued_scripts[] = $handle;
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

	private function template(): NotificationTemplate {
		return ( new ReflectionClass( NotificationTemplate::class ) )->newInstanceWithoutConstructor();
	}

	public function test_bell_enqueues_style_and_script_for_logged_in_user(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$this->template()->html_icon_notification();

		$this->assertContains( 'lp-notifications', $this->enqueued_styles );
		$this->assertContains( 'lp-notifications', $this->enqueued_scripts );
	}

	public function test_view_all_links_to_the_current_users_tab_by_key(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		\LP_Profile::$instance_args = array();

		$html = $this->template()->html_icon_notification();

		$this->assertStringContainsString( 'href="https://example.com/profile/u/notifications/"', $html );
		$this->assertSame( array( 7 ), \LP_Profile::$instance_args, 'profile of the logged-in user, not the viewed one' );
	}

	public function test_guest_bell_enqueues_nothing(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$this->assertSame( '', $this->template()->html_icon_notification() );
		$this->assertSame( array(), $this->enqueued_styles );
		$this->assertSame( array(), $this->enqueued_scripts );
	}

	public function test_profile_tab_enqueues_only_for_owner(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		\LP_Profile::$instance->user         = $this->user( 7 );
		\LP_Profile::$instance->user_current = $this->user( 7 );
		ProfileNotificationsTemplate::tab_content();
		// Standalone: the table loads neither the bell script nor the bell stylesheet.
		$this->assertContains( 'lp-user-notifications-manager', $this->enqueued_styles );
		$this->assertNotContains( 'lp-notifications', $this->enqueued_styles );
		$this->assertNotContains( 'lp-notifications', $this->enqueued_scripts );
		$this->assertContains( 'lp-user-notifications-manager', $this->enqueued_scripts );

		$this->enqueued_scripts = array();
		\LP_Profile::$instance->user         = $this->user( 8 );
		\LP_Profile::$instance->user_current = $this->user( 7 );
		ProfileNotificationsTemplate::tab_content();
		$this->assertSame( array(), $this->enqueued_scripts );
	}

	public function test_script_registration_depends_on_load_ajax(): void {
		// Read the registration source: dependency on 'lp-load-ajax' (window.lpAJAXG).
		$assets_src = file_get_contents( dirname( __DIR__, 4 ) . '/inc/class-lp-assets.php' );

		$this->assertMatchesRegularExpression(
			"/'lp-notifications'\s*=>\s*new LP_Asset_Key\(\s*self::url\( 'js\/dist\/frontend\/notifications'.*?array\( 'lp-load-ajax' \)/s",
			$assets_src
		);
		// Async (like lp-load-ajax): the script waits for window.lpAJAXG and the page itself.
		$this->assertMatchesRegularExpression(
			"/'lp-notifications'\s*=>\s*new LP_Asset_Key\(\s*self::url\( 'js\/dist\/frontend\/notifications'.*?'strategy' => 'async'/s",
			$assets_src
		);
		// The users' notifications manager is standalone: only lp-load-ajax, never the bell script.
		foreach ( array( 'inc/class-lp-assets.php', 'inc/admin/class-lp-admin-assets.php' ) as $file ) {
			$this->assertMatchesRegularExpression(
				'#\'lp-user-notifications-manager\'\s*=>\s*new LP_Asset_Key\(\s*\S+url\( \'js/dist/frontend/user-notifications-manager\'[^)]*\),\s*array\( \'lp-load-ajax\' \)#s',
				file_get_contents( dirname( __DIR__, 4 ) . '/' . $file )
			);
		}
		$this->assertMatchesRegularExpression(
			"/'lp-notifications'\s*=>\s*new LP_Asset_Key\(\s*self::url\( 'css\/frontend\/notifications'.*?array\( 'learnpress-widgets' \)/s",
			$assets_src
		);
	}
}
