<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\Databases\QuizQuestionsDB;
use LearnPress\Models\QuizPostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use ReflectionProperty;

/**
 * Unit tests for QuizPostModel option getters.
 *
 * Strategy: pre-populate $meta_data so getters read meta without DB / get_post_meta.
 */
class QuizPostModelTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// Legacy class, not autoloaded. Used by PostModel::get_meta_value_by_key().
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}
	}

	/**
	 * Build a QuizPostModel with meta_data pre-populated.
	 *
	 * @param array $meta key → value pairs written to meta_data.
	 */
	private function make_quiz( array $meta = [] ): QuizPostModel {
		Functions\when( 'maybe_unserialize' )->returnArg( 1 );
		Functions\when( 'is_serialized' )->justReturn( false );

		$quiz            = new QuizPostModel( [ 'ID' => 10 ] );
		$quiz->meta_data = (object) $meta;

		return $quiz;
	}

	/**
	 * Build a QuizPostModel without meta, get_post_meta returns $value.
	 *
	 * @param mixed $value value returned by get_post_meta.
	 */
	private function make_quiz_no_meta( $value ): QuizPostModel {
		Functions\when( 'maybe_unserialize' )->returnArg( 1 );
		Functions\when( 'is_serialized' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( $value );

		return new QuizPostModel( [ 'ID' => 10 ] );
	}

	// -------------------------------------------------------------------------
	// get_pagination
	// -------------------------------------------------------------------------

	public function test_get_pagination_returns_meta_value(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_PAGINATION => '5' ] );

		$this->assertSame( 5, $quiz->get_pagination() );
	}

	public function test_get_pagination_zero_shows_all_on_one_page(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_PAGINATION => '0' ] );

		$this->assertSame( 0, $quiz->get_pagination() );
	}

	public function test_get_pagination_zero_from_post_meta_shows_all_on_one_page(): void {
		$quiz = $this->make_quiz_no_meta( '0' );

		$this->assertSame( 0, $quiz->get_pagination() );
	}

	public function test_get_pagination_number_from_post_meta(): void {
		$quiz = $this->make_quiz_no_meta( '3' );

		$this->assertSame( 3, $quiz->get_pagination() );
	}

	public function test_get_pagination_negative_becomes_absolute_value(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_PAGINATION => '-3' ] );

		$this->assertSame( 3, $quiz->get_pagination() );
	}

	public function test_get_pagination_invalid_string_becomes_zero(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_PAGINATION => 'abc' ] );

		$this->assertSame( 0, $quiz->get_pagination() );
	}

	public function test_get_pagination_default_one_when_meta_missing(): void {
		$quiz = $this->make_quiz_no_meta( '' );

		$this->assertSame( 1, $quiz->get_pagination() );
	}

	// -------------------------------------------------------------------------
	// has_review
	// -------------------------------------------------------------------------

	public function test_has_review_true_when_yes(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_REVIEW => 'yes' ] );

		$this->assertTrue( $quiz->has_review() );
	}

	public function test_has_review_false_when_no(): void {
		$quiz = $this->make_quiz( [ QuizPostModel::META_KEY_REVIEW => 'no' ] );

		$this->assertFalse( $quiz->has_review() );
	}

	public function test_has_review_default_yes_when_meta_missing(): void {
		$quiz = $this->make_quiz_no_meta( '' );

		$this->assertTrue( $quiz->has_review() );
	}

	// -------------------------------------------------------------------------
	// get_question_ids_assigned
	// -------------------------------------------------------------------------

	public function test_get_question_ids_assigned_is_not_changed_by_filter(): void {
		$wpdb = Mockery::mock();
		$wpdb->shouldReceive( 'get_col' )->andReturn( [ '1', '2', '3' ] );
		$db = Mockery::mock( QuizQuestionsDB::class );
		$db->shouldReceive( 'get_quiz_questions' )->andReturn( 'SQL' );
		$db->wpdb = $wpdb;
		$instance = new ReflectionProperty( QuizQuestionsDB::class, '_instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, $db );

		// Ex: addon Random Quiz limits questions.
		Filters\expectApplied( 'learn-press/quiz/question-ids' )->once()->andReturn( [ '3' ] );

		$quiz = $this->make_quiz();

		try {
			$this->assertSame( [ '3' ], $quiz->get_question_ids() );
			$this->assertSame( [ '1', '2', '3' ], $quiz->get_question_ids_assigned() );
		} finally {
			$instance->setValue( null, null );
		}
	}
}
