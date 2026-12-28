<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Ajax\MiniApp;

use Brain\Monkey\Functions;
use LearnPress\Ajax\MiniApp\MiniAppRunAjax;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Services\MiniApp\MiniAppQueryService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for MiniAppRunAjax: who can run a query, and which copy of the app is used.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppRunAjaxTest extends BrainMonkeyTestCase {

	private $row;
	private $query_service;
	private $user_id = 36;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Request', false ) ) {
			eval( 'class LP_Request { public static $data = ""; public static function get_param( $key, $default = null, $type = "", $method = "" ) { return self::$data; } }' );
			eval( 'class LP_REST_Response { public $status = "error"; public $message = ""; public $data = null; }' );
			eval( 'class LP_Settings { public static function get_option( $name, $default = false ) { return $default; } }' );
		}

		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user_id );
		Functions\when( 'user_can' )->alias( static fn( $user_id ) => 1 === $user_id );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'roles' => array( 'subscriber' ) ) );

		$this->row = array(
			'app_id'            => '5',
			'status'            => 'publish',
			'payload'           => '{"title":"draft"}',
			'published_payload' => '{"title":"published"}',
			'access'            => '{"user_ids":[36]}',
		);
		$db        = Mockery::mock( MiniAppDB::class );
		$db->shouldReceive( 'get_apps' )->andReturnUsing( fn( $filter ) => 5 === $filter->app_id ? array( (object) $this->row ) : array() );
		$this->set_instance( MiniAppDB::class, '_instance', $db );

		$this->query_service = Mockery::mock( MiniAppQueryService::class );
		$this->set_instance( MiniAppQueryService::class, 'instance', $this->query_service );
	}

	private function set_instance( string $class_name, string $property, $value ): void {
		$instance = new ReflectionProperty( $class_name, $property );
		$instance->setAccessible( true );
		$instance->setValue( null, $value );
	}

	private function send( array $data ) {
		$sent = null;
		Functions\when( 'wp_send_json' )->alias(
			static function ( $response ) use ( &$sent ) {
				$sent = $response;
			}
		);
		\LP_Request::$data = json_encode( $data );
		( new MiniAppRunAjax() )->mini_app_query();

		return $sent;
	}

	private function request( array $change = array() ): array {
		return array_merge(
			array(
				'app_id'   => 5,
				'query_id' => 'q',
			),
			$change
		);
	}

	public function test_viewer_runs_published_copy_as_current_user(): void {
		$this->query_service->shouldReceive( 'run' )->once()
			->with( array( 'title' => 'published' ), 'q', array( 'page' => 2 ), 36 )
			->andReturn( array( array( 'count' => 1.0 ) ) );

		// user_id and payload of the request are not used.
		$response = $this->send(
			$this->request(
				array(
					'filters' => array( 'page' => 2 ),
					'user_id' => 1,
					'payload' => array( 'title' => 'fake' ),
				)
			)
		);

		$this->assertSame( 'success', $response->status );
		$this->assertSame( array( 'rows' => array( array( 'count' => 1.0 ) ) ), $response->data );
	}

	public function test_only_administrator_runs_working_copy(): void {
		$this->query_service->shouldReceive( 'run' )->once()->with( array( 'title' => 'draft' ), 'q', array(), 1 )->andReturn( array() );

		$this->assertSame( 'error', $this->send( $this->request( array( 'draft' => true ) ) )->status );

		$this->user_id = 1;
		$this->assertSame( 'success', $this->send( $this->request( array( 'draft' => true ) ) )->status );
	}

	public function test_no_access_and_unknown_app_have_the_same_answer(): void {
		$this->query_service->shouldNotReceive( 'run' );

		$unknown              = $this->send( $this->request( array( 'app_id' => 6 ) ) );
		$this->row['access']  = '{"user_ids":[]}';
		$removed              = $this->send( $this->request() );
		$this->user_id        = 0;
		$guest                = $this->send( $this->request() );

		$this->assertSame( 'error', $unknown->status );
		$this->assertNull( $unknown->data );
		$this->assertEquals( $unknown, $removed );
		$this->assertEquals( $unknown, $guest );
	}

	public function test_invalid_types_are_rejected(): void {
		$this->query_service->shouldNotReceive( 'run' );

		$this->assertSame( 'error', $this->send( $this->request( array( 'query_id' => array( 'q' ) ) ) )->status );
		$this->assertSame( 'error', $this->send( $this->request( array( 'filters' => 'x' ) ) )->status );
		$this->assertTrue( MiniAppRunAjax::is_action_allowed( 'mini_app_query' ) );
		$this->assertFalse( MiniAppRunAjax::is_action_allowed( 'catch_lp_ajax' ) );
	}
}
