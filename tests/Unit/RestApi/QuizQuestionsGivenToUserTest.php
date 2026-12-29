<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\RestApi;

use Brain\Monkey\Functions;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Question\QuestionPostModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserItems\UserQuizModel;
use LearnPress\Models\UserModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use LP_Jwt_Quiz_V1_Controller;
use LP_REST_Users_Controller;
use LP_User_Item_Quiz;
use Mockery;
use WP_REST_Request;

/**
 * REST API and app must use questions given to user by QuizPostModel::get_question_ids(),
 * not questions assigned to quiz (addon Random Quiz can give questions not assigned).
 *
 * Quiz 20: questions 1, 2, 3 are assigned, user is given 2, 9.
 *
 * Run in separate processes: LP classes are stubbed by eval.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class QuizQuestionsGivenToUserTest extends BrainMonkeyTestCase {
	const QUIZ_ID   = 20;
	const COURSE_ID = 10;
	const GIVEN     = [ '2', 9 ];

	/**
	 * @var array Objects returned by find(), by cache key.
	 */
	private $cache = [];
	/**
	 * @var QuizPostModel|Mockery\MockInterface
	 */
	private $quiz;

	protected function setUp(): void {
		parent::setUp();

		defined( 'LP_ITEM_COMPLETED' ) || define( 'LP_ITEM_COMPLETED', 'completed' );
		eval(
			'class WP_REST_Request implements ArrayAccess {
				private $p;
				public function __construct( array $p = [] ) { $this->p = $p; }
				public function offsetExists( $k ): bool { return isset( $this->p[ $k ] ); }
				#[ReturnTypeWillChange]
				public function offsetGet( $k ) { return $this->p[ $k ] ?? null; }
				public function offsetSet( $k, $v ): void { $this->p[ $k ] = $v; }
				public function offsetUnset( $k ): void { unset( $this->p[ $k ] ); }
			}
			class LP_Abstract_REST_Controller { public function __construct() {} }
			class LP_Question_Filter { public $ID; }
			class LP_REST_Jwt_Posts_Controller {
				public function get_parent_course_id( $id ) { return 10; }
			}
			class LP_User_Item { public function get_item_id() { return 20; } }
			class LP_User_Items_Result_DB {
				public static $result = false;
				public static function instance() { return new self(); }
				public function get_result( $id ) { return self::$result; }
			}
			class LP_Question {
				private $id;
				public static function get_question( $id ) { $q = new self(); $q->id = (int) $id; return $q; }
				public function check( $answered ) { return [ "correct" => "right" === $answered, "mark" => 1 ]; }
				public function get_mark() { return 1; }
			}'
		);

		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key ) {
				return $this->cache[ $key ] ?? false;
			}
		);
		Functions\when( 'rest_ensure_response' )->returnArg();
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$this->quiz = Mockery::mock( QuizPostModel::class );
		$this->quiz->shouldReceive( 'get_question_ids' )->andReturn( self::GIVEN )->byDefault();
		$this->quiz->shouldReceive( 'has_instant_check', 'has_show_correct_review' )->andReturn( true );
		$this->cache[ 'quizPostModel/find/' . self::QUIZ_ID ] = $this->quiz;
	}

	protected function tearDown(): void {
		parent::tearDown();
		// Mocks can not be serialized by separate process.
		$this->cache = [];
		$this->quiz  = null;
	}

	/**
	 * @dataProvider questions_check
	 */
	public function test_check_answer_only_question_given( int $question_id, bool $valid ): void {
		require_once LP_INC_PATH . 'rest-api/v1/frontend/class-lp-rest-users-controller.php';

		$user_quiz = Mockery::mock( UserQuizModel::class );
		$user_quiz->shouldReceive( 'has_started' )->andReturn( true );
		$user_quiz->shouldReceive( 'instant_check_question' )
			->times( $valid ? 1 : 0 )
			->with( $question_id, 'a' )
			->andReturn( [ 'correct' => true ] );
		$user_course = Mockery::mock( UserCourseModel::class );
		$user_course->shouldReceive( 'get_item_attend' )->andReturn( $user_quiz );
		$course = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_item_model' )->andReturn( $this->quiz );
		$course->shouldReceive( 'has_no_enroll_requirement' )->andReturn( false );
		$course->shouldReceive( 'is_item_blocked_by_password' )->andReturn( false );
		$question = Mockery::mock( QuestionPostModel::class );
		$question->shouldReceive( 'get_explanation' )->andReturn( '' );
		Functions\when( 'learn_press_get_question_options_for_js' )->justReturn( [] );

		$this->cache[ 'courseModel/find/id/' . self::COURSE_ID ]                  = $course;
		$this->cache['userModel/find/id/5']                                       = Mockery::mock( UserModel::class );
		$this->cache[ 'userCourseModel/find/5/' . self::COURSE_ID . '/lp_course' ] = $user_course;
		$this->cache[ "questionPostModel/find/{$question_id}" ]                   = $question;

		$response = ( new LP_REST_Users_Controller() )->check_answer(
			new WP_REST_Request(
				[
					'course_id'   => self::COURSE_ID,
					'item_id'     => self::QUIZ_ID,
					'question_id' => $question_id,
					'answered'    => 'a',
				]
			)
		);

		$this->assertSame( $valid ? 'success' : 'error', $response['status'] );
		$this->assertSame( $valid ? '' : 'The quiz question is invalid', $response['message'] );
	}

	public static function questions_check(): array {
		return [
			'assigned and given'     => [ 2, true ],
			'not assigned but given' => [ 9, true ],
			'assigned but not given' => [ 3, false ],
			'other question'         => [ 100, false ],
		];
	}

	/**
	 * Regression: guest got questions, answer key of draft/private/scheduled course has option no enroll requirement.
	 *
	 * @dataProvider guest_endpoints
	 */
	public function test_guest_blocked_when_course_not_public( string $endpoint ): void {
		require_once LP_INC_PATH . 'rest-api/v1/frontend/class-lp-rest-users-controller.php';
		eval(
			'class LP_Helper { public static function get_link_no_cache( $link ) { return $link; } }
			class WP_REST_Response extends ArrayObject {}'
		);
		\Patchwork\redefine( UserModel::class . '::find', static fn() => false );
		\Patchwork\redefine( UserCourseModel::class . '::find', static fn() => false );
		Functions\when( 'rest_ensure_response' )->alias( static fn( $data ) => new \WP_REST_Response( $data ) );

		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\expect( 'learn_press_rest_prepare_user_questions' )->never();
		Functions\expect( 'learn_press_get_question_options_for_js' )->never();
		$course = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_item_model' )->andReturn( $this->quiz );
		$course->shouldReceive( 'get_item_link' )->andReturn( '' );
		$course->shouldReceive( 'is_item_blocked_by_password' )->andReturn( false );
		$course->shouldReceive( 'has_no_enroll_requirement' )->andReturn( true );
		$course->shouldReceive( 'can_guest_learn' )->once()->andReturn( false );
		$this->cache[ 'courseModel/find/id/' . self::COURSE_ID ] = $course;
		$this->cache['questionPostModel/find/2']                 = Mockery::mock( QuestionPostModel::class );

		$response = ( new LP_REST_Users_Controller() )->$endpoint(
			new WP_REST_Request(
				[
					'course_id'   => self::COURSE_ID,
					'item_id'     => self::QUIZ_ID,
					'question_id' => 2,
					'answered'    => 'a',
				]
			)
		)->getArrayCopy();

		$this->assertSame( 'error', $response['status'] );
		$this->assertArrayNotHasKey( 'results', $response );
		$this->assertArrayNotHasKey( 'options', $response );
		$this->assertContains(
			$response['message'],
			[ 'You have to log in to start the quiz.', 'User not enrolled course!' ]
		);
	}

	public static function guest_endpoints(): array {
		return [
			'start-quiz'   => [ 'start_quiz' ],
			'submit-quiz'  => [ 'submit_quiz' ],
			'check-answer' => [ 'check_answer' ],
		];
	}

	/**
	 * @dataProvider attempts
	 */
	public function test_app_quiz_questions( string $status, array $result_ids, array $expected ): void {
		$results = Mockery::mock();
		$results->shouldReceive( 'get' )->andReturn( [] );
		$results->shouldReceive( 'getQuestions' )->with()->andReturn( array_fill_keys( $result_ids, [] ) );
		$results->shouldReceive( 'getQuestions' )->with( 'ids' )->andReturn( $result_ids );
		$time = Mockery::mock();
		$time->shouldReceive( 'toSql' )->andReturn( '' );
		$user_quiz = Mockery::mock();
		$user_quiz->shouldReceive( 'get_status' )->andReturn( $status );
		$user_quiz->shouldReceive( 'get_results' )->andReturn( $results );
		$user_quiz->shouldReceive( 'get_start_time' )->andReturn( $time );
		$user_quiz->shouldIgnoreMissing( [] );
		$user_quiz->shouldReceive( 'get_retaken_count' )->andReturn( 0 );

		$output = $this->get_app_quiz( $user_quiz );

		$this->assertSame( $expected, $output['question_ids'] );
		$this->assertSame( $expected, array_map( 'intval', $output['questions'] ) );
	}

	public static function attempts(): array {
		return [
			'started'                       => [ 'started', [], [ 2, 9 ] ],
			'started, question 9 is checked' => [ 'started', [ 9 ], [ 2, 9 ] ],
			'completed keeps questions did' => [ 'completed', [ 1, 9 ], [ 1, 9 ] ],
		];
	}

	public function test_app_not_attempted_shows_only_number_of_questions_user_does(): void {
		$this->quiz->shouldReceive( 'get_question_ids' )->andReturn( [ 1, 2, 3, 4, 5 ] );
		$this->quiz->shouldReceive( 'count_questions' )->andReturn( 2 );

		$this->assertSame( [ 1, 2 ], $this->get_app_quiz( false )['questions'] );
	}

	/**
	 * @param mixed $user_quiz
	 */
	private function get_app_quiz( $user_quiz ): array {
		require_once LP_INC_PATH . 'jwt/rest-api/version1/class-lp-rest-quiz-v1-controller.php';

		$user_course = Mockery::mock();
		$user_course->shouldReceive( 'get_item' )->andReturn( $user_quiz );
		$user = Mockery::mock();
		$user->shouldReceive( 'get_course_data' )->andReturn( $user_course );
		Functions\when( 'learn_press_get_current_user' )->justReturn( $user );
		Functions\when( 'lp_jwt_prepare_date_response' )->justReturn( '' );
		Functions\when( 'learn_press_get_question_support_answer_options' )->justReturn( [] );
		// Returns question ids received.
		Functions\when( 'learn_press_rest_prepare_user_questions' )->returnArg();

		$quiz = Mockery::mock();
		$quiz->shouldReceive( 'get_id' )->andReturn( self::QUIZ_ID );
		$quiz->shouldReceive( 'get_question_ids' )->never();
		$quiz->shouldReceive( 'get_duration' )->andReturn( false );
		$quiz->shouldIgnoreMissing( 0 );

		return ( new LP_Jwt_Quiz_V1_Controller() )->get_quiz_results( $quiz, true );
	}

	/**
	 * User passed: right 2/2 questions given, quiz has 3 questions assigned.
	 */
	public function test_result_completed_uses_mark_of_questions_given(): void {
		require_once LP_INC_PATH . 'user-item/class-lp-user-item-quiz.php';

		\LP_User_Items_Result_DB::$result = [
			'questions' => [
				2 => [ 'answered' => 'right' ],
				9 => [ 'answered' => 'right' ],
			],
		];
		$this->quiz->shouldReceive( 'get_mark' )->andReturn( 2 );
		$graduation = '';
		Functions\when( 'learn_press_update_user_item_field' )->alias(
			static function ( $data ) use ( &$graduation ) {
				$graduation = $data['graduation'];
			}
		);

		$result = $this->make_user_item_quiz( 'completed' )->calculate_results();

		$this->assertEquals( 100, $result['result'] );
		$this->assertSame( 'passed', $graduation );
	}

	/**
	 * Regression: teacher edits quiz later, opening the completed quiz changed passed to failed.
	 */
	public function test_result_completed_keeps_result_saved(): void {
		require_once LP_INC_PATH . 'user-item/class-lp-user-item-quiz.php';

		\LP_User_Items_Result_DB::$result = [
			'mark'      => 2,
			'user_mark' => 2,
			'result'    => 100,
			'status'    => '',
			'questions' => [
				2 => [ 'answered' => 'right' ],
				9 => [ 'answered' => 'right' ],
			],
		];
		$this->quiz->shouldReceive( 'get_mark' )->andReturn( 3 );
		Functions\expect( 'learn_press_update_user_item_field' )->never();

		$result = $this->make_user_item_quiz( 'completed' )->calculate_results();

		$this->assertSame( 2, $result['mark'] );
		$this->assertSame( 100, $result['result'] );
		$this->assertSame( 'completed', $result['status'] );
	}

	public function test_result_started_uses_questions_given(): void {
		require_once LP_INC_PATH . 'user-item/class-lp-user-item-quiz.php';

		$this->quiz->shouldReceive( 'get_mark' )->andReturn( 2 );

		$result = $this->make_user_item_quiz( 'started' )->calculate_results();

		$this->assertSame( [ 2, 9 ], array_keys( $result['questions'] ) );
		$this->assertSame( 2, $result['mark'] );
	}

	private function make_user_item_quiz( string $status ): LP_User_Item_Quiz {
		$legacy_quiz = Mockery::mock();
		$legacy_quiz->shouldReceive( 'get_question_ids' )->andReturn( [ 1, 2, 3 ] );
		$legacy_quiz->shouldReceive( 'get_mark' )->andReturn( 3 );
		$legacy_quiz->shouldReceive( 'get_id' )->andReturn( self::QUIZ_ID );
		$legacy_quiz->shouldReceive( 'get_passing_grade' )->andReturn( '80%' );
		$legacy_quiz->shouldReceive( 'get_data' )->andReturn( 80 );
		$legacy_quiz->shouldReceive( 'get_negative_marking' )->andReturn( false );
		Functions\when( 'learn_press_get_quiz' )->justReturn( $legacy_quiz );

		$item = Mockery::mock( LP_User_Item_Quiz::class )->makePartial();
		$item->shouldAllowMockingProtectedMethods();
		$item->shouldReceive( 'get_user_item_id' )->andReturn( 1 );
		$item->shouldReceive( 'get_status' )->andReturn( $status );
		$item->shouldReceive( 'get_time_interval' )->andReturn( '' );
		$item->shouldReceive( 'get_quiz' )->andReturn( $legacy_quiz );
		$item->shouldReceive( '_set_data' );

		return $item;
	}
}
