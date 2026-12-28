<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\UserModel;
use LearnPress\TemplateHooks\Course\CourseMaterialTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use WP_Error;

/**
 * Regression: user who can not read a course (not public, password required) must not enroll it or get its materials.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class PrivateCourseAccessTest extends BrainMonkeyTestCase {
	private const COURSE_ID = 12;
	private const AUTHOR_ID = 7;
	private const USER_ID   = 5;

	private function make_course( string $status, string $no_enroll = 'no' ): CourseModel {
		$course            = new CourseModel(
			array(
				'ID'          => self::COURSE_ID,
				'post_status' => $status,
				'post_author' => self::AUTHOR_ID,
			)
		);
		$course->meta_data = (object) array(
			CoursePostModel::META_KEY_NO_REQUIRED_ENROLL => $no_enroll,
			CoursePostModel::META_KEY_MAX_STUDENTS       => 0,
			CoursePostModel::META_KEY_EXTERNAL_LINK_BY_COURSE => '',
			CoursePostModel::META_KEY_REGULAR_PRICE      => '',
			CoursePostModel::META_KEY_SALE_PRICE         => '',
			CoursePostModel::META_KEY_PRICE              => 0,
		);

		return $course;
	}

	private function make_user( int $user_id ): UserModel {
		return new UserModel( array( 'ID' => $user_id ) );
	}

	/**
	 * @param int[]        $readers Users have cap read_post on the course.
	 * @param object|false $user_course
	 */
	private function stub_wp( array $readers = array(), $user_course = false, int $current_user_id = 0 ): void {
		if ( ! class_exists( 'LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}
		defined( 'ADMIN_ROLE' ) || define( 'ADMIN_ROLE', 'administrator' );
		$can = static fn( $user_id, $cap, $id = 0 ) => 'read_post' === $cap && self::COURSE_ID === $id && in_array( $user_id, $readers, true );
		Functions\when( 'user_can' )->alias( $can );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = 0 ) => $can( $current_user_id, $cap, $id ) );
		Functions\when( 'get_current_user_id' )->justReturn( $current_user_id );
		Functions\when( 'get_post_status_object' )->alias( static fn( $status ) => (object) array( 'public' => 'publish' === $status ) );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'metadata_exists' )->justReturn( false );
		Functions\when( 'maybe_unserialize' )->returnArg( 1 );
		Functions\when( 'is_serialized' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );

		Mockery::mock( 'alias:LearnPress\Models\UserItems\UserCourseModel' )
			->shouldReceive( 'find' )->andReturn( $user_course );
	}

	public static function enroll_cases(): array {
		return array(
			'private, subscriber'      => array( 'private', self::USER_ID, array(), false ),
			'private, guest'           => array( 'private', 0, array(), false ),
			'private, user can read'   => array( 'private', self::USER_ID, array( self::USER_ID ), true ),
			'draft, even who can read' => array( 'draft', self::USER_ID, array( self::USER_ID ), false ),
			'publish, subscriber'      => array( 'publish', self::USER_ID, array(), true ),
		);
	}

	/**
	 * @dataProvider enroll_cases
	 */
	public function test_can_enroll( string $status, int $user_id, array $readers, bool $expected ): void {
		$this->stub_wp( $readers );
		$result = $this->make_course( $status )->can_enroll( $user_id ? $this->make_user( $user_id ) : false );

		if ( $expected ) {
			$this->assertTrue( $result );
		} else {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'course_not_publish', $result->get_error_code() );
		}
	}

	public static function material_cases(): array {
		return array(
			// status, no enroll requirement, user id, enrolled, readers, shown, password required.
			'password, guest, no need enroll' => array( 'publish', 'yes', 0, false, array(), false, true ),
			'password, enrolled subscriber'   => array( 'publish', 'no', self::USER_ID, true, array(), false, true ),
			'password, author'                => array( 'publish', 'no', self::AUTHOR_ID, false, array(), true, true ),
			'private, enrolled subscriber'    => array( 'private', 'no', self::USER_ID, true, array(), false ),
			'private, guest, no need enroll'  => array( 'private', 'yes', 0, false, array(), false ),
			'draft, guest, no need enroll'    => array( 'draft', 'yes', 0, false, array(), false ),
			'private, enrolled, can read'     => array( 'private', 'no', self::USER_ID, true, array( self::USER_ID ), true ),
			'private, author'                 => array( 'private', 'no', self::AUTHOR_ID, false, array(), true ),
			'publish, enrolled subscriber'    => array( 'publish', 'no', self::USER_ID, true, array(), true ),
			'publish, subscriber not enroll'  => array( 'publish', 'no', self::USER_ID, false, array(), false ),
			'publish, guest, no need enroll'  => array( 'publish', 'yes', 0, false, array(), true ),
		);
	}

	/**
	 * @dataProvider material_cases
	 */
	public function test_render_material_items( string $status, string $no_enroll, int $user_id, bool $enrolled, array $readers, bool $expected, bool $password_required = false ): void {
		$user_course = false;
		if ( $enrolled ) {
			$user_course = Mockery::mock();
			$user_course->shouldReceive( 'has_enrolled_or_finished' )->andReturn( true );
		}
		$this->stub_wp( $readers, $user_course, $user_id );
		Functions\when( 'post_password_required' )->justReturn( $password_required );

		$cached = array(
			'courseModel/find/id/' . self::COURSE_ID => $this->make_course( $status, $no_enroll ),
		);
		if ( $user_id ) {
			$cached[ "userModel/find/id/{$user_id}" ] = $this->make_user( $user_id );
		} else {
			// Guest is not cached, real find() queries DB.
			Mockery::mock( 'alias:LearnPress\Models\UserModel' )->shouldReceive( 'find' )->andReturn( false );
		}
		Functions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $cached ) {
				foreach ( $cached as $name => $value ) {
					if ( substr( $key, -strlen( $name ) ) === $name ) {
						return $value;
					}
				}

				return false;
			}
		);

		Mockery::mock( 'alias:LP_Settings' )->shouldReceive( 'get_option' )->andReturn( -1 );
		$material_db = Mockery::mock( 'alias:LP_Material_Files_DB' );
		$material_db->shouldReceive( 'getInstance' )->andReturn( $material_db );
		$material_db->shouldReceive( 'get_total' )->andReturn( 1 );
		// Reaching the query of files means access is allowed.
		$material_db->shouldReceive( 'get_material_by_item_id' )->times( $expected ? 1 : 0 )->andReturn( array() );

		$content = CourseMaterialTemplate::render_material_items(
			array(
				'item_id'   => self::COURSE_ID,
				'item_type' => LP_COURSE_CPT,
				'paged'     => 1,
				'per_page'  => -1,
			)
		);

		$this->assertSame( '', $content->content );
	}
}
