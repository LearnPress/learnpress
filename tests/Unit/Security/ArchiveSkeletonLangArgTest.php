<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression: ?lang= is put in REST URLs sent with the wp_rest nonce,
 * so it must not carry other query args (ex: &rest_route=/wp/v2/users).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ArchiveSkeletonLangArgTest extends BrainMonkeyTestCase {
	protected function setUp(): void {
		parent::setUp();

		eval( 'class WP_Query { public function get( $k ) { return ""; } }' );
		eval(
			'class LP_Helper { public static function sanitize_params_submitted( $value ) {
				return is_array( $value ) ? array_map( [ self::class, "sanitize_params_submitted" ], $value ) : $value;
			} }'
		);
		Functions\when( 'learn_press_is_course_category' )->justReturn( false );
		Functions\when( 'learn_press_is_course_tag' )->justReturn( false );

		eval( 'class WP_Embed { public function run_shortcode() {} public function autoembed() {} }' );
		$GLOBALS['wp_embed'] = new \WP_Embed(); // The file hooks it on load.
		require_once LP_INC_PATH . 'lp-template-functions.php';
		$GLOBALS['wp_query'] = new \WP_Query();
	}

	public function test_lang_args_accept_only_language_codes(): void {
		$cases = [
			'code'          => [ 'en', true ],
			'region'        => [ 'zh-hans', true ],
			'locale'        => [ 'de_DE_formal', true ],
			'injected args' => [ 'x&rest_route=/wp/v2/users&roles=administrator', false ],
			'fragment'      => [ 'en#a', false ],
			'trailing line' => [ "en\n", false ],
			'array'         => [ [ 'en' ], false ],
		];

		foreach ( $cases as $name => [ $value, $kept ] ) {
			$_GET = [
				'lang'             => $value,
				'pll-current-lang' => $value,
				'c_search'         => 'a&b',
			];

			$args = lp_archive_skeleton_get_args();

			$this->assertSame( $kept, isset( $args['lang'] ), $name );
			$this->assertSame( $kept, isset( $args['pll-current-lang'] ), $name );
			$this->assertSame( 'a&b', $args['c_search'] );
		}
	}
}
