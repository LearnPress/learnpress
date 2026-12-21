<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\Notification;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Filters\Notification\NotificationMessageFilter;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationMessageModel.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationMessageModelTest extends BrainMonkeyTestCase {

	private $db_mock;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );

		$this->db_mock                              = Mockery::mock( NotificationMessageDB::class );
		$this->db_mock->wpdb                        = Mockery::mock();
		$this->db_mock->tb_lp_notification_messages = 'wp_learnpress_notification_messages';
		$this->set_singleton( NotificationMessageDB::class, $this->db_mock );
	}

	protected function tearDown(): void {
		$this->set_singleton( NotificationMessageDB::class, null );
		$this->db_mock = null;
		parent::tearDown();
	}

	private function set_singleton( string $class_name, $instance ): void {
		$prop = new ReflectionProperty( $class_name, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	public function test_map_to_object_reads_a_db_row(): void {
		$payload = array(
			'version'     => 1,
			'title'       => 'Enrolled in PHP 101',
			'description' => 'Welcome aboard!',
			'image'       => 'https://example.com/course.jpg',
			'action'      => array(
				'label' => 'View Course',
				'url'   => 'https://example.com/courses/php-101/',
			),
			'data'        => array( 'course_id' => 77 ),
		);

		$model = new NotificationMessageModel(
			(object) array(
				'notification_id' => '42',
				'type'            => 'course_enrolled',
				'payload'         => json_encode( $payload ),
				'event_key'       => 'course_enrolled:77',
				'created_at'      => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 42, $model->get_notification_id() );
		$this->assertSame( 'course_enrolled', $model->type );
		$this->assertSame( $payload, $model->get_payload_data() );
		$this->assertSame( 'course_enrolled:77', $model->event_key );
		$this->assertSame( strtotime( '2026-12-02 10:00:00 UTC' ), $model->get_created_timestamp() );

		$this->assertSame( json_encode( $payload ), $model->payload );
	}

	public function test_malformed_payload_reads_as_empty(): void {
		$model = new NotificationMessageModel( array( 'payload' => '{malformed-json' ) );

		$this->assertSame( 0, $model->get_notification_id() );
		$this->assertSame( array(), $model->get_payload_data() );
		$this->assertSame( 0, $model->get_created_timestamp() );
	}

	/**
	 * Expect one get_item_model_from_db() lookup by event_key, answered with $row.
	 *
	 * @param string      $event_key Event key looked up.
	 * @param object|null $row       Row returned by wpdb::get_row().
	 */
	private function expect_event_key_lookup( string $event_key, $row ): void {
		$sql = 'SQL ' . $event_key;
		$this->db_mock->shouldReceive( 'get_query_single_row' )->once();
		$this->db_mock->shouldReceive( 'get_messages' )
			->once()
			->with( Mockery::on( static fn( NotificationMessageFilter $filter ): bool => $event_key === $filter->event_key ) )
			->andReturn( $sql );
		$this->db_mock->wpdb->shouldReceive( 'get_row' )->once()->with( $sql )->andReturn( $row );
	}

	private function make_model( ?string $event_key ): NotificationMessageModel {
		$model             = new NotificationMessageModel();
		$model->type       = 'course_finished';
		$model->set_payload_data( array( 'course_id' => 55 ) );
		$model->event_key  = $event_key;
		$model->created_at = '2026-12-02 10:30:00';

		return $model;
	}

	public function test_set_and_get_payload_data(): void {
		$model = new NotificationMessageModel();
		$model->set_payload_data( array( 'course_id' => 5 ) );
		$this->assertSame( '{"course_id":5}', $model->payload );
		$this->assertSame( array( 'course_id' => 5 ), $model->get_payload_data() );

		$model->set_payload_data();
		$this->assertSame( array(), $model->get_payload_data() );

		// Valid JSON that is not an object/array reads as empty.
		$model->payload = '5';
		$this->assertSame( array(), $model->get_payload_data() );
	}

	public function test_get_payload_data_by_key_returns_value_or_default(): void {
		$model = new NotificationMessageModel();
		$this->assertNull( $model->get_payload_data_by_key( 'course_id' ) );

		$model->payload = 'not-json';
		$this->assertSame( 0, $model->get_payload_data_by_key( 'course_id', 0 ) );

		$model->set_payload_data(
			array(
				'course_id' => 5,
				'is_manual' => false,
			)
		);
		$this->assertSame( 5, $model->get_payload_data_by_key( 'course_id', 0 ) );
		$this->assertFalse( $model->get_payload_data_by_key( 'is_manual', true ) );
		$this->assertSame( 0, $model->get_payload_data_by_key( 'order_id', 0 ) );
	}

	public function test_find_and_find_by_event_key(): void {
		$this->assertFalse( NotificationMessageModel::find( 0 ) );
		$this->assertFalse( NotificationMessageModel::find( -3 ) );
		$this->assertFalse( NotificationMessageModel::find_by_event_key( '  ' ) );

		$row = (object) array(
			'notification_id' => '15',
			'type'            => 'order_completed',
			'payload'         => '{"version":1,"title":"Paid"}',
			'event_key'       => 'order_completed:100',
			'created_at'      => '2026-12-02 10:00:00',
		);

		$this->db_mock->shouldReceive( 'get_query_single_row' )->once();
		$this->db_mock->shouldReceive( 'get_messages' )
			->once()
			->with( Mockery::on( static fn( NotificationMessageFilter $filter ): bool => 15 === $filter->notification_id ) )
			->andReturn( 'SQL 15' );
		$this->db_mock->wpdb->shouldReceive( 'get_row' )->once()->with( 'SQL 15' )->andReturn( $row );
		$found = NotificationMessageModel::find( 15 );
		$this->assertInstanceOf( NotificationMessageModel::class, $found );
		$this->assertSame( 15, $found->get_notification_id() );

		$this->expect_event_key_lookup( 'order_completed:100', $row );
		$found = NotificationMessageModel::find_by_event_key( ' order_completed:100 ' );
		$this->assertInstanceOf( NotificationMessageModel::class, $found );
		$this->assertSame( 15, $found->get_notification_id() );
		$this->assertSame( array( 'version' => 1, 'title' => 'Paid' ), $found->get_payload_data() );

		$this->expect_event_key_lookup( 'missing:1', null );
		$this->assertFalse( NotificationMessageModel::find_by_event_key( 'missing:1' ) );
	}

	public function test_find_by_event_key_logs_db_errors_and_returns_false(): void {
		if ( ! class_exists( 'LP_Debug', false ) ) {
			eval( 'class LP_Debug { public static function error_log( $e ) {} }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test stub.
		}
		$this->db_mock->shouldReceive( 'get_query_single_row' )->once();
		$this->db_mock->shouldReceive( 'get_messages' )->once()->andThrow( new Exception( 'DB down' ) );

		$this->assertFalse( NotificationMessageModel::find_by_event_key( 'course_finished:55' ) );
	}

	public function test_save_rejects_empty_message(): void {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'required' );
		( new NotificationMessageModel() )->save();
	}

	public function test_save_inserts_new_event_key_with_json_payload(): void {
		$this->expect_event_key_lookup( 'course_finished:55', null );
		$this->db_mock->shouldReceive( 'insert_data' )
			->once()
			->with(
				Mockery::on(
					static fn( array $args ): bool => 'course_finished' === $args['data']['type']
						&& '{"course_id":55}' === $args['data']['payload']
						&& 'course_finished:55' === $args['data']['event_key']
						&& '2026-12-02 10:30:00' === $args['data']['created_at']
						&& 'wp_learnpress_notification_messages' === $args['table_name']
						&& 'notification_id' === $args['key_auto_increment']
				)
			)
			->andReturn( 99 );

		$model = $this->make_model( 'course_finished:55' )->save();
		$this->assertSame( 99, $model->get_notification_id() );
	}

	public function test_save_reuses_stored_event_key_without_inserting(): void {
		$this->expect_event_key_lookup( 'course_finished:55', (object) array( 'notification_id' => '55' ) );
		$this->db_mock->shouldNotReceive( 'insert_data' );

		$this->assertSame( 55, $this->make_model( 'course_finished:55' )->save()->get_notification_id() );
	}

	public function test_save_surfaces_a_duplicate_key_error_of_a_concurrent_insert(): void {
		// Another request stored the same event_key between the lookup and the insert.
		$this->expect_event_key_lookup( 'course_finished:55', null );
		$this->db_mock->shouldReceive( 'insert_data' )->once()->andThrow( new Exception( 'Duplicate entry' ) );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Duplicate entry' );
		$this->make_model( 'course_finished:55' )->save();
	}

	public function test_save_without_event_key_omits_the_column_and_surfaces_insert_errors(): void {
		$this->db_mock->shouldNotReceive( 'get_messages' );
		$this->db_mock->shouldReceive( 'insert_data' )
			->once()
			->with( Mockery::on( static fn( array $args ): bool => ! array_key_exists( 'event_key', $args['data'] ) ) )
			->andThrow( new Exception( 'Insert failed' ) );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Insert failed' );
		$this->make_model( '  ' )->save();
	}

	public function test_save_refuses_a_stored_message(): void {
		$model = new NotificationMessageModel(
			array(
				'notification_id' => 7,
				'type'            => 'custom',
				'created_at'      => '2026-12-02 10:30:00',
			)
		);
		$model->set_payload_data( array( 'title' => 'Edited' ) );

		$this->db_mock->shouldNotReceive( 'insert_data' );
		$this->db_mock->shouldNotReceive( 'update_data' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'cannot be changed' );
		$model->save();
	}
}
