<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use LearnPress\TemplateHooks\Admin\AdminTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for the settings tab "Notifications".
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationsSettingsTest extends BrainMonkeyTestCase {

	/** @var array<string, string> Stored options. */
	private $options = array();

	protected function setUp(): void {
		parent::setUp();

		defined( 'LP_PLUGIN_PATH' ) || define( 'LP_PLUGIN_PATH', dirname( __DIR__, 3 ) );

		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'htmlentities2' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'get_option' )->alias( fn( $name, $value = false ) => $this->options[ $name ] ?? $value );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
			}
		);
	}

	private function tab() {
		if ( ! class_exists( 'LearnPress\TemplateHooks\Admin\AdminSettingsPage', false ) ) {
			eval(
				'namespace LearnPress\TemplateHooks\Admin;
				class AdminSettingsPage {
					public static function instance() { return new self(); }
					public function get_active_tab() { return "notifications"; }
					public function get_active_section() { return false; }
					public function get_sections() { return []; }
				}'
			);
		}

		require_once LP_PLUGIN_PATH . '/inc/abstract-settings.php';
		require_once LP_PLUGIN_PATH . '/inc/settings/abstract-settings-page.php';
		require_once LP_PLUGIN_PATH . '/inc/admin/meta-box/class-lp-meta-box-helper.php';

		return require LP_PLUGIN_PATH . '/inc/admin/settings/class-lp-settings-notifications.php';
	}

	/** The Pro group is commented out in the config: declare two add-on rows through the filter. */
	private function add_addon_fields(): void {
		Functions\when( 'apply_filters' )->alias(
			static function ( $tag, $value ) {
				if ( 'learn-press/notification/settings-fields' === $tag ) {
					foreach ( array( 'noti_pro_announcement', 'noti_pro_web_push' ) as $id ) {
						$value[] = array(
							'title'   => $id,
							'id'      => $id,
							'default' => 'no',
							'type'    => 'checkbox',
							'desc'    => '',
							'addon'   => array(
								'label' => 'Add-on',
								'url'   => 'https://example.com/',
							),
						);
					}
				}

				return $value;
			}
		);
	}

	private function html( $tab ): string {
		ob_start();
		$tab->admin_page_settings();

		return (string) preg_replace( '/\s+/', ' ', ob_get_clean() );
	}

	public function test_fields_and_defaults(): void {
		$defaults = array();
		foreach ( $this->tab()->get_settings() as $field ) {
			if ( isset( $field['id'] ) ) {
				$defaults[ $field['id'] ] = $field['default'];
			}
		}

		$this->assertSame(
			array(
				'noti_bell_menu'                  => 'yes',
				'noti_bell_course_player'         => 'no',
				'noti_sound'                      => 'yes',
				'noti_student_course_enrolled'    => 'yes',
				'noti_student_course_finished'    => 'yes',
				'noti_student_quiz_finished'      => 'yes',
				'noti_student_comment_reply'      => 'yes',
				'noti_instructor_course_enrolled' => 'yes',
				'noti_instructor_course_finished' => 'yes',
				'noti_instructor_quiz_finished'   => 'yes',
				'noti_admin_order_completed'      => 'yes',
				'noti_retention_days'             => '90',
			),
			$defaults
		);
	}

	public function test_page_shows_defaults_and_locks_pro_rows_without_the_addon(): void {
		$this->add_addon_fields();
		$this->options['learn_press_noti_pro_web_push'] = 'yes';
		$html = $this->html( $this->tab() );

		$this->assertSame( 4, substr_count( $html, '<section ' ) );
		$this->assertSame( 13, substr_count( $html, 'lp-toggle-enable__input' ) );
		$this->assertSame( 10, substr_count( $html, 'lp-toggle-enable is-enabled' ) );
		$this->assertSame( 2, substr_count( $html, ' disabled/>' ) );
		$this->assertSame( 2, substr_count( $html, 'lp-settings-noti-row is-disabled' ) );
		$this->assertStringContainsString( '<option value="90" selected>', $html );
		$this->assertStringContainsString( 'name="learn_press_noti_bell_menu"', $html );
		$this->assertSame( 2, substr_count( $html, '<button type="button"' ) );
	}

	public function test_saving_without_the_addon_keeps_the_stored_pro_values(): void {
		$this->add_addon_fields();
		$this->options['learn_press_noti_pro_web_push'] = 'yes';

		$_POST = array(
			'learn_press_noti_bell_menu'      => '1',
			'learn_press_noti_retention_days' => '7',
		);
		$this->tab()->save_settings();
		$_POST = array();

		$this->assertSame( 'yes', $this->options['learn_press_noti_bell_menu'] );
		$this->assertSame( 'no', $this->options['learn_press_noti_bell_course_player'], 'unchecked' );
		$this->assertSame( '90', $this->options['learn_press_noti_retention_days'], 'not in the list: default' );
		$this->assertSame( 'yes', $this->options['learn_press_noti_pro_web_push'] );
	}

	public function test_pro_rows_can_be_changed_with_the_addon(): void {
		define( 'LP_ADDON_ANNOUNCEMENTS_FILE', 'x' );
		$this->add_addon_fields();
		$tab = $this->tab();

		$this->assertStringNotContainsString( ' disabled/>', $this->html( $tab ) );

		$_POST = array( 'learn_press_noti_pro_announcement' => '1' );
		$tab->save_settings();
		$_POST = array();
		$this->assertSame( 'yes', $this->options['learn_press_noti_pro_announcement'] );
		$this->assertSame( 'no', $this->options['learn_press_noti_pro_web_push'] );
	}

	public function test_toggle_optional_keys(): void {
		$plain = AdminTemplate::html_toggle_enable( array( 'name' => 'a', 'value' => true ) );
		$this->assertStringContainsString( '<label class="lp-toggle-enable is-enabled">', $plain );
		$this->assertStringContainsString( 'checked/>', $plain );
		$this->assertStringNotContainsString( 'disabled', $plain );
		$this->assertStringNotContainsString( 'aria-label', $plain );
	}

	public function test_toggle_off_sends_1_after_it_is_checked(): void {
		$off = AdminTemplate::html_toggle_enable( array( 'name' => 'a', 'value' => false ) );
		$this->assertStringContainsString( 'value="1"', $off );
		$this->assertStringNotContainsString( 'checked', $off );
	}
}
