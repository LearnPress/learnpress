<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Course;

use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Course changes status without user (WP-Cron) must sync status to table learnpress_courses.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CoursePostTypeSyncStatusTest extends BrainMonkeyTestCase {

	private function load_post_type_with_stubs(): \LP_Course_Post_Type {
		defined( 'LP_COURSE_CPT' ) || define( 'LP_COURSE_CPT', 'lp_course' );

		eval(
			'class LP_Abstract_Post_Type {
				public static $can_save = false;
				public function __construct() {}
				public function check_post( int $post_id = 0 ): bool {
					return self::$can_save;
				}
			}
			class LP_Background_Single_Course {
				public static $cleaned = 0;
				public static function clean_cache_courses() {
					++self::$cleaned;
				}
			}'
		);

		require_once dirname( __DIR__, 3 ) . '/inc/custom-post-types/course.php';

		return \LP_Course_Post_Type::instance();
	}

	private function make_post( string $type ): object {
		return (object) array(
			'ID'        => 7,
			'post_type' => $type,
		);
	}

	/**
	 * @dataProvider data_status_changed
	 */
	public function test_sync_status_without_save_post_saves_status( string $new_status, string $old_status ): void {
		$course_model              = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course_model->post_status = $old_status;
		$course_model->shouldReceive( 'find' )->once()->with( 7 )->andReturn( $course_model );
		$course_model->shouldReceive( 'save' )->once()->with( true );

		$post_type = $this->load_post_type_with_stubs();
		$this->assertNotFalse( has_action( 'transition_post_status', array( $post_type, 'sync_status_without_save_post' ) ) );

		$post_type->sync_status_without_save_post( $new_status, $old_status, $this->make_post( 'lp_course' ) );

		$this->assertSame( $new_status, $course_model->post_status );
		$this->assertSame( 1, \LP_Background_Single_Course::$cleaned );
	}

	public function data_status_changed(): array {
		return array(
			'scheduled course is published' => array( 'publish', 'future' ),
			'course is unpublished'         => array( 'draft', 'publish' ),
		);
	}

	/**
	 * @dataProvider data_skipped
	 */
	public function test_sync_status_without_save_post_skips( string $new_status, string $old_status, string $type, bool $can_save ): void {
		$course_model = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course_model->shouldNotReceive( 'find' );

		$post_type                         = $this->load_post_type_with_stubs();
		\LP_Abstract_Post_Type::$can_save = $can_save;
		$post_type->sync_status_without_save_post( $new_status, $old_status, $this->make_post( $type ) );

		$this->assertSame( 0, \LP_Background_Single_Course::$cleaned );
	}

	public function data_skipped(): array {
		return array(
			'other post type'         => array( 'publish', 'future', 'post', false ),
			'same status'             => array( 'publish', 'publish', 'lp_course', false ),
			'new course'              => array( 'publish', 'new', 'lp_course', false ),
			'auto draft'              => array( 'draft', 'auto-draft', 'lp_course', false ),
			'save_post() will handle' => array( 'publish', 'future', 'lp_course', true ),
		);
	}
}
