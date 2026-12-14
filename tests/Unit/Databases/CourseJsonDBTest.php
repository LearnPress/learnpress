<?php

declare( strict_types=1 );

namespace {
	defined( 'LP_COURSE_CATEGORY_TAX' ) || define( 'LP_COURSE_CATEGORY_TAX', 'course_category' );
	defined( 'LP_COURSE_TAXONOMY_TAG' ) || define( 'LP_COURSE_TAXONOMY_TAG', 'course_tag' );

	if ( ! class_exists( 'LP_Settings', false ) ) {
		/**
		 * Minimal stub of LP_Settings. The real file calls LP_Settings::instance()
		 * at load time (cache/DB access), so it cannot be required in unit tests.
		 * CourseJsonDB only uses LP_Settings::get_option().
		 */
		class LP_Settings {
			/**
			 * Options the test injects, keyed by the full option name.
			 *
			 * @var array
			 */
			public static array $lp_test_options = [];

			public static function get_option( string $name = '', $default = false ) {
				$key = "learn_press_{$name}";

				return array_key_exists( $key, self::$lp_test_options ) ? self::$lp_test_options[ $key ] : $default;
			}
		}
	}
}

namespace LearnPress\Tests\Unit\Databases {

use Brain\Monkey\Functions;
use LearnPress\Databases\Course\CourseJsonDB;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseJsonDB insert, using a fake wpdb that records inserted data.
 * Regression: learnpress_courses.ID is NOT auto-increment (it is the post ID),
 * so insert must keep ID in the data.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseJsonDBTest extends BrainMonkeyTestCase {

	/**
	 * @var object Fake wpdb.
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );

		$this->wpdb = new class() {
			public $prefix             = 'wp_';
			public $users              = 'wp_users';
			public $usermeta           = 'wp_usermeta';
			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $options            = 'wp_options';
			public $terms              = 'wp_terms';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $comments           = 'wp_comments';
			public $commentmeta        = 'wp_commentmeta';
			public $last_error         = '';
			public $inserted   = [];
			public $insert_id  = 0;

			public function hide_errors() {}

			public function has_cap( $cap ) {
				return false;
			}

			public function insert( $table, $data ) {
				$this->inserted = [ $table, $data ];

				return 1;
			}

			public $results_queue = [];

			public function get_results( $query ) {
				if ( ! empty( $this->results_queue ) ) {
					return array_shift( $this->results_queue );
				}

				return [];
			}

			public function get_var( $query ) {
				return 0;
			}

			public function query( $query ) {
				return true;
			}

			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$query = str_replace( '%s', "'%s'", $query );

				return vsprintf( $query, $args );
			}
		};

		$GLOBALS['wpdb'] = $this->wpdb;

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		( new \ReflectionProperty( CourseJsonDB::class, "_instance" ) )->setValue( null, null );
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( CourseJsonDB::class, "_instance" ) )->setValue( null, null );
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_insert_data_keeps_id_when_key_auto_increment_empty(): void {
		$db = CourseJsonDB::getInstance();

		$db->insert_data(
			[
				'data'               => [
					'ID'    => 123,
					'title' => 'Course JSON',
				],
				'filter'             => new CourseJsonFilter(),
				'table_name'         => $db->tb_lp_courses,
				'key_auto_increment' => '',
			]
		);

		[ $table, $data ] = $this->wpdb->inserted;

		$this->assertSame( 'wp_learnpress_courses', $table );
		$this->assertArrayHasKey( 'ID', $data );
		$this->assertSame( 123, $data['ID'] );
	}

	public function test_insert_data_removes_real_auto_increment_key(): void {
		$db = CourseJsonDB::getInstance();

		$db->insert_data(
			[
				'data'               => [
					'ID'    => 123,
					'title' => 'Course JSON',
				],
				'filter'             => new CourseJsonFilter(),
				'table_name'         => $db->tb_lp_courses,
				'key_auto_increment' => 'ID',
			]
		);

		[ , $data ] = $this->wpdb->inserted;

		$this->assertArrayNotHasKey( 'ID', $data );
	}

	public function test_get_courses_excludes_auto_draft_on_list_query(): void {
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_courses( $filter ) ) );

		$this->assertStringContainsString( "AND c.post_status != 'auto-draft'", $sql );
	}

	public function test_get_courses_does_not_exclude_auto_draft_when_lookup_by_id(): void {
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->ID                  = 123;
		$filter->only_fields         = [ 'ID' ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_courses( $filter ) ) );

		$this->assertStringContainsString( 'AND c.ID = 123', $sql );
		$this->assertStringNotContainsString( "post_status != 'auto-draft'", $sql );
	}

	/**
	 * Inject options into the LP_Settings stub.
	 *
	 * @param array $options
	 */
	private function inject_settings( array $options ): void {
		\LP_Settings::$lp_test_options = $options;
	}

	private function normalized_sql( $sql ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $sql ) );
	}

	public function test_get_courses_filters_category_by_term_id_with_exists(): void {
		$this->inject_settings( [] );
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ 5, 7 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'AND EXISTS', $sql );
		$this->assertStringContainsString( "tx.taxonomy = 'course_category'", $sql );
		$this->assertStringContainsString( 'tx.term_id IN (5,7)', $sql );
		$this->assertStringNotContainsString( 'term_taxonomy_id IN', $sql );
	}

	public function test_get_courses_sanitizes_and_dedupes_term_ids(): void {
		$this->inject_settings( [] );
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ '5', 5, 0, 'abc', 7 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'tx.term_id IN (5,7)', $sql );
	}

	public function test_get_courses_empty_after_sanitize_adds_no_term_clause(): void {
		$this->inject_settings( [] );
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ 0, 'abc' ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringNotContainsString( 'tx.term_id IN', $sql );
	}

	public function test_get_courses_filters_tag_by_term_id_with_exists(): void {
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->tag_ids             = [ 9, 12 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'AS r_tag', $sql );
		$this->assertStringContainsString( "tag.taxonomy = 'course_tag'", $sql );
		$this->assertStringContainsString( 'tag.term_id IN (9,12)', $sql );
		$this->assertStringNotContainsString( 'term_taxonomy_id IN', $sql );
	}

	public function test_get_courses_combines_category_and_tag(): void {
		$this->inject_settings( [] );
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ 5 ];
		$filter->tag_ids             = [ 9 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'tx.term_id IN (5)', $sql );
		$this->assertStringContainsString( 'tag.term_id IN (9)', $sql );
		// Both clauses are separate EXISTS predicates (AND-combined by the WHERE chain).
		$this->assertSame( 2, substr_count( $sql, 'AND EXISTS' ) );
	}

	public function test_get_courses_recurses_subcategories_when_setting_yes(): void {
		$this->inject_settings( [ 'learn_press_get_courses_of_subcategory' => 'yes' ] );
		// First recursion query: parent 5 has child 10; second query: 10 has no children.
		$this->wpdb->results_queue    = [
			[ (object) [ 'term_id' => 10 ] ],
			[],
		];
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ 5 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'tx.term_id IN (5,10)', $sql );
	}

	public function test_get_courses_no_recursion_when_setting_not_yes(): void {
		$this->inject_settings( [] );
		// If recursion ran it would consume this row and add term 10 to the IN list.
		$this->wpdb->results_queue    = [ [ (object) [ 'term_id' => 10 ] ] ];
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->term_ids            = [ 5 ];
		$filter->return_string_query = true;

		$sql = $this->normalized_sql( $db->get_courses( $filter ) );

		$this->assertStringContainsString( 'tx.term_id IN (5)', $sql );
		$this->assertStringNotContainsString( '5,10', $sql );
	}

	public function test_recursion_sub_categories_returns_empty_for_empty_input(): void {
		$db = CourseJsonDB::getInstance();

		$this->assertSame( [], $db->recursion_sub_categories( [] ) );
		$this->assertSame( [], $db->recursion_sub_categories( [ 0, 'abc' ] ) );
	}

	public function test_recursion_sub_categories_walks_multiple_levels(): void {
		// Level 1: parents [5] -> children 10, 11. Level 2: parents [10,11] -> child 12.
		// Level 3: parent [12] -> no children.
		$this->wpdb->results_queue = [
			[ (object) [ 'term_id' => 10 ], (object) [ 'term_id' => 11 ] ],
			[ (object) [ 'term_id' => 12 ] ],
			[],
		];
		$db = CourseJsonDB::getInstance();

		$this->assertSame( [ 5, 10, 11, 12 ], $db->recursion_sub_categories( [ 5 ] ) );
	}

	public function test_recursion_sub_categories_stops_on_cycle(): void {
		// Level 1: 5 -> 10. Level 2: 10 -> 5 (cycle back). 5 is already collected, so the loop must stop.
		$this->wpdb->results_queue = [
			[ (object) [ 'term_id' => 10 ] ],
			[ (object) [ 'term_id' => 5 ] ],
		];
		$db = CourseJsonDB::getInstance();

		$this->assertSame( [ 5, 10 ], $db->recursion_sub_categories( [ 5 ] ) );
	}

	public function test_get_courses_with_id_and_explicit_post_status_still_filters_status(): void {
		$db                          = CourseJsonDB::getInstance();
		$filter                      = new CourseJsonFilter();
		$filter->ID                  = 123;
		$filter->post_status         = [ 'publish' ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_courses( $filter ) ) );

		$this->assertStringContainsString( 'AND c.ID = 123', $sql );
		$this->assertStringContainsString( "AND c.post_status IN ('publish')", $sql );
		$this->assertStringNotContainsString( "post_status != 'auto-draft'", $sql );
	}
}

} // End namespace LearnPress\Tests\Unit\Databases
