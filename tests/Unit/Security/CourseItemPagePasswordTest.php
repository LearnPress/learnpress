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
			// password required, can edit course, layout, template.
			'password, classic layout' => array( true, false, 'classic', 'single-course.php' ),
			'password, modern layout'  => array( true, false, 'modern', 'single-course-layout.php' ),
			'password, can edit'       => array( true, true, 'classic', 'content-single-item.php' ),
			'no password or entered'   => array( false, false, 'classic', 'content-single-item.php' ),
		);
	}

	/**
	 * @dataProvider cases
	 */
	public function test_item_page_template( bool $password_required, bool $can_edit, string $layout, string $expected ): void {
		require_once LP_ABSPATH . 'inc/class-lp-page-controller.php';

		$GLOBALS['post'] = (object) array( 'ID' => self::COURSE_ID );
		Functions\when( 'get_queried_object' )->justReturn( $GLOBALS['post'] );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'setup_postdata' )->justReturn( true );
		Functions\when( 'post_password_required' )->alias(
			static fn( $post ) => $password_required && self::COURSE_ID === $post->ID
		);
		Functions\when( 'current_user_can' )->alias(
			static fn( $cap, $id = 0 ) => $can_edit && 'edit_post' === $cap && self::COURSE_ID === $id
		);
		Mockery::mock( 'alias:LearnPress\Helpers\Template' )->shouldReceive( 'check_template_is_override' )->andReturn( false );
		Mockery::mock( 'alias:LP_Settings' )->shouldReceive( 'get_option' )->andReturn( $layout );
		Mockery::mock( 'alias:LP_Global' )->shouldReceive( 'course_item' )->andReturn( (object) array( 'ID' => 20 ) );

		$class      = new ReflectionClass( \LP_Page_Controller::class );
		$controller = $class->newInstanceWithoutConstructor();
		$method     = $class->getMethod( 'get_page_template' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( $controller ) );
	}
}
