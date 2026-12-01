<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use LearnPress\Databases\CourseSectionDB;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseSectionDB::get_sections_of_course / get_sections_items_of_course,
 * using a fake wpdb that records queries.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseSectionDBTest extends BrainMonkeyTestCase {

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
			public $queries            = [];
			public $results            = [];

			public function hide_errors() {}

			public function has_cap( $cap ) {
				return false;
			}

			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$query = str_replace( '%s', "'%s'", $query );

				return vsprintf( $query, $args );
			}

			public function get_results( $query ) {
				$this->queries[] = $query;

				return $this->results;
			}
		};

		$GLOBALS['wpdb'] = $this->wpdb;

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		CourseSectionDB::$_instance = null;
	}

	protected function tearDown(): void {
		CourseSectionDB::$_instance = null;
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function last_query(): string {
		return trim( preg_replace( '/\s+/', ' ', (string) end( $this->wpdb->queries ) ) );
	}

	public function test_get_sections_of_course_gets_all_sections_without_limit(): void {
		$this->wpdb->results = [ (object) [ 'section_id' => 1 ] ];

		$rs  = CourseSectionDB::getInstance()->get_sections_of_course( 5 );
		$sql = $this->last_query();

		$this->assertSame( $this->wpdb->results, $rs );
		$this->assertStringContainsString( 'FROM wp_learnpress_sections AS st', $sql );
		$this->assertStringContainsString( 'AND st.section_course_id = 5', $sql );
		$this->assertStringContainsString( 'ORDER BY st.section_order ASC', $sql );
		$this->assertStringNotContainsString( 'LIMIT', $sql );
		$this->assertStringNotContainsString( 'JOIN', $sql );
	}

	public function test_get_sections_items_of_course_only_publish(): void {
		CourseSectionDB::getInstance()->get_sections_items_of_course( 5 );
		$sql = $this->last_query();

		$this->assertStringContainsString( 'SELECT st.section_id,st.section_course_id,st.section_name,st.section_order,st.section_description,si.item_id,si.item_order,si.item_type,p.post_status,p.post_title', $sql );
		$this->assertStringContainsString( 'INNER JOIN wp_learnpress_section_items AS si ON si.section_id = st.section_id', $sql );
		$this->assertStringContainsString( "INNER JOIN wp_posts AS p ON si.item_id = p.ID AND p.post_status = 'publish'", $sql );
		$this->assertStringContainsString( 'AND st.section_course_id = 5', $sql );
		$this->assertStringContainsString( 'ORDER BY st.section_order ASC, si.item_order ASC', $sql );
		$this->assertStringNotContainsString( 'LIMIT', $sql );
	}

	public function test_get_sections_items_of_course_all_statuses(): void {
		CourseSectionDB::getInstance()->get_sections_items_of_course( 5, true );
		$sql = $this->last_query();

		$this->assertStringContainsString( 'INNER JOIN wp_posts AS p ON si.item_id = p.ID WHERE', $sql );
		$this->assertStringNotContainsString( 'post_status =', $sql );
	}

	public function test_get_sections_items_of_course_returns_empty_array_when_no_rows(): void {
		$this->wpdb->results = null;

		$this->assertSame( [], CourseSectionDB::getInstance()->get_sections_items_of_course( 5 ) );
	}
}
