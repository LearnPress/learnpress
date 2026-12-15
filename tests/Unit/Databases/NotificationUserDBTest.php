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

	public function test_insert_recipients_ignore_skips_existing_and_returns_only_newly_inserted_users(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( array(), $db->insert_recipients_ignore( 0, array( 10 ) ) );
		$this->assertSame( array(), $db->insert_recipients_ignore( 50, array( 0, -2, 'abc' ) ) );
		$this->assertSame( array(), $this->wpdb->queries );

		// User 10 already exists; users 11 and 12 are new.
		$this->wpdb->results_queue = array(
			array( (object) array( 'user_id' => '10' ) ),
		);
		$this->wpdb->affected      = 2;

		$inserted = $db->insert_recipients_ignore( 50, array( 10, '11', 12, 11, 0 ), '2026-12-02 09:00:00' );

		$this->assertSame( array( 11, 12 ), $inserted );
		$this->assertCount( 2, $this->wpdb->queries );
		$this->assertStringContainsString( 'WHERE notification_id = 50 AND user_id IN (10,11,12)', $this->normalize_sql( $this->wpdb->queries[0] ) );
		$this->assertSame(
			"INSERT IGNORE INTO wp_learnpress_notification_users (notification_id, user_id, created_at) VALUES (50, 11, '2026-12-02 09:00:00'), (50, 12, '2026-12-02 09:00:00')",
			$this->last_query()
		);
	}

	public function test_insert_recipients_ignore_returns_empty_when_all_already_exist_or_race_lost(): void {
		$db = NotificationUserDB::getInstance();

		// Case 1: all recipients already exist -> no INSERT query executed.
		$this->wpdb->results_queue = array(
			array(
				(object) array( 'user_id' => 10 ),
				(object) array( 'user_id' => 11 ),
			),
		);
		$this->assertSame( array(), $db->insert_recipients_ignore( 50, array( 10, 11 ) ) );
		$this->assertCount( 1, $this->wpdb->queries );

		// Case 2: concurrent race -> INSERT IGNORE affects 0 rows -> returns [].
		$this->wpdb->queries       = array();
		$this->wpdb->results_queue = array( array() );
		$this->wpdb->affected      = 0;
		$this->assertSame( array(), $db->insert_recipients_ignore( 50, array( 10 ), '2026-12-02 09:00:00' ) );
		$this->assertCount( 2, $this->wpdb->queries );
	}

	public function test_get_inbox_rows_joins_messages_excludes_archived_and_applies_cursor(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( array(), $db->get_inbox_rows( 0 ) );
		$this->assertSame( array(), $this->wpdb->queries );

		// First page (before_id = 0) with clamped limit.
		$db->get_inbox_rows( 7, 500, 0 );
		$first_sql = $this->last_query();

		$this->assertStringContainsString( 'FROM wp_learnpress_notification_users AS u', $first_sql );
		$this->assertStringContainsString( 'INNER JOIN wp_learnpress_notification_messages AS m ON m.notification_id = u.notification_id', $first_sql );
		$this->assertStringContainsString( 'AND u.user_id = 7', $first_sql );
		$this->assertStringContainsString( 'AND u.archived_at IS NULL', $first_sql );
		$this->assertStringNotContainsString( 'expires_at', $first_sql );
		$this->assertStringNotContainsString( 'u.id <', $first_sql );
		$this->assertStringContainsString( 'ORDER BY u.id DESC', $first_sql );
		$this->assertStringContainsString( 'LIMIT 0, 100', $first_sql );

		// Next cursor page (before_id = 250).
		$db->get_inbox_rows( 7, 21, 250 );
		$cursor_sql = $this->last_query();
		$this->assertStringContainsString( 'AND u.id < 250', $cursor_sql );
		$this->assertStringContainsString( 'LIMIT 0, 21', $cursor_sql );
	}

	public function test_get_inbox_rows_only_unread_adds_read_filter(): void {
		$db = NotificationUserDB::getInstance();

		$db->get_inbox_rows( 7, 21, 0 );
		$this->assertStringNotContainsString( 'read_at IS NULL', $this->last_query() );

		$db->get_inbox_rows( 7, 21, 0, true );
		$this->assertStringContainsString( 'AND u.read_at IS NULL', $this->last_query() );
	}

	public function test_get_inbox_page_filters_searches_and_paginates(): void {
		$db    = NotificationUserDB::getInstance();
		$total = 0;

		$this->assertSame( array(), $db->get_inbox_page( 0, array(), $total ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->var_result = 24;
		$db->get_inbox_page(
			7,
			array(
				'status'   => 'read',
				'search'   => 'Web_%',
				'paged'    => 3,
				'per_page' => 10,
			),
			$total
		);
		$sql = $this->normalize_sql( $this->wpdb->queries[0] );

		$this->assertSame( 24, $total );
		$this->assertStringContainsString( 'AND u.user_id = 7', $sql );
		$this->assertStringContainsString( 'AND u.archived_at IS NULL', $sql );
		$this->assertStringContainsString( 'AND u.read_at IS NOT NULL', $sql );
		$this->assertStringContainsString( "p.post_title LIKE '%Web\\_\\%%'", $sql );
		$this->assertStringContainsString( "oi.order_item_name LIKE '%Web\\_\\%%'", $sql );
		$this->assertStringContainsString( "'$.course_id'", $sql );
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
			'SELECT COUNT(*) AS total, COALESCE(SUM(read_at IS NULL), 0) AS unread FROM wp_learnpress_notification_users WHERE user_id = 9 AND archived_at IS NULL',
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
		$this->assertStringContainsString( 'SELECT COUNT(*) FROM wp_learnpress_notification_users WHERE user_id = 9 AND archived_at IS NULL AND read_at IS NULL', $sql );
		$this->assertStringNotContainsString( 'JOIN', $sql );
	}

	public function test_mark_read_mark_all_read_and_archive_enforce_user_isolation(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( 0, $db->mark_read( 0, 10 ) );
		$this->assertSame( 0, $db->mark_read( 5, 0 ) );
		$this->assertSame( 0, $db->mark_all_read( 0 ) );
		$this->assertSame( 0, $db->archive( 0, 10 ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->affected = 1;
		$this->assertSame( 1, $db->mark_read( 5, 101, '2026-12-02 12:00:00' ) );
		$this->assertSame(
			"UPDATE wp_learnpress_notification_users SET read_at = '2026-12-02 12:00:00' WHERE 1=1 AND user_id = 5 AND notification_id = 101 AND archived_at IS NULL AND read_at IS NULL",
			$this->last_query()
		);

		$this->assertSame( 0, $db->mark_unread( 0, 101 ) );
		$this->wpdb->affected = 1;
		$this->assertSame( 1, $db->mark_unread( 5, 101 ) );
		$this->assertSame(
			'UPDATE wp_learnpress_notification_users SET read_at = NULL WHERE 1=1 AND user_id = 5 AND notification_id = 101 AND archived_at IS NULL AND read_at IS NOT NULL',
			$this->last_query()
		);

		$this->wpdb->affected = 4;
		$this->assertSame( 4, $db->mark_all_read( 5, '2026-12-02 12:05:00' ) );
		$this->assertSame(
			"UPDATE wp_learnpress_notification_users SET read_at = '2026-12-02 12:05:00' WHERE 1=1 AND user_id = 5 AND archived_at IS NULL AND read_at IS NULL",
			$this->last_query()
		);

		$this->wpdb->affected = 1;
		$this->assertSame( 1, $db->archive( 5, 101, '2026-12-02 12:10:00' ) );
		$this->assertSame(
			"UPDATE wp_learnpress_notification_users SET archived_at = '2026-12-02 12:10:00' WHERE 1=1 AND user_id = 5 AND notification_id = 101 AND archived_at IS NULL",
			$this->last_query()
		);
	}

	public function test_get_inbox_page_filters_by_course_within_the_user(): void {
		$total = 0;

		NotificationUserDB::getInstance()->get_inbox_page( 7, array( 'course_id' => 30 ), $total );
		$sql = $this->normalize_sql( $this->wpdb->queries[0] );

		$this->assertStringContainsString( 'AND u.user_id = 7', $sql );
		$this->assertStringContainsString( "'$.course_id' ) ) AS UNSIGNED ) = 30", $sql );
		$this->assertStringContainsString( 'oi.item_id = 30', $sql );
	}

	public function test_get_inbox_page_filters_by_type(): void {
		$total = 0;

		NotificationUserDB::getInstance()->get_inbox_page( 7, array( 'type' => 'course_enrolled' ), $total );

		$this->assertStringContainsString( "AND m.type = 'course_enrolled'", $this->normalize_sql( $this->wpdb->queries[0] ) );
	}

	public function test_cleanup_queries_and_db_error_handling(): void {
		$db = NotificationUserDB::getInstance();

		$this->assertSame( array(), $db->get_user_rows_batch( 0 ) );
		$this->assertSame( 0, $db->delete_by_ids( array() ) );
		$this->assertSame( 0, $db->delete_old_archived_batch( '   ' ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$db->get_user_rows_batch( 44, 999 );
		$this->assertStringContainsString( 'SELECT id, notification_id FROM wp_learnpress_notification_users WHERE user_id = 44 ORDER BY id ASC LIMIT 500', $this->last_query() );

		$this->wpdb->affected = 2;
		$this->assertSame( 2, $db->delete_by_ids( array( 1, 2 ) ) );
		$this->assertStringContainsString( 'DELETE FROM wp_learnpress_notification_users WHERE 1=1 AND id IN (1,2)', $this->last_query() );

		$this->assertSame( 2, $db->delete_old_archived_batch( '2026-11-01 00:00:00', 500 ) );
		$this->assertStringContainsString( "DELETE FROM wp_learnpress_notification_users WHERE archived_at IS NOT NULL AND archived_at <= '2026-11-01 00:00:00' ORDER BY archived_at, id LIMIT 500", $this->last_query() );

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
