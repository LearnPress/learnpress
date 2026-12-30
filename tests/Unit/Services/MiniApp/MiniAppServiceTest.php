<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services\MiniApp;

use Brain\Monkey\Functions;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Databases\MiniApp\MiniAppMessageDB;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for MiniAppService: who can open an app, and what is deleted with it.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppServiceTest extends BrainMonkeyTestCase {

	private $db;
	private $message_db;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Settings', false ) ) {
			eval( 'class LP_Settings { public static $enable = "yes"; public static function get_option( $name, $default = false ) { return self::$enable; } }' );
		}

		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'current_time' )->justReturn( '2026-12-25 00:00:00' );
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'user_can' )->alias( static fn( $user_id ) => 1 === $user_id );
		Functions\when( 'wp_parse_id_list' )->alias( static fn( $v ) => array_map( 'intval', is_array( $v ) ? $v : array_filter( explode( ',', (string) $v ) ) ) );
		Functions\when( 'wp_roles' )->justReturn(
			(object) array(
				'roles' => array(
					'lp_teacher' => array(),
					'subscriber' => array(),
				),
			)
		);
		Functions\when( 'get_userdata' )->alias(
			static fn( $user_id ) => 99 === $user_id ? false : (object) array( 'roles' => array( 2 === $user_id ? 'lp_teacher' : 'subscriber' ) )
		);

		$this->db         = $this->mock_db( MiniAppDB::class );
		$this->message_db = $this->mock_db( MiniAppMessageDB::class );
	}

	private function mock_db( string $class_name ) {
		$mock     = Mockery::mock( $class_name );
		$instance = new ReflectionProperty( $class_name, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $mock );

		return $mock;
	}

	private function row( array $change = array() ): object {
		return (object) array_merge(
			array(
				'app_id'     => '5',
				'title'      => 'App',
				'author_id'  => '1',
				'status'     => 'publish',
				'access'     => '{"roles":["lp_teacher"],"user_ids":[36]}',
			),
			$change
		);
	}

	public function test_who_can_open_an_app(): void {
		$service = MiniAppService::instance();
		$app     = new MiniAppModel( $this->row() );

		$this->assertTrue( $service->can_open( $app, 1 ), 'administrator' );
		$this->assertTrue( $service->can_open( $app, 2 ), 'role' );
		$this->assertTrue( $service->can_open( $app, 36 ), 'user' );
		$this->assertFalse( $service->can_open( $app, 37 ), 'another user' );
		$this->assertFalse( $service->can_open( $app, 0 ), 'guest' );
		$this->assertFalse( $service->can_open( $app, 99 ), 'deleted user' );

		$this->assertFalse( $service->can_open( new MiniAppModel( $this->row( array( 'status' => 'draft' ) ) ), 1 ), 'draft' );
		$this->assertFalse( $service->can_open( new MiniAppModel( $this->row( array( 'access' => null ) ) ), 2 ), 'no audience' );

		\LP_Settings::$enable = 'no';
		$this->assertFalse( $service->can_open( $app, 1 ), 'feature is off' );
	}

	public function test_visible_apps_of_a_user(): void {
		$this->db->shouldReceive( 'get_apps' )->andReturn(
			array(
				$this->row(),
				$this->row(
					array(
						'app_id' => '6',
						'status' => 'draft',
					)
				),
				$this->row(
					array(
						'app_id' => '7',
						'access' => '{"user_ids":[40]}',
					)
				),
			)
		);

		$apps = MiniAppService::instance()->get_visible_apps( 36 );

		$this->assertSame( array( 5 ), array_map( static fn( $app ) => $app->get_id(), $apps ) );
		$this->assertSame( array(), MiniAppService::instance()->get_visible_apps( 0 ) );
	}

	public function test_delete_removes_messages_and_only_images_of_the_app(): void {
		$this->message_db->shouldReceive( 'get_messages' )->andReturn(
			array(
				(object) array(
					'message_id'     => '1',
					'app_id'         => '5',
					'attachment_ids' => '70,71',
				),
			)
		);
		$this->db->shouldReceive( 'delete_app' )->once()->with( 5 )->andReturn( 1 );
		$this->message_db->shouldReceive( 'delete_messages' )->once()->with( 5 )->andReturn( 1 );
		Functions\when( 'get_post_meta' )->alias( static fn( $id ) => 70 === $id ? '5' : '' );
		Functions\expect( 'wp_delete_attachment' )->once()->with( 70, true );

		$this->assertTrue( MiniAppService::instance()->delete( new MiniAppModel( $this->row() ) ) );
	}

	public function test_revert_goes_back_one_version_without_publishing(): void {
		$this->db->shouldReceive( 'update_app' )->andReturn( true );
		$this->message_db->shouldReceive( 'insert_message' )->andReturn( 1 );
		$code    = static fn( string $js ) => array(
			'title' => 'App',
			'ui'    => array( 'js' => $js ),
		);
		$service = MiniAppService::instance();
		$app     = new MiniAppModel( $this->row( array( 'status' => 'draft' ) ) );

		$app->payload = $code( 'one' );
		$service->publish( $app, false );
		$this->assertSame( 0, $app->get_revert_version(), 'only one version' );
		$app->payload = $code( 'two' );
		$service->publish( $app, false );
		$service->publish( $app, false );
		$this->assertSame( $code( 'one' ), $app->previous_payload, 'the same code published again' );

		// A draft goes back to the published version first, then to the one before.
		$app->payload = $code( 'draft' );
		$service->revert( $app, 1 );
		$this->assertSame( $code( 'two' ), $app->payload );
		$this->assertStringContainsString( 'v1', $service->revert( $app, 1 )['reply'] );
		$this->assertSame( $code( 'one' ), $app->payload );
		$this->assertSame( $code( 'two' ), $app->published_payload, 'users keep their version' );
		$this->assertSame( 3, $app->get_next_version() );
	}

	public function test_revert_needs_an_earlier_version(): void {
		$this->db->shouldNotReceive( 'update_app' );
		$this->expectException( \Exception::class );
		MiniAppService::instance()->revert( new MiniAppModel( $this->row() ), 1 );
	}

	public function test_settings_keep_only_known_roles_and_users(): void {
		$this->db->shouldReceive( 'update_app' )->once()->andReturn( true );

		$app = MiniAppService::instance()->update_settings(
			new MiniAppModel( $this->row() ),
			array(
				'roles'      => array( 'subscriber', 'x' ),
				'user_ids'   => array( '7', 'x', 7 ),
				'menus'      => array( 'x', 'course_builder' ),
			)
		);

		$this->assertSame(
			array(
				'roles'    => array( 'subscriber' ),
				'user_ids' => array( 7 ),
				'menus'    => array( 'course_builder' ),
			),
			$app->access
		);
	}

	public function test_erased_user_is_removed_from_audience(): void {
		$this->db->shouldReceive( 'get_apps' )->andReturn( array( $this->row(), $this->row( array( 'access' => '{"user_ids":[40]}' ) ) ) );
		$this->db->shouldReceive( 'update_app' )->once()->with(
			Mockery::on( static fn( $data ) => '{"roles":["lp_teacher"],"user_ids":[]}' === $data['access'] && ! array_key_exists( 'payload', $data ) )
		)->andReturn( true );

		MiniAppService::instance()->remove_user( 36 );
		$this->addToAssertionCount( 1 );
	}
}
