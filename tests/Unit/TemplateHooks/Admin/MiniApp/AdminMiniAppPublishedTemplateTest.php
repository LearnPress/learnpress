<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Admin\MiniApp;

use Brain\Monkey\Functions;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\TemplateHooks\Admin\MiniApp\AdminMiniAppMyTemplate;
use LearnPress\TemplateHooks\Admin\MiniApp\AdminMiniAppPublishedTemplate;
use LearnPress\TemplateHooks\Admin\MiniApp\AdminMiniAppTemplate;
use LearnPress\TemplateHooks\Profile\ProfileMiniAppTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;
use ReflectionProperty;

/**
 * Unit tests of what users who cannot manage apps see: menus, profile tab and list.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AdminMiniAppPublishedTemplateTest extends BrainMonkeyTestCase {

	private $service;
	private $user_id = 2;

	protected function setUp(): void {
		parent::setUp();

		defined( 'LP_COURSE_CPT' ) || define( 'LP_COURSE_CPT', 'lp_course' );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user_id );
		Functions\when( 'current_user_can' )->alias( fn( $capability ) => 1 === $this->user_id || ( 2 === $this->user_id && 'edit_lp_courses' === $capability ) );
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => "$url&$key=$value" );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_kses_allowed_html' )->justReturn( array() );
		Functions\when( 'wp_kses' )->returnArg();

		$this->service = Mockery::mock( MiniAppService::class );
		$this->service->shouldReceive( 'is_manager' )->andReturnUsing( static fn( $user_id ) => 1 === $user_id );
		$instance = new ReflectionProperty( MiniAppService::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $this->service );
	}

	private function app(): MiniAppModel {
		return new MiniAppModel(
			(object) array(
				'app_id' => '5',
				'title'  => '<b>Report</b>',
				'status' => 'publish',
			)
		);
	}

	private function template( string $class_name ) {
		return ( new ReflectionClass( $class_name ) )->newInstanceWithoutConstructor();
	}

	public function test_menus_are_hidden_from_instructor_without_app(): void {
		$this->service->shouldReceive( 'get_visible_apps' )->andReturn( array() );
		$menus = array( array( 'slug' => 'courses' ), array( 'slug' => 'mini-app' ) );

		$this->assertSame( 'manage_options', AdminMiniAppTemplate::get_menu_capability() );
		$this->assertCount( 1, $this->template( AdminMiniAppTemplate::class )->course_builder_menu( $menus ) );

		// Administrators can always open Settings.
		$this->user_id = 1;
		$this->assertCount( 2, $this->template( AdminMiniAppTemplate::class )->course_builder_menu( $menus ) );
	}

	public function test_menus_are_shown_to_instructor_with_app(): void {
		// Asked once for all menus.
		$this->service->shouldReceive( 'get_visible_apps' )->once()->with( 2 )->andReturn( array( $this->app() ) );
		$menus = array( array( 'slug' => 'mini-app' ) );

		$this->assertSame( 'edit_lp_courses', AdminMiniAppTemplate::get_menu_capability() );
		$this->assertSame( 'edit_lp_courses', AdminMiniAppTemplate::get_menu_capability() );
		$this->assertCount( 1, $this->template( AdminMiniAppTemplate::class )->course_builder_menu( $menus ) );

		// A student with an app still has no menu in wp-admin.
		$this->user_id = 36;
		$this->assertSame( 'manage_options', AdminMiniAppTemplate::get_menu_capability() );
	}

	public function test_app_has_its_own_item_only_in_the_chosen_menus(): void {
		eval( 'class LP_Request { public static $get = array(); public static function get_param( $key, $default = "" ) { return self::$get[ $key ] ?? $default; } }' );
		eval( 'class LP_Settings { public static function get_option( $name, $default = false ) { return $default; } }' );
		Functions\when( 'home_url' )->alias( static fn( $path ) => 'https://example.com/' . $path );
		$app = static fn( int $id, string $access ) => new MiniAppModel(
			(object) array(
				'app_id' => $id,
				'title'  => "<b>App $id</b>",
				'access' => $access,
			)
		);
		$this->service->shouldReceive( 'get_visible_apps' )->andReturn(
			array( $app( 9, '{"menus":["admin","course_builder"]}' ), $app( 7, '{"menus":["admin"]}' ), $app( 5, '' ) )
		);
		$template = $this->template( AdminMiniAppTemplate::class );
		$slug     = 'admin.php?page=learn-press-mini-apps&mini_app=9';

		$items = $template->admin_menu( array( 'tools' => array() ) );
		$this->assertSame( array( 'tools', 'mini_app_7', 'mini_app_9' ), array_keys( $items ) );
		$this->assertSame( $slug, $items['mini_app_9']['id'] );
		$this->assertSame( '&lt;b&gt;App 9&lt;/b&gt;', $items['mini_app_9']['menu_title'], 'WordPress does not escape it' );
		$this->assertSame( 'edit_lp_courses', $items['mini_app_9']['capability'] );

		$groups = $template->admin_menu_group( array( 'operations' => array( 'a' => 'x', 'mini_apps' => 'learn-press-mini-apps', 'b' => 'y' ) ) );
		$this->assertSame( array( 'x', 'learn-press-mini-apps', 'admin.php?page=learn-press-mini-apps&mini_app=7', $slug, 'y' ), array_values( $groups['operations'] ) );

		$menus = array( array( 'slug' => 'courses' ), array( 'slug' => 'mini-app', 'icon' => 'icon', 'priority' => 46 ) );
		$items = $template->course_builder_menu( $menus );
		$this->assertCount( 3, $items );
		$this->assertSame( '<b>App 9</b>', $items[2]['title'], 'escaped by the sidebar' );
		$this->assertStringContainsString( 'mini_app=9', $items[2]['link'] );
		$this->assertFalse( $items[2]['is_active'] );
		$this->assertArrayNotHasKey( 'is_active', $items[1] );
		$this->assertNull( $template->admin_menu_current( null ) );

		\LP_Request::$get = array( 'page' => 'learn-press-mini-apps', 'mini_app' => '9' );
		$items             = $template->course_builder_menu( $menus );
		$this->assertTrue( $items[2]['is_active'] );
		$this->assertFalse( $items[1]['is_active'] );
		$this->assertSame( $slug, $template->admin_menu_current( null ) );

		\LP_Request::$get['mini_app'] = '5';
		$this->assertNull( $template->admin_menu_current( null ), 'not in the menu' );
	}

	public function test_profile_tab_is_only_for_the_owner_with_an_app(): void {
		$this->service->shouldReceive( 'get_visible_apps' )->with( 36 )->andReturn( array( $this->app() ) );
		$this->service->shouldReceive( 'get_visible_apps' )->with( 37 )->andReturn( array() );
		$template = $this->template( ProfileMiniAppTemplate::class );
		$tabs     = array( 'mini-apps' => array() );
		$user     = static function ( int $id ) {
			$user = Mockery::mock();
			$user->shouldReceive( 'get_id' )->andReturn( $id );

			return $user;
		};

		$this->user_id = 36;
		$this->assertSame( $tabs, $template->display_profile_tab( $tabs, $user( 36 ) ) );
		$this->assertSame( array(), $template->display_profile_tab( $tabs, $user( 2 ) ), 'profile of another user' );
		$this->assertSame( array(), $template->display_profile_tab( $tabs, false ) );
		$this->user_id = 37;
		$this->assertSame( array(), $template->display_profile_tab( $tabs, $user( 37 ) ), 'no app' );
	}

	public function test_list_has_only_open_and_escapes_the_title(): void {
		$this->service->shouldReceive( 'get_visible_apps' )->with( 2 )->andReturn( array( $this->app() ) );

		$html = AdminMiniAppPublishedTemplate::render_viewer_html( array( 'place' => 'admin' ) )->content;

		$this->assertStringContainsString( 'page=learn-press-mini-apps&mini_app=5', $html );
		$this->assertStringContainsString( '&lt;b&gt;Report', $html );
		$this->assertStringNotContainsString( 'unpublish', $html );
		$this->assertStringNotContainsString( '#my', $html );
	}

	public function test_app_is_only_opened_by_its_audience(): void {
		Functions\when( '_wp_specialchars' )->returnArg();
		$db              = Mockery::mock( MiniAppDB::class );
		$db->shouldReceive( 'get_apps' )->andReturnUsing( static fn() => array(
				(object) array(
					'app_id' => 5,
					'title'  => 'App',
				),
			)
		);
		$instance = new ReflectionProperty( MiniAppDB::class, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $db );
		$this->service->shouldReceive( 'can_open' )->andReturn( false, true );
		$this->service->shouldReceive( 'get_payload' )->andReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$args = array(
			'place'  => 'admin',
			'app_id' => 5,
		);
		$this->assertStringContainsString( 'do not have permission', AdminMiniAppPublishedTemplate::render_viewer_html( $args )->content );
		$this->assertStringContainsString( 'lp-mini-apps__open', AdminMiniAppPublishedTemplate::render_viewer_html( $args )->content );
	}

	public function test_list_of_administrators(): void {
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		$filters = array();
		$status  = 'publish';
		$db      = Mockery::mock( MiniAppDB::class );
		$db->shouldReceive( 'get_apps' )->andReturnUsing(
			static function ( $filter ) use ( &$filters, &$status ) {
				$filters[] = $filter;

				return array(
					(object) array(
						'app_id'            => 5,
						'title'             => 'App',
						'status'            => $status,
						'published_version' => 1,
					),
				);
			}
		);
		$instance = new ReflectionProperty( MiniAppDB::class, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $db );

		$html = AdminMiniAppMyTemplate::html_list( array( 'status' => 'publish' ) );

		$this->assertSame( 'publish', $filters[0]->status );
		foreach ( array( 'lp-mini-app-state--live', 'name="title"', 'name="status"', 'lp-mini-app-unpublish', 'lp-mini-app-delete', 'href="#my/5"' ) as $part ) {
			$this->assertStringContainsString( $part, $html );
		}
		$this->assertStringContainsString( 'page=learn-press-mini-apps&mini_app=5" class="lp-button lp-mini-app-open"', $html );

		$status = 'draft';
		$this->assertStringNotContainsString( 'lp-mini-app-open', AdminMiniAppMyTemplate::html_list( array() ), 'only published apps can be opened' );
	}

	public function test_labels_of_versions(): void {
		$app          = new MiniAppModel();
		$app->payload = array( 'title' => 'One' );
		$this->assertSame( '<span class="lp-mini-app-state lp-mini-app-state--draft">Draft v1</span>', AdminMiniAppMyTemplate::html_state( $app ) );
		$this->assertSame( 'Publish v1', AdminMiniAppMyTemplate::get_publish_label( $app ) );

		$app->status            = MiniAppModel::STATUS_PUBLISH;
		$app->published_payload = $app->payload;
		$app->published_version = 1;
		$this->assertSame( '<span class="lp-mini-app-state lp-mini-app-state--live">Live v1</span>', AdminMiniAppMyTemplate::html_state( $app ) );

		$app->payload = array( 'title' => 'Two' );
		$this->assertSame( '<span class="lp-mini-app-state lp-mini-app-state--live">Live v1</span> · <span class="lp-mini-app-state lp-mini-app-state--draft">Draft v2</span>', AdminMiniAppMyTemplate::html_state( $app ) );
		$this->assertSame( 'Publish v2', AdminMiniAppMyTemplate::get_publish_label( $app ) );

		$app->status = MiniAppModel::STATUS_DRAFT;
		$this->assertSame( '<span class="lp-mini-app-state lp-mini-app-state--unpublished">Unpublished v1</span>', AdminMiniAppMyTemplate::html_state( $app ) );
	}

	public function test_state_label_has_the_date_of_publishing_or_of_the_last_change(): void {
		Functions\when( 'get_option' )->alias( static fn( $name ) => array( 'date_format' => 'Y-m-d', 'time_format' => 'H:i', 'gmt_offset' => 7 )[ $name ] ?? '' );
		Functions\when( 'date_i18n' )->alias( 'gmdate' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );

		$app                    = new MiniAppModel();
		$app->published_version = 1;
		$app->status            = MiniAppModel::STATUS_PUBLISH;
		$app->published_at      = '2026-12-18 09:40:08';
		$app->updated_at        = '2026-12-20 01:00:00';
		$this->assertStringEndsWith( ' · Published 2026-12-18 16:40', AdminMiniAppMyTemplate::html_state( $app ) );

		$app->status = MiniAppModel::STATUS_DRAFT;
		$this->assertStringEndsWith( ' · Last Modified 2026-12-20 08:00', AdminMiniAppMyTemplate::html_state( $app ) );
	}

	public function test_access_label_names_roles_and_counts_users(): void {
		$roles = Mockery::mock();
		$roles->shouldReceive( 'get_names' )->andReturn(
			array(
				'lp_teacher' => 'Instructor',
				'subscriber' => 'Subscriber',
			)
		);
		Functions\when( 'wp_roles' )->justReturn( $roles );
		Functions\when( 'translate_user_role' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );

		$app = new MiniAppModel();
		$this->assertSame( 'Administrators only', AdminMiniAppMyTemplate::get_access_label( $app ) );

		$app->access = array(
			'roles'    => array( 'lp_teacher', 'deleted_role' ),
			'user_ids' => array( 3, 4, 5 ),
		);
		$this->assertSame( 'Instructor, 3 users', AdminMiniAppMyTemplate::get_access_label( $app ) );

		$app->access = array( 'user_ids' => array( 3 ) );
		$this->assertSame( '1 user', AdminMiniAppMyTemplate::get_access_label( $app ) );
	}

	public function test_manager_list_is_refused(): void {
		$this->assertStringContainsString( 'do not have permission', AdminMiniAppMyTemplate::render_html( array() )->content );
	}
}
