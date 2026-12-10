<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Functions;
use LearnPress\Databases\PostDB;
use LearnPress\Filters\QuestionPostFilter;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for LP_Abstract_Post_Type::init_list_posts_filter.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AdminListPostsFilterTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wpdb'] = new class() {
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

			public function has_cap( $cap ) {
				return false;
			}

			public function prepare( $query, ...$args ) {
				if ( isset( $args[0] ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}

				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}
		};

		if ( ! class_exists( '\\LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}
		require_once LP_INC_PATH . 'custom-post-types/abstract.php';

		( new \ReflectionProperty( PostDB::class, '_instance' ) )->setValue( null, null );

		Functions\when( 'get_post_type_object' )->justReturn(
			(object) [ 'cap' => (object) [ 'read_private_posts' => 'read_private_lp_lessons' ] ]
		);
		Functions\when( 'get_post_stati' )->justReturn( [ 'publish', 'private' ] );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_object_taxonomies' )->justReturn( [ 'question_tag' ] );
		Functions\when( 'sanitize_title' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Run init_list_posts_filter with query vars, return where clauses as one line.
	 */
	private function where_of( array $query_vars ): string {
		$post_type = new class() extends \LP_Abstract_Post_Type {
			public function __construct() {}

			public function filter_of( $wp_query ) {
				return $this->init_list_posts_filter( $wp_query, new QuestionPostFilter() );
			}
		};

		$wp_query = \Mockery::mock( 'WP_Query' );
		$wp_query->shouldReceive( 'get' )->andReturnUsing( static fn( $key ) => $query_vars[ $key ] ?? '' );

		return preg_replace( '/\s+/', ' ', implode( ' ', $post_type->filter_of( $wp_query )->where ) );
	}

	public function test_hides_private_posts_of_others_without_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertStringContainsString(
			"AND ( p.post_status != 'private' OR p.post_author = 7 )",
			$this->where_of( [] )
		);
	}

	public function test_no_private_restriction_with_cap(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertStringNotContainsString( 'private', $this->where_of( [] ) );
	}

	public function test_term_filter_includes_child_terms(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( (object) [ 'term_id' => 3 ] );
		Functions\when( 'get_term_children' )->justReturn( [ 4, 5 ] );

		$this->assertStringContainsString( 'tx.term_id IN (3,4,5)', $this->where_of( [ 'question_tag' => 'a' ] ) );
	}

	public function test_unknown_term_returns_no_result(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( false );

		$this->assertStringContainsString( 'AND 1=0', $this->where_of( [ 'question_tag' => 'x' ] ) );
	}
}
