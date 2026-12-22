<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Filters\Notification\NotificationMessageFilter;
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

	public function test_empty_table_deletes_all_messages_without_restarting_the_ids(): void {
		NotificationMessageDB::getInstance()->empty_table();

		$this->assertSame( 'DELETE FROM wp_learnpress_notification_messages', end( $this->wpdb->queries ) );
	}

	public function test_get_messages_filters_by_id_and_event_key(): void {
		$db = NotificationMessageDB::getInstance();

		$this->wpdb->results = array(
			(object) array(
				'notification_id' => '15',
				'type'            => 'course_enrolled',
			),
		);

		$filter                  = new NotificationMessageFilter();
		$filter->notification_id = 15;
		$filter->limit           = 1;
		$this->assertSame( $this->wpdb->results, $db->get_messages( $filter ) );
		$this->assertStringContainsString( 'FROM wp_learnpress_notification_messages AS m', $this->last_query() );
		$this->assertStringContainsString( 'AND m.notification_id = 15', $this->last_query() );
		$this->assertStringContainsString( 'LIMIT 0, 1', $this->last_query() );

		$filter            = new NotificationMessageFilter();
		$filter->event_key = 'course_enrolled:99';
		$db->get_messages( $filter );
		$this->assertStringContainsString( "AND m.event_key = 'course_enrolled:99'", $this->last_query() );
	}

	public function test_orphan_and_delete_queries_are_bounded_and_scoped(): void {
		$db = NotificationMessageDB::getInstance();

		$this->assertSame( array(), $db->get_orphan_ids_among( array() ) );
		$this->assertSame( 0, $db->delete_by_ids( array() ) );
		$this->assertSame( array(), $this->wpdb->queries );

		$this->wpdb->results = array( (object) array( 'notification_id' => '12' ) );
		$orphans_among       = $db->get_orphan_ids_among( array( 9, '12' ) );
		$this->assertSame( array( 12 ), $orphans_among );
		$this->assertStringContainsString( 'LEFT JOIN wp_learnpress_notification_users AS u ON u.notification_id = m.notification_id WHERE m.notification_id IN (9,12) AND u.id IS NULL', $this->last_query() );

		$db->get_orphan_ids_batch( 0 );
		$this->assertStringContainsString( 'WHERE u.id IS NULL ORDER BY m.notification_id ASC LIMIT 1', $this->last_query() );

		$this->wpdb->affected = 2;
		$deleted              = $db->delete_by_ids( array( 9, 12 ) );
		$this->assertSame( 2, $deleted );
		$this->assertStringContainsString( 'DELETE FROM wp_learnpress_notification_messages WHERE 1=1 AND notification_id IN (9,12)', $this->last_query() );
	}

	public function test_get_messages_applies_filter_conditions(): void {
		$filter                   = new NotificationMessageFilter();
		$filter->notification_ids = array( 1, 2 );
		$filter->type             = 'course_finished';

		NotificationMessageDB::getInstance()->get_messages( $filter );
		$sql = $this->last_query();

		$this->assertStringContainsString( 'AND m.notification_id IN (1,2)', $sql );
		$this->assertStringContainsString( "AND m.type = 'course_finished'", $sql );
	}

	public function test_get_messages_with_only_invalid_ids_matches_nothing(): void {
		$filter                   = new NotificationMessageFilter();
		$filter->notification_ids = array( 'invalid', -5 );

		// The condition must stay: dropping it would return every message.
		NotificationMessageDB::getInstance()->get_messages( $filter );
		$this->assertStringContainsString( 'AND m.notification_id IN (0,-5)', $this->last_query() );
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
