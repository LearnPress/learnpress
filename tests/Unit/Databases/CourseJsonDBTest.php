<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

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
