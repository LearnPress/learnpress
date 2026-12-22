<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\QuizQuestionsDB;
use LearnPress\Models\QuizPostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Regression: an instructor must not link questions of another instructor to own quiz,
 * because the response returns the answers (IDOR, lp-load-ajax=add_questions_to_quiz).
 *
 * Static lookups are replaced with Mockery alias mocks, so each test runs in a
 * separate process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class QuizAddQuestionsIdorTest extends BrainMonkeyTestCase {

	const OWN_QUIZ_ID        = 19;
	const VICTIM_QUIZ_ID     = 20;
	const OWN_QUESTION_ID    = 21;
	const VICTIM_QUESTION_ID = 22;

	/**
	 * @var Mockery\MockInterface
	 */
	private $quiz_question_alias;

	/**
	 * @var Mockery\MockInterface
	 */
	private $question_alias;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_get_current_user' )->justReturn( (object) [ 'ID' => 2 ] );
		Functions\when( 'user_can' )->alias(
			static fn( $user, $cap, $id = 0 ) => 'edit_lp_lesson' === $cap
				&& in_array( $id, [ self::OWN_QUIZ_ID, self::OWN_QUESTION_ID ], true )
		);

		$this->question_alias = Mockery::mock( 'alias:LearnPress\Models\Question\QuestionPostModel' );
		$this->question_alias->shouldReceive( 'find' )->andReturnUsing(
			static function ( $question_id ) {
				// Real PostModel permission check, on the id of question.
				$question     = Mockery::mock( 'LearnPress\Models\PostModel' )->makePartial();
				$question->ID = $question_id;

				return $question;
			}
		);

		$this->quiz_question_alias = Mockery::mock( 'overload:LearnPress\Models\Quiz\QuizQuestionModel' );
		$this->quiz_question_alias->shouldReceive( 'find' )->andReturn( false );

		$db = Mockery::mock( QuizQuestionsDB::class );
		$db->shouldReceive( 'get_last_number_order' )->andReturn( 0 );
		$instance = new \ReflectionProperty( QuizQuestionsDB::class, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $db );
	}

	public function test_add_questions_to_quiz_rejects_question_of_other_instructor(): void {
		$this->quiz_question_alias->shouldNotReceive( 'save' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'You do not have permission to edit this item.' );

		// Own question first: nothing must be saved when one question is not allowed.
		( new QuizPostModel( [ 'ID' => self::OWN_QUIZ_ID ] ) )->add_questions_to_quiz(
			[ 'question_ids' => [ self::OWN_QUESTION_ID, self::VICTIM_QUESTION_ID ] ]
		);
	}

	public function test_add_questions_to_quiz_accepts_own_question(): void {
		$this->quiz_question_alias->shouldReceive( 'save' )->once();

		$added = ( new QuizPostModel( [ 'ID' => self::OWN_QUIZ_ID ] ) )->add_questions_to_quiz(
			[ 'question_ids' => [ self::OWN_QUESTION_ID ] ]
		);

		$this->assertCount( 1, $added );
		$this->assertSame( self::OWN_QUESTION_ID, $added[0]->question_id );
	}

	public function test_create_question_and_add_checks_quiz_before_creating_question(): void {
		$this->question_alias->shouldNotReceive( 'check_type_valid' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'You do not have permission to edit this item.' );

		( new QuizPostModel( [ 'ID' => self::VICTIM_QUIZ_ID ] ) )->create_question_and_add(
			[
				'question_title' => 'Injected',
				'question_type'  => 'true_or_false',
			]
		);
	}
}
