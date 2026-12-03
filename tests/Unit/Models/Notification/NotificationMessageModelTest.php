<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\Notification;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\NotificationMessageDB;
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

		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );

		$this->db_mock = Mockery::mock( NotificationMessageDB::class );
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

	public function test_map_to_object_normalizes_types_json_round_trip_and_nullable_utc_fields(): void {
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
				'content_html'    => '<div class="lp-noti">Enrolled</div>',
				'event_key'       => '   ',
				'created_at'      => '2026-12-02 10:00:00',
				'expires_at'      => null,
			)
		);

		$this->assertSame( 42, $model->get_notification_id() );
		$this->assertSame( 'course_enrolled', $model->type );
		$this->assertSame( $payload, $model->payload );
		$this->assertNull( $model->event_key );
		$this->assertNull( $model->expires_at );
		$this->assertSame( strtotime( '2026-12-02 10:00:00 UTC' ), $model->get_created_timestamp() );
		$this->assertFalse( $model->is_expired( '2026-12-03 00:00:00' ) );

		$decoded_again = json_decode( $model->get_payload_json(), true );
		$this->assertSame( $payload, $decoded_again );
	}

	public function test_malformed_data_and_expiration_comparisons(): void {
		$model = new NotificationMessageModel(
			array(
				'notification_id' => -10,
				'payload'         => '{malformed-json',
				'expires_at'      => '2026-12-02 12:00:00',
			)
		);

		$this->assertSame( 0, $model->get_notification_id() );
		$this->assertSame( array(), $model->payload );
		$this->assertSame( 0, $model->get_created_timestamp() );
		$this->assertFalse( $model->is_expired( '2026-12-02 11:59:59' ) );
		$this->assertTrue( $model->is_expired( '2026-12-02 12:00:00' ) );
		$this->assertTrue( $model->is_expired( '2026-12-02 12:00:01' ) );
	}

	public function test_find_and_find_by_event_key_delegate_to_db(): void {
		$this->assertFalse( NotificationMessageModel::find( 0 ) );
		$this->assertFalse( NotificationMessageModel::find( -3 ) );
		$this->assertFalse( NotificationMessageModel::find_by_event_key( '  ' ) );

		$this->db_mock->shouldReceive( 'get_by_id' )
			->once()
			->with( 15 )
			->andReturn(
				(object) array(
					'notification_id' => 15,
					'type'            => 'order_completed',
					'payload'         => '{"version":1,"title":"Paid"}',
					'content_html'    => '<p>Paid</p>',
					'event_key'       => 'order_completed:100',
					'created_at'      => '2026-12-02 10:00:00',
					'expires_at'      => null,
				)
			);

		$found = NotificationMessageModel::find( 15 );
		$this->assertInstanceOf( NotificationMessageModel::class, $found );
		$this->assertSame( 15, $found->get_notification_id() );
		$this->assertSame( 'order_completed:100', $found->event_key );

		$this->db_mock->shouldReceive( 'get_by_event_key' )
			->once()
			->with( 'missing:1' )
			->andReturn( null );
		$this->assertFalse( NotificationMessageModel::find_by_event_key( 'missing:1' ) );
	}

	public function test_save_delegates_to_db_and_rejects_invalid_data_or_persistence_failure(): void {
		$empty = new NotificationMessageModel();
		try {
			$empty->save();
			$this->fail( 'Expected validation exception for empty message.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'required', $e->getMessage() );
		}

		$model               = new NotificationMessageModel();
		$model->type         = 'course_finished';
		$model->payload      = array(
			'version' => 1,
			'title'   => 'Congratulations!',
		);
		$model->content_html = '<div>Congratulations!</div>';
		$model->event_key    = 'course_finished:55';
		$model->created_at   = '2026-12-02 10:30:00';

		$this->db_mock->shouldReceive( 'insert_message' )
			->once()
			->with(
				Mockery::on(
					static function ( array $data ): bool {
						return 'course_finished' === $data['type']
							&& 'course_finished:55' === $data['event_key']
							&& null === $data['expires_at']
							&& '2026-12-02 10:30:00' === $data['created_at'];
					}
				)
			)
			->andReturn( 99 );

		$model->save();
		$this->assertSame( 99, $model->get_notification_id() );
		$arr = $model->to_array();
		$this->assertSame( 99, $arr['notification_id'] );
		$this->assertNull( $arr['expires_at'] );

		// Persistence failure (<= 0).
		$failing          = new NotificationMessageModel();
		$failing->type    = 'custom';
		$failing->payload = array(
			'version' => 1,
			'title'   => 'Test',
		);

		$this->db_mock->shouldReceive( 'insert_message' )->once()->andReturn( 0 );
		$this->expectException( Exception::class );
		$failing->save();
	}
}
