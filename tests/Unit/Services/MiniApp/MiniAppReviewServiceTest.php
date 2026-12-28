<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services\MiniApp;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppReviewService;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for MiniAppReviewService, and MiniAppService::publish() that needs it.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppReviewServiceTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'current_time' )->justReturn( '2026-12-25 00:00:00' );

		$db = Mockery::mock( MiniAppDB::class );
		$db->shouldReceive( 'update_app' )->andReturn( true );
		$this->set_instance( MiniAppDB::class, '_instance', $db );
	}

	private function set_instance( string $class_name, string $property, $value ): void {
		$instance = new ReflectionProperty( $class_name, $property );
		$instance->setAccessible( true );
		$instance->setValue( null, $value );
	}

	private function payload( string $js = '', string $html = '', string $css = '' ): array {
		return array(
			'title' => 'App',
			'ui'    => array(
				'html' => $html,
				'css'  => $css,
				'js'   => $js,
			),
		);
	}

	private function app( string $js = '' ): MiniAppModel {
		return new MiniAppModel(
			array(
				'app_id'    => 5,
				'title'     => 'App',
				'author_id' => 1,
				'payload'   => json_encode( $this->payload( $js ) ),
			)
		);
	}

	public function test_each_rule_finds_its_code(): void {
		$cases = array(
			'location in js'        => $this->payload( 'location.href = x' ),
			'window.open in js'     => $this->payload( 'window . open( x )' ),
			'WebRTC in js'          => $this->payload( 'new webkitRTCPeerConnection()' ),
			'network request in js' => $this->payload( 'fetch( x )' ),
			'eval in js'            => $this->payload( 'new Function( x )' ),
			'meta tag in html'      => $this->payload( '', '<META http-equiv="refresh">' ),
			'script tag in html'    => $this->payload( '', '</script><script>' ),
			'embedded page in js'   => $this->payload( 'document.createElement( "iframe" )' ),
			'inline handler in js'  => $this->payload( 'x.innerHTML = `<b class="a" onclick="b()">`' ),
			'inline handler in html' => $this->payload( '', '<img src=x/onerror=b()>' ),
			'external URL in css'   => $this->payload( '', '', 'a{background:url(//evil.example/a)}' ),
			'password field in html' => $this->payload( '', '<input type="password">' ),
			'password field in js'  => $this->payload( "input.setAttribute( 'type', 'password' )" ),
			'external URL in html'  => $this->payload( '', '<a href="https://evil.example">' ),
		);
		$found = array();
		foreach ( $cases as $expected => $payload ) {
			$result = MiniAppReviewService::instance()->scan( $payload );
			$this->assertContains( $expected, $result );
			$found[] = preg_replace( '/ in \w+$/', '', $expected );
		}

		$this->assertSame( array(), array_diff( array_keys( MiniAppReviewService::RULES ), $found ), 'Rules without a test.' );
	}

	public function test_normal_code_is_not_reported(): void {
		$payload = $this->payload(
			"// Draw the chart\nconst svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );\nbutton.addEventListener( 'click', () => details.open( 1 ) );\nconst evaluation = a / b; for ( let i = 0;i<n;i++ ) { const one = 1; } list.append( 'one' );",
			'<div class="online" data-on="1"><button>On</button></div>',
			'.on { color: #333 }'
		);

		$this->assertSame( array(), MiniAppReviewService::instance()->scan( $payload ) );
	}

	public function test_clean_app_is_published(): void {
		$app = $this->app();

		MiniAppService::instance()->publish( $app, false );
		$this->assertTrue( $app->is_published() );
		$this->assertSame( $app->payload, $app->published_payload );
		$this->assertSame( 1, $app->published_version );
		MiniAppService::instance()->publish( $app, false );
		$this->assertSame( 1, $app->published_version, 'the same code published again' );
	}

	public function test_problems_need_confirmation(): void {
		$app = $this->app( 'eval( 1 )' );

		try {
			MiniAppService::instance()->publish( $app, false );
			$this->fail( 'Published with problems.' );
		} catch ( Exception $e ) {
			$this->assertFalse( $app->is_published() );
		}
		$this->assertTrue( MiniAppService::instance()->publish( $app, true )->is_published() );
	}

	public function test_app_without_content_is_not_published(): void {
		$app          = $this->app();
		$app->payload = array();

		$this->expectException( Exception::class );
		MiniAppService::instance()->publish( $app, true );
	}
}
