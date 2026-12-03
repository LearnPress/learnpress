<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\NotificationMessageDB;
use LearnPress\Filters\NotificationFilter;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationMessageDB SQL building and edge cases.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationMessageDBTest extends BrainMonkeyTestCase {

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

		$this->wpdb      = new FakeNotificationMessageWpdb();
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
		$prop = new ReflectionProperty( NotificationMessageDB::class, '_instance' );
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

	public function test_get_by_id_and_event_key_build_prepared_queries_and_reject_empty_inputs(): void {
		$db = NotificationMessageDB::getInstance();

		$this->assertNull( $db->get_by_id( 0 ) );
		$this->assertNull( $db->get_by_event_key( '   ' ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->results = array(
			(object) array(
				'notification_id' => '15',
				'type'            => 'course_enrolled',
			),
		);

		$row = $db->get_by_id( 15 );
		$this->assertNotNull( $row );
		$this->assertStringContainsString( 'FROM wp_learnpress_notification_messages AS m', $this->last_query() );
		$this->assertStringContainsString( 'AND m.notification_id = 15', $this->last_query() );
		$this->assertStringContainsString( 'LIMIT 0, 1', $this->last_query() );

		$db->get_by_event_key( 'course_enrolled:99' );
		$this->assertStringContainsString( "AND m.event_key = 'course_enrolled:99'", $this->last_query() );
	}

	public function test_insert_message_omits_null_optional_columns_so_mysql_uses_default_null(): void {
		$this->wpdb->affected  = 1;
		$this->wpdb->insert_id = 42;

		$id = NotificationMessageDB::getInstance()->insert_message(
			array(
				'type'         => 'user_logged_in',
				'payload'      => '{"version":1,"title":"Hello"}',
				'content_html' => '<div class="lp-notification-body">Hello</div>',
				'event_key'    => null,
				'created_at'   => '2026-12-02 10:00:00',
				'expires_at'   => null,
			)
		);

		$this->assertSame( 42, $id );
		$sql = $this->last_query();
		$this->assertStringStartsWith( 'INSERT INTO wp_learnpress_notification_messages (type, payload, content_html, created_at) VALUES (', $sql );
		$this->assertStringNotContainsString( 'event_key', $sql );
		$this->assertStringNotContainsString( 'expires_at', $sql );
	}

	public function test_insert_message_reuses_existing_event_key_without_inserting(): void {
		$this->wpdb->results = array(
			(object) array( 'notification_id' => 77 ),
		);

		$id = NotificationMessageDB::getInstance()->insert_message(
			array(
				'type'         => 'order_completed',
				'payload'      => '{"version":1,"title":"Order"}',
				'content_html' => '<div>Order</div>',
				'event_key'    => 'order_completed:500',
				'created_at'   => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 77, $id );
		$this->assertCount( 1, $this->wpdb->queries );
		$this->assertStringContainsString( "AND m.event_key = 'order_completed:500'", $this->last_query() );
	}

	public function test_insert_message_recovers_from_concurrent_duplicate_event_key_race(): void {
		// 1st SELECT by event_key finds nothing; INSERT IGNORE affects 0 rows (lost race); 2nd SELECT finds winner 88.
		$this->wpdb->results_queue = array(
			array(),
			array( (object) array( 'notification_id' => 88 ) ),
		);
		$this->wpdb->affected      = 0;
		$this->wpdb->insert_id     = 0;

		$id = NotificationMessageDB::getInstance()->insert_message(
			array(
				'type'         => 'course_enrolled',
				'payload'      => '{"version":1,"title":"Enrolled"}',
				'content_html' => '<div>Enrolled</div>',
				'event_key'    => 'course_enrolled:321',
				'created_at'   => '2026-12-02 10:00:00',
				'expires_at'   => '2026-12-31 23:59:59',
			)
		);

		$this->assertSame( 88, $id );
		$this->assertCount( 3, $this->wpdb->queries );
		$insert_sql = $this->normalize_sql( $this->wpdb->queries[1] );
		$this->assertStringStartsWith( 'INSERT IGNORE INTO wp_learnpress_notification_messages (type, payload, content_html, created_at, event_key, expires_at)', $insert_sql );
		$this->assertStringContainsString( "'course_enrolled:321'", $insert_sql );
		$this->assertStringContainsString( "'2026-12-31 23:59:59'", $insert_sql );
	}

	public function test_insert_message_validates_required_fields_and_surfaces_db_errors(): void {
		$db = NotificationMessageDB::getInstance();

		try {
			$db->insert_message(
				array(
					'type'    => '',
					'payload' => '{}',
				)
			);
			$this->fail( 'Expected exception for empty type.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'required', $e->getMessage() );
		}

		$this->wpdb->last_error = 'Deadlock found when trying to get lock';
		$this->expectException( Exception::class );
		$db->insert_message(
			array(
				'type'         => 'custom',
				'payload'      => '{"version":1,"title":"Hi"}',
				'content_html' => '<div>Hi</div>',
			)
		);
	}

	public function test_expired_orphan_and_delete_queries_are_bounded_and_scoped(): void {
		$db = NotificationMessageDB::getInstance();

		$this->assertSame( array(), $db->get_orphan_ids_among( array( 0, -5, 'invalid' ) ) );
		$this->assertSame( 0, $db->delete_by_ids( array() ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->results = array(
			(object) array( 'notification_id' => '9' ),
			(object) array( 'notification_id' => '12' ),
		);
		$expired             = $db->get_expired_ids( '2026-12-02 12:00:00', 9999 );
		$this->assertSame( array( 9, 12 ), $expired );
		$this->assertStringContainsString( "WHERE expires_at IS NOT NULL AND expires_at <= '2026-12-02 12:00:00' ORDER BY notification_id ASC LIMIT 500", $this->last_query() );

		$this->wpdb->results = array( (object) array( 'notification_id' => '12' ) );
		$orphans_among       = $db->get_orphan_ids_among( array( 9, '12', 12, 0 ) );
		$this->assertSame( array( 12 ), $orphans_among );
		$this->assertStringContainsString( 'LEFT JOIN wp_learnpress_notification_users AS u ON u.notification_id = m.notification_id WHERE m.notification_id IN (9,12) AND u.id IS NULL', $this->last_query() );

		$db->get_orphan_ids_batch( 0 );
		$this->assertStringContainsString( 'WHERE u.id IS NULL ORDER BY m.notification_id ASC LIMIT 1', $this->last_query() );

		$this->wpdb->affected = 2;
		$deleted              = $db->delete_by_ids( array( 9, 12 ) );
		$this->assertSame( 2, $deleted );
		$this->assertStringContainsString( 'DELETE FROM wp_learnpress_notification_messages WHERE 1=1 AND notification_id IN (9,12)', $this->last_query() );
	}

	public function test_get_messages_applies_filter_conditions_including_exclude_expired(): void {
		$filter                   = NotificationFilter::for_messages();
		$filter->notification_ids = array( 1, 2 );
		$filter->type             = 'course_finished';
		$filter->exclude_expired  = true;
		$filter->now_gmt          = '2026-12-02 08:00:00';

		NotificationMessageDB::getInstance()->get_messages( $filter );
		$sql = $this->last_query();

		$this->assertStringContainsString( 'AND m.notification_id IN (1,2)', $sql );
		$this->assertStringContainsString( "AND m.type = 'course_finished'", $sql );
		$this->assertStringContainsString( "AND (m.expires_at IS NULL OR m.expires_at > '2026-12-02 08:00:00')", $sql );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-local fake wpdb avoids anonymous class serialization issues in isolated PHPUnit processes.
class FakeNotificationMessageWpdb {
	public $prefix             = 'wp_';
	public $users              = 'wp_users';
	public $posts              = 'wp_posts';
	public $postmeta           = 'wp_postmeta';
	public $options            = 'wp_options';
	public $terms              = 'wp_terms';
	public $term_relationships = 'wp_term_relationships';
	public $term_taxonomy      = 'wp_term_taxonomy';
	public $last_error         = '';
	public $insert_id          = 0;
	public $queries            = array();
	public $results            = array();
	public $results_queue      = array();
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

		return 0;
	}

	public function query( $query ) {
		$this->queries[] = $query;

		return $this->affected;
	}
}
