<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Course;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

/**
 * Regression: comment links on a lesson page pointed to the previous page (the referer).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class LessonCommentLinkTest extends BrainMonkeyTestCase {
	private const LINK = 'https://example.com/lessons/a/#comment-5';

	private function link( bool $submitted, $referer, string $post_type = 'lp_lesson' ): string {
		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';
		Functions\when( 'did_action' )->justReturn( $submitted ? 1 : 0 );
		Functions\when( 'wp_get_referer' )->justReturn( $referer );
		Functions\when( 'get_comment' )->returnArg();
		Functions\when( 'get_post_type' )->justReturn( $post_type );

		$controller = ( new ReflectionClass( \LP_Page_Controller::class ) )->newInstanceWithoutConstructor();

		return $controller->edit_lesson_comment_links(
			self::LINK,
			(object) array(
				'comment_ID'      => '5',
				'comment_post_ID' => '60',
			)
		);
	}

	public function test_referer_is_ignored_when_viewing_a_lesson(): void {
		$this->assertSame( self::LINK, $this->link( false, 'https://example.com/course/a/' ) );
	}

	public function test_returns_to_the_lesson_after_submitting_a_comment(): void {
		$lesson = 'https://example.com/course/a/lessons/a/';

		$this->assertSame( $lesson . '#comment-5', $this->link( true, $lesson ) );
		$this->assertSame( self::LINK, $this->link( true, false ), 'no referer' );
		$this->assertSame( self::LINK, $this->link( true, $lesson, 'post' ), 'not a lesson' );
	}
}
