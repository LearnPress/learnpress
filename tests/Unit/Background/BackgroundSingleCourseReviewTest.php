<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Background;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionClass;

/**
 * Course of instructor must be reviewed when it is published or scheduled.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackgroundSingleCourseReviewTest extends BrainMonkeyTestCase {

	private function review( string $status, bool $is_instructor = true, string $required_review = 'yes' ): void {
		eval( 'class LP_Async_Request {}' );
		Mockery::mock( 'alias:LP_Settings' )->shouldReceive( 'get_option' )->andReturn( $required_review );
		$user = Mockery::mock();
		$user->shouldReceive( 'is_instructor' )->andReturn( $is_instructor );
		Functions\when( 'learn_press_get_current_user' )->justReturn( $user );

		require_once dirname( __DIR__, 3 ) . '/inc/background-process/class-lp-background-single-course.php';

		$course              = Mockery::mock();
		$course->post_status = $status;
		$course->shouldReceive( 'get_id' )->andReturn( 7 );

		$background = \LP_Background_Single_Course::instance();
		$reflection = new ReflectionClass( $background );
		$property   = $reflection->getProperty( 'lp_course' );
		$property->setAccessible( true );
		$property->setValue( $background, $course );
		$method = $reflection->getMethod( 'review_post_author' );
		$method->setAccessible( true );
		$method->invoke( $background );
	}

	/**
	 * @dataProvider data_need_review
	 */
	public function test_review_post_author_sets_pending( string $status ): void {
		Functions\expect( 'wp_update_post' )->once()->with(
			array(
				'ID'          => 7,
				'post_status' => 'pending',
			),
			Mockery::any()
		);

		$this->review( $status );
	}

	public function data_need_review(): array {
		return array( array( 'publish' ), array( 'future' ) );
	}

	/**
	 * @dataProvider data_no_review
	 */
	public function test_review_post_author_keeps_status( string $status, bool $is_instructor, string $required_review ): void {
		Functions\expect( 'wp_update_post' )->never();

		$this->review( $status, $is_instructor, $required_review );
	}

	public function data_no_review(): array {
		return array(
			'draft'            => array( 'draft', true, 'yes' ),
			'not instructor'   => array( 'future', false, 'yes' ),
			'review turned off' => array( 'future', true, 'no' ),
		);
	}
}
