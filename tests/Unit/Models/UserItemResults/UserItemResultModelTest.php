<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\UserItemResults;

use Brain\Monkey\Functions;
use LearnPress\Models\UserItemResults\UserItemResultModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Tests for UserItemResultModel.
 */
class UserItemResultModelTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		// get_result() decodes via LP_Helper::json_decode().
		if ( ! class_exists( 'LP_Helper' ) ) {
			require_once LP_ABSPATH . 'inc/class-lp-helper.php';
		}

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	public function test_get_result_by_key_returns_value_or_default(): void {
		$userItemResultModel = new UserItemResultModel();
		$this->assertNull( $userItemResultModel->get_result_by_key( 'missing' ) );

		$userItemResultModel->map_to_object( [ 'result' => 'not-json' ] );
		$this->assertSame( 'def', $userItemResultModel->get_result_by_key( 'missing', 'def' ) );

		$userItemResultModel->map_to_object( [ 'result' => '5' ] );
		$this->assertSame( 'def', $userItemResultModel->get_result_by_key( 'questions', 'def' ) );

		$userItemResultModel->set_result(
			[
				'zero'      => 0,
				'questions' => [ 10 => [ 'answered' => 'a' ] ],
			]
		);
		$this->assertSame( 0, $userItemResultModel->get_result_by_key( 'zero', 5 ) );
		$this->assertSame( [ 10 => [ 'answered' => 'a' ] ], $userItemResultModel->get_result_by_key( 'questions', [] ) );
		$this->assertSame( [], $userItemResultModel->get_result_by_key( 'missing', [] ) );
	}
}
