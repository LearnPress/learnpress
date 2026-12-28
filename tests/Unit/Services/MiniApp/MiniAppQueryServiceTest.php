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
 * Unit tests for MiniAppQueryService and the SQL of MiniAppReportDB: each viewer only gets their rows.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppQueryServiceTest extends BrainMonkeyTestCase {
	const ADMIN      = 1;
	const INSTRUCTOR = 2;
	const NO_COURSE  = 3;
	const STUDENT    = 36;

	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Course_Filter', false ) ) {
			eval( '#[AllowDynamicProperties] class LP_Course_Filter { public $post_author; public $only_fields; public $post_status; public $limit; public $run_query_count; }' );
			eval(
				'class LP_Course_DB {
					public static $filter;
					public static function getInstance() { return new self(); }
					public function get_courses( $filter ) {
						self::$filter = $filter;
						return 2 === $filter->post_author ? array( (object) array( "ID" => "10" ), (object) array( "ID" => "11" ) ) : array();
					}
				}'
			);
			eval( 'class LP_Debug { public static function error_log( $e ) {} }' );
		}

		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'get_option' )->alias( static fn( $name, $default_value = false ) => 'gmt_offset' === $name ? '7' : $default_value );
		Functions\when( 'user_can' )->alias(
			static fn( $user_id, $capability ) => self::ADMIN === $user_id
				|| ( 'lp_teacher' === $capability && in_array( $user_id, array( self::INSTRUCTOR, self::NO_COURSE ), true ) )
		);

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

	private function run_query( int $user_id, array $query = array(), array $filters = array() ): string {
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
		MiniAppQueryService::instance()->run( array( 'queries' => array( $query ) ), 'q', $filters, $user_id );

		return end( $this->wpdb->queries );
	}

	public function test_scope_of_each_viewer_in_each_dataset(): void {
		$expected = array(
			'enrollments'   => array( 'ui.item_id IN (10,11)', 'ui.user_id = 36' ),
			'orders'        => array( 'oi.item_id IN (10,11)', "opm.meta_key = '_user_id' AND opm.meta_value = '36'" ),
			'courses'       => array( 'c.ID IN (10,11)', 'sui.user_id = 36' ),
			'quiz_attempts' => array( 'ui.ref_id IN (10,11)', 'ui.user_id = 36' ),
		);
		$this->assertSame( array_keys( MiniAppReportDB::DATASETS ), array_keys( $expected ) );

		foreach ( $expected as $dataset => list( $courses, $own ) ) {
			$query = array( 'dataset' => $dataset );

			$sql = $this->run_query( self::ADMIN, $query );
			$this->assertStringNotContainsString( $courses, $sql, $dataset );
			$this->assertStringNotContainsString( '36', $sql, $dataset );

			$sql = $this->run_query( self::INSTRUCTOR, $query );
			$this->assertStringContainsString( "AND {$courses}", $sql, $dataset );

			$sql = $this->run_query( self::STUDENT, $query );
			$this->assertStringContainsString( $own, $sql, $dataset );

			$this->assertStringContainsString( 'AND 1 = 0', $this->run_query( self::NO_COURSE, $query ), $dataset );
			$this->assertStringNotContainsString( '{', $sql, $dataset );
		}
	}

	/**
	 * The Co-Instructor add-on adds shared courses with this filter.
	 */
	public function test_courses_of_instructor_use_query_of_course_builder(): void {
		\Brain\Monkey\Filters\expectApplied( 'lp/course-builder/courses/query/filter' )
			->once()
			->andReturnUsing(
				static function ( $filter ) {
					$filter->filter_extra = 'extra_co_instructor';

					return $filter;
				}
			);

		$this->run_query( self::INSTRUCTOR );

		$this->assertSame( self::INSTRUCTOR, \LP_Course_DB::$filter->post_author );
		$this->assertSame( 'extra_co_instructor', \LP_Course_DB::$filter->filter_extra );
	}

	public function test_guest_and_unknown_query_do_not_reach_the_database(): void {
		foreach ( array( array( 0, 'q' ), array( self::ADMIN, 'other' ) ) as list( $user_id, $query_id ) ) {
			try {
				MiniAppQueryService::instance()->run(
					array(
						'queries' => array(
							array(
								'id'           => 'q',
								'dataset'      => 'orders',
								'user_filters' => array(),
							),
						),
					),
					$query_id,
					array(),
					$user_id
				);
				$this->fail( 'No exception.' );
			} catch ( Exception $e ) {
				$this->assertSame( array(), $this->wpdb->queries );
			}
		}
	}

	public function test_student_total_of_a_course_counts_only_them(): void {
		$query = array(
			'dataset'  => 'courses',
			'measures' => array( 'students' ),
		);

		$this->assertStringContainsString( '(36 = 0 OR cui.user_id = 36)', $this->run_query( self::STUDENT, $query ) );
		$this->assertStringContainsString( '(0 = 0 OR cui.user_id = 0)', $this->run_query( self::INSTRUCTOR, $query ) );
	}

	public function test_values_are_prepared_and_pages_are_limited(): void {
		$sql = $this->run_query(
			self::ADMIN,
			array(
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
		$this->assertStringContainsString( 'GROUP BY p.ID', $this->run_query( self::ADMIN, $query ) );

		// One row for each ordered course.
		$query['dimensions'][] = 'course';
		$this->assertStringNotContainsString( 'GROUP BY', $this->run_query( self::ADMIN, $query ) );
	}

	public function test_name_of_a_table_in_a_value_is_not_replaced(): void {
		$sql = $this->run_query(
			self::ADMIN,
			array(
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
			$this->run_query( self::ADMIN );
			$this->fail( 'No exception.' );
		} catch ( Exception $e ) {
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
	}
}
