<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Helpers;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Base class for all LearnPress unit tests.
 *
 * - Boots/tears down Brain Monkey per test so WP function stubs are isolated.
 * - Integrates Mockery assertions into PHPUnit lifecycle via the trait.
 *
 * Usage:
 *   class MyTest extends BrainMonkeyTestCase { ... }
 */
abstract class BrainMonkeyTestCase extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Stub the most common WP functions so tests don't need to re-stub them.
		// Override per-test with Monkey\Functions\when() as needed.
		Monkey\Functions\stubTranslationFunctions(); // __(), _e(), esc_html__(), …
		Monkey\Functions\stubEscapeFunctions();      // esc_attr(), esc_html(), esc_url(), …
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Skip a test of code which is commented out or not merged, it runs again when the method is back.
	 *
	 * @param string $class_name
	 * @param string $method
	 */
	protected function skip_if_no_method( string $class_name, string $method ): void {
		$this->assertTrue( class_exists( $class_name ), "$class_name must be loaded first, else its tests are always skipped." );
		if ( ! method_exists( $class_name, $method ) ) {
			$this->markTestSkipped( "$class_name::$method() does not exist." );
		}
	}
}
