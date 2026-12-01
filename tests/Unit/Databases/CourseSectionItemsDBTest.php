<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\Databases\Course\CourseSectionItemsDB;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseSectionItemsDB, using a fake wpdb that records queries.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseSectionItemsDBTest extends BrainMonkeyTestCase {

	/**
	 * @var object Fake wpdb.
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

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

			public function query( $query ) {
				$this->queries[] = $query;

				return 1;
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

		CourseSectionItemsDB::$_instance = null;
	}

	protected function tearDown(): void {
		CourseSectionItemsDB::$_instance = null;
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function last_query(): string {
		return trim( preg_replace( '/\s+/', ' ', (string) end( $this->wpdb->queries ) ) );
	}

	public function test_delete_item_not_in_tb_post_only_deletes_items_not_exists(): void {
		CourseSectionItemsDB::getInstance()->delete_item_not_in_tb_post( 10 );

		$sql = $this->last_query();

		$this->assertStringContainsString( 'DELETE si FROM wp_learnpress_section_items AS si', $sql );
		$this->assertStringContainsString( 'AND s.section_course_id = 10', $sql );
		$this->assertStringContainsString( 'LEFT JOIN wp_posts AS p ON si.item_id = p.ID', $sql );
		$this->assertStringContainsString( 'AND p.ID IS NULL', $sql );
		// Must not remove items by status (draft, trash...).
		$this->assertStringNotContainsString( 'post_status', $sql );
	}

	public function test_get_first_item_id_selects_only_item_id(): void {
		$this->wpdb->results = [ (object) [ 'item_id' => 42 ] ];

		$item_id = CourseSectionItemsDB::getInstance()->get_first_item_id( 10 );
		$sql     = $this->last_query();

		$this->assertSame( 42, $item_id );
		$this->assertStringContainsString( 'SELECT si.item_id FROM wp_learnpress_section_items AS si', $sql );
		$this->assertStringNotContainsString( 'si.section_item_id', $sql );
		$this->assertStringContainsString( 'AND s.section_course_id = 10', $sql );
		$this->assertStringContainsString( "AND p.post_status = 'publish'", $sql );
		$this->assertStringContainsString( 'ORDER BY s.section_order ASC, si.item_order ASC', $sql );
	}

	public function test_get_total_items_sanitizes_item_type_aliases(): void {
		Filters\expectApplied( 'learn-press/course/item-types-support' )
			->once()
			->andReturn(
				[
					'lp_lesson',
					'lp_quiz` ; DROP TABLE wp_posts; --',
					'!!!',
				]
			);
		Functions\when( 'sanitize_key' )->alias(
			static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) )
		);

		$expected            = (object) [
			'count_items' => '3',
			'lp_lesson'   => '2',
		];
		$this->wpdb->results = [ $expected ];

		$result = CourseSectionItemsDB::getInstance()->get_total_items( 10 );
		$sql    = $this->last_query();

		$this->assertSame( $expected, $result );
		$this->assertStringContainsString( "SUM(si.item_type = 'lp_lesson') AS `lp_lesson`", $sql );
		$this->assertStringContainsString( "SUM(si.item_type = 'lp_quizdroptablewp_posts--') AS `lp_quizdroptablewp_posts--`", $sql );
		$this->assertStringNotContainsString( ';', $sql );
		$this->assertStringNotContainsString( 'AS ``', $sql );
	}
}
