<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\Notification;

use Brain\Monkey\Functions;
use LearnPress\Databases\NotificationUserDB;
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

	public function test_distinguishes_recipient_id_from_notification_id_and_embeds_joined_message(): void {
		$model = new NotificationUserModel(
			(object) array(
				'id'                 => '501',
				'notification_id'    => '42',
				'user_id'            => '7',
				'read_at'            => null,
				'archived_at'        => '',
				'created_at'         => '2026-12-02 10:05:00',
				'type'               => 'course_enrolled',
				'payload'            => '{"version":1,"title":"Course"}',
				'content_html'       => '<div>Course</div>',
				'event_key'          => 'course_enrolled:88',
				'message_created_at' => '2026-12-02 10:00:00',
				'expires_at'         => null,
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
		$this->assertFalse( $model->is_archived() );
		$this->assertNull( $model->read_at );
		$this->assertNull( $model->archived_at );

		$this->assertInstanceOf( NotificationMessageModel::class, $model->message );
		$this->assertSame( 42, $model->message->get_notification_id() );
		$this->assertSame( '2026-12-02 10:00:00', $model->message->created_at );

		$arr = $model->to_array();
		$this->assertSame( 501, $arr['id'] );
		$this->assertSame( 42, $arr['notification_id'] );
		$this->assertFalse( $arr['is_read'] );
		$this->assertSame( 'course_enrolled', $arr['type'] );
	}

	public function test_find_and_find_for_user_delegate_to_db_and_reject_invalid_ids(): void {
		$this->assertFalse( NotificationUserModel::find( 0 ) );
		$this->assertFalse( NotificationUserModel::find_for_user( 0, 42 ) );
		$this->assertFalse( NotificationUserModel::find_for_user( 7, -1 ) );

		$this->db_mock->shouldReceive( 'get_by_user_and_notification' )
			->once()
			->with( 7, 42 )
			->andReturn(
				(object) array(
					'id'              => 501,
					'notification_id' => 42,
					'user_id'         => 7,
					'read_at'         => '2026-12-02 11:00:00',
					'archived_at'     => null,
					'created_at'      => '2026-12-02 10:05:00',
				)
			);

		$found = NotificationUserModel::find_for_user( 7, 42 );
		$this->assertInstanceOf( NotificationUserModel::class, $found );
		$this->assertTrue( $found->is_read() );
		$this->assertNull( $found->message );
	}

	public function test_mark_read_and_archive_handle_invalid_state_and_persistence_failure(): void {
		$invalid = new NotificationUserModel(
			array(
				'id'              => -1,
				'notification_id' => -5,
				'user_id'         => 0,
			)
		);
		$this->assertSame( 0, $invalid->get_id() );
		$this->assertSame( 0, $invalid->notification_id );
		$this->assertFalse( $invalid->mark_read() );
		$this->assertFalse( $invalid->archive() );

		$model = new NotificationUserModel(
			array(
				'id'              => 501,
				'notification_id' => 42,
				'user_id'         => 7,
				'created_at'      => '2026-12-02 10:05:00',
			)
		);

		// DB update affects 0 rows (e.g. concurrently archived / failure) -> returns false, read_at stays null.
		$this->db_mock->shouldReceive( 'mark_read' )
			->once()
			->with( 7, 42, '2026-12-02 12:00:00' )
			->andReturn( 0 );
		$this->assertFalse( $model->mark_read( '2026-12-02 12:00:00' ) );
		$this->assertNull( $model->read_at );

		// Successful mark_read -> updates read_at; subsequent call is idempotent without extra query.
		$this->db_mock->shouldReceive( 'mark_read' )
			->once()
			->with( 7, 42, '2026-12-02 12:01:00' )
			->andReturn( 1 );
		$this->assertTrue( $model->mark_read( '2026-12-02 12:01:00' ) );
		$this->assertSame( '2026-12-02 12:01:00', $model->read_at );
		$this->assertTrue( $model->mark_read( '2026-12-02 12:02:00' ) );
		$this->assertSame( '2026-12-02 12:01:00', $model->read_at );

		// Successful archive -> subsequent mark_read returns false, subsequent archive is idempotent.
		$this->db_mock->shouldReceive( 'archive' )
			->once()
			->with( 7, 42, '2026-12-02 12:05:00' )
			->andReturn( 1 );
		$this->assertTrue( $model->archive( '2026-12-02 12:05:00' ) );
		$this->assertTrue( $model->is_archived() );
		$this->assertFalse( $model->mark_read() );
		$this->assertTrue( $model->archive() );
	}
}
