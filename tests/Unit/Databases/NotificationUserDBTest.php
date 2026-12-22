<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationUserDB SQL building, user isolation, cursors, and batching.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationUserDBTest extends BrainMonkeyTestCase {

	/**
	 * @var object Fake wpdb.
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );

		$this->wpdb      = new FakeNotificationUserWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->reset_singleton();
	}

	protected function tearDown(): void {
		$this->reset_singleton();
		$this->wpdb = null;
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function reset_singleton(): void {
		$prop = new ReflectionProperty( NotificationUserDB::class, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, null );
	}

	private function normalize_sql( string $sql ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
	}

	private function last_query(): string {
		return $this->normalize_sql( (string) end( $this->wpdb->queries ) );
	}

	public function test_insert_recipients_inserts_ignore_without_lookup_and_returns_new_row_count(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( 0, $db->insert_recipients( array( 'notification_id' => 0, 'receiver_ids' => array( 10 ) ) ) );
		$this->assertSame( 0, $db->insert_recipients( array( 'notification_id' => 50, 'receiver_ids' => array( 0, -2, 'abc' ) ) ) );
		$this->assertSame( array(), $this->wpdb->queries );

		// User 10 already attached: INSERT IGNORE skips it, 2 new rows.
		$this->wpdb->affected = 2;

		$inserted = $db->insert_recipients(
			array(
				'notification_id' => 50,
				'receiver_ids'    => array( 10, '11', 12, 11, 0 ),
				'created_at'      => '2026-12-02 09:00:00',
			)
		);

		$this->assertSame( 2, $inserted );
		// INSERT only, no SELECT lookup.
		$this->assertCount( 1, $this->wpdb->queries );
		$this->assertSame(
			"INSERT IGNORE INTO wp_learnpress_notification_users (notification_id, user_id, created_at) VALUES (50, 10, '2026-12-02 09:00:00'), (50, 11, '2026-12-02 09:00:00'), (50, 12, '2026-12-02 09:00:00')",
			$this->last_query()
		);
	}

	public function test_cleanup_queries_are_bounded_and_select_the_right_rows(): void {
		$db = NotificationUserDB::getInstance();

		$db->get_expired_rows_batch( '2026-09-01 00:00:00', 9999 );
		$this->assertSame(
			"SELECT u.id, u.notification_id FROM wp_learnpress_notification_messages AS m INNER JOIN wp_learnpress_notification_users AS u ON u.notification_id = m.notification_id WHERE m.created_at < '2026-09-01 00:00:00' LIMIT 500",
			$this->last_query()
		);

		$db->get_read_rows_batch( 0 );
		$this->assertSame(
			'SELECT id, notification_id FROM wp_learnpress_notification_users WHERE read_at IS NOT NULL LIMIT 1',
			$this->last_query()
		);

		$db->empty_table();
		$this->assertSame( 'TRUNCATE TABLE wp_learnpress_notification_users', $this->last_query() );

		$this->wpdb->last_error = 'denied';
		$this->expectException( Exception::class );
		$db->empty_table();
	}

	public function test_insert_recipients_returns_zero_when_all_already_exist(): void {
		$db = NotificationUserDB::getInstance();

		$this->wpdb->affected = 0;
		$this->assertSame( 0, $db->insert_recipients( array( 'notification_id' => 50, 'receiver_ids' => array( 10, 11 ) ) ) );
		$this->assertCount( 1, $this->wpdb->queries );
	}

	public function test_get_inbox_rows_joins_messages_and_clamps_limit(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( array(), $db->get_inbox_rows( 0 ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$db->get_inbox_rows( 7, 500 );
		$first_sql = $this->last_query();

		$this->assertStringContainsString( 'FROM wp_learnpress_notification_users AS u', $first_sql );
		$this->assertStringContainsString( 'INNER JOIN wp_learnpress_notification_messages AS m ON m.notification_id = u.notification_id', $first_sql );
		$this->assertStringContainsString( 'AND u.user_id = 7', $first_sql );
		$this->assertStringNotContainsString( 'archived_at', $first_sql );
		$this->assertStringNotContainsString( 'expires_at', $first_sql );
		$this->assertStringContainsString( 'ORDER BY u.id DESC', $first_sql );
		$this->assertStringContainsString( 'LIMIT 0, 100', $first_sql );
	}

	public function test_get_inbox_rows_only_unread_adds_read_filter(): void {
		$db = NotificationUserDB::getInstance();

		$db->get_inbox_rows( 7, 20 );
		$this->assertStringNotContainsString( 'read_at IS NULL', $this->last_query() );

		$db->get_inbox_rows( 7, 20, true );
		$this->assertStringContainsString( 'AND u.read_at IS NULL', $this->last_query() );
	}

	public function test_get_notifications_by_user_filters_and_paginates(): void {
		$db    = NotificationUserDB::getInstance();
		$total = 0;

		$this->assertSame( array(), $db->get_notifications_by_user( 0, array(), $total ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->var_result = 24;
		$db->get_notifications_by_user(
			7,
			array(
				'status'   => 'read',
				'paged'    => 3,
				'per_page' => 10,
			),
			$total
		);
		$sql = $this->normalize_sql( $this->wpdb->queries[0] );

		$this->assertSame( 24, $total );
		$this->assertStringContainsString( 'AND u.user_id = 7', $sql );
		$this->assertStringContainsString( 'AND u.read_at IS NOT NULL', $sql );
		$this->assertStringContainsString( 'ORDER BY u.id DESC', $sql );
		$this->assertStringNotContainsString( '$.title', $sql );
		$this->assertStringContainsString( 'LIMIT 20, 10', $sql );
	}

	public function test_count_inbox_returns_total_and_unread_in_one_query(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame(
			array(
				'total'  => 0,
				'unread' => 0,
			),
			$db->count_inbox( 0 )
		);
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->row_result = (object) array(
			'total'  => '6',
			'unread' => '2',
		);
		$this->assertSame(
			array(
				'total'  => 6,
				'unread' => 2,
			),
			$db->count_inbox( 9 )
		);
		$this->assertSame(
			'SELECT COUNT(*) AS total, COALESCE(SUM(read_at IS NULL), 0) AS unread FROM wp_learnpress_notification_users WHERE user_id = 9',
			$this->last_query()
		);
	}

	public function test_count_unread_is_index_only_without_join(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( 0, $db->count_unread( 0 ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->var_result = '5';
		$count                  = $db->count_unread( 9 );

		$this->assertSame( 5, $count );
		$sql = $this->last_query();
		$this->assertStringContainsString( 'SELECT COUNT(*) FROM wp_learnpress_notification_users WHERE user_id = 9 AND read_at IS NULL', $sql );
		$this->assertStringNotContainsString( 'JOIN', $sql );
	}

	public function test_mark_all_read_and_delete_enforce_user_isolation(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( 0, $db->mark_all_read( 0 ) );
		$this->assertSame( 0, $db->delete( 0, 10 ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->affected = 4;
		$this->assertSame( 4, $db->mark_all_read( 5, '2026-12-02 12:05:00' ) );
		$this->assertSame(
			"UPDATE wp_learnpress_notification_users SET read_at = '2026-12-02 12:05:00' WHERE 1=1 AND user_id = 5 AND read_at IS NULL",
			$this->last_query()
		);

		$this->wpdb->affected = 1;
		$this->assertSame( 1, $db->delete( 5, 101 ) );
		$this->assertSame(
			'DELETE FROM wp_learnpress_notification_users WHERE 1=1 AND user_id = 5 AND id = 101',
			$this->last_query()
		);
	}

	public function test_get_notifications_by_user_filters_by_course_within_the_user(): void {
		$total = 0;

		NotificationUserDB::getInstance()->get_notifications_by_user( 7, array( 'course_id' => 30 ), $total );
		$sql = $this->normalize_sql( $this->wpdb->queries[0] );

		$this->assertStringContainsString( 'AND u.user_id = 7', $sql );
		$this->assertStringContainsString( "CAST( SUBSTRING_INDEX( m.payload, '\"course_id\":', -1 ) AS UNSIGNED ), 0 ) = 30", $sql );
		$this->assertStringContainsString( "oi.order_id = NULLIF( CAST( SUBSTRING_INDEX( m.payload, '\"order_id\":', -1 ) AS UNSIGNED ), 0 )", $sql );
		$this->assertStringNotContainsString( 'JSON_', $sql, 'JSON functions need MySQL 5.7.8+.' );
		$this->assertStringContainsString( 'oi.item_id = 30', $sql );
	}

	public function test_get_notifications_by_user_searches_course_and_order_item_names_with_like(): void {
		$total = 0;

		NotificationUserDB::getInstance()->get_notifications_by_user( 7, array( 'course_search' => 'Web_%' ), $total );
		$sql = $this->normalize_sql( $this->wpdb->queries[0] );

		$this->assertStringContainsString( 'AND u.user_id = 7', $sql );
		$this->assertStringContainsString( "p.post_title LIKE '%Web\\_\\%%'", $sql );
		$this->assertStringContainsString( "oi.order_item_name LIKE '%Web\\_\\%%'", $sql );
		$this->assertStringNotContainsString( 'oi.item_id =', $sql, 'Text search is not the exact ID filter.' );
	}

	public function test_get_notifications_by_user_filters_by_type(): void {
		$total = 0;

		NotificationUserDB::getInstance()->get_notifications_by_user( 7, array( 'type' => 'course_enrolled' ), $total );

		$this->assertStringContainsString( "AND m.type = 'course_enrolled'", $this->normalize_sql( $this->wpdb->queries[0] ) );
	}

	public function test_cleanup_queries_and_db_error_handling(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( array(), $db->get_user_rows_batch( 0 ) );
		$this->assertSame( 0, $db->delete_by_ids( array() ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$db->get_user_rows_batch( 44, 999 );
		$this->assertStringContainsString( 'SELECT id, notification_id FROM wp_learnpress_notification_users WHERE user_id = 44 ORDER BY id ASC LIMIT 500', $this->last_query() );

		$this->wpdb->affected = 2;
		$this->assertSame( 2, $db->delete_by_ids( array( 1, 2 ) ) );
		$this->assertStringContainsString( 'DELETE FROM wp_learnpress_notification_users WHERE 1=1 AND id IN (1,2)', $this->last_query() );

		$this->wpdb->last_error = 'Table crashed';
		$this->expectException( Exception::class );
		$db->count_unread( 9 );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-local fake wpdb avoids anonymous class serialization issues in isolated PHPUnit processes.
class FakeNotificationUserWpdb {
	public $prefix             = 'wp_';
	public $users              = 'wp_users';
	public $posts              = 'wp_posts';
	public $postmeta           = 'wp_postmeta';
	public $options            = 'wp_options';
	public $terms              = 'wp_terms';
	public $term_relationships = 'wp_term_relationships';
	public $term_taxonomy      = 'wp_term_taxonomy';
	public $last_error         = '';
	public $queries            = array();
	public $results            = array();
	public $results_queue      = array();
	public $var_result         = 0;
	public $row_result         = null;
	public $affected           = 0;

	public function hide_errors() {}

	public function has_cap( $cap ) {
		return false;
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		if ( isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$query = str_replace( array( '%d', '%s' ), array( '%d', "'%s'" ), $query );

		return vsprintf( $query, $args );
	}

	public function get_results( $query ) {
		$this->queries[] = $query;
		if ( ! empty( $this->results_queue ) ) {
			return array_shift( $this->results_queue );
		}

		return $this->results;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;

		return $this->var_result;
	}

	public function get_row( $query ) {
		$this->queries[] = $query;

		return $this->row_result;
	}

	public function query( $query ) {
		$this->queries[] = $query;

		return $this->affected;
	}
}
