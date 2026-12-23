<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\UserItems;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\UserItemResultsDB;
use LearnPress\Filters\UserItemResultsFilter;
use LearnPress\Models\Question\QuestionPostModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Models\UserItemMeta\UserQuizMetaModel;
use LearnPress\Models\UserItemResults\UserItemResultModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserItems\UserQuizModel;
use LearnPress\Models\UserModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionProperty;
use WP_Error;

/**
 * Unit tests for UserQuizModel instant check guard, can check and history filter.
 *
 * Strategy: QuestionPostModel::find() is served from wp_cache_get, UserItemResultsDB singleton
 * is replaced by a mock, so no DB access is needed.
 */
class UserQuizModelTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// QuestionPostModel::find() builds a filter before reading cache.
		if ( ! class_exists( 'LP_Question_Filter', false ) ) {
			eval( 'class LP_Question_Filter { public $ID = 0; }' );
		}
	}

	protected function tearDown(): void {
		( new ReflectionProperty( UserItemResultsDB::class, '_instance' ) )->setValue( null, null );

		parent::tearDown();
	}

	/**
	 * Make QuestionPostModel::find( $id, true ) return a model from cache.
	 */
	private function stub_question_found(): void {
		Functions\when( 'maybe_unserialize' )->returnArg( 1 );
		Functions\when( 'is_serialized' )->justReturn( false );
		Functions\when( 'wp_cache_get' )->justReturn( new QuestionPostModel( [ 'ID' => 5 ] ) );
	}

	/**
	 * Partial mock UserQuizModel with can_check_instant_answer() returning $can_check.
	 *
	 * @param mixed $can_check
	 *
	 * @return UserQuizModel|Mockery\MockInterface
	 */
	private function make_user_quiz( $can_check, array $questions_checked = [] ) {
		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$userQuizModel->shouldReceive( 'can_check_instant_answer' )->with( 5 )->andReturn( $can_check );
		$userQuizModel->shouldReceive( 'get_checked_questions' )->andReturn( $questions_checked );

		return $userQuizModel;
	}

	// -------------------------------------------------------------------------
	// instant_check_question
	// -------------------------------------------------------------------------

	public function test_instant_check_question_throws_wp_error_message(): void {
		$this->stub_question_found();
		$userQuizModel = $this->make_user_quiz( new WP_Error( 'already_checked', 'This question is already selected' ) );
		$userQuizModel->shouldNotReceive( 'calculate_quiz_result' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'This question is already selected' );

		$userQuizModel->instant_check_question( 5, 'a' );
	}

	public function test_instant_check_question_throws_when_filter_returns_false(): void {
		$this->stub_question_found();
		$userQuizModel = $this->make_user_quiz( false );
		$userQuizModel->shouldNotReceive( 'calculate_quiz_result' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Cannot check the answer to the question.' );

		$userQuizModel->instant_check_question( 5, 'a' );
	}

	public function test_instant_check_question_returns_checked_when_allowed(): void {
		$this->stub_question_found();
		$userQuizModel = $this->make_user_quiz( true );
		$userQuizModel->shouldReceive( 'get_user_item_id' )->andReturn( 0 );
		$userQuizModel->shouldReceive( 'calculate_quiz_result' )
			->once()
			->with(
				[
					'instant_check' => 1,
					5               => 'a',
				]
			)
			->andReturn(
				[
					'questions' => [
						5 => [
							'mark'    => 2,
							'correct' => true,
						],
					],
				]
			);

		$checked = $userQuizModel->instant_check_question( 5, 'a' );

		$this->assertSame(
			[
				'answered' => 'a',
				'mark'     => 2,
				'correct'  => true,
			],
			$checked
		);
	}

	/**
	 * Result returned only has the question checking, questions not checked are dropped.
	 */
	public function test_instant_check_question_keeps_only_questions_checked(): void {
		$this->stub_question_found();
		$userQuizModel = $this->make_user_quiz( true, [ 7 ] );
		$userQuizModel->shouldReceive( 'get_user_item_id' )->andReturn( 0 );
		$userQuizModel->shouldReceive( 'calculate_quiz_result' )
			->once()
			->andReturn(
				[
					'questions' => [
						5 => [
							'answered' => 'a',
							'mark'     => 2,
							'correct'  => true,
						],
						7 => [
							'answered' => 'b',
							'mark'     => 1,
							'correct'  => true,
						],
						// Question not checked yet, must not be kept.
						9 => [ 'answered' => '' ],
					],
				]
			);

		$checked = $userQuizModel->instant_check_question( 5, 'a' );

		$this->assertSame(
			[
				'answered' => 'a',
				'mark'     => 2,
				'correct'  => true,
			],
			$checked
		);
	}

	// -------------------------------------------------------------------------
	// filter_questions_checked
	// -------------------------------------------------------------------------

	public function test_filter_questions_checked_keeps_only_questions_checked(): void {
		$userQuizModel = new UserQuizModel();

		$questions = [
			5 => [ 'answered' => 'a' ],
			7 => [ 'answered' => 'b' ],
			9 => [ 'answered' => '' ],
		];

		$this->assertSame(
			[
				5 => [ 'answered' => 'a' ],
				7 => [ 'answered' => 'b' ],
			],
			$userQuizModel->filter_questions_checked( $questions, [ '5', 7 ] )
		);
	}

	public function test_filter_questions_checked_empty_when_no_question_checked(): void {
		$userQuizModel = new UserQuizModel();

		$this->assertSame( [], $userQuizModel->filter_questions_checked( [ 5 => [ 'answered' => 'a' ] ], [] ) );
	}

	// -------------------------------------------------------------------------
	// get_history
	// -------------------------------------------------------------------------

	public function test_get_history_filters_by_user_id(): void {
		$captured = null;
		$db       = Mockery::mock( UserItemResultsDB::class );
		$db->shouldReceive( 'get_user_item_results' )
			->once()
			->andReturnUsing(
				function ( UserItemResultsFilter $filter ) use ( &$captured ) {
					$captured = $filter;

					return [];
				}
			);
		( new ReflectionProperty( UserItemResultsDB::class, '_instance' ) )->setValue( null, $db );

		$userQuizModel            = new UserQuizModel();
		$userQuizModel->user_id   = 7;
		$userQuizModel->item_id   = 20;
		$userQuizModel->item_type = LP_QUIZ_CPT;
		$userQuizModel->ref_id    = 30;
		$userQuizModel->ref_type  = LP_COURSE_CPT;

		$history = $userQuizModel->get_history( 3 );

		$this->assertSame( [], $history );
		$this->assertInstanceOf( UserItemResultsFilter::class, $captured );
		$this->assertSame( 7, $captured->user_id );
		$this->assertSame( 20, $captured->item_id );
		$this->assertSame( 30, $captured->ref_id );
		$this->assertSame( 4, $captured->limit );
	}

	// -------------------------------------------------------------------------
	// can_check_instant_answer
	// -------------------------------------------------------------------------

	/**
	 * @param bool $instant_check
	 * @param UserCourseModel|false $userCourseModel
	 * @param int[] $checked_questions
	 *
	 * @return UserQuizModel|Mockery\MockInterface
	 */
	private function make_user_quiz_to_check( bool $instant_check, $userCourseModel, array $checked_questions = [], string $status = UserQuizModel::STATUS_STARTED ) {
		$quizPostModel = Mockery::mock( QuizPostModel::class );
		$quizPostModel->shouldReceive( 'has_instant_check' )->andReturn( $instant_check );

		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$userQuizModel->shouldReceive( 'get_status' )->andReturn( $status );
		$userQuizModel->shouldReceive( 'get_quiz_post_model' )->andReturn( $quizPostModel );
		$userQuizModel->shouldReceive( 'get_user_course_model' )->andReturn( $userCourseModel );
		$userQuizModel->shouldReceive( 'get_checked_questions' )->andReturn( $checked_questions );

		return $userQuizModel;
	}

	/**
	 * @param true|WP_Error $can_impact_item
	 *
	 * @return UserCourseModel|Mockery\MockInterface
	 */
	private function make_user_course( $can_impact_item = true ) {
		$userCourseModel = Mockery::mock( UserCourseModel::class );
		$userCourseModel->shouldReceive( 'can_impact_item' )->andReturn( $can_impact_item );

		return $userCourseModel;
	}

	public function test_can_check_instant_answer_true_when_all_valid(): void {
		$userQuizModel = $this->make_user_quiz_to_check( true, $this->make_user_course(), [ 6 ] );

		$this->assertTrue( $userQuizModel->can_check_instant_answer( 5 ) );
	}

	public function test_can_check_instant_answer_error_when_instant_check_disable(): void {
		$userQuizModel = $this->make_user_quiz_to_check( false, $this->make_user_course() );

		$can_check = $userQuizModel->can_check_instant_answer( 5 );

		$this->assertInstanceOf( WP_Error::class, $can_check );
		$this->assertSame( 'instant_check_disable', $can_check->get_error_code() );
	}

	public function test_can_check_instant_answer_error_when_user_not_enrolled(): void {
		$userQuizModel = $this->make_user_quiz_to_check( true, false );

		$can_check = $userQuizModel->can_check_instant_answer( 5 );

		$this->assertInstanceOf( WP_Error::class, $can_check );
		$this->assertSame( 'not_enrolled_course', $can_check->get_error_code() );
	}

	public function test_can_check_instant_answer_error_when_course_can_not_impact_item(): void {
		// Course finished or expired.
		$error         = new WP_Error( 'course_finished', 'Course is finished' );
		$userQuizModel = $this->make_user_quiz_to_check( true, $this->make_user_course( $error ) );

		$can_check = $userQuizModel->can_check_instant_answer( 5 );

		$this->assertSame( $error, $can_check );
	}

	public function test_can_check_instant_answer_error_when_quiz_completed(): void {
		// Check on a completed attempt must not rewrite its result saved.
		$userQuizModel = $this->make_user_quiz_to_check( true, $this->make_user_course(), [], UserQuizModel::STATUS_COMPLETED );

		$can_check = $userQuizModel->can_check_instant_answer( 5 );

		$this->assertInstanceOf( WP_Error::class, $can_check );
		$this->assertSame( 'quiz_not_started', $can_check->get_error_code() );
	}

	public function test_instant_check_question_throws_when_quiz_completed(): void {
		$this->stub_question_found();
		Functions\when( '__' )->returnArg( 1 );
		$userQuizModel = $this->make_user_quiz_to_check( true, $this->make_user_course(), [], UserQuizModel::STATUS_COMPLETED );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'The quiz is not in progress.' );
		$userQuizModel->instant_check_question( 5, 'a' );
	}

	public function test_can_check_instant_answer_error_when_already_checked(): void {
		$userQuizModel = $this->make_user_quiz_to_check( true, $this->make_user_course(), [ 5 ] );

		$can_check = $userQuizModel->can_check_instant_answer( 5 );

		$this->assertInstanceOf( WP_Error::class, $can_check );
		$this->assertSame( 'already_checked', $can_check->get_error_code() );
	}

	/**
	 * Build a quiz result shaped like UserQuizModel::handle_finish() returns.
	 */
	private function make_finished_result(): array {
		$snapshot = array(
			'ID'             => 492,
			'question_type'  => 'single_choice',
			'answers_config' => array(
				array(
					'title'   => 'First option',
					'value'   => 'a',
					'is_true' => '',
				),
				array(
					'title'   => 'Third option',
					'value'   => 'c',
					'is_true' => 'yes',
				),
			),
			'meta_data'      => array( '_lp_explanation' => 'Secret' ),
		);

		$result              = array(
			'questions' => array(
				492 => array(
					'questionSnapshot' => $snapshot,
					'answered'         => '',
					'correct'          => false,
					'mark'             => 0,
				),
			),
			'mark'      => 1,
			'user_mark' => 0,
			'pass'      => 0,
		);
		$result['answered']  = $result['questions'];
		$result['results']   = $result;
		$result['attempts']  = array();

		return $result;
	}

	public function test_remove_questions_snapshot_strips_answer_key_everywhere(): void {
		$result = UserQuizModel::remove_questions_snapshot( $this->make_finished_result() );

		$json = json_encode( $result ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$this->assertStringNotContainsString( 'questionSnapshot', $json );
		$this->assertStringNotContainsString( 'is_true', $json );
		$this->assertStringNotContainsString( 'answers_config', $json );
		$this->assertStringNotContainsString( 'Secret', $json );
	}

	public function test_remove_questions_snapshot_keeps_summary_and_verdict(): void {
		$result = UserQuizModel::remove_questions_snapshot( $this->make_finished_result() );

		$this->assertSame( 1, $result['mark'] );
		$this->assertSame( 0, $result['pass'] );
		$this->assertSame(
			array(
				'answered' => '',
				'correct'  => false,
				'mark'     => 0,
			),
			$result['questions'][492]
		);
		$this->assertSame( $result['questions'], $result['answered'] );
		$this->assertSame( $result['questions'], $result['results']['questions'] );
	}

	public function test_remove_questions_snapshot_handles_object_and_empty(): void {
		$question                   = new \stdClass();
		$question->questionSnapshot = array( 'answers_config' => array() );
		$question->answered         = 'a';

		$result = UserQuizModel::remove_questions_snapshot( array( 'questions' => array( 5 => $question ) ) );
		$this->assertFalse( isset( $result['questions'][5]->questionSnapshot ) );
		$this->assertSame( 'a', $result['questions'][5]->answered );

		$this->assertSame( array( 'pass' => 1 ), UserQuizModel::remove_questions_snapshot( array( 'pass' => 1 ) ) );
	}

	/**
	 * extra_data is stored as JSON: encode via wp_json_encode, decode via LP_Helper::json_decode.
	 */
	private function stub_extra_data_json(): void {
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	public function test_get_retaken_count_reads_extra_data_first(): void {
		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$this->stub_extra_data_json();
		$userQuizModel->set_extra_data( [ UserQuizMetaModel::KEY_RETAKEN_COUNT => 3 ] );
		$userQuizModel->shouldNotReceive( 'get_meta_value_from_key' );

		$this->assertSame( 3, $userQuizModel->get_retaken_count() );
	}

	public function test_get_retaken_count_extra_data_zero_wins_over_meta(): void {
		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$this->stub_extra_data_json();
		$userQuizModel->set_extra_data( [ UserQuizMetaModel::KEY_RETAKEN_COUNT => 0 ] );
		$userQuizModel->shouldNotReceive( 'get_meta_value_from_key' );

		$this->assertSame( 0, $userQuizModel->get_retaken_count() );
	}

	public function test_get_retaken_count_falls_back_to_meta_when_key_missing_in_extra_data(): void {
		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$this->stub_extra_data_json();
		$userQuizModel->set_extra_data( [ 'other_key' => 'x' ] );
		$userQuizModel->shouldReceive( 'get_meta_value_from_key' )
			->with( UserQuizMetaModel::KEY_RETAKEN_COUNT, 0 )
			->andReturn( '2' );

		$this->assertSame( 2, $userQuizModel->get_retaken_count() );
	}

	public function test_get_retaken_count_falls_back_to_meta_when_extra_data_null(): void {
		$userQuizModel             = Mockery::mock( UserQuizModel::class )->makePartial();
		$userQuizModel->extra_data = null;
		$userQuizModel->shouldReceive( 'get_meta_value_from_key' )
			->with( UserQuizMetaModel::KEY_RETAKEN_COUNT, 0 )
			->andReturn( 0 );

		$this->assertSame( 0, $userQuizModel->get_retaken_count() );
	}

	public function test_set_retaken_count_stores_meta_and_extra_data_keeping_other_keys(): void {
		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$this->stub_extra_data_json();
		$userQuizModel->set_extra_data( [ 'other_key' => 'x' ] );
		$userQuizModel->shouldReceive( 'set_meta_value_for_key' )
			->once()
			->with( UserQuizMetaModel::KEY_RETAKEN_COUNT, 4 );

		$userQuizModel->set_retaken_count( 4 );

		$this->assertSame(
			[
				'other_key'                         => 'x',
				UserQuizMetaModel::KEY_RETAKEN_COUNT => 4,
			],
			$userQuizModel->get_extra_data()
		);
	}

	// -------------------------------------------------------------------------
	// get_result
	// -------------------------------------------------------------------------

	/**
	 * Get result of a user quiz whose row in user_item_results has $result_json.
	 *
	 * @param string|null $result_json
	 */
	private function get_result_of_saved( $result_json ): array {
		// get_result() decodes via LP_Helper::json_decode().
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}

		$userItemResultModel = ( new UserItemResultModel() )->map_to_object( [ 'result' => $result_json ] );
		// Constructor of UserItemModel also finds the user.
		Functions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $userItemResultModel ) {
				return 0 === strpos( $key, 'userItemResultModel/' ) ? $userItemResultModel : new UserModel();
			}
		);

		$userQuizModel = Mockery::mock( UserQuizModel::class )->makePartial();
		$userQuizModel->shouldReceive( 'get_user_item_id' )->andReturn( 9 );

		return $userQuizModel->get_result();
	}

	public function test_get_result_has_all_keys_when_quiz_just_started(): void {
		$result = $this->get_result_of_saved( null );

		$this->assertSame( 0, $result['result'] );
		$this->assertSame( [], $result['questions'] );
	}

	public function test_get_result_keeps_instant_check_questions_and_fills_missing_keys(): void {
		$result = $this->get_result_of_saved( '{"questions":{"5":{"answered":"a"}}}' );

		$this->assertSame( [ 5 => [ 'answered' => 'a' ] ], $result['questions'] );
		$this->assertSame( 0, $result['result'] );
	}

	public function test_get_result_returns_saved_values_when_completed(): void {
		$result = $this->get_result_of_saved( '{"result":80,"pass":1}' );

		$this->assertSame( 80, $result['result'] );
		$this->assertSame( 1, $result['pass'] );
	}
}
