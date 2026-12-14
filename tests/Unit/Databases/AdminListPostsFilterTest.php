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
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Run init_list_posts_filter with query vars and tax_query (WP_Tax_Query::get_sql result or null).
	 */
	private function filter_of( array $query_vars, ?array $tax_sql = null ) {
		$post_type = new class() extends \LP_Abstract_Post_Type {
			public function __construct() {}

			public function filter_of( $wp_query ) {
				return $this->init_list_posts_filter( $wp_query, new QuestionPostFilter() );
			}
		};

		$wp_query = \Mockery::mock( 'WP_Query' );
		$wp_query->shouldReceive( 'get' )->andReturnUsing( static fn( $key ) => $query_vars[ $key ] ?? '' );
		$wp_query->tax_query = null;
		if ( null !== $tax_sql ) {
			$wp_query->tax_query = \Mockery::mock( 'WP_Tax_Query' );
			$wp_query->tax_query->shouldReceive( 'get_sql' )->with( 'p', 'ID' )->andReturn( $tax_sql );
		}

		return $post_type->filter_of( $wp_query );
	}

	/**
	 * Where clauses as one line.
	 */
	private function where_of( array $query_vars, ?array $tax_sql = null ): string {
		return preg_replace( '/\s+/', ' ', implode( ' ', $this->filter_of( $query_vars, $tax_sql )->where ) );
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

	public function test_init_list_posts_filter_adds_tax_query_join_and_group_by(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		// Ex: Polylang add taxonomy 'language' to tax_query.
		$filter = $this->filter_of(
			[],
			[
				'join'  => ' LEFT JOIN wp_term_relationships ON (p.ID = wp_term_relationships.object_id)',
				'where' => ' AND ( wp_term_relationships.term_taxonomy_id IN (49) )',
			]
		);

		$this->assertContains( ' AND ( wp_term_relationships.term_taxonomy_id IN (49) )', $filter->where );
		$this->assertContains( ' LEFT JOIN wp_term_relationships ON (p.ID = wp_term_relationships.object_id)', $filter->join );
		$this->assertSame( 'p.ID', $filter->group_by );
	}

	public function test_init_list_posts_filter_tax_query_where_only_not_group_by(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		// Term not exists, WP_Tax_Query return where 0 = 1, no join.
		$filter = $this->filter_of( [], [ 'join' => '', 'where' => ' AND 0 = 1' ] );

		$this->assertContains( ' AND 0 = 1', $filter->where );
		$this->assertEmpty( $filter->join );
		$this->assertEmpty( $filter->group_by );
	}

	public function test_init_list_posts_filter_empty_tax_query_adds_nothing(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$filter = $this->filter_of( [], [ 'join' => '', 'where' => '' ] );

		$this->assertSame( [], $filter->where );
		$this->assertEmpty( $filter->join );
		$this->assertEmpty( $filter->group_by );
	}

	public function test_init_list_posts_filter_without_tax_query(): void {
		Functions\when( 'current_user_can' )->justReturn( true );

		$filter = $this->filter_of( [] );

		$this->assertSame( [], $filter->where );
		$this->assertEmpty( $filter->group_by );
	}
}
