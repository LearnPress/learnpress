<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationService core API, security validation, retries, and pagination.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationServiceTest extends BrainMonkeyTestCase {

	private $msg_db;
	private $user_db;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );

				return trim( strip_tags( (string) $text ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $text ) => trim( strip_tags( (string) $text ) )
		);
		// LP_Helper::sanitize_params_submitted() unslashes before sanitizing.
		Functions\when( 'wp_unslash' )->alias( static fn( $value ) => is_string( $value ) ? stripslashes( $value ) : $value );
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn( $text ) => (string) $text );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url ) => parse_url( (string) $url ) );
		Functions\when( 'esc_html' )->alias(
			static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_url' )->alias(
			static fn( $url ) => htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url, $protocols = null ) {
				$raw    = trim( (string) $url );
				$parsed = parse_url( $raw );
				if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) ) {
					return '';
				}
				if ( is_array( $protocols ) && ! in_array( strtolower( $parsed['scheme'] ), $protocols, true ) ) {
					return '';
				}

				return filter_var( $raw, FILTER_SANITIZE_URL ) ?: '';
			}
		);
		Functions\when( 'wp_kses' )->alias(
			static function ( $html, $allowed_html ) {
				$allowed = '<' . implode( '><', array_keys( $allowed_html ) ) . '>';

				return strip_tags( (string) $html, $allowed );
			}
		);

		$this->msg_db                              = Mockery::mock( NotificationMessageDB::class );
		$this->msg_db->wpdb                        = Mockery::mock();
		$this->msg_db->tb_lp_notification_messages = 'wp_learnpress_notification_messages';
		$this->user_db                             = Mockery::mock( NotificationUserDB::class );

		$this->set_singleton( NotificationMessageDB::class, '_instance', $this->msg_db );
		$this->set_singleton( NotificationUserDB::class, '_instance', $this->user_db );
		$this->set_singleton( NotificationService::class, 'instance', null );
	}

	protected function tearDown(): void {
		$this->set_singleton( NotificationMessageDB::class, '_instance', null );
		$this->set_singleton( NotificationUserDB::class, '_instance', null );
		$this->set_singleton( NotificationService::class, 'instance', null );
		$this->msg_db  = null;
		$this->user_db = null;
		parent::tearDown();
	}

	private function set_singleton( string $class_name, string $prop_name, $instance ): void {
		$prop = new ReflectionProperty( $class_name, $prop_name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	/**
	 * Expect NotificationUserModel::find_by_user( $user_id, $id ) to read $row.
	 *
	 * @param int         $user_id User ID.
	 * @param int         $id      Recipient row ID.
	 * @param object|null $row     Row returned by the query, null for none.
	 */
	private function expect_user_notification_row( int $user_id, int $id, $row ): void {
		$sql = "SQL {$user_id}/{$id}";

		if ( ! isset( $this->user_db->wpdb ) ) {
			$this->user_db->wpdb = Mockery::mock();
			$this->user_db->shouldReceive( 'get_query_single_row' );
			$this->user_db->shouldReceive( 'get_user_notifications' )->andReturnUsing(
				static fn( $filter ) => "SQL {$filter->user_id}/{$filter->id}"
			);
		}

		$this->user_db->wpdb->shouldReceive( 'get_row' )->once()->with( $sql )->andReturn( $row );
	}

	/**
	 * Expect NotificationUserModel::save() of row $id: read_at set (read) or null (unread).
	 *
	 * @param int  $id      Recipient row ID.
	 * @param bool $is_read Expected read state written.
	 */
	private function expect_save( int $id, bool $is_read ): void {
		$this->user_db->shouldReceive( 'update_data' )
			->once()
			->with(
				Mockery::on(
					static fn( array $args ): bool => $id === $args['data']['id']
						&& $is_read === ( null !== $args['data']['read_at'] )
						&& 'id' === $args['where_key']
				)
			)
			->andReturn( true );
	}

	/**
	 * Expect NotificationMessageModel::save() to insert a new message: no stored row for its
	 * event_key (when it has one), then insert_data() returns $id.
	 *
	 * @param int           $id            Notification ID returned by insert_data().
	 * @param bool          $has_event_key Whether the message is looked up by event_key first.
	 * @param callable|null $match         Check on insert_data()'s `data`.
	 */
	private function expect_message_insert( int $id, bool $has_event_key, ?callable $match = null ): void {
		if ( $has_event_key ) {
			$this->msg_db->shouldReceive( 'get_query_single_row' )->once();
			$this->msg_db->shouldReceive( 'get_messages' )->once()->andReturn( 'SQL event_key' );
			$this->msg_db->wpdb->shouldReceive( 'get_row' )->once()->with( 'SQL event_key' )->andReturn( null );
		}

		$this->msg_db->shouldReceive( 'insert_data' )
			->once()
			->with( Mockery::on( static fn( array $args ): bool => null === $match || $match( $args['data'] ) ) )
			->andReturn( $id );
	}

	public function test_create_persists_sanitized_snapshot_and_fires_created_hook_when_rows_inserted(): void {
		$service = NotificationService::instance();

		$this->expect_message_insert(
			101,
			true,
			static function ( array $data ): bool {
				$decoded = json_decode( $data['payload'], true );

				return 'course_enrolled' === $data['type']
					&& 'course_enrolled:55' === $data['event_key']
					&& '2026-12-02 10:00:00' === $data['created_at']
					&& array( 'user_id' => 7, 'course_id' => 77 ) === $decoded;
			}
		);

		$this->user_db->shouldReceive( 'insert_recipients' )
			->once()
			->with(
				array(
					'notification_id' => 101,
					'receiver_ids'    => array( 7, 8 ),
					'created_at'      => '2026-12-02 10:00:00',
				)
			)
			->andReturn( 2 );

		Actions\expectDone( 'learn-press/notification/created' )
			->once()
			->with(
				101,
				array( 7, 8 ),
				array(
					'user_id'   => 7,
					'course_id' => 77,
				),
				'course_enrolled'
			);

		$id = $service->create_notification(
			array(
				'type'         => 'course_enrolled',
				'payload'      => array(
					'user_id'   => 7,
					'course_id' => 77,
				),
				'receiver_ids' => array( 7, '8', 7, 0, -3 ),
				'event_key'    => 'course_enrolled:55',
				'created_at'   => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 101, $id );
	}

	public function test_create_rejects_empty_payload_and_oversized_event_key(): void {
		$service = NotificationService::instance();

		try {
			$service->create_notification(
				array(
					'type'         => 'custom',
					'payload'      => array(),
					'receiver_ids' => array( 5 ),
				)
			);
			$this->fail( 'Expected exception for empty payload.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'payload', $e->getMessage() );
		}

		// Oversized event_key (> 191 chars).
		try {
			$service->create_notification(
				array(
					'type'         => 'custom',
					'payload'      => array( 'title' => 'Valid' ),
					'receiver_ids' => array( 5 ),
					'event_key'    => str_repeat( 'a', 192 ),
				)
			);
			$this->fail( 'Expected exception for oversized event_key.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'event_key', $e->getMessage() );
		}
	}

	public function test_create_with_empty_recipients_returns_zero_without_writing_orphan_message(): void {
		$service = NotificationService::instance();

		Actions\expectDone( 'learn-press/notification/created' )->never();

		$result = $service->create_notification(
			array(
				'type'         => 'custom',
				'payload'      => array( 'title' => 'No valid users' ),
				'receiver_ids' => array( 0, -10, '', 'guest' ),
			)
		);

		$this->assertSame( 0, $result );
	}

	public function test_create_message_data_filter_changes_type_event_key_and_created_at(): void {
		$service = NotificationService::instance();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'learn-press/notification/message-data' === $hook ) {
					$value['type']       = 'custom_changed';
					$value['event_key']  = 'custom:1';
					$value['created_at'] = '2026-12-03 11:00:00';
				}

				return $value;
			}
		);

		$this->expect_message_insert(
			300,
			true,
			static fn( array $data ): bool => 'custom_changed' === $data['type']
				&& 'custom:1' === $data['event_key']
				&& '2026-12-03 11:00:00' === $data['created_at']
		);
		$this->user_db->shouldReceive( 'insert_recipients' )
			->once()
			->with(
				array(
					'notification_id' => 300,
					'receiver_ids'    => array( 10 ),
					'created_at'      => '2026-12-03 11:00:00',
				)
			)
			->andReturn( 0 );

		$this->assertSame(
			300,
			$service->create_notification(
				array(
					'type'         => 'custom',
					'payload'      => array( 'title' => 'T' ),
					'receiver_ids' => array( 10 ),
				)
			)
		);
	}

	public function test_create_message_data_filter_invalid_event_key_throws(): void {
		$service = NotificationService::instance();

		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				if ( 'learn-press/notification/message-data' === $hook ) {
					$value['event_key']       = array( 'bad' );
					$value['notification_id'] = 99;
				}

				return $value;
			}
		);

		$this->user_db->shouldNotReceive( 'insert_recipients' );
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid notification event_key.' );

		$service->create_notification(
			array(
				'type'         => 'custom',
				'payload'      => array( 'title' => 'T' ),
				'receiver_ids' => array( 10 ),
			)
		);
	}

	public function test_create_retry_semantics_emit_hook_only_when_rows_inserted_and_propagate_partial_failures(): void {
		$service = NotificationService::instance();

		// Full duplicate retry: insert_recipients inserts 0 rows -> created hook MUST NOT fire.
		$this->expect_message_insert( 200, true );
		$this->user_db->shouldReceive( 'insert_recipients' )
			->once()
			->andReturn( 0 );

		Actions\expectDone( 'learn-press/notification/created' )->never();

		$this->assertSame(
			200,
			$service->create_notification(
				array(
					'type'         => 'order_completed',
					'payload'      => array( 'title' => 'Order #50' ),
					'receiver_ids' => array( 10, 11 ),
					'event_key'    => 'order_completed:50',
				)
			)
		);

		// Partial-batch retry: users 10 & 11 existed, 12 newly attached -> hook fires with all receivers.
		$this->expect_message_insert( 200, true );
		$this->user_db->shouldReceive( 'insert_recipients' )
			->once()
			->andReturn( 1 );

		Actions\expectDone( 'learn-press/notification/created' )
			->once()
			->with( 200, array( 10, 11, 12 ), Mockery::type( 'array' ), 'order_completed' );

		$this->assertSame(
			200,
			$service->create_notification(
				array(
					'type'         => 'order_completed',
					'payload'      => array( 'title' => 'Order #50' ),
					'receiver_ids' => array( 10, 11, 12 ),
					'event_key'    => 'order_completed:50',
				)
			)
		);

		// Partial failure during recipient attachment: propagates exception without firing created hook.
		$this->expect_message_insert( 201, false );
		$this->user_db->shouldReceive( 'insert_recipients' )
			->once()
			->andThrow( new Exception( 'Batch recipient insert failed' ) );

		$this->expectException( Exception::class );
		$service->create_notification(
			array(
				'type'         => 'custom',
				'payload'      => array( 'title' => 'Failure' ),
				'receiver_ids' => array( 10 ),
			)
		);
	}

	public function test_get_list_cursor_pagination_ignores_forged_args_and_stays_stable_under_arrivals_and_deletes(): void {
		$service = NotificationService::instance();

		$this->assertSame(
			array(
				'items'       => array(),
				'has_more'    => false,
				'next_cursor' => null,
			),
			$service->get_list( 0, array( 'user_id' => 7 ) )
		);

		// Page 1 with limit = 2 -> queries limit + 1 = 3 rows; ignores forged $args['user_id'] = 999.
		$this->user_db->shouldReceive( 'get_inbox_rows' )
			->once()
			->with( 7, 3, 0, false )
			->andReturn(
				array(
					(object) array(
						'id'              => 30,
						'notification_id' => 300,
						'user_id'         => 7,
						'read_at'         => null,
						'created_at'      => '2026-12-02 10:03:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N30"}',
					),
					(object) array(
						'id'              => 20,
						'notification_id' => 200,
						'user_id'         => 7,
						'read_at'         => null,
						'created_at'      => '2026-12-02 10:02:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N20"}',
					),
					(object) array(
						'id'              => 10,
						'notification_id' => 100,
						'user_id'         => 7,
						'read_at'         => '2026-12-02 10:05:00',
						'created_at'      => '2026-12-02 10:01:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N10"}',
					),
				)
			);

		$page1 = $service->get_list(
			7,
			array(
				'limit'   => 2,
				'user_id' => 999,
			)
		);
		$this->assertCount( 2, $page1['items'] );
		$this->assertTrue( $page1['has_more'] );
		$this->assertSame( 20, $page1['next_cursor'] );
		$this->assertSame( 30, $page1['items'][0]->get_id() );
		$this->assertSame( 20, $page1['items'][1]->get_id() );

		// Even if new item id=31 arrives and item id=30 is deleted before Page 2 loads,
		// before_id = 20 fetches strictly < 20 without duplicating 20 or skipping 10!
		$this->user_db->shouldReceive( 'get_inbox_rows' )
			->once()
			->with( 7, 3, 20, false )
			->andReturn(
				array(
					(object) array(
						'id'              => 10,
						'notification_id' => 100,
						'user_id'         => 7,
						'read_at'         => '2026-12-02 10:05:00',
						'created_at'      => '2026-12-02 10:01:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N10"}',
					),
				)
			);

		$page2 = $service->get_list(
			7,
			array(
				'limit'     => 2,
				'before_id' => $page1['next_cursor'],
			)
		);
		$this->assertCount( 1, $page2['items'] );
		$this->assertFalse( $page2['has_more'] );
		$this->assertNull( $page2['next_cursor'] );
		$this->assertSame( 10, $page2['items'][0]->get_id() );
	}

	public function test_get_list_only_unread_and_count_inbox(): void {
		$service = NotificationService::instance();

		$this->user_db->shouldReceive( 'get_inbox_rows' )->once()->with( 7, 21, 0, true )->andReturn( array() );
		$this->assertSame( array(), $service->get_list( 7, array( 'only_unread' => true ) )['items'] );

		$this->user_db->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn(
			array(
				'total'  => 4,
				'unread' => 1,
			)
		);
		$this->assertSame(
			array(
				'total'  => 4,
				'unread' => 1,
			),
			$service->count_inbox( 7 )
		);
	}

	public function test_count_and_mutations_enforce_ownership_and_reject_forged_notification_ids(): void {
		$service = NotificationService::instance();

		$this->assertSame( 0, $service->count_unread( 0 ) );
		$this->assertFalse( $service->mark_read( 0, 100 ) );
		$this->assertFalse( $service->mark_read( 7, -5 ) );
		$this->assertSame( 0, $service->mark_all_read( 0 ) );
		$this->assertFalse( $service->delete( 0, 100 ) );

		$this->user_db->shouldReceive( 'count_unread' )->once()->with( 7 )->andReturn( 3 );
		$this->assertSame( 3, $service->count_unread( 7 ) );

		$this->user_db->tb_lp_notification_users = 'wp_learnpress_notification_users';

		// Forged row 999 (belongs to user 8, not user 7): not found -> false, nothing saved.
		$this->expect_user_notification_row( 7, 999, null );
		$this->assertFalse( $service->mark_read( 7, 999 ) );

		// Forged row 999 on delete (missing, or another user's) -> false, nothing deleted.
		$this->user_db->shouldReceive( 'get_by_id' )->once()->with( 999 )->andReturn( null );
		$this->assertFalse( $service->delete( 7, 999 ) );
		$this->user_db->shouldReceive( 'get_by_id' )->once()->with( 998 )->andReturn(
			(object) array(
				'id'              => 998,
				'notification_id' => 100,
				'user_id'         => 8,
			)
		);
		$this->assertFalse( $service->delete( 7, 998 ) );

		// Owned unread notification 100 -> saved with read_at set -> true.
		$this->expect_user_notification_row(
			7,
			10,
			(object) array(
				'id'              => 10,
				'notification_id' => 100,
				'user_id'         => 7,
				'read_at'         => null,
				'created_at'      => '2026-12-02 10:00:00',
			)
		);
		$this->expect_save( 10, true );
		$this->assertTrue( $service->mark_read( 7, 10 ) );

		// Already read -> true without saving (update_data expected once only, above).
		$this->expect_user_notification_row(
			7,
			10,
			(object) array(
				'id'              => 10,
				'notification_id' => 100,
				'user_id'         => 7,
				'read_at'         => '2026-12-02 10:05:00',
				'created_at'      => '2026-12-02 10:00:00',
			)
		);
		$this->assertTrue( $service->mark_read( 7, 10 ) );

		// mark_unread: invalid ids, forged id, owned read -> saved with read_at null, already unread -> true without saving.
		$this->assertFalse( $service->mark_unread( 0, 100 ) );
		$this->expect_user_notification_row( 7, 999, null );
		$this->assertFalse( $service->mark_unread( 7, 999 ) );
		$this->expect_user_notification_row(
			7,
			11,
			(object) array(
				'id'              => 11,
				'notification_id' => 101,
				'user_id'         => 7,
				'read_at'         => '2026-12-02 10:05:00',
				'created_at'      => '2026-12-02 10:00:00',
			)
		);
		$this->expect_save( 11, false );
		$this->assertTrue( $service->mark_unread( 7, 11 ) );
		$this->expect_user_notification_row(
			7,
			12,
			(object) array(
				'id'              => 12,
				'notification_id' => 102,
				'user_id'         => 7,
				'read_at'         => null,
				'created_at'      => '2026-12-02 10:00:00',
			)
		);
		$this->assertTrue( $service->mark_unread( 7, 12 ) );

		// mark_all_read.
		$this->user_db->shouldReceive( 'mark_all_read' )->once()->with( 7 )->andReturn( 2 );
		$this->assertSame( 2, $service->mark_all_read( 7 ) );

		// Owned delete of row 10 -> removes it, then cleans its message 100 if orphaned -> true.
		$this->user_db->shouldReceive( 'get_by_id' )->once()->with( 10 )->andReturn(
			(object) array(
				'id'              => 10,
				'notification_id' => 100,
				'user_id'         => 7,
			)
		);
		$this->user_db->shouldReceive( 'delete' )->once()->with( 7, 10 )->andReturn( 1 );
		$this->msg_db->shouldReceive( 'get_orphan_ids_among' )->once()->with( array( 100 ) )->andReturn( array( 100 ) );
		$this->msg_db->shouldReceive( 'delete_by_ids' )->once()->with( array( 100 ) )->andReturn( 1 );
		$this->assertTrue( $service->delete( 7, 10 ) );
	}

	public function test_item_from_row_embeds_joined_message_columns(): void {
		$item = NotificationService::item_from_row(
			(object) array(
				'id'                 => '501',
				'notification_id'    => '42',
				'user_id'            => '7',
				'created_at'         => '2026-12-02 10:05:00',
				'type'               => 'course_enrolled',
				'payload'            => '{"version":1,"title":"Course"}',
				'event_key'          => 'course_enrolled:88',
				'message_created_at' => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 501, $item->get_id() );
		$this->assertInstanceOf( NotificationMessageModel::class, $item->message );
		$this->assertSame( 42, $item->message->get_notification_id() );
		$this->assertSame( 'course_enrolled', $item->message->type );
		$this->assertSame( 'Course', $item->message->get_payload_data()['title'] );
		$this->assertSame( '2026-12-02 10:00:00', $item->message->created_at );

		// No message columns: nothing embedded.
		$plain = NotificationService::item_from_row( array( 'id' => 1, 'notification_id' => 2, 'user_id' => 7 ) );
		$this->assertNull( $plain->message );
	}


}
