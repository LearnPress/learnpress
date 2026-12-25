<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Session;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for LP_Session_Handler: owner of session when user is logged in.
 */
class LPSessionHandlerTest extends BrainMonkeyTestCase {

	public function test_login_loads_session_of_user_instead_of_guest(): void {
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		if ( ! class_exists( 'LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}
		require_once LP_INC_PATH . 'class-lp-session-handler.php';

		$user_id = 0;
		Functions\when( 'learn_press_remove_cookie' )->justReturn( true );
		Functions\when( 'get_user_by' )->justReturn( false );
		Functions\when( 'is_serialized' )->justReturn( false );
		Functions\when( 'wp_set_current_user' )->alias(
			static function ( $id ) use ( &$user_id ) {
				$user_id = $id;
			}
		);
		Functions\when( 'get_current_user_id' )->alias(
			static function () use ( &$user_id ) {
				return $user_id;
			}
		);
		Functions\when( 'is_user_logged_in' )->alias(
			static function () use ( &$user_id ) {
				return $user_id > 0;
			}
		);

		$session = new class() extends \LP_Session_Handler {
			public $_customer_id = 'guest-key';
			protected $_data     = [
				'cart'       => 'guest cart',
				'guest_only' => 'x',
			];
			public $deleted      = [];

			public function __construct() {}

			public function get_session_by_customer_id( string $customer_id = '' ) {
				return '5' === $customer_id ? [ 'cart' => 'user cart' ] : [];
			}

			public function delete_session( string $customer_id ): bool {
				$this->deleted[] = $customer_id;

				return true;
			}
		};

		$session->handle_when_user_login_success( 'name', (object) [ 'ID' => 5 ] );

		$this->assertSame( '5', $session->get_customer_id() );
		$this->assertSame( [ 'guest-key' ], $session->deleted );
		$this->assertSame( 'user cart', $session->get( 'cart' ) );
		$this->assertNull( $session->get( 'guest_only' ) );

		$expiration = ( new \ReflectionClass( \LP_Session_Handler::class ) )->getProperty( '_session_expiration' );
		$expiration->setAccessible( true );
		$this->assertEqualsWithDelta( time() + 6 * DAY_IN_SECONDS, $expiration->getValue( $session ), 5 );
	}

	/**
	 * Application password: user is guest at init, only known when WP handles the REST request.
	 */
	public function test_user_known_after_init_reads_and_writes_same_session(): void {
		if ( ! class_exists( 'LP_Helper', false ) ) {
			require_once LP_INC_PATH . 'class-lp-helper.php';
		}
		require_once LP_INC_PATH . 'class-lp-session-handler.php';

		$user_id = 0;
		Functions\when( 'is_serialized' )->justReturn( false );
		Functions\when( 'maybe_serialize' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'get_current_user_id' )->alias(
			static function () use ( &$user_id ) {
				return $user_id;
			}
		);

		$session = new class() extends \LP_Session_Handler {
			public $_customer_id = 'guest-key';
			public $db           = [ '5' => [ 'old' => 'user' ] ];

			public function __construct() {}

			public function get_session_by_customer_id( string $customer_id = '' ) {
				return $this->db[ $customer_id ] ?? [];
			}

			public function save_data(): bool {
				$this->db[ $this->get_customer_id() ] = $this->_data;

				return true;
			}
		};

		$session->set( 'cart', 'guest cart', true );
		$this->assertSame( [ 'cart' => 'guest cart' ], $session->get_session_data() );

		$user_id = 5;
		$session->set( 'cart', 'user cart', true );

		$expected = [
			'old'  => 'user',
			'cart' => 'user cart',
		];
		$this->assertSame( $expected, $session->get_session_data() );
		$this->assertSame( $expected, $session->db['5'] );
		$this->assertSame( [ 'cart' => 'guest cart' ], $session->db['guest-key'] );

		$session->remove( 'cart', true );
		$this->assertSame( [ 'old' => 'user' ], $session->db['5'] );
	}
}
