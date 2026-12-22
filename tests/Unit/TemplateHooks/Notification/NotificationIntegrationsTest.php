<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\Gutenberg\Blocks\Notifications\NotificationsBlockType;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use LearnPress\Shortcodes\NotificationsShortcode;
use LearnPress\Widgets\NotificationsWidget;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

if ( ! defined( 'LP_PLUGIN_PATH' ) ) {
	define( 'LP_PLUGIN_PATH', dirname( __DIR__, 4 ) . '/' );
}

if ( ! class_exists( 'LP_Settings', false ) ) {
	eval( 'class LP_Settings { public static $options = array(); public static function get_option( $name = "", $default = false ) { return self::$options[ $name ] ?? $default; } }' );
}

if ( ! class_exists( 'WP_Widget', false ) ) {
	eval(
		'class WP_Widget {
			public $id_base;
			public $name;
			public function __construct( $id_base = "", $name = "", $widget_options = [], $control_options = [] ) {
				$this->id_base = $id_base;
				$this->name    = $name;
			}
			public function get_field_id( $k ) { return "w-$k"; }
			public function get_field_name( $k ) { return "w[$k]"; }
		}'
	);
}

if ( ! class_exists( 'WP_Block_Type', false ) ) {
	eval(
		'class WP_Block_Type {
			public $name;
			public function __construct( $name = null ) { $this->name = $name; }
		}'
	);
}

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
 * Shared-renderer integrations: shortcode, classic widget, Gutenberg block and
 * Elementor all delegate to NotificationTemplate — guests render nothing.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationIntegrationsTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// Frontend, not an administrator: "View All" goes to the Profile tab.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'lp_skeleton_animation_html' )->alias(
			static function () {
				echo 'Loading';
			}
		);

		\LP_Profile::$instance = new \LP_Profile();
	}

	private function template(): NotificationTemplate {
		return ( new ReflectionClass( NotificationTemplate::class ) )->newInstanceWithoutConstructor();
	}

	private function widget(): NotificationsWidget {
		return ( new ReflectionClass( NotificationsWidget::class ) )->newInstanceWithoutConstructor();
	}

	private function block(): NotificationsBlockType {
		return ( new ReflectionClass( NotificationsBlockType::class ) )->newInstanceWithoutConstructor();
	}

	private function widget_args(): array {
		return array(
			'before_widget' => '<div class="w">',
			'after_widget'  => '</div>',
			'before_title'  => '<h2>',
			'after_title'   => '</h2>',
		);
	}

	public function test_shortcode_delegates_to_template(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$shortcode = ( new ReflectionClass( NotificationsShortcode::class ) )->newInstanceWithoutConstructor();
		$html      = $shortcode->render( '' );
		$this->assertStringContainsString( 'lp-notifications', $html );
		$this->assertStringContainsString( 'data-notification-instance', $html );
	}

	public function test_widget_renders_shell_and_title_for_logged_in_user(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		ob_start();
		$this->widget()->widget( $this->widget_args(), array( 'title' => 'My alerts' ) );
		$out = ob_get_clean();

		$this->assertStringContainsString( 'My alerts', $out );
		$this->assertStringContainsString( 'data-notification-instance', $out );
		$this->assertStringContainsString( '<div class="w">', $out );
	}

	public function test_widget_prints_nothing_for_guests(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		ob_start();
		$this->widget()->widget( $this->widget_args(), array( 'title' => 'My alerts' ) );
		$out = ob_get_clean();

		$this->assertSame( '', $out );
	}

	public function test_block_render_returns_bell_shell(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( 'class="wp-block-learnpress-notifications"' );

		$html = $this->block()->render_content_block_template( array(), '', null );

		$this->assertStringContainsString( 'wp-block-learnpress-notifications', $html );
		$this->assertStringContainsString( 'data-notification-instance', $html );
		$this->assertStringContainsString( 'lp-notifications__bell', $html );
	}

	public function test_block_passes_position_to_dropdown(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( '' );

		$html = $this->block()->render_content_block_template( array( 'position' => 'top-right' ), '', null );

		$this->assertStringContainsString( 'lp-notifications__dropdown--top-right', $html );
	}

	public function test_block_renders_empty_for_guests_and_uses_path_block_json(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( 'class="wp-block-learnpress-notifications"' );

		$html = $this->block()->render_content_block_template( array(), '', null );
		$this->assertStringNotContainsString( 'data-notification-instance', $html );

		// apiVersion 3 block metadata must live under assets/src/apps/js/blocks/.
		$this->assertStringContainsString(
			'assets/src/apps/js/blocks/notifications',
			$this->block()->path_block_json
		);
		$json = json_decode(
			file_get_contents( dirname( __DIR__, 4 ) . '/assets/src/apps/js/blocks/notifications/block.json' ),
			true
		);
		$this->assertSame( 3, $json['apiVersion'] );
		$this->assertSame( 'learnpress/notifications', $json['name'] );
	}

	public function test_elementor_config_registers_widget_in_widgets_only(): void {
		// Elementor config is a static array — the notifications widget belongs
		// in 'widgets', never in 'loadAjax' (the template callback already covers it).
		$src = file_get_contents( dirname( __DIR__, 4 ) . '/inc/ExternalPlugin/Elementor/lp-elementor-widgets-config.php' );

		$this->assertMatchesRegularExpression(
			"/'notifications'\s*=>\s*NotificationsElementor::class/",
			$src
		);
		$load_ajax = preg_match( "/'loadAjax'\s*=>.*?\]\s*\)/s", $src, $m ) ? $m[0] : '';
		$this->assertStringNotContainsString( 'NotificationsElementor', $load_ajax );
	}

	public function test_widget_and_shortcode_pass_position_to_dropdown(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$shortcode = ( new ReflectionClass( NotificationsShortcode::class ) )->newInstanceWithoutConstructor();

		ob_start();
		$this->widget()->widget( array(), array( 'position' => 'top-left' ) );
		$this->assertStringContainsString( 'lp-notifications__dropdown--top-left', ob_get_clean() );

		$this->assertStringContainsString(
			'lp-notifications__dropdown--top-right',
			$shortcode->render( array( 'position' => 'top-right' ) )
		);
	}

	public function test_shortcode_renders_nothing_for_guests(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$shortcode = ( new ReflectionClass( NotificationsShortcode::class ) )->newInstanceWithoutConstructor();

		$this->assertSame( '', $shortcode->render( '' ) );
	}

	private function count_bells( array $items ): int {
		return count( array_filter( $items, static fn( $item ) => NotificationTemplate::MENU_ITEM_URL === $item->url ) );
	}

	public function test_primary_menu_has_one_bell_when_on_and_none_when_off(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$template = $this->template();
		$link     = (object) array( 'url' => '/courses/' );
		$bell     = (object) array( 'url' => NotificationTemplate::MENU_ITEM_URL );
		$primary  = (object) array( 'theme_location' => 'primary' );
		$footer   = (object) array( 'theme_location' => 'footer' );

		$items = $template->filter_menu_items( array( $link ), $primary );
		$this->assertSame( NotificationTemplate::MENU_ITEM_URL, end( $items )->url, 'added last' );
		$this->assertSame( array( $bell, $link ), $template->filter_menu_items( array( $bell, $link ), $primary ), 'hand-placed one stays where it is' );
		$this->assertSame( 0, $this->count_bells( $template->filter_menu_items( array( $link ), $footer ) ) );
		$this->assertSame( 0, $this->count_bells( $template->filter_menu_items( array( $link ) ) ), 'no menu arguments' );

		\LP_Settings::$options = array( 'noti_bell_menu' => 'no' );
		$this->assertSame( array( $link ), array_values( $template->filter_menu_items( array( $bell, $link ), $primary ) ) );
		$this->assertSame( 1, $this->count_bells( $template->filter_menu_items( array( $bell ), $footer ) ), 'other menus keep theirs' );
	}

	public function test_guests_have_no_menu_bell(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$items = array( (object) array( 'url' => NotificationTemplate::MENU_ITEM_URL ), (object) array( 'url' => '/courses/' ) );

		foreach ( array( 'primary', 'footer' ) as $location ) {
			$this->assertCount( 1, $this->template()->filter_menu_items( $items, (object) array( 'theme_location' => $location ) ) );
		}
	}

	public function test_other_menu_items_keep_their_link(): void {
		$template = ( new ReflectionClass( NotificationTemplate::class ) )->newInstanceWithoutConstructor();

		$this->assertSame( '<a>x</a>', $template->render_menu_item( '<a>x</a>', (object) array( 'url' => '/x/' ) ) );
	}
}
