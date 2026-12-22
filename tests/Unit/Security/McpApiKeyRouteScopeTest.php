<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use LearnPress\MCP\Auth\ApiKeyAuthenticator;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;

/**
 * An MCP API key must only authenticate the MCP route WordPress really dispatches.
 */
class McpApiKeyRouteScopeTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( $value, '/\\' );
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp'], $_GET['rest_route'], $_SERVER['REQUEST_URI'] );
		parent::tearDown();
	}

	/**
	 * Run the target check with the URL naming MCP and WordPress dispatching $dispatched_route.
	 *
	 * @param mixed $dispatched_route Value of the rest_route query var.
	 *
	 * @return bool
	 */
	private function is_target( $dispatched_route ): bool {
		$_GET['rest_route']     = '/lp/v1/mcp';
		$_SERVER['REQUEST_URI'] = '/wp-json/lp/v1/mcp';
		$GLOBALS['wp']          = (object) array( 'query_vars' => array( 'rest_route' => $dispatched_route ) );

		$reflection    = new ReflectionClass( ApiKeyAuthenticator::class );
		$authenticator = $reflection->newInstanceWithoutConstructor();
		$method        = $reflection->getMethod( 'is_target_rest_request' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( $authenticator );
	}

	/**
	 * Separate process: REST_REQUEST must not leak into other tests.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_is_target_rest_request_follows_dispatched_route(): void {
		$this->assertFalse( $this->is_target( '/lp/v1/mcp' ), 'Non-REST entry point, e.g. admin-ajax.php' );

		define( 'REST_REQUEST', true );

		foreach ( array( '/lp/v1/mcp', '/lp/v1/mcp/', '/mcp/mcp-adapter-default-server' ) as $route ) {
			$this->assertTrue( $this->is_target( $route ), $route );
		}

		foreach ( array( '/wp/v2/users', '/batch/v1', '/lp/v1/mcp-other', '/lp/v1/mcp/other', '', null, array( '/lp/v1/mcp' ) ) as $route ) {
			$this->assertFalse( $this->is_target( $route ), (string) json_encode( $route ) );
		}
	}
}
