<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Course;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The comment form of a lesson must post the ID of its course.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CommentPostItemCourseTest extends BrainMonkeyTestCase {

	private function load( $item ): void {
		// The global post is the lesson: it is not a course.
		Functions\when( 'get_the_ID' )->justReturn( 60 );
		eval( 'class LP_Course { public static function get_course( $id ) { return false; } }' );
		eval( 'class LP_Global { public static $item; public static function course_item() { return self::$item; } }' );
		\LP_Global::$item = $item;
		eval( 'class LP_Request { public static function get_param( $key, $default = "", $type = "", $method = "" ) { return $default; } }' );
		require_once dirname( __DIR__, 3 ) . '/inc/course/lp-course-functions.php';
	}

	private function render( $item ): string {
		$this->load( $item );

		ob_start();
		learn_press_comment_post_item_course( 60 );

		return ob_get_clean();
	}

	/** Lesson 60 of course 30. */
	private function make_item() {
		return new class() {
			public function get_id() {
				return 60;
			}

			public function get_course() {
				return new class() {
					public function get_id() {
						return 30;
					}

					public function get_item_link( $item_id ) {
						return "https://example.com/course/a/lessons/{$item_id}/";
					}
				};
			}
		};
	}

	public function test_comment_link_uses_the_course_of_the_current_lesson_only(): void {
		$this->load( $this->make_item() );
		Functions\when( 'learn_press_is_support_course_item_type' )->justReturn( true );
		Functions\when( 'learn_press_get_post_type' )->justReturn( 'lp_lesson' );
		Functions\when( 'get_the_permalink' )->alias( static fn( $id ) => "https://example.com/lessons/{$id}/" );
		$link = static fn( int $post_id ) => learn_press_item_comment_link(
			"https://example.com/lessons/{$post_id}/#comment-1",
			(object) array( 'comment_post_ID' => (string) $post_id ),
			array(),
			0
		);

		$this->assertSame( 'https://example.com/course/a/lessons/60/#comment-1', $link( 60 ) );
		$this->assertSame( 'https://example.com/lessons/61/#comment-1', $link( 61 ), 'comment of another lesson' );
	}

	public function test_course_of_the_current_item_is_posted(): void {
		$item = $this->make_item();

		$this->assertSame( '<input type="hidden" name="comment-post-item-course" value="30" />', $this->render( $item ) );
	}

	public function test_nothing_is_posted_outside_a_course(): void {
		$this->assertSame( '', $this->render( null ) );
	}
}
