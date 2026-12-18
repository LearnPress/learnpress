<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\Question;

use Brain\Monkey\Functions;
use LearnPress\Models\Question\QuestionAnswerConfigModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Tests for QuestionAnswerConfigModel.
 */
class QuestionAnswerConfigModelTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// get_answers() decodes via LP_Helper::json_decode().
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	public function test_get_answer_by_key_returns_value_or_default(): void {
		$model = new QuestionAnswerConfigModel();
		$this->assertNull( $model->get_answer_by_key( 'a' ) );

		$model->answers = 'not-json';
		$this->assertSame( 'def', $model->get_answer_by_key( 'a', 'def' ) );

		$model->set_answer_by_key_value( 'a', array( 'title' => 'A' ) );
		$model->set_answer_by_key_value( 'zero', 0 );
		$this->assertSame( array( 'title' => 'A' ), $model->get_answer_by_key( 'a' ) );
		$this->assertSame( 0, $model->get_answer_by_key( 'zero', 5 ) );
		$this->assertSame( 'def', $model->get_answer_by_key( 'missing', 'def' ) );
	}
}
