<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionClass;

/**
 * Regression: page of course item must not show content when the course requires password.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CourseItemPagePasswordTest extends BrainMonkeyTestCase {
	private const COURSE_ID = 12;

	public static function cases(): array {
		return array(
			// blocked by password of course, layout, template.
			'blocked, classic layout' => array( true, 'classic', 'single-course.php' ),
			'blocked, modern layout'  => array( true, 'modern', 'single-course-layout.php' ),
			'not blocked'             => array( false, 'classic', 'content-single-item.php' ),
		);
	}

	/**
	 * @dataProvider cases
	 */
	public function test_item_page_template( bool $blocked, string $layout, string $expected ): void {
		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';

		$GLOBALS['post'] = (object) array( 'ID' => self::COURSE_ID );
		Functions\when( 'get_queried_object' )->justReturn( $GLOBALS['post'] );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'setup_postdata' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Mockery::mock( 'alias:LearnPress\Models\UserModel' )->shouldReceive( 'find' )->andReturn( false );
		$course = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course->shouldReceive( 'find' )->with( self::COURSE_ID, true )->andReturn( $course );
		$course->shouldReceive( 'is_item_blocked_by_password' )->with( LP_LESSON_CPT, false )->andReturn( $blocked );
		$item = Mockery::mock();
		$item->shouldReceive( 'get_item_type' )->andReturn( LP_LESSON_CPT );
		Mockery::mock( 'alias:LearnPress\Helpers\Template' )->shouldReceive( 'check_template_is_override' )->andReturn( false );
		Mockery::mock( 'alias:LP_Settings' )->shouldReceive( 'get_option' )->andReturn( $layout );
		Mockery::mock( 'alias:LP_Global' )->shouldReceive( 'course_item' )->andReturn( $item );

		$class      = new ReflectionClass( \LP_Page_Controller::class );
		$controller = $class->newInstanceWithoutConstructor();
		$method     = $class->getMethod( 'get_page_template' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( $controller ) );
	}
}
