<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use LearnPress\Databases\PostDB;
use LearnPress\Filters\CoursePostFilter;
use LearnPress\Filters\PostFilter;
use LearnPress\Filters\QuestionPostFilter;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for PostDB::get_posts term_ids and tag_ids filtering.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class PostDBTest extends BrainMonkeyTestCase {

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

			public function hide_errors() {}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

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
		};

		$GLOBALS['wpdb'] = $this->wpdb;

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}

		( new \ReflectionProperty( PostDB::class, '_instance' ) )->setValue( null, null );
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( PostDB::class, '_instance' ) )->setValue( null, null );
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_get_posts_term_ids_filters_by_term_id_and_course_taxonomy(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new CoursePostFilter();
		$filter->term_ids            = [ '12', 34, 12, 0, '' ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringContainsString(
			"AND EXISTS ( SELECT 1 FROM wp_term_relationships AS r_term INNER JOIN wp_term_taxonomy AS tx ON r_term.term_taxonomy_id = tx.term_taxonomy_id WHERE r_term.object_id = p.ID AND tx.taxonomy = 'course_category' AND tx.term_id IN (12,34) )",
			$sql
		);
		$this->assertStringNotContainsString( 'r_term_p.term_taxonomy_id IN', $sql );
	}

	public function test_get_posts_tag_ids_filters_by_term_id_and_course_tag_taxonomy(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new CoursePostFilter();
		$filter->tag_ids             = [ 5, '9', 5, 0 ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringContainsString(
			"AND EXISTS ( SELECT 1 FROM wp_term_relationships AS r_tag INNER JOIN wp_term_taxonomy AS tag ON r_tag.term_taxonomy_id = tag.term_taxonomy_id WHERE r_tag.object_id = p.ID AND tag.taxonomy = 'course_tag' AND tag.term_id IN (5,9) )",
			$sql
		);
	}

	public function test_get_posts_combines_term_ids_and_tag_ids_independently(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new CoursePostFilter();
		$filter->term_ids            = [ 10 ];
		$filter->tag_ids             = [ 20 ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringContainsString( "tx.taxonomy = 'course_category' AND tx.term_id IN (10)", $sql );
		$this->assertStringContainsString( "tag.taxonomy = 'course_tag' AND tag.term_id IN (20)", $sql );
	}

	public function test_get_posts_default_post_filter_uses_wp_category_and_post_tag(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new PostFilter();
		$filter->term_ids            = [ 3 ];
		$filter->tag_ids             = [ 7 ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringContainsString( "tx.taxonomy = 'category' AND tx.term_id IN (3)", $sql );
		$this->assertStringContainsString( "tag.taxonomy = 'post_tag' AND tag.term_id IN (7)", $sql );
	}

	public function test_get_posts_question_filter_uses_question_tag_taxonomy(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new QuestionPostFilter();
		$filter->tag_ids             = [ 15 ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringContainsString( "tag.taxonomy = 'question_tag' AND tag.term_id IN (15)", $sql );
	}

	public function test_get_posts_ignores_only_zero_or_invalid_term_and_tag_ids(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new CoursePostFilter();
		$filter->term_ids            = [ 0, '', 'abc' ];
		$filter->tag_ids             = [ 0, '' ];
		$filter->return_string_query = true;

		$sql = trim( preg_replace( '/\s+/', ' ', (string) $db->get_posts( $filter ) ) );

		$this->assertStringNotContainsString( 'wp_term_relationships', $sql );
	}

	public function test_get_posts_post_title_escapes_like_wildcards(): void {
		$db                          = PostDB::getInstance();
		$filter                      = new CoursePostFilter();
		$filter->post_title          = '100%_off';
		$filter->return_string_query = true;

		$sql = (string) $db->get_posts( $filter );

		$this->assertStringContainsString( "p.post_title LIKE '%100\\%\\_off%'", $sql );
	}

	public function test_parse_wp_order_by_replaces_table_and_splits_last_direction(): void {
		$db = PostDB::getInstance();

		$this->assertSame(
			[
				'order_by' => 'p.menu_order ASC, p.post_date',
				'order'    => 'DESC',
			],
			$db->parse_wp_order_by( 'wp_posts.menu_order ASC, wp_posts.post_date DESC' )
		);
	}

	public function test_parse_wp_order_by_handles_backtick_and_lowercase_direction(): void {
		$db = PostDB::getInstance();

		$this->assertSame(
			[
				'order_by' => 'p.menu_order',
				'order'    => 'ASC',
			],
			$db->parse_wp_order_by( ' `wp_posts`.menu_order asc ' )
		);
	}

	public function test_parse_wp_order_by_without_direction_uses_asc(): void {
		$db = PostDB::getInstance();

		$this->assertSame(
			[
				'order_by' => 'RAND()',
				'order'    => 'ASC',
			],
			$db->parse_wp_order_by( 'RAND()' )
		);
	}

	public function test_parse_wp_order_by_empty_returns_empty_order_by(): void {
		$db = PostDB::getInstance();

		$this->assertSame( '', $db->parse_wp_order_by( '' )['order_by'] );
	}

	public function test_parse_wp_order_by_not_replace_other_tables(): void {
		$db = PostDB::getInstance();

		$this->assertSame(
			'CAST(wp_postmeta.meta_value AS DECIMAL(19,4))',
			$db->parse_wp_order_by( 'CAST(wp_postmeta.meta_value AS DECIMAL(19,4)) DESC' )['order_by']
		);
	}
}
