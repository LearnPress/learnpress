<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Filters\Notification\NotificationUserFilter;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;
use ReflectionProperty;

if ( ! class_exists( 'LP_Debug', false ) ) {
	eval( 'class LP_Debug { public static $logged = array(); public static function error_log( $e ) { self::$logged[] = $e->getMessage(); } }' );
}

if ( ! class_exists( 'LP_Settings', false ) ) {
	eval( 'class LP_Settings { public static $options = array(); public static function get_option( $name = "", $default = false ) { return self::$options[ $name ] ?? $default; } }' );
}

/**
 * Fake recipient DB recording every call.
 */
class FakeUserDB extends NotificationUserDB {
	public $row_batches        = array();
	public $deleted_row_ids    = array();
	public $single_deletes     = array();
	public $single_delete_result = 1;
	public $row_by_id            = array();
	public $expired_batches      = array();
	public $expired_before       = array();
	public $read_batches         = array();
	public $is_emptied           = false;

	public function __construct() {
	}

	public function get_user_rows_batch( int $user_id, int $limit = 500 ): array {
		return array_shift( $this->row_batches ) ?? array();
	}

	public function get_expired_rows_batch( string $before, int $limit = 500 ): array {
		$this->expired_before[] = $before;

		return array_shift( $this->expired_batches ) ?? array();
	}

	public function get_read_rows_batch( int $limit = 500 ): array {
		return array_shift( $this->read_batches ) ?? array();
	}

	public function empty_table(): void {
		$this->is_emptied = true;
	}

	public function delete_by_ids( array $ids ): int {
		$this->deleted_row_ids[] = $ids;

		return count( $ids );
	}

	public function get_user_notifications( NotificationUserFilter $filter, int &$total_rows = 0 ) {
		$row = $this->row_by_id[ $filter->id ] ?? null;

		$this->wpdb = Mockery::mock();
		$this->wpdb->shouldReceive( 'get_row' )->andReturn( $row && $row->user_id === $filter->user_id ? $row : null );

		return 'SQL';
	}

	public function delete( int $user_id, int $id ): int {
		$this->single_deletes[] = array( $user_id, $id );

		return $this->single_delete_result;
	}
}

/**
 * Fake message DB recording every call.
 */
class FakeMessageDB extends NotificationMessageDB {
	public $orphan_batches   = array();
	public $orphans_among    = array();
	public $orphan_among_arg = null;
	public $deleted_msg_ids  = array();
	public $is_emptied       = false;

	public function __construct() {
	}

	public function get_orphan_ids_among( array $notification_ids ): array {
		$this->orphan_among_arg = $notification_ids;

		return $this->orphans_among;
	}

	public function empty_table(): void {
		$this->is_emptied = true;
	}

	public function get_orphan_ids_batch( int $limit = 500 ): array {
		return array_shift( $this->orphan_batches ) ?? array();
	}

	public function delete_by_ids( array $notification_ids ): int {
		$this->deleted_msg_ids[] = $notification_ids;

		return count( $notification_ids );
	}
}

class MaintenanceTestableService extends NotificationService {
	public $user_db;
	public $message_db;

	protected function get_user_db(): NotificationUserDB {
		return $this->user_db;
	}

	protected function get_message_db(): NotificationMessageDB {
		return $this->message_db;
	}
}

/** Throws inside cleanup_batch_limit to verify errors are caught + logged. */
class FailingLimitService extends MaintenanceTestableService {
	protected function cleanup_batch_limit(): int {
		throw new Exception( 'boom' );
	}
}

/**
 * Maintenance tests: deleted_user cleanup, bounded daily cron, schedule clearing.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationMaintenanceTest extends BrainMonkeyTestCase {

	private MaintenanceTestableService $service;
	private FakeUserDB $user_db;
	private FakeMessageDB $message_db;

	protected function setUp(): void {
		parent::setUp();

		\LP_Debug::$logged = array();

		Functions\when( 'apply_filters' )->returnArg( 2 );

		$this->user_db    = new FakeUserDB();
		$this->message_db = new FakeMessageDB();
		$this->service    = ( new ReflectionClass( MaintenanceTestableService::class ) )
			->newInstanceWithoutConstructor();
		$this->service->user_db    = $this->user_db;
		$this->service->message_db = $this->message_db;
		$this->set_user_db_singleton( $this->user_db );
	}

	protected function tearDown(): void {
		$this->set_user_db_singleton( null );
		parent::tearDown();
	}

	private function set_user_db_singleton( ?NotificationUserDB $instance ): void {
		$prop = new ReflectionProperty( NotificationUserDB::class, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	private function row( int $id, int $notification_id ) {
		return (object) array(
			'id'              => $id,
			'notification_id' => $notification_id,
		);
	}

	public function test_deleted_user_removes_recipients_then_deletes_only_affected_orphans(): void {
		$this->user_db->row_batches = array(
			array( $this->row( 1, 10 ), $this->row( 2, 11 ), $this->row( 3, 10 ) ),
		);
		$this->message_db->orphans_among = array( 11 );

		$this->service->on_deleted_user( 7 );

		$this->assertSame( array( array( 1, 2, 3 ) ), $this->user_db->deleted_row_ids );
		$this->assertSame( array( 10, 11 ), $this->message_db->orphan_among_arg );
		$this->assertSame( array( array( 11 ) ), $this->message_db->deleted_msg_ids );
	}

	public function test_deleted_user_ignores_invalid_ids_and_skips_orphan_check_when_no_rows(): void {
		$this->service->on_deleted_user( 0 );
		$this->service->on_deleted_user( -3 );

		$this->assertSame( array(), $this->user_db->deleted_row_ids );

		// Empty batch → no deletions, no orphan scan.
		$this->service->on_deleted_user( 9 );
		$this->assertSame( array(), $this->user_db->deleted_row_ids );
		$this->assertNull( $this->message_db->orphan_among_arg );
	}

	public function test_deleted_user_partial_batch_stops_without_follow_up(): void {
		Functions\expect( 'wp_schedule_single_event' )->never();
		$this->user_db->row_batches = array( array( $this->row( 1, 10 ) ) ); // 1 row < 500

		$this->service->on_deleted_user( 7 );
		$this->assertCount( 1, $this->user_db->deleted_row_ids );
	}

	public function test_deleted_user_schedules_follow_up_when_max_batches_reached(): void {
		// Batch size 1, so every batch is full; 6 batches available, max is 5.
		Functions\when( 'apply_filters' )->alias(
			static fn( $tag, $value ) => 'learn-press/notification/cleanup/batch-size' === $tag ? 1 : $value
		);
		$this->user_db->row_batches = array_map( fn( $i ) => array( $this->row( $i, 10 + $i ) ), range( 1, 6 ) );
		$scheduled                  = array();
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( $time, $hook, $args ) use ( &$scheduled ) {
				$scheduled[] = array( $hook, $args );
			}
		);

		$this->service->on_deleted_user( 7 );

		$this->assertCount( 5, $this->user_db->deleted_row_ids );
		$this->assertSame( array( array( NotificationService::DELETED_USER_HOOK, array( 7 ) ) ), $scheduled );
		$this->assertSame( array( 11, 12, 13, 14, 15 ), $this->message_db->orphan_among_arg, 'orphan check still runs for affected IDs' );
	}

	public function test_deleted_user_failure_is_logged_not_thrown(): void {
		$service = ( new ReflectionClass( FailingLimitService::class ) )->newInstanceWithoutConstructor();
		$service->user_db    = $this->user_db;
		$service->message_db = $this->message_db;

		$service->on_deleted_user( 7 );
		$this->assertNotEmpty( \LP_Debug::$logged );
	}

	public function test_delete_removes_the_message_with_its_last_recipient(): void {
		$this->user_db->row_by_id[30]    = $this->owned_row( 30, 5 );
		$this->message_db->orphans_among = array( 5 );

		$this->assertTrue( $this->service->delete( 7, 30 ) );

		$this->assertSame( array( array( 7, 30 ) ), $this->user_db->single_deletes );
		$this->assertSame( array( 5 ), $this->message_db->orphan_among_arg );
		$this->assertSame( array( array( 5 ) ), $this->message_db->deleted_msg_ids );
	}

	public function test_delete_keeps_the_message_while_other_recipients_remain(): void {
		$this->user_db->row_by_id[30]    = $this->owned_row( 30, 5 );
		$this->message_db->orphans_among = array();

		$this->assertTrue( $this->service->delete( 7, 30 ) );

		$this->assertSame( array( 5 ), $this->message_db->orphan_among_arg, 'checked' );
		$this->assertEmpty( $this->message_db->deleted_msg_ids );
	}

	public function test_delete_of_a_missing_row_does_not_touch_messages(): void {
		$this->user_db->row_by_id[30]        = $this->owned_row( 30, 5 );
		$this->user_db->single_delete_result = 0;

		$this->assertFalse( $this->service->delete( 7, 30 ) );
		// Unknown row, or another user's: no delete query at all.
		$this->assertFalse( $this->service->delete( 7, 31 ) );
		$this->assertFalse( $this->service->delete( 8, 30 ) );
		$this->assertCount( 1, $this->user_db->single_deletes );
		$this->assertNull( $this->message_db->orphan_among_arg );
		$this->assertEmpty( $this->message_db->deleted_msg_ids );
	}

	private function owned_row( int $id, int $notification_id ) {
		return (object) array(
			'id'              => $id,
			'notification_id' => $notification_id,
			'user_id'         => 7,
		);
	}

	public function test_cron_deletes_rows_older_than_the_setting_and_their_messages(): void {
		$this->user_db->expired_batches  = array( array( $this->row( 1, 10 ), $this->row( 2, 10 ) ) );
		$this->message_db->orphans_among = array( 10 );
		\LP_Settings::$options           = array( 'noti_retention_days' => '30' );

		$this->service->run_cleanup();

		$this->assertSame( array( array( 1, 2 ) ), $this->user_db->deleted_row_ids );
		$this->assertSame( array( 10 ), $this->message_db->orphan_among_arg );
		$this->assertSame( array( array( 10 ) ), $this->message_db->deleted_msg_ids );
		$this->assertEqualsWithDelta( time() - 30 * DAY_IN_SECONDS, strtotime( $this->user_db->expired_before[0] . ' UTC' ), 5 );
	}

	public function test_cron_continues_soon_when_expired_rows_remain(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $tag, $value ) => 'learn-press/notification/cleanup/batch-size' === $tag ? 1 : $value
		);
		$this->user_db->expired_batches = array_map( fn( $i ) => array( $this->row( $i, 10 + $i ) ), range( 1, 6 ) );
		$scheduled                      = array();
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function ( $time, $hook ) use ( &$scheduled ) {
				$scheduled[] = $hook;
			}
		);

		$this->service->run_cleanup();
		$this->assertCount( 5, $this->user_db->deleted_row_ids );
		$this->assertSame( array( NotificationService::CRON_HOOK ), $scheduled );

		$this->service->run_cleanup();
		$this->assertCount( 6, $this->user_db->deleted_row_ids );
		$this->assertCount( 1, $scheduled, 'nothing left: not scheduled again' );
	}

	public function test_cron_retention_defaults_to_90_days_and_never_or_invalid_keeps_everything(): void {
		$this->service->run_cleanup();
		$this->assertEqualsWithDelta( time() - 90 * DAY_IN_SECONDS, strtotime( $this->user_db->expired_before[0] . ' UTC' ), 5 );

		foreach ( array( 'never', '', '-5' ) as $value ) {
			\LP_Settings::$options           = array( 'noti_retention_days' => $value );
			$this->message_db->orphan_batches = array( array( 8 ) );
			$this->service->run_cleanup();
		}
		$this->assertCount( 1, $this->user_db->expired_before, 'never queried again' );
		$this->assertCount( 3, $this->message_db->deleted_msg_ids, 'orphan cleanup still runs' );
	}

	public function test_delete_read_reports_whether_rows_remain(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $tag, $value ) => 'learn-press/notification/cleanup/batch-size' === $tag ? 1 : $value
		);
		$this->user_db->read_batches = array_map( fn( $i ) => array( $this->row( $i, 10 + $i ) ), range( 1, 6 ) );

		$this->assertTrue( $this->service->delete_read() );
		$this->assertCount( 5, $this->user_db->deleted_row_ids );
		$this->assertFalse( $this->service->delete_read() );
		$this->assertCount( 6, $this->user_db->deleted_row_ids );
	}

	public function test_delete_all_empties_both_tables(): void {
		$this->service->delete_all();

		$this->assertTrue( $this->user_db->is_emptied );
		$this->assertTrue( $this->message_db->is_emptied );
	}

	public function test_cron_removes_orphaned_messages(): void {
		$this->message_db->orphan_batches = array( array( 8 ) );

		$this->service->run_cleanup();

		$this->assertSame( array( array( 8 ) ), $this->message_db->deleted_msg_ids );
	}

	public function test_cron_without_orphans_deletes_nothing(): void {
		$this->service->run_cleanup();

		$this->assertEmpty( $this->message_db->deleted_msg_ids );
	}

	public function test_cron_respects_max_batches_cap(): void {
		// Full-size batches keep looping; only CLEANUP_MAX_BATCHES stops them.
		$this->message_db->orphan_batches = array_fill( 0, 9, array_fill( 0, 500, 1 ) );

		$this->service->run_cleanup();
		$this->assertCount( 5, $this->message_db->deleted_msg_ids, 'orphan phase stops at CLEANUP_MAX_BATCHES' );
	}

	public function test_cron_failure_is_logged_not_thrown(): void {
		$service = ( new ReflectionClass( FailingLimitService::class ) )->newInstanceWithoutConstructor();
		$service->user_db    = $this->user_db;
		$service->message_db = $this->message_db;

		$service->run_cleanup();
		$this->assertNotEmpty( \LP_Debug::$logged );
	}

	public function test_init_schedules_daily_cron_only_when_unscheduled(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		$scheduled = array();
		Functions\when( 'wp_schedule_event' )->alias(
			static function ( $time, $recurrence, $hook ) use ( &$scheduled ) {
				$scheduled[] = array( $recurrence, $hook );
			}
		);
		Functions\when( 'add_action' )->justReturn( true );

		$this->service->init();
		$this->assertSame( array( array( 'daily', NotificationService::CRON_HOOK ) ), $scheduled );
	}

	public function test_init_does_not_duplicate_an_existing_schedule(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( time() + 3600 );
		$scheduled = array();
		Functions\when( 'wp_schedule_event' )->alias(
			static function () use ( &$scheduled ) {
				$scheduled[] = true;
			}
		);
		Functions\when( 'add_action' )->justReturn( true );

		$this->service->init();
		$this->assertSame( array(), $scheduled );
	}

	public function test_deactivate_clears_the_schedule(): void {
		$cleared = array();
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( $hook ) use ( &$cleared ) {
				$cleared[] = $hook;
			}
		);

		$this->service->clear_cron_schedule();
		$this->assertSame( array( NotificationService::CRON_HOOK ), $cleared );
	}
}
