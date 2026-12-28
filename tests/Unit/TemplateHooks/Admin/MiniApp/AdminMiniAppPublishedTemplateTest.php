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

	public function test_labels_of_versions(): void {
		$app          = new MiniAppModel();
		$app->payload = array( 'title' => 'One' );
		$this->assertSame( 'Draft', AdminMiniAppMyTemplate::get_state_label( $app ) );
		$this->assertSame( 'Publish v1', AdminMiniAppMyTemplate::get_publish_label( $app ) );

		$app->status            = MiniAppModel::STATUS_PUBLISH;
		$app->published_payload = $app->payload;
		$app->published_version = 1;
		$this->assertSame( 'v1 live', AdminMiniAppMyTemplate::get_state_label( $app ) );

		$app->payload = array( 'title' => 'Two' );
		$this->assertSame( 'v1 live · v2 draft', AdminMiniAppMyTemplate::get_state_label( $app ) );
		$this->assertSame( 'Publish v2', AdminMiniAppMyTemplate::get_publish_label( $app ) );

		$app->status = MiniAppModel::STATUS_DRAFT;
		$this->assertSame( 'Unpublished · last v1', AdminMiniAppMyTemplate::get_state_label( $app ) );
	}

	public function test_manager_list_is_refused(): void {
		$this->assertStringContainsString( 'do not have permission', AdminMiniAppPublishedTemplate::render_html( array() )->content );
	}
}
