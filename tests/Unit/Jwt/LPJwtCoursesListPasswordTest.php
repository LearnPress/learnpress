<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Jwt;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Regression: public list courses v1 returned excerpt and settings (requirements, FAQs...) of courses have password.
 *
 * Run in separate processes: LP classes are stubbed by eval.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class LPJwtCoursesListPasswordTest extends BrainMonkeyTestCase {

	/**
	 * @dataProvider data_password
	 */
	public function test_list_hides_content_of_course_has_password( string $post_password, bool $visible ): void {
		eval( 'class LP_REST_Jwt_Posts_Controller {}' );
		Functions\when( 'get_permalink' )->justReturn( '' );
		Functions\when( 'learn_press_format_price' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( $post_password );

		$course = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course->shouldReceive( 'find' )->andReturn( $course );
		$course->shouldReceive( 'get_title', 'get_image_url', 'get_meta_value_by_key' )->andReturn( '' );
		$course->shouldReceive( 'get_author_model', 'has_sale_price' )->andReturn( false );
		$course->shouldReceive( 'get_categories' )->andReturn( [] );
		$course->shouldReceive( 'get_price', 'get_regular_price', 'get_sale_price', 'count_students' )->andReturn( 0 );

		require_once LP_INC_PATH . 'jwt/rest-api/version1/class-lp-rest-courses-v1-controller.php';
		$controller = Mockery::mock( 'LP_Jwt_Courses_V1_Controller' )->makePartial();
		$controller->shouldReceive( 'get_course_meta' )->andReturn( [ '_lp_faqs' => 'Secret faq' ] );
		$controller->shouldReceive( 'render_course_price' )->andReturn( '' );
		$controller->shouldReceive( 'get_course_rating' )->andReturn( false );

		$row  = (object) [
			'ID'           => 15,
			'post_name'    => 'course',
			'post_excerpt' => 'Secret excerpt',
		];
		$item = $controller->prepare_struct_courses_response( [ $row ], [] )[0];

		$this->assertSame( ! $visible, $item->password_required );
		$this->assertSame( $visible ? 'Secret excerpt' : '', $item->excerpt );
		$this->assertEquals( (object) ( $visible ? [ '_lp_faqs' => 'Secret faq' ] : [] ), $item->meta_data );
	}

	public static function data_password(): array {
		return [
			'has password' => [ 'pass', false ],
			'no password'  => [ '', true ],
		];
	}
}
