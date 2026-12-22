<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Regression: preview items and body of a course not public must not be readable via REST jwt.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RestPreviewItemParentCourseTest extends BrainMonkeyTestCase {
	private const ITEM_ID   = 20;
	private const COURSE_ID = 10;

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_REST_Jwt_Controller', false ) ) {
			eval( 'abstract class LP_REST_Jwt_Controller {}' );
		}
		foreach ( array( 'filter', 'post-type-filter', 'course-filter' ) as $name ) {
			require_once LP_ABSPATH . "inc/Filters/class-lp-{$name}.php";
		}
		$dir = LP_ABSPATH . 'inc/jwt/rest-api/version1/';
		require_once $dir . 'class-lp-rest-posts-controller.php';
		require_once $dir . 'class-lp-rest-lessons-v1-controller.php';
		require_once $dir . 'class-lp-rest-quiz-v1-controller.php';
		require_once $dir . 'class-lp-rest-questions-v1-controller.php';
	}

	private function make_course( int $id, string $status ): object {
		return (object) array(
			'ID'           => (string) $id,
			'post_title'   => 'Secret title',
			'post_name'    => 'secret-slug',
			'post_content' => 'Secret body',
			'post_author'  => '7',
			'post_status'  => $status,
			'post_type'    => 'lp_course',
		);
	}

	/**
	 * @param string   $course_status
	 * @param bool     $can_read_course User has cap read_post on the course.
	 * @param int      $user_id
	 * @param object[] $courses Courses exist, default one course with $course_status.
	 * @param int[]    $course_ids Course ids of sections contain the item.
	 */
	private function stub_wp( string $course_status, bool $can_read_course = false, int $user_id = 0, ?array $courses = null, array $course_ids = array( self::COURSE_ID ) ): void {
		$courses = array_column( $courses ?? array( $this->make_course( self::COURSE_ID, $course_status ) ), null, 'ID' );

		// Same as LP_User::can_view_item(), flag is true with any preview item.
		$user = Mockery::mock();
		$user->shouldReceive( 'can_view_content_course' )->andReturn( (object) array( 'flag' => false ) );
		$user->shouldReceive( 'can_view_item' )->andReturn( (object) array( 'flag' => true ) );

		Functions\when( 'get_post' )->justReturn(
			(object) array(
				'ID'          => self::ITEM_ID,
				'post_status' => 'publish',
				'post_parent' => 0,
			)
		);
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'lp_rest_check_post_permissions' )->justReturn( false );
		Functions\when( 'get_post_status_object' )->alias(
			static fn( $status ) => (object) array( 'public' => 'publish' === $status )
		);
		Functions\when( 'current_user_can' )->alias(
			static fn( $cap, $id = 0 ) => $can_read_course && 'read_post' === $cap && self::COURSE_ID === $id
		);
		Functions\when( 'get_current_user_id' )->justReturn( $user_id );
		Functions\when( 'learn_press_get_user' )->justReturn( $user );
		// Quiz is preview only by hook.
		Filters\expectApplied( 'learnpress/course/item-preview' )->andReturn( true );

		Mockery::mock( 'alias:LearnPress\Models\CourseSectionItemModel' )
			->shouldReceive( 'get_courses_from_item_id' )
			->andReturn( array_map( static fn( $id ) => (object) array( 'section_course_id' => (string) $id ), $course_ids ) );

		$course_model = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course_model->shouldReceive( 'find' )->andReturn( $course_model );
		$course_model->shouldReceive( 'get_item_model' )->andReturn( (object) array( 'ID' => self::ITEM_ID ) );

		// CoursePostModel::find() query via PostDB.
		$wpdb = Mockery::mock();
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing( static fn( $id ) => $courses[ $id ] ?? null );
		$post_db       = Mockery::mock( 'alias:LearnPress\Databases\PostDB' );
		$post_db->wpdb = $wpdb;
		$post_db->shouldReceive( 'getInstance' )->andReturn( $post_db );
		$post_db->shouldReceive( 'get_query_single_row' );
		$post_db->shouldReceive( 'get_posts' )->andReturnUsing( static fn( $filter ) => $filter->ID );
	}

	public static function controllers(): array {
		return array(
			'lesson' => array( 'LP_Jwt_Lessons_V1_Controller' ),
			'quiz'   => array( 'LP_Jwt_Quiz_V1_Controller' ),
		);
	}

	public static function not_public_cases(): array {
		$cases = array();
		foreach ( self::controllers() as $type => $controller ) {
			foreach ( array( 'private', 'draft', 'pending', 'trash' ) as $status ) {
				foreach ( array( 0, 5 ) as $user_id ) {
					$cases[ "$type $status user $user_id" ] = array( $controller[0], $status, $user_id );
				}
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider not_public_cases
	 */
	public function test_check_read_permission_denies_preview_of_course_not_public( string $controller, string $status, int $user_id ): void {
		$this->stub_wp( $status, false, $user_id );
		$this->assertFalse( ( new $controller() )->check_read_permission( self::ITEM_ID ) );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_check_read_permission_allows_guest_preview_of_published_course( string $controller ): void {
		$this->stub_wp( 'publish' );
		$this->assertTrue( ( new $controller() )->check_read_permission( self::ITEM_ID ) );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_check_read_permission_allows_preview_for_user_can_read_course( string $controller ): void {
		$this->stub_wp( 'draft', true, 7 );
		$this->assertTrue( ( new $controller() )->check_read_permission( self::ITEM_ID ) );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_get_assigned_blanks_course_not_readable( string $controller ): void {
		$this->stub_wp( 'private' );
		$this->assertSame(
			array(
				'id'      => (string) self::COURSE_ID,
				'title'   => '',
				'slug'    => '',
				'content' => '',
				'author'  => '7',
			),
			( new $controller() )->get_assigned( self::ITEM_ID )['course']
		);
	}

	public function test_get_assigned_of_question_blanks_course_not_readable(): void {
		$this->stub_wp( 'draft' );
		$quiz = (object) array(
			'ID'           => 30,
			'post_title'   => '',
			'post_name'    => '',
			'post_content' => '',
			'post_author'  => '7',
		);
		Mockery::mock( 'overload:LP_Question_CURD' )->shouldReceive( 'get_quiz' )->andReturn( $quiz );
		$assigned = ( new \LP_Jwt_Questions_V1_Controller() )->get_assigned( self::ITEM_ID );
		$this->assertSame( '', $assigned['course']['content'] );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_get_assigned_keeps_course_readable( string $controller ): void {
		$this->stub_wp( 'publish' );
		$assigned = ( new $controller() )->get_assigned( self::ITEM_ID );
		$this->assertSame( 'Secret body', $assigned['course']['content'] );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_get_assigned_keeps_private_course_for_user_can_read( string $controller ): void {
		$this->stub_wp( 'private', true, 7 );
		$assigned = ( new $controller() )->get_assigned( self::ITEM_ID );
		$this->assertSame( 'secret-slug', $assigned['course']['slug'] );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_item_of_many_courses_uses_course_readable( string $controller ): void {
		$courses = array( $this->make_course( 11, 'draft' ), $this->make_course( 9, 'publish' ) );
		$this->stub_wp( '', false, 0, $courses, array( 11, 9 ) );
		$instance = new $controller();
		$this->assertTrue( $instance->check_read_permission( self::ITEM_ID ) );
		$this->assertSame( '9', $instance->get_assigned( self::ITEM_ID )['course']['id'] );
	}

	/**
	 * @dataProvider controllers
	 */
	public function test_item_of_course_deleted_is_denied( string $controller ): void {
		$this->stub_wp( '', false, 0, array() );
		$instance = new $controller();
		$this->assertFalse( $instance->check_read_permission( self::ITEM_ID ) );
		$this->assertSame( array(), $instance->get_assigned( self::ITEM_ID ) );
	}
}
