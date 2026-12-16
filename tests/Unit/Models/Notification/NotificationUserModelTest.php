<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\Notification;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Filters\Notification\NotificationUserFilter;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationUserModel.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationUserModelTest extends BrainMonkeyTestCase {

	private $db_mock;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );

		$this->db_mock = Mockery::mock( NotificationUserDB::class );
		$this->set_singleton( NotificationUserDB::class, $this->db_mock );
	}

	protected function tearDown(): void {
		$this->set_singleton( NotificationUserDB::class, null );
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

	public function test_distinguishes_recipient_id_from_notification_id_and_ignores_message_columns(): void {
		$model = new NotificationUserModel(
			(object) array(
				'id'                 => '501',
				'notification_id'    => '42',
				'user_id'            => '7',
				'read_at'            => null,
				'created_at'         => '2026-12-02 10:05:00',
				'type'               => 'course_enrolled',
				'payload'            => '{"version":1,"title":"Course"}',
				'event_key'          => 'course_enrolled:88',
				'message_created_at' => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 501, $model->get_id() );
		$this->assertSame( 42, $model->notification_id );
		$this->assertSame( 7, $model->user_id );
		$this->assertTrue( $model->is_owner( 7 ) );
		$this->assertFalse( $model->is_owner( 8 ) );
		$this->assertFalse( $model->is_owner( 0 ) );
		$this->assertTrue( $model->is_unread() );
		$this->assertFalse( $model->is_read() );
		$this->assertNull( $model->read_at );

		// Joined message columns are embedded by NotificationService::item_from_row(), not by the model.
		$this->assertNull( $model->message );
	}

	public function test_find_rejects_invalid_id(): void {
		$this->assertFalse( NotificationUserModel::find( 0 ) );
	}

	public function test_get_message_model_returns_embedded_or_loads_once_by_notification_id(): void {
		$message_db = Mockery::mock( NotificationMessageDB::class );
		$this->set_singleton( NotificationMessageDB::class, $message_db );

		// Embedded message: no query (the mock only expects IDs 43 and 44).
		$joined          = new NotificationUserModel( array( 'notification_id' => 42 ) );
		$joined->message = new NotificationMessageModel(
			array(
				'notification_id' => 42,
				'type'            => 'course_enrolled',
				'payload'         => '{"version":1}',
			)
		);
		$this->assertSame( $joined->message, $joined->get_message_model() );

		// Invalid notification_id: false without query.
		$this->assertFalse( ( new NotificationUserModel( array( 'notification_id' => 0 ) ) )->get_message_model() );

		// Not embedded: loaded once, then kept.
		$model = new NotificationUserModel( array( 'notification_id' => 43 ) );
		$message_db->shouldReceive( 'get_by_id' )
			->once()
			->with( 43 )
			->andReturn(
				(object) array(
					'notification_id' => 43,
					'type'            => 'course_finished',
					'payload'         => '{"version":1}',
				)
			);
		$message = $model->get_message_model();
		$this->assertInstanceOf( NotificationMessageModel::class, $message );
		$this->assertSame( 43, $message->get_notification_id() );
		$this->assertSame( $message, $model->get_message_model() );

		// Message row missing: false.
		$message_db->shouldReceive( 'get_by_id' )->once()->with( 44 )->andReturn( null );
		$this->assertFalse( ( new NotificationUserModel( array( 'notification_id' => 44 ) ) )->get_message_model() );

		$this->set_singleton( NotificationMessageDB::class, null );
	}

	public function test_find_notification_by_user_queries_one_row_scoped_to_user_and_notification(): void {
		$this->assertFalse( NotificationUserModel::find_notification_by_user( 0, 42 ) );
		$this->assertFalse( NotificationUserModel::find_notification_by_user( 7, -1 ) );

		$filters = array();
		$wpdb    = Mockery::mock();
		$this->db_mock->wpdb = $wpdb;
		$this->db_mock->shouldReceive( 'get_query_single_row' )->twice();
		$this->db_mock->shouldReceive( 'get_user_notifications' )->twice()->andReturnUsing(
			static function ( $filter ) use ( &$filters ) {
				$filters[] = $filter;

				return "SQL {$filter->user_id}/{$filter->notification_id}";
			}
		);
		$wpdb->shouldReceive( 'get_row' )->once()->with( 'SQL 7/42' )->andReturn(
			(object) array(
				'id'              => 501,
				'notification_id' => 42,
				'user_id'         => 7,
				'read_at'         => '2026-12-02 11:00:00',
				'created_at'      => '2026-12-02 10:05:00',
			)
		);
		$wpdb->shouldReceive( 'get_row' )->once()->with( 'SQL 7/43' )->andReturn( null );

		$found = NotificationUserModel::find_notification_by_user( 7, 42 );
		$this->assertInstanceOf( NotificationUserModel::class, $found );
		$this->assertSame( 501, $found->get_id() );
		$this->assertTrue( $found->is_read() );
		$this->assertSame( 7, $filters[0]->user_id );
		$this->assertSame( 42, $filters[0]->notification_id );

		$this->assertFalse( NotificationUserModel::find_notification_by_user( 7, 43 ) );
	}

	public function test_save_updates_own_columns_by_id(): void {
		$this->db_mock->tb_lp_notification_users = 'wp_learnpress_notification_users';

		$model          = new NotificationUserModel(
			array(
				'id'              => 501,
				'notification_id' => 42,
				'user_id'         => 7,
				'read_at'         => '2026-12-02 11:00:00',
				'created_at'      => '2026-12-02 10:05:00',
			)
		);
		$model->read_at = null;

		$this->db_mock->shouldReceive( 'update_data' )
			->once()
			->with(
				Mockery::on(
					static function ( array $args ): bool {
						return 501 === $args['data']['id']
							&& null === $args['data']['read_at']
							&& 'id' === $args['where_key']
							&& 'wp_learnpress_notification_users' === $args['table_name']
							&& $args['filter'] instanceof NotificationUserFilter;
					}
				)
			)
			->andReturn( true );
		$this->assertSame( $model, $model->save() );
	}

	public function test_save_inserts_new_row_and_requires_notification_and_user(): void {
		$this->db_mock->tb_lp_notification_users = 'wp_learnpress_notification_users';

		$this->db_mock->shouldReceive( 'insert_data' )
			->once()
			->with(
				Mockery::on(
					static function ( array $args ): bool {
						return 42 === $args['data']['notification_id']
							&& 7 === $args['data']['user_id']
							&& '' !== $args['data']['created_at']
							&& 'id' === $args['key_auto_increment'];
					}
				)
			)
			->andReturn( 900 );
		$this->db_mock->shouldNotReceive( 'update_data' );

		$model = new NotificationUserModel(
			array(
				'notification_id' => 42,
				'user_id'         => 7,
			)
		);
		$model->save();
		$this->assertSame( 900, $model->get_id() );
		$this->assertNotSame( '', $model->created_at );

		// Missing user: refuse, never insert (insert_data expected once only).
		$this->expectException( Exception::class );
		( new NotificationUserModel( array( 'notification_id' => 42 ) ) )->save();
	}
}
