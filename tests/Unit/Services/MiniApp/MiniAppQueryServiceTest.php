<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services\MiniApp;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\MiniApp\MiniAppReportDB;
use LearnPress\Services\MiniApp\MiniAppQueryService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for MiniAppQueryService and the SQL of MiniAppReportDB: every viewer gets the rows of the whole site.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppQueryServiceTest extends BrainMonkeyTestCase {
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Debug', false ) ) {
			eval( 'class LP_Debug { public static function error_log( $e ) {} }' );
		}

		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'get_option' )->alias( static fn( $name, $default_value = false ) => 'gmt_offset' === $name ? '7' : $default_value );
		$this->wpdb = $this->make_wpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$instance = new ReflectionProperty( MiniAppReportDB::class, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}

	private function make_wpdb() {
		return new class() {
			public $prefix             = 'wp_';
			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $users              = 'wp_users';
			public $usermeta           = 'wp_usermeta';
			public $options            = 'wp_options';
			public $terms              = 'wp_terms';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $last_error         = '';
			public $rows               = array();
			public $queries            = array();

			public function prepare( $sql, ...$args ) {
				$args = is_array( $args[0] ?? null ) ? $args[0] : $args;

				return vsprintf( str_replace( '%s', "'%s'", $sql ), array_map( static fn( $v ) => is_string( $v ) ? addslashes( $v ) : $v, $args ) );
			}

			public function hide_errors() {}

			public function has_cap( $cap ) {
				return false;
			}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

			public function get_results( $sql ) {
				$this->queries[] = $sql;

				return $this->rows;
			}
		};
	}

	private function run_query( array $query = array(), array $filters = array() ): string {
		$query = array_merge(
			array(
				'id'           => 'q',
				'dataset'      => 'enrollments',
				'measures'     => array( 'count' ),
				'dimensions'   => array(),
				'filters'      => array(),
				'user_filters' => array(),
				'order_by'     => array(),
				'limit'        => 100,
			),
			$query
		);
		MiniAppQueryService::instance()->run( array( 'queries' => array( $query ) ), 'q', $filters );

		return end( $this->wpdb->queries );
	}

	public function test_rows_of_the_whole_site_in_each_dataset(): void {
		Functions\expect( 'get_current_user_id' )->never();
		Functions\expect( 'user_can' )->never();

		foreach ( array_keys( MiniAppReportDB::DATASETS ) as $dataset ) {
			$sql = $this->run_query( array( 'dataset' => $dataset ) );
			$this->assertDoesNotMatchRegularExpression( '/user_id = \d|\b1 = 0\b|_user_id/', $sql, $dataset );
			$this->assertStringNotContainsString( '{', $sql, $dataset );
		}
	}

	public function test_students_of_a_course_are_all_counted(): void {
		$sql = $this->run_query(
			array(
				'dataset'  => 'courses',
				'measures' => array( 'students' ),
			)
		);

		$this->assertStringContainsString( "cui.status IN ('enrolled', 'finished') ))", $sql );
	}

	public function test_unknown_query_does_not_reach_the_database(): void {
		try {
			MiniAppQueryService::instance()->run( array( 'queries' => array( array( 'id' => 'q' ) ) ), 'other', array() );
			$this->fail( 'No exception.' );
		} catch ( Exception $e ) {
			$this->assertSame( array(), $this->wpdb->queries );
		}
	}

	public function test_values_are_prepared_and_pages_are_limited(): void {
		$sql = $this->run_query( array(
				'dimensions'   => array( 'course' ),
				'filters'      => array(
					array(
						'field' => 'student_name',
						'op'    => 'contains',
						'value' => array( "a' OR 1=1 --%" ),
					),
				),
				'user_filters' => array(
					array(
						'name'  => 'from',
						'field' => 'day',
						'op'    => 'gte',
					),
				),
				'order_by'     => array(
					array(
						'field' => 'count',
						'dir'   => 'desc',
					),
				),
			),
			array(
				'from' => '2026-12-01',
				'page' => '3',
			)
		);

		$this->assertStringContainsString( "LIKE '%a\\' OR 1=1 --", $sql );
		// Stored in UTC, the site is UTC+7.
		$this->assertStringContainsString( "DATE_FORMAT(DATE_ADD(ui.start_time, INTERVAL 420 MINUTE), '%Y-%m-%d') >= '2026-12-01'", $sql );
		$this->assertStringContainsString( 'GROUP BY 1', $sql );
		$this->assertStringContainsString( 'ORDER BY 2 DESC, 1 ASC', $sql );
		$this->assertStringContainsString( 'LIMIT 200, 100', $sql );
	}

	public function test_list_of_orders_has_one_row_for_each_order(): void {
		$query = array(
			'dataset'    => 'orders',
			'measures'   => array(),
			'dimensions' => array( 'order_id', 'status' ),
		);
		$this->assertStringContainsString( 'GROUP BY p.ID', $this->run_query( $query ) );

		// One row for each ordered course.
		$query['dimensions'][] = 'course';
		$this->assertStringNotContainsString( 'GROUP BY', $this->run_query( $query ) );
	}

	public function test_name_of_a_table_in_a_value_is_not_replaced(): void {
		$sql = $this->run_query( array(
				'filters' => array(
					array(
						'field' => 'course',
						'op'    => 'eq',
						'value' => array( '{users}' ),
					),
				),
			)
		);

		$this->assertStringContainsString( "'{users}'", $sql );
	}

	public function test_database_error_is_not_shown_to_viewer(): void {
		$this->wpdb->last_error = "Table 'secret.wp_posts' does not exist";

		try {
			$this->run_query();
			$this->fail( 'No exception.' );
		} catch ( Exception $e ) {
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}
}
