<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: an instructor must not read another instructor's item by passing preview_id of an own post.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseItemInstructorAccessTest extends BrainMonkeyTestCase {
	protected function setUp(): void {
		parent::setUp();
		defined( 'LP_LESSON_CPT' ) || define( 'LP_LESSON_CPT', 'lp_lesson' );
		defined( 'LP_QUIZ_CPT' ) || define( 'LP_QUIZ_CPT', 'lp_quiz' );
		defined( 'LP_QUESTION_CPT' ) || define( 'LP_QUESTION_CPT', 'lp_question' );
		defined( 'LP_TEACHER_ROLE' ) || define( 'LP_TEACHER_ROLE', 'lp_teacher' );

		if ( ! class_exists( 'LP_Request', false ) ) {
			eval( 'class LP_Request { public static function get_param( $key, $default = "" ) { return "preview_id" === $key ? 10 : $default; } }' );
		}
		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';

		Functions\when( 'get_post' )->justReturn( (object) array( 'post_author' => 7 ) );
	}

	private function run_guard( string $role ): array {
		$user     = \Mockery::mock();
		$user->ID = 7;
		$user->shouldReceive( 'has_cap' )->andReturnUsing( static fn( $cap ) => $cap === $role );
		Functions\when( 'wp_get_current_user' )->justReturn( $user );

		$query             = \Mockery::mock( 'WP_Query' );
		$query->query_vars = array(
			'post_type' => 'lp_lesson',
			'name'      => 'lesson-of-someone-else',
		);
		$set               = array();
		$query->shouldReceive( 'set' )->andReturnUsing(
			static function ( $key, $value ) use ( &$set ) {
				$set[ $key ] = $value;
			}
		);

		$controller = \Mockery::mock( \LP_Page_Controller::class )->makePartial();
		$controller->set_link_item_course_default_wp_to_page_404( $query );

		return $set;
	}

	public function test_instructor_query_is_limited_to_own_items(): void {
		$this->assertSame(
			array(
				'author'         => 7,
				'author__not_in' => array(),
			),
			$this->run_guard( LP_TEACHER_ROLE )
		);
	}

	public function test_administrator_query_is_not_limited(): void {
		$this->assertSame( array(), $this->run_guard( 'administrator' ) );
	}
}
