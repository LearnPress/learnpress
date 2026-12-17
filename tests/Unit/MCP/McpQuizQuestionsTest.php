<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\MCP;

use Brain\Monkey\Functions;
use LearnPress\MCP\Domain\QuestionTools;
use LearnPress\MCP\Domain\QuizTools;
use LearnPress\Models\Question\QuestionPostModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionMethod;

/**
 * MCP tools edit quiz must use all questions assigned.
 * Filter of addon (ex: Random Quiz) can limit, shuffle get_question_ids(), get_mark().
 */
class McpQuizQuestionsTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// Legacy classes, not autoloaded. Used by QuestionPostModel::find().
		require_once LP_INC_PATH . 'Filters/class-lp-filter.php';
		require_once LP_INC_PATH . 'Filters/class-lp-post-type-filter.php';
		require_once LP_INC_PATH . 'Filters/class-lp-question-filter.php';
	}

	/**
	 * Quiz has questions 1, 2, 3, 4, filter only returns question 3.
	 *
	 * @return QuizPostModel|Mockery\MockInterface
	 */
	private function make_quiz_limited_by_filter() {
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);

		$quiz = Mockery::mock( QuizPostModel::class )->shouldIgnoreMissing();
		$quiz->shouldReceive( 'get_id' )->andReturn( 10 );
		$quiz->shouldReceive( 'get_question_ids_assigned' )->andReturn( [ '1', '2', '3', '4' ] );
		$quiz->shouldReceive( 'get_question_ids' )->andReturn( [ '3' ] );
		$quiz->shouldReceive( 'get_mark' )->andReturn( 2.0 );

		return $quiz;
	}

	/**
	 * @dataProvider positions
	 */
	public function test_reorder_question_saves_position_of_all_questions( int $position, array $expected ): void {
		$quiz = $this->make_quiz_limited_by_filter();
		$quiz->shouldReceive( 'update_question_position' )->once()->with( [ 'question_ids' => $expected ] );

		$method = new ReflectionMethod( QuestionTools::class, 'reorder_question' );
		$method->setAccessible( true );
		$method->invoke( null, $quiz, 4, $position );
	}

	public static function positions(): array {
		return [
			'first'           => [ 1, [ 4, 1, 2, 3 ] ],
			'middle'          => [ 2, [ 1, 4, 2, 3 ] ],
			'0 is append'     => [ 0, [ 1, 2, 3, 4 ] ],
			'more than total' => [ 99, [ 1, 2, 3, 4 ] ],
		];
	}

	public function test_current_order_is_position_in_all_questions(): void {
		$method = new ReflectionMethod( QuestionTools::class, 'current_order' );
		$method->setAccessible( true );
		$quiz = $this->make_quiz_limited_by_filter();

		$this->assertSame( 3, $method->invoke( null, $quiz, 3 ) );
		$this->assertSame( 0, $method->invoke( null, $quiz, 99 ) );
	}

	/**
	 * @dataProvider permissions
	 */
	public function test_quiz_details_mark_matches_questions_returned( bool $can_edit, array $ids, float $mark ): void {
		$quiz = $this->make_quiz_limited_by_filter();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( $can_edit );
		Functions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $quiz ) {
				if ( false !== strpos( $key, 'quizPostModel/find/10' ) ) {
					return $quiz;
				}

				// Each question has mark 2.
				$id       = (int) substr( $key, strrpos( $key, '/' ) + 1 );
				$question = Mockery::mock( QuestionPostModel::class )->shouldIgnoreMissing();
				$question->shouldReceive( 'get_id' )->andReturn( $id );
				$question->shouldReceive( 'get_mark' )->andReturn( 2.0 );
				$question->shouldReceive( 'get_answer_option' )->andReturn( [] );

				return $question;
			}
		);

		$details = QuizTools::get_quiz_details( [ 'quiz_id' => 10 ] );

		$this->assertIsArray( $details );
		$this->assertSame( $ids, array_column( $details['quiz']['questions'], 'question_id' ) );
		$this->assertSame( $mark, $details['quiz']['mark'] );
	}

	public static function permissions(): array {
		return [
			'can edit quiz gets all questions' => [ true, [ 1, 2, 3, 4 ], 8.0 ],
			'others get questions of filter'   => [ false, [ 3 ], 2.0 ],
		];
	}
}
