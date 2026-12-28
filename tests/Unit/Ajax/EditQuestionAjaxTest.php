<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Ajax;

use Brain\Monkey\Functions;
use LearnPress\Ajax\EditQuestionAjax;
use LearnPress\Models\Question\QuestionAnswerModel;
use LearnPress\Models\Question\QuestionPostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

use function Patchwork\redefine;

/**
 * Unit tests for EditQuestionAjax::update_question_answers_config().
 *
 * Strategy: finder and QuestionAnswerModel::save() are redefined, so no DB is needed.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class EditQuestionAjaxTest extends BrainMonkeyTestCase {

	/**
	 * @var object|null response sent by wp_send_json()
	 */
	private $sent;

	protected function setUp(): void {
		parent::setUp();

		eval(
			'class LP_Helper {
				public static function json_decode( string $json, bool $assoc = false ) {
					return json_decode( $json, $assoc );
				}
				public static function sanitize_params_submitted( $value, $type = "text", $unslash = true ) {
					return $value;
				}
			}'
		);
		require_once LP_INC_PATH . 'Models/class-lp-rest-response.php';

		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'learn_press_random_value' )->justReturn( 'random' );
		Functions\when( 'wp_send_json' )->alias(
			function ( $response ) {
				$this->sent = $response;
			}
		);
	}

	protected function tearDown(): void {
		unset( $_REQUEST['data'] );
		parent::tearDown();
	}

	/**
	 * Send answers for a single choice question having answers 1 and 2.
	 */
	private function update_answers( array $answers ): void {
		$existing = [
			new QuestionAnswerModel( [ 'question_answer_id' => 1 ] ),
			new QuestionAnswerModel( [ 'question_answer_id' => 2 ] ),
		];

		$question = Mockery::mock( QuestionPostModel::class );
		$question->shouldReceive( 'get_type' )->andReturn( 'single_choice' );
		$question->shouldReceive( 'is_legacy_answer_type' )->andReturn( true );
		$question->shouldReceive( 'get_answer_option' )->andReturn( $existing );
		$question->shouldReceive( 'save_answers_config' )->once();

		redefine( QuestionPostModel::class . '::find', fn() => $question );
		redefine(
			QuestionAnswerModel::class . '::save',
			function () {
				if ( empty( $this->question_answer_id ) ) {
					$this->question_answer_id = 33;
				}
			}
		);

		$_REQUEST['data'] = json_encode(
			[
				'question_id' => 9,
				'answers'     => $answers,
			]
		);
		( new EditQuestionAjax() )->update_question_answers_config();
	}

	public function test_update_question_answers_config_returns_new_answer_with_id(): void {
		$this->update_answers(
			[
				[ 'question_answer_id' => 1, 'title' => 'A', 'value' => 'a', 'is_true' => 'yes', 'order' => 1 ],
				[ 'question_answer_id' => 2, 'title' => 'B', 'value' => 'b', 'is_true' => '', 'order' => 2 ],
				[ 'title' => 'C', 'value' => '', 'is_true' => '', 'order' => 3 ],
			]
		);

		$this->assertSame( 'success', $this->sent->status, $this->sent->message );
		$this->assertSame(
			[
				'question_answer_id' => 33,
				'question_id'        => 9,
				'title'              => 'C',
				'value'              => 'random',
				'order'              => 3,
				'is_true'            => '',
			],
			$this->sent->data->new_question_answer
		);
	}

	public function test_update_question_answers_config_without_new_answer(): void {
		$this->update_answers(
			[
				[ 'question_answer_id' => 1, 'title' => 'A', 'value' => 'a' ],
				[ 'question_answer_id' => 2, 'title' => 'B', 'value' => 'b' ],
			]
		);

		$this->assertSame( 'success', $this->sent->status, $this->sent->message );
		$this->assertObjectNotHasProperty( 'new_question_answer', $this->sent->data );
	}
}
