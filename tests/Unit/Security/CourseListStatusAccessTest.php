<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Services\CourseService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Regression: GET lp/v1/courses must not list non-public courses to visitors,
 * nor non-public courses of other instructors to an instructor.
 *
 * Static lookups are replaced with Mockery alias mocks, so each test runs in a
 * separate process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CourseListStatusAccessTest extends BrainMonkeyTestCase {

	const INSTRUCTOR_ID       = 2;
	const OTHER_INSTRUCTOR_ID = 3;

	protected function setUp(): void {
		parent::setUp();

		$db = Mockery::mock( 'alias:LearnPress\Databases\Course\CourseJsonDB' );
		$db->shouldReceive( 'getInstance' )->andReturnSelf();
		$db->wpdb = Mockery::mock();
		$db->wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $query, ...$args ) => vsprintf( $query, $args ) );

		$helper = Mockery::mock( 'alias:LP_Helper' );
		$helper->shouldReceive( 'sanitize_params_submitted' )->andReturnUsing( static fn( $value ) => $value );

		$settings = Mockery::mock( 'alias:LP_Settings' );
		$settings->shouldReceive( 'get_option' )->andReturn( 10 );

		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
	}

	private function get_filter( array $caps, int $user_id, array $params ): CourseJsonFilter {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );

		$filter = new CourseJsonFilter();
		CourseService::handle_params_for_query_list_courses( $filter, $params );

		return $filter;
	}

	/**
	 * @dataProvider provide_visitor_params
	 */
	public function test_visitor_only_gets_publish( array $params ): void {
		$filter = $this->get_filter( [], 0, $params );

		$this->assertSame( [ 'publish' ], $filter->post_status );
	}

	public static function provide_visitor_params(): array {
		return [
			'status omitted' => [ [] ],
			'status empty'   => [ [ 'c_status' => '' ] ],
			'status all'     => [ [ 'c_status' => 'all' ] ],
			'status list'    => [ [ 'c_status' => 'draft,private' ] ],
		];
	}

	public function test_instructor_only_gets_own_non_public_courses(): void {
		$filter = $this->get_filter(
			[ 'lp_teacher', 'edit_lp_courses' ],
			self::INSTRUCTOR_ID,
			[
				'c_status' => 'all',
				'c_author' => self::OTHER_INSTRUCTOR_ID,
			]
		);

		$this->assertSame( [], $filter->post_status );
		$this->assertSame( [ 'AND ( c.post_status = publish OR c.post_author = ' . self::INSTRUCTOR_ID . ' )' ], $filter->where );
		$this->assertSame( self::OTHER_INSTRUCTOR_ID, $filter->post_author );
	}

	public function test_instructor_gets_publish_courses_of_other_instructor(): void {
		$filter = $this->get_filter(
			[ 'lp_teacher', 'edit_lp_courses' ],
			self::INSTRUCTOR_ID,
			[ 'c_author' => self::OTHER_INSTRUCTOR_ID ]
		);

		$this->assertSame( [ 'publish' ], $filter->post_status );
		$this->assertSame( [], $filter->where );
		$this->assertSame( self::OTHER_INSTRUCTOR_ID, $filter->post_author );
	}

	/**
	 * @dataProvider provide_manager_caps
	 */
	public function test_manager_gets_all_courses( string $cap ): void {
		$filter = $this->get_filter( [ $cap ], 1, [ 'c_status' => 'all' ] );

		$this->assertSame( [], $filter->post_status );
		$this->assertSame( [], $filter->where );
		$this->assertFalse( isset( $filter->post_author ) );
	}

	public static function provide_manager_caps(): array {
		return [
			'administrator'     => [ 'administrator' ],
			'edit others cap'   => [ 'edit_others_lp_courses' ],
		];
	}
}
