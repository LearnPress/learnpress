<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: with no Courses page assigned, regular pages must not be detected as the course archive.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class PageControllerIsPageCoursesTest extends BrainMonkeyTestCase {
	private $url_current = '';

	protected function setUp(): void {
		parent::setUp();
		defined( 'LP_COURSE_TAXONOMY_TAG' ) || define( 'LP_COURSE_TAXONOMY_TAG', 'course_tag' );
		defined( 'LP_COURSE_CATEGORY_TAX' ) || define( 'LP_COURSE_CATEGORY_TAX', 'course_category' );

		if ( ! class_exists( 'LP_Helper', false ) ) {
			eval( 'class LP_Helper { public static $url = ""; public static function getUrlCurrent(): string { return self::$url; } }' );
		}
		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';

		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'learn_press_get_page_id' )->justReturn( 0 );
		// Same as WP: ID 0 resolves to the current post.
		Functions\when( 'get_the_permalink' )->justReturn( 'https://example.com/blog/' );
		Functions\when( 'untrailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) );
		Functions\when( 'home_url' )->alias( static fn( $path ) => 'https://example.com/' . $path );
	}

	public function test_regular_page_is_not_courses_when_page_unassigned(): void {
		\LP_Helper::$url = 'https://example.com/blog';

		$this->assertFalse( \LP_Page_Controller::is_page_courses() );
	}

	public function test_default_courses_slug_still_detected(): void {
		\LP_Helper::$url = 'https://example.com/courses/page/2';

		$this->assertTrue( \LP_Page_Controller::is_page_courses() );
	}
}
