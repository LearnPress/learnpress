<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Unit tests for the currency lists in config/settings.
 */
class CurrenciesConfigTest extends BrainMonkeyTestCase {

	/**
	 * Load a file of config/settings the way Config::get() does.
	 *
	 * @param string $name File name without extension.
	 *
	 * @return array
	 */
	private function load_settings( string $name ): array {
		Functions\when( 'apply_filters' )->alias(
			static fn( $tag, $value ) => $value
		);

		return include dirname( __DIR__, 3 ) . '/config/settings/' . $name . '.php';
	}

	#[Test]
	public function every_currency_has_a_symbol(): void {
		$currencies = $this->load_settings( 'currencies' );
		$symbols    = $this->load_settings( 'currency-symbols' );

		$this->assertSame( [], array_values( array_diff( array_keys( $currencies ), array_keys( $symbols ) ) ) );
	}

	#[Test]
	public function cryptocurrencies_are_listed_with_their_symbols(): void {
		$currencies = $this->load_settings( 'currencies' );
		$symbols    = $this->load_settings( 'currency-symbols' );

		$this->assertSame( 'Bitcoin', $currencies['BTC'] );
		$this->assertSame( 'Nano', $currencies['XNO'] );
		$this->assertSame( "\u{04FE}", html_entity_decode( $symbols['XNO'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
