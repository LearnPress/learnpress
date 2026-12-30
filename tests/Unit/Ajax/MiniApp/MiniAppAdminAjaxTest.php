<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Ajax\MiniApp;

use Brain\Monkey\Functions;
use LearnPress\Ajax\MiniApp\MiniAppAdminAjax;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Databases\MiniApp\MiniAppMessageDB;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for MiniAppAdminAjax: every action is for administrators only.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppAdminAjaxTest extends BrainMonkeyTestCase {

	private $db;
	private $ai;
	private $sent;
	private $user_id = 1;

	protected function setUp(): void {
		parent::setUp();

		defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
		if ( ! class_exists( 'LP_Request', false ) ) {
			eval( 'class LP_Request { public static $data = "{}"; public static function get_param( $key, $default = null, $type = "", $method = "" ) { return self::$data; } }' );
			eval(
				'class LP_Settings {
					public static $options = array();
					public static function get_option( $name, $default = false ) { return self::$options[ $name ] ?? $default; }
					public static function update_option( $name, $value ) { self::$options[ $name ] = $value; }
				}'
			);
		}

		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user_id );
		Functions\when( 'user_can' )->alias( static fn( $user_id, $capability ) => 1 === $user_id && 'manage_options' === $capability );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'current_time' )->justReturn( '2026-12-25 00:00:00' );
		Functions\when( 'wp_send_json' )->alias(
			function ( $response ) {
				$this->sent = $response;
			}
		);

		$this->db = Mockery::mock( MiniAppDB::class );
		$this->set_instance( MiniAppDB::class, '_instance', $this->db );
		$this->ai = Mockery::mock( MiniAppAiService::class );
		$this->set_instance( MiniAppAiService::class, 'instance', $this->ai );
	}

	private function set_instance( string $class_name, string $property, $value ): void {
		$instance = new ReflectionProperty( $class_name, $property );
		$instance->setAccessible( true );
		$instance->setValue( null, $value );
	}

	private function actions(): array {
		$actions = new ReflectionProperty( MiniAppAdminAjax::class, 'actions' );
		$actions->setAccessible( true );

		return $actions->getValue();
	}

	private function send( string $action, array $data = array() ) {
		\LP_Request::$data = json_encode( $data );
		( new MiniAppAdminAjax() )->{$action}();

		return $this->sent;
	}

	public function test_every_action_needs_an_administrator(): void {
		// No expectation is set: a call of the database, AI or an upload fails the test.
		$this->assertCount( 10, $this->actions() );
		foreach ( array( 2, 36, 0 ) as $user_id ) {
			$this->user_id = $user_id;
			foreach ( $this->actions() as $action ) {
				$response = $this->send(
					$action,
					array(
						'app_id' => 5,
						'prompt' => 'Orders',
						'enable' => 'no',
					)
				);
				$this->assertSame( 'error', $response->status, $action );
				$this->assertSame( 'You do not have permission to manage Mini Apps.', $response->message, $action );
			}
		}
		$this->assertSame( array(), \LP_Settings::$options );
	}

	public function test_action_nonce_is_required(): void {
		\LP_Request::$data = '{}';
		$this->assertFalse( MiniAppAdminAjax::verify_action_nonce() );

		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => 'good' === $nonce && 'lp_mini_app_admin' === $action ? 1 : false );
		\LP_Request::$data = '{"lp_action_nonce":"bad"}';
		$this->assertFalse( MiniAppAdminAjax::verify_action_nonce() );
		\LP_Request::$data = '{"lp_action_nonce":"good"}';
		$this->assertTrue( MiniAppAdminAjax::verify_action_nonce() );
	}

	public function test_only_settings_work_when_feature_is_off(): void {
		\LP_Settings::$options['mini_app_enable'] = 'no';
		$this->assertSame( 'Mini Apps are disabled.', $this->send( 'mini_app_chat', array( 'prompt' => 'Orders' ) )->message );

		$this->ai->shouldReceive( 'get_status' )->andReturn( 'ready' );
		$this->ai->shouldReceive( 'get_providers' )->andReturn( array( 'openai' => 'OpenAI' ) );
		$response = $this->send(
			'mini_app_save_settings',
			array(
				'enable'   => 'yes',
				'provider' => 'unknown',
			)
		);

		$this->assertSame( 'success', $response->status );
		$this->assertSame(
			array(
				'mini_app_enable'      => 'yes',
				'mini_app_ai_provider' => '',
			),
			\LP_Settings::$options
		);
	}

	public function test_refused_or_failed_prompt_creates_nothing(): void {
		$this->ai->shouldReceive( 'generate' )->once()->andReturn(
			array(
				'reply'    => 'I can only read data.',
				'payload'  => null,
				'rejected' => array(),
			)
		);

		$response = $this->send( 'mini_app_chat', array( 'prompt' => 'Delete all orders' ) );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( 'I can only read data.', $response->message );
	}

	/**
	 * @param string $js
	 * @param bool   $valid
	 *
	 * @return array Result of MiniAppAiService::generate()
	 */
	private function answer( string $js, bool $valid = true ): array {
		return array(
			'reply'    => $valid ? 'Done.' : '',
			'payload'  => $valid ? array(
				'version' => 1,
				'title'   => 'Orders',
				'queries' => array(
					array(
						'id'           => 'orders',
						'dataset'      => 'orders',
						'measures'     => array( 'count' ),
						'dimensions'   => array(),
						'filters'      => array(),
						'user_filters' => array(),
						'order_by'     => array(),
						'limit'        => 10,
					),
				),
				'ui'      => array(
					'html' => '',
					'css'  => '',
					'js'   => $js,
				),
			) : null,
			'rejected' => array(
				'answer'   => array( 'reply' => 'First' ),
				'problems' => array( 'eval in js' ),
			),
		);
	}

	public function test_answer_with_problems_is_corrected_in_another_request(): void {
		$transients = array();
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'wp_parse_id_list' )->returnArg();
		Functions\when( 'wp_generate_password' )->justReturn( 'secret-key' );
		Functions\when( 'get_transient' )->alias(
			function ( $name ) use ( &$transients ) {
				return $transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) use ( &$transients ) {
				$transients[ $name ] = $value;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) use ( &$transients ) {
				unset( $transients[ $name ] );
			}
		);
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( 0 );
		Functions\when( 'date_i18n' )->justReturn( '' );

		$message_db = Mockery::mock( MiniAppMessageDB::class );
		$message_db->shouldReceive( 'insert_message' )->times( 2 )->andReturn( 1 );
		$this->set_instance( MiniAppMessageDB::class, '_instance', $message_db );
		$this->db->shouldReceive( 'insert_app' )->once()->andReturn( 5 );

		$first = $this->answer( 'eval( 1 )' );
		$this->ai->shouldReceive( 'generate' )->once()->with( 'Orders', array(), array(), array(), array() )->andReturn( $first );
		$this->ai->shouldReceive( 'generate' )->once()->with( 'Orders', array(), array(), array(), $first['rejected'] )->andThrow( new \Exception( 'Timeout' ) );

		$this->assertSame( array( 'fix' => 'secret-key' ), $this->send( 'mini_app_chat', array( 'prompt' => 'Orders' ) )->data );

		// Another administrator cannot use the key.
		$this->user_id = 2;
		$this->assertStringContainsString( 'expired', $this->send( 'mini_app_chat_fix', array( 'fix' => 'secret-key' ) )->message );

		// The correction fails: the first app is kept with its warnings.
		$this->user_id = 1;
		$response      = $this->send( 'mini_app_chat_fix', array( 'fix' => 'secret-key' ) );
		$this->assertSame( 'success', $response->status );
		$this->assertSame( 5, $response->data['app_id'] );
		$this->assertSame( array( 'eval in js' ), $response->data['rules'] );

		$this->assertStringContainsString( 'expired', $this->send( 'mini_app_chat_fix', array( 'fix' => 'secret-key' ) )->message, 'used once' );
	}

	public function test_answer_that_stays_invalid_creates_nothing(): void {
		Functions\when( 'get_transient' )->justReturn(
			array(
				'app_id'    => 0,
				'prompt'    => 'Orders',
				'image_ids' => array(),
				'answer'    => $this->answer( '', false ),
			)
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		$this->ai->shouldReceive( 'generate' )->once()->andReturn( $this->answer( '', false ) );

		$response = $this->send( 'mini_app_chat_fix', array( 'fix' => 'x' ) );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( 'eval in js', $response->message );
	}

	public function test_image_of_another_app_or_the_library_is_refused(): void {
		Functions\when( 'get_attached_file' )->justReturn( '/private.png' );
		foreach ( array( '', '9' ) as $app_id ) {
			Functions\when( 'get_post_meta' )->justReturn( $app_id );
			$response = $this->send(
				'mini_app_chat',
				array(
					'prompt'    => 'Orders',
					'image_ids' => array( 70 ),
				)
			);
			$this->assertSame( 'Invalid image.', $response->message );
		}
	}

	public function test_review_tells_who_will_see_sensitive_data(): void {
		$roles = Mockery::mock();
		$roles->roles = array( 'subscriber' => array() );
		$roles->shouldReceive( 'get_names' )->andReturn( array( 'subscriber' => 'Subscriber' ) );
		Functions\when( 'wp_roles' )->justReturn( $roles );
		Functions\when( 'translate_user_role' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $one, $many, $total ) => 1 === $total ? $one : $many );

		$row = array(
			'app_id'  => '5',
			'payload' => '{"queries":[{"dimensions":["course","student_email"],"measures":[]},{"dimensions":[],"measures":["revenue"]}]}',
			'access'  => '{"user_ids":[36]}',
		);
		// Saving is not expected: Cancel must not change who can open the app.
		$this->db->shouldReceive( 'get_apps' )->andReturnUsing(
			static function () use ( &$row ) {
				return array( (object) $row );
			}
		);
		$notice = fn( array $data = array() ) => $this->send( 'mini_app_review', array( 'app_id' => 5 ) + $data )->data['notice'];

		$this->assertSame( 'This app shows student emails, revenue of the whole site to: 1 user.', $notice() );
		$this->assertStringEndsWith(
			'to: Subscriber, 2 users.',
			$notice(
				array(
					'roles'    => array( 'subscriber' ),
					'user_ids' => array( 36, 37 ),
				)
			),
			'audience of the form'
		);
		$this->assertSame( '', $notice( array( 'user_ids' => array() ) ), 'administrators only' );

		$row['payload'] = '{"queries":[{"dimensions":["course"],"measures":["count"]}]}';
		$this->assertSame( '', $notice() );
	}

	public function test_unknown_app(): void {
		$this->db->shouldReceive( 'get_apps' )->andReturn( array() );

		foreach ( array( 'mini_app_save', 'mini_app_review', 'mini_app_publish', 'mini_app_unpublish', 'mini_app_revert', 'mini_app_delete' ) as $action ) {
			$this->assertSame( 'The Mini App does not exist.', $this->send( $action, array( 'app_id' => 9 ) )->message, $action );
		}
	}
}
