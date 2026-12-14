<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\ExternalPlugin;

use Brain\Monkey\Functions;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Filters\PostFilter;
use LearnPress\Filters\UserItemsFilter;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for LP_Polylang filter query by language.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class LPPolylangTest extends BrainMonkeyTestCase {

	/**
	 * @var \LP_Polylang
	 */
	private $pll;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wpdb'] = new class() {
			public $prefix             = 'wp_';
			public $users              = 'wp_users';
			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $options            = 'wp_options';
			public $terms              = 'wp_terms';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';

			public function hide_errors() {}

			public function has_cap( $cap ) {
				return false;
			}

			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}
		};

		$_REQUEST = [];
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
		// Request not has param pll-current-lang.
		\Mockery::mock( 'alias:LP_Request' )->shouldReceive( 'get_param' )->andReturn( '' );

		$files = [
			'class-lp-helper.php',
			'Databases/class-lp-db.php',
			'Filters/class-lp-filter.php',
			'Filters/class-lp-post-type-filter.php',
			'Filters/class-lp-course-filter.php',
			'ExternalPlugin/Polylang/class-lp-polylang.php',
		];
		foreach ( $files as $file ) {
			require_once LP_INC_PATH . $file;
		}

		Functions\when( 'pll_default_language' )->justReturn( 'en' );
		Functions\when( 'pll_current_language' )->justReturn( false );

		$this->pll = \LP_Polylang::instance();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$_REQUEST = [];
		parent::tearDown();
	}

	private function where_str( $filter ): string {
		return preg_replace( '/\s+/', ' ', implode( ' ', $filter->where ) );
	}

	public function test_filter_query_json_courses_by_pll_current_lang(): void {
		$filter = $this->pll->filter_query_json_courses( new CourseJsonFilter(), [ 'pll-current-lang' => 'vi' ] );
		$where  = $this->where_str( $filter );

		$this->assertStringContainsString( 'r_term_pll.object_id = c.ID', $where );
		$this->assertStringContainsString( "pll_term_taxonomy.taxonomy = 'language'", $where );
		$this->assertStringContainsString( "pll_terms.slug = 'vi'", $where );
	}

	public function test_filter_query_json_courses_fallback_param_lang(): void {
		$filter = $this->pll->filter_query_json_courses( new CourseJsonFilter(), [ 'lang' => 'vi' ] );

		$this->assertStringContainsString( "pll_terms.slug = 'vi'", $this->where_str( $filter ) );
	}

	public function test_filter_query_json_courses_without_lang_not_filter(): void {
		$filter = $this->pll->filter_query_json_courses( new CourseJsonFilter(), [] );

		$this->assertSame( [], $filter->where );
	}

	public function test_filter_query_courses_current_lang(): void {
		Functions\when( 'pll_current_language' )->justReturn( 'vi' );

		$filter = $this->pll->filter_query_courses_current_lang( new \LP_Course_Filter() );
		$where  = $this->where_str( $filter );

		$this->assertStringContainsString( 'r_term_pll.object_id = p.ID', $where );
		$this->assertStringContainsString( "pll_terms.slug = 'vi'", $where );
	}

	public function test_filter_query_courses_current_lang_empty_not_filter(): void {
		$filter = $this->pll->filter_query_courses_current_lang( new \LP_Course_Filter() );

		$this->assertSame( [], $filter->where );
	}

	public function test_filter_items_not_assign_by_lang_of_course(): void {
		Functions\when( 'pll_is_translated_post_type' )->justReturn( true );
		Functions\when( 'pll_get_post_language' )->justReturn( 'vi' );
		$filter            = new PostFilter();
		$filter->post_type = 'lp_lesson';

		$filter = $this->pll->filter_items_not_assign_by_lang( $filter, [], (object) [ 'ID' => 10 ] );

		$this->assertStringContainsString( "r_term_pll.object_id = p.ID AND pll_term_taxonomy.taxonomy = 'language' AND pll_terms.slug = 'vi'", $this->where_str( $filter ) );
	}

	public function test_filter_items_not_assign_item_type_not_translated(): void {
		Functions\when( 'pll_is_translated_post_type' )->justReturn( false );
		Functions\when( 'pll_get_post_language' )->justReturn( 'vi' );
		$filter            = new PostFilter();
		$filter->post_type = 'lp_lesson';

		$filter = $this->pll->filter_items_not_assign_by_lang( $filter, [], (object) [ 'ID' => 10 ] );

		$this->assertSame( [], $filter->where );
	}

	public function test_filter_items_not_assign_parent_no_lang(): void {
		Functions\when( 'pll_is_translated_post_type' )->justReturn( true );
		Functions\when( 'pll_get_post_language' )->justReturn( false );
		$filter            = new PostFilter();
		$filter->post_type = 'lp_question';

		$filter = $this->pll->filter_items_not_assign_by_lang( $filter, [], (object) [ 'ID' => 10 ] );

		$this->assertSame( [], $filter->where );
	}

	public function test_filter_query_user_purchased_courses_by_lang(): void {
		$filter = $this->pll->filter_query_user_purchased_courses( new UserItemsFilter(), [ 'pll-current-lang' => 'vi' ] );

		$this->assertStringContainsString( 'r_term_pll.object_id = ui.item_id', $this->where_str( $filter ) );
	}

	public function test_filter_query_user_purchased_courses_default_lang_show_all(): void {
		$filter = $this->pll->filter_query_user_purchased_courses( new UserItemsFilter(), [ 'pll-current-lang' => 'en' ] );

		$this->assertSame( [], $filter->where );
	}

	public function test_filter_query_user_purchased_courses_without_lang(): void {
		$filter = $this->pll->filter_query_user_purchased_courses( new UserItemsFilter(), [] );

		$this->assertSame( [], $filter->where );
	}

	/**
	 * Run pll_rewrite_rules with Polylang options, languages en (default), vi.
	 */
	private function rewrite_rules_of( array $pll_options ): array {
		Functions\when( 'pll_languages_list' )->justReturn( [ 'en', 'vi' ] );
		Functions\when( 'get_option' )->justReturn( $pll_options );
		Functions\when( 'maybe_unserialize' )->returnArg();

		return $this->pll->pll_rewrite_rules(
			[
				'course-builder' => [
					'home' => [ '^course-builder/?$' => 'index.php?is_course_builder=1' ],
				],
			]
		);
	}

	public function test_pll_rewrite_rules_add_prefix_lang_not_default(): void {
		$rules = $this->rewrite_rules_of( [ 'force_lang' => 1, 'hide_default' => 1, 'rewrite' => 1 ] );

		// Rule original kept for default language (hidden on URL).
		$this->assertSame( [ '^course-builder/?$' => 'index.php?is_course_builder=1' ], $rules['course-builder']['home'] );
		$this->assertSame( [ '^vi/course-builder/?$' => 'index.php?is_course_builder=1' ], $rules['course-builder']['home_vi'] );
		$this->assertArrayNotHasKey( 'home_en', $rules['course-builder'] );
	}

	public function test_pll_rewrite_rules_show_default_lang_on_url(): void {
		$rules = $this->rewrite_rules_of( [ 'force_lang' => 1, 'hide_default' => 0, 'rewrite' => 1 ] );

		$this->assertSame( [ '^en/course-builder/?$' => 'index.php?is_course_builder=1' ], $rules['course-builder']['home_en'] );
		$this->assertArrayHasKey( 'home_vi', $rules['course-builder'] );
		$this->assertArrayHasKey( 'home', $rules['course-builder'] );
	}

	public function test_pll_rewrite_rules_prefix_language_when_not_rewrite(): void {
		$rules = $this->rewrite_rules_of( [ 'force_lang' => 1, 'hide_default' => 1, 'rewrite' => 0 ] );

		$this->assertSame( [ '^language/vi/course-builder/?$' => 'index.php?is_course_builder=1' ], $rules['course-builder']['home_vi'] );
	}

	public function test_pll_rewrite_rules_lang_not_on_url_keep_rules(): void {
		// force_lang: 0 set from content, 2 subdomain, 3 domain.
		foreach ( [ 0, 2, 3 ] as $force_lang ) {
			$rules = $this->rewrite_rules_of( [ 'force_lang' => $force_lang, 'hide_default' => 1, 'rewrite' => 1 ] );

			$this->assertSame( [ 'home' ], array_keys( $rules['course-builder'] ), "force_lang = $force_lang" );
		}
	}

	public function test_course_builder_link_lang_from_content_add_param_lang(): void {
		Functions\when( 'pll_current_language' )->justReturn( 'vi' );
		Functions\when( 'get_option' )->justReturn( [ 'force_lang' => 0, 'hide_default' => 1 ] );
		Functions\when( 'maybe_unserialize' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . '?' . $key . '=' . $value );

		$this->assertSame( 'http://site.test/course-builder/?lang=vi', $this->pll->course_builder_link( 'http://site.test/course-builder/' ) );
	}

	public function test_course_builder_link_lang_from_content_hidden_default(): void {
		Functions\when( 'pll_current_language' )->justReturn( 'en' );
		Functions\when( 'get_option' )->justReturn( [ 'force_lang' => 0, 'hide_default' => 1 ] );
		Functions\when( 'maybe_unserialize' )->returnArg();

		$this->assertSame( 'http://site.test/course-builder/', $this->pll->course_builder_link( 'http://site.test/course-builder/' ) );
	}

	public function test_course_builder_link_directory_use_links_model(): void {
		Functions\when( 'pll_current_language' )->justReturn( 'vi' );
		Functions\when( 'get_option' )->justReturn( [ 'force_lang' => 1, 'hide_default' => 1 ] );
		Functions\when( 'maybe_unserialize' )->returnArg();
		$links_model = \Mockery::mock();
		$links_model->shouldReceive( 'switch_language_in_link' )
			->with( 'http://site.test/course-builder/', 'vi' )
			->andReturn( 'http://site.test/vi/course-builder/' );
		Functions\when( 'PLL' )->justReturn( (object) [ 'links_model' => $links_model ] );

		$this->assertSame( 'http://site.test/vi/course-builder/', $this->pll->course_builder_link( 'http://site.test/course-builder/' ) );
	}

	public function test_course_builder_link_no_current_lang(): void {
		$this->assertSame( 'http://site.test/course-builder/', $this->pll->course_builder_link( 'http://site.test/course-builder/' ) );
	}
}
