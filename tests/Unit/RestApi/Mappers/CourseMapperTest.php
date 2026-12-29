<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi\Mappers;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\UserModel;
use LearnPress\RestApi\Mappers\CourseMapper;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseMapper.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseMapperTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'lp_course_level' )->justReturn( array( 'all' => 'All levels', 'beginner' => 'Beginner' ) );

		Functions\when( 'get_avatar_url' )->justReturn( 'http://example.test/avatar.png' );
		Functions\when( 'get_post_meta' )->justReturn( '30 minute' );
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);

		Functions\when( 'learn_press_format_price' )->alias(
			static function ( $price ) {
				return '&#36;' . number_format( (float) $price, 2 );
			}
		);
	}

	/**
	 * Build a CourseModel mock with sensible defaults; override per test.
	 *
	 * @param array $overrides method => return value
	 * @param bool $is_blocked course needs a password the caller has not supplied
	 */
	private function make_course( array $overrides = array(), bool $is_blocked = false ): CourseModel {
		$defaults = array(
			'get_id'                => 101,
			'get_title'             => 'PHP Basics',
			'get_status'            => 'publish',
			'get_permalink'         => 'http://example.test/courses/php-basics',
			'get_image_url'         => 'http://example.test/image.png',
			'get_short_description' => 'Short excerpt',
			'get_description'       => 'Full description',
			'get_price'             => 49.0,
			'get_regular_price'     => 59.0,
			'get_sale_price'        => 49.0,
			'has_sale_price'        => true,
			'is_free'               => false,
			'get_duration'          => '10 hours',
			'count_students'        => 120,
			'count_items'           => 8,
			'get_categories'        => array( (object) array( 'term_id' => 5, 'name' => 'Programming', 'slug' => 'programming' ) ),
			'get_tags'              => array( (object) array( 'term_id' => 9, 'name' => 'PHP', 'slug' => 'php' ) ),
			'get_author_model'      => null,
			'get_section_items'     => array(),
			'get_meta_value_by_key' => '',
		);

		$course = Mockery::mock( CourseModel::class );
		foreach ( array_merge( $defaults, $overrides ) as $method => $return ) {
			if ( 'get_meta_value_by_key' === $method && is_array( $return ) ) {
				$course->shouldReceive( $method )->andReturnUsing(
					static function ( $key, $default = '' ) use ( $return ) {
						return $return[ $key ] ?? $default;
					}
				);
			} elseif ( 'get_meta_value_by_key' === $method ) {
				$course->shouldReceive( $method )->andReturn( $return );
			} else {
				$course->shouldReceive( $method )->withNoArgs()->andReturn( $return );
			}
		}
		$course->shouldReceive( 'is_item_blocked_by_password' )->with( LP_COURSE_CPT, false )->andReturn( $is_blocked );
		$course->post_name = 'php-basics';

		return $course;
	}

	private function make_user( int $id = 42 ): UserModel {
		$user = Mockery::mock( UserModel::class );
		$user->shouldReceive( 'get_id' )->andReturn( $id );
		$user->shouldReceive( 'get_display_name' )->andReturn( 'Test User' );

		return $user;
	}

	public function test_summary_contains_all_fields(): void {
		$author = Mockery::mock( UserModel::class );
		$author->shouldReceive( 'get_id' )->andReturn( 7 );
		$author->shouldReceive( 'get_display_name' )->andReturn( 'Instructor Name' );
		$author->shouldReceive( 'get_avatar_url' )->andReturn( 'http://example.test/avatar.png' );

		$course = $this->make_course(
			array(
				'get_author_model'      => $author,
				'get_meta_value_by_key' => array(
					CoursePostModel::META_KEY_LEVEL    => 'beginner',
					CoursePostModel::META_KEY_DURATION => '10 hour',
				),
			)
		);

		$summary = CourseMapper::summary( $course );

		$this->assertSame( 101, $summary['id'] );
		$this->assertSame( 'PHP Basics', $summary['title'] );
		$this->assertSame( 'php-basics', $summary['slug'] );
		$this->assertArrayNotHasKey( 'status', $summary ); // always publish in v2, so not returned
		$this->assertSame( 'http://example.test/courses/php-basics', $summary['permalink'] );
		$this->assertSame( 'http://example.test/image.png', $summary['image'] );
		$this->assertSame( 'Short excerpt', $summary['excerpt'] );
		$this->assertSame( '$49.00', $summary['price'] );
		$this->assertSame( '$59.00', $summary['regular_price'] );
		$this->assertSame( '$49.00', $summary['sale_price'] );
		$this->assertFalse( $summary['is_free'] );
		$this->assertSame( '10 Hours', $summary['duration'] );
		$this->assertSame( 'Beginner', $summary['level'] );
		$this->assertSame( 120, $summary['count_students'] );
		$this->assertSame( 8, $summary['count_items'] );
		$this->assertSame( 7, $summary['instructor']['id'] );
		$this->assertSame( 'Instructor Name', $summary['instructor']['display_name'] );
		$this->assertSame( 'http://example.test/avatar.png', $summary['instructor']['avatar'] );
		$this->assertSame(
			array( array( 'term_id' => 5, 'name' => 'Programming', 'slug' => 'programming' ) ),
			$summary['categories']
		);
		$this->assertSame(
			array( array( 'term_id' => 9, 'name' => 'PHP', 'slug' => 'php' ) ),
			$summary['tags']
		);
	}

	public function test_summary_applies_filter_with_data_and_course(): void {
		$course = $this->make_course();

		Filters\expectApplied( 'learn-press/rest-v2/course/summary' )
			->once()
			->with( Mockery::type( 'array' ), $course )
			->andReturnUsing(
				static function ( array $data ) {
					$data['extra'] = 'added';

					return $data;
				}
			);

		$summary = CourseMapper::summary( $course );

		$this->assertSame( 101, $summary['id'] );
		$this->assertSame( 'added', $summary['extra'] );
	}

	public function test_summary_keeps_original_data_when_filter_returns_non_array(): void {
		$course = $this->make_course();

		Filters\expectApplied( 'learn-press/rest-v2/course/summary' )->once()->andReturn( null );

		$summary = CourseMapper::summary( $course );

		$this->assertSame( 101, $summary['id'] );
		$this->assertSame( 'PHP Basics', $summary['title'] );
	}

	public function test_detail_adds_meta_curriculum_and_user_course(): void {
		$section        = new \stdClass();
		$section->id    = 1;
		$section->items = array(
			(object) array(
				'id'       => 201,
				'type'     => 'lp_lesson',
				'title'    => 'Intro',
				'preview'  => true,
			),
		);

		$course = $this->make_course(
			array(
				'get_section_items'     => array( $section ),
				'get_meta_value_by_key' => array(
					CoursePostModel::META_KEY_REQUIREMENTS => array( 'req1' ),
					CoursePostModel::META_KEY_TARGET       => array( 'target1' ),
					CoursePostModel::META_KEY_FEATURES     => array( 'feat1' ),
					CoursePostModel::META_KEY_FAQS         => array( array( 'q' => 'Q1' ) ),
				),
			)
		);

		$detail = CourseMapper::detail( $course, null );

		$this->assertSame( 'Full description', $detail['description'] );
		$this->assertSame( array( 'req1' ), $detail['requirements'] );
		$this->assertSame( array( 'target1' ), $detail['target_audiences'] );
		$this->assertSame( array( 'feat1' ), $detail['key_features'] );
		$this->assertSame( array( array( 'q' => 'Q1' ) ), $detail['faqs'] );

		// Curriculum: sections with items but no item content.
		$this->assertCount( 1, $detail['curriculum']['sections'] );
		$section_out = $detail['curriculum']['sections'][0];
		$this->assertSame( 1, $section_out['id'] );
		$item_out = $section_out['items'][0];
		$this->assertSame( 201, $item_out['id'] );
		$this->assertSame( 'lp_lesson', $item_out['type'] );
		$this->assertSame( 'Intro', $item_out['title'] );
		$this->assertTrue( $item_out['preview'] );
		$this->assertSame( '30 Minutes', $item_out['duration'] );
		$this->assertArrayNotHasKey( 'content', $item_out );
		$this->assertSame( 8, $detail['curriculum']['items_count'] );

		// Guest → user_course null.
		$this->assertNull( $detail['user_course'] );
	}

	/**
	 * Regression: GET /lp/v2/course/{id} returned meta and curriculum of a password-protected course.
	 */
	public function test_detail_hides_content_of_password_protected_course(): void {
		$section        = new \stdClass();
		$section->id    = 1;
		$section->items = array(
			(object) array(
				'id'    => 201,
				'type'  => 'lp_lesson',
				'title' => 'Secret lesson',
			),
		);

		$course = $this->make_course(
			array(
				// CourseModel returns empty texts itself, see CourseModelTest.
				'get_short_description' => '',
				'get_description'       => '',
				'get_section_items'     => array( $section ),
				'get_meta_value_by_key' => array(
					CoursePostModel::META_KEY_REQUIREMENTS => array( 'Secret requirement' ),
					CoursePostModel::META_KEY_TARGET       => array( 'Secret target' ),
					CoursePostModel::META_KEY_FEATURES     => array( 'Secret feature' ),
					CoursePostModel::META_KEY_FAQS         => array( array( 'q' => 'Secret faq' ) ),
				),
			),
			true
		);

		$detail = CourseMapper::detail( $course, null );

		$this->assertStringNotContainsString( 'Secret', json_encode( $detail ) );
		$this->assertSame( '', $detail['requirements'] );
		$this->assertSame( '', $detail['target_audiences'] );
		$this->assertSame( '', $detail['key_features'] );
		$this->assertSame( '', $detail['faqs'] );
		$this->assertSame(
			array(
				'sections'    => array(),
				'items_count' => 8,
			),
			$detail['curriculum']
		);
		$this->assertSame( 'PHP Basics', $detail['title'] );
	}

	public function test_user_course_is_null_for_guest(): void {
		$course = $this->make_course();

		$this->assertNull( CourseMapper::user_course( $course, null ) );
	}

	public function test_user_course_empty_object_when_no_record(): void {
		$user_course_static = Mockery::mock( 'overload:LearnPress\Models\UserItems\UserCourseModel' );
		$user_course_static->shouldReceive( 'find' )->andReturn( false );

		$course = $this->make_course();
		$course->shouldReceive( 'can_enroll' )->andReturn( true );
		$course->shouldReceive( 'can_purchase' )->andReturn( true );

		$result = CourseMapper::user_course( $course, $this->make_user() );

		$this->assertSame( '', $result['status'] );
		$this->assertSame( '', $result['graduation'] );
		$this->assertFalse( $result['enrolled'] );
		$this->assertFalse( $result['finished'] );
		$this->assertTrue( $result['can_enroll'] );
		$this->assertTrue( $result['can_purchase'] );
		$this->assertNull( $result['progress'] );
	}

	public function test_can_enroll_wp_error_becomes_false(): void {
		$user_course_static = Mockery::mock( 'overload:LearnPress\Models\UserItems\UserCourseModel' );
		$user_course_static->shouldReceive( 'find' )->andReturn( false );

		$course = $this->make_course();
		// can_enroll/can_purchase return WP_Error objects — must NOT be cast to true.
		$course->shouldReceive( 'can_enroll' )->andReturn( new \WP_Error( 'x', 'no' ) );
		$course->shouldReceive( 'can_purchase' )->andReturn( new \WP_Error( 'y', 'no' ) );

		$result = CourseMapper::user_course( $course, $this->make_user() );

		$this->assertFalse( $result['can_enroll'] );
		$this->assertFalse( $result['can_purchase'] );
	}

	public function test_user_course_with_enrolled_record_includes_progress(): void {
		$user_course_mock = Mockery::mock( 'overload:LearnPress\Models\UserItems\UserCourseModel' );
		$user_course_mock->shouldReceive( 'find' )->andReturn( $user_course_mock );
		$user_course_mock->shouldReceive( 'get_graduation' )->andReturn( 'passed' );
		$user_course_mock->shouldReceive( 'has_enrolled' )->andReturn( true );
		$user_course_mock->shouldReceive( 'has_finished' )->andReturn( false );
		$user_course_mock->shouldReceive( 'calculate_course_results' )->andReturn(
			array(
				'result'          => 66.6,
				'completed_items' => 4,
				'count_items'     => 6,
			)
		);
		$user_course_mock->status = 'enrolled';

		$course = $this->make_course();
		$course->shouldReceive( 'can_enroll' )->andReturn( new \WP_Error( 'x', 'already enrolled' ) );
		$course->shouldReceive( 'can_purchase' )->andReturn( false );

		$result = CourseMapper::user_course( $course, $this->make_user() );

		$this->assertSame( 'enrolled', $result['status'] );
		$this->assertSame( 'passed', $result['graduation'] );
		$this->assertTrue( $result['enrolled'] );
		$this->assertFalse( $result['finished'] );
		$this->assertFalse( $result['can_enroll'] );
		$this->assertFalse( $result['can_purchase'] );
		$this->assertSame( 66.6, $result['progress']['percent'] );
		$this->assertSame( 4, $result['progress']['completed_items'] );
		$this->assertSame( 6, $result['progress']['count_items'] );
	}
}
