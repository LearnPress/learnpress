<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Ajax;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Only users who can edit others courses change the author from Course Builder settings.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CourseBuilderSaveCourseTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'LP_COURSE_CPT' ) ) {
			define( 'LP_COURSE_CPT', 'lp_course' );
		}

		eval(
			'namespace LearnPress\\Ajax {
				abstract class AbstractAjax {}
			}
			namespace LearnPress\\Models {
				class CoursePostModel {
					public $post_author = 5;
					public $meta_data;
				}
			}'
		);

		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'get_post_type_object' )->justReturn(
			(object) [ 'cap' => (object) [ 'edit_others_posts' => 'edit_others_lp_courses' ] ]
		);

		require_once dirname( __DIR__, 3 ) . '/inc/Ajax/CourseBuilder/CourseBuilderAjax.php';
	}

	private function author_after_save( bool $can_edit_others ): int {
		Functions\when( 'current_user_can' )->justReturn( $can_edit_others );

		$course            = new \LearnPress\Models\CoursePostModel();
		$course->meta_data = new \stdClass();

		$ajax   = new \LearnPress\Ajax\CourseBuilder\CourseBuilderAjax();
		$method = new \ReflectionMethod( $ajax, 'save_author_settings_to_model' );
		$method->setAccessible( true );
		$method->invokeArgs( $ajax, [ &$course, [ '_post_author' => 9 ] ] );

		return (int) $course->post_author;
	}

	public function test_save_author_keeps_author_without_edit_others_cap(): void {
		$this->assertSame( 5, $this->author_after_save( false ) );
	}

	public function test_save_author_changes_author_with_edit_others_cap(): void {
		$this->assertSame( 9, $this->author_after_save( true ) );
	}
}
