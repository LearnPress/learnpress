<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: DOM XSS via ?author= on admin list screens.
 * Admin scripts receive only allowed url params, and author only as user ids.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class AdminUrlParamsTest extends BrainMonkeyTestCase {
	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Abstract_Assets', false ) ) {
			eval( 'abstract class LP_Abstract_Assets {}' );
		}
		require_once LP_INC_PATH . 'admin/class-lp-admin-assets.php';
	}

	private function get_url_params( array $args ): array {
		Functions\when( 'lp_archive_skeleton_get_args' )->justReturn( $args );

		return \LP_Admin_Assets::get_url_params();
	}

	public function test_get_url_params_keeps_only_allowed_keys(): void {
		$this->assertSame(
			[
				'author'           => '1',
				'lang'             => 'en',
				'pll-current-lang' => 'en',
			],
			$this->get_url_params(
				[
					'post_type'        => 'lp_course',
					'author'           => '1',
					'lang'             => 'en',
					'pll-current-lang' => 'en',
					'x'                => "'",
				]
			)
		);
		$this->assertSame( [], $this->get_url_params( [] ) );
	}

	public function test_get_url_params_author_accepts_only_ids(): void {
		$cases = [
			'one id'        => [ '1', true ],
			'list ids'      => [ '1,25', true ],
			'payload'       => [ "x' class='create-course-modal lp-animation' onanimationstart='alert(1)' x='", false ],
			'id then quote' => [ "1' x='", false ],
			'trailing line' => [ "1\n", false ],
			'empty'         => [ '', false ],
			'array'         => [ [ '1' ], false ],
		];

		foreach ( $cases as $name => [ $value, $kept ] ) {
			$this->assertSame( $kept ? [ 'author' => $value ] : [], $this->get_url_params( [ 'author' => $value ] ), $name );
		}
	}
}
