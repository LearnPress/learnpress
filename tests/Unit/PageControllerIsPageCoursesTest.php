<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: with no Courses page assigned, regular pages must not be detected as the course archive,
 * and the request URL must not make a course item query skip the 404 guard.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class PageControllerIsPageCoursesTest extends BrainMonkeyTestCase {
	protected function setUp(): void {
		parent::setUp();
		defined( 'LP_COURSE_TAXONOMY_TAG' ) || define( 'LP_COURSE_TAXONOMY_TAG', 'course_tag' );
		defined( 'LP_COURSE_CATEGORY_TAX' ) || define( 'LP_COURSE_CATEGORY_TAX', 'course_category' );

		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';

		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'learn_press_get_page_id' )->justReturn( 0 );
		// Same as WP: is_page( 0 ) is true on any page.
		Functions\when( 'is_page' )->justReturn( true );
	}

	public function test_regular_page_is_not_courses_when_page_unassigned(): void {
		$this->assertFalse( \LP_Page_Controller::is_page_courses() );
	}

	public function test_courses_archive_detected(): void {
		Functions\when( 'is_post_type_archive' )->justReturn( true );

		$this->assertTrue( \LP_Page_Controller::is_page_courses() );
	}

	public function test_courses_page_detected_from_parsed_query(): void {
		Functions\when( 'learn_press_get_page_id' )->justReturn( 5 );
		Functions\when( 'is_page' )->alias( static fn( $id ) => 5 === $id );

		$this->assertTrue( \LP_Page_Controller::is_page_courses() );
	}

	public function test_item_404_guard_runs_before_courses_branch(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( true );

		$query = \Mockery::mock( 'WP_Query' );
		$query->shouldReceive( 'is_main_query' )->andReturn( true );
		$query->shouldReceive( 'is_404' )->andReturn( true );
		$query->shouldNotReceive( 'set' );

		$controller = \Mockery::mock( \LP_Page_Controller::class )->makePartial();
		$controller->shouldReceive( 'set_link_item_course_default_wp_to_page_404' )->once()->with( $query );

		$this->assertSame( $query, $controller->pre_get_posts( $query ) );
	}
}
