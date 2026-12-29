<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Jwt;

use Brain\Monkey\Functions;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Checkout v1 must never complete a paid order when no payment is made.
 *
 * Run in separate processes: LP classes are stubbed by eval.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class LPJwtCheckoutV1ControllerTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		eval(
			'class LP_REST_Jwt_Controller {}
			class LP_REST_Response { public $status = ""; public $message = ""; public $data; }
			class LP_Gateway_Abstract {
				public function get_id() { return "paypal"; }
				public function get_title() { return "PayPal"; }
				public function process_payment( $order_id ) { return [ "redirect" => "https://paypal.test/" . $order_id ]; }
			}
			class LP_Gateways {
				public static function instance() { return new self(); }
				public function get_available_payment_gateways() { return [ "paypal" => new LP_Gateway_Abstract() ]; }
			}
			class LP_Checkout {
				public static $created = 0;
				public $payment_method;
				public $payment_method_str;
				public $order_comment;
				public static function instance() { return new self(); }
				public function create_order() {
					++self::$created;
					LP_Order::$orders[99] = [ "status" => "pending", "total" => LearnPress::instance()->cart->total ];
					return 99;
				}
			}
			class Test_Cart {
				public $total = 0;
				public function empty_cart() { return $this; }
				public function add_to_cart() { return "cart-id"; }
				public function needs_payment() { return $this->total > 0; }
				public function calculate_totals() { return (object) [ "total" => $this->total ]; }
			}
			class LearnPress {
				public static $instance;
				public $cart;
				public static function instance() { return self::$instance; }
			}
			class LP_Order {
				public static $orders = [];
				private $id;
				public function __construct( $id ) { $this->id = $id; }
				public function get_id() { return $this->id; }
				public function get_order_number() { return "#" . $this->id; }
				public function get_status() { return self::$orders[ $this->id ]["status"]; }
				public static function get_status_label( $status ) { return $status; }
				public function has_status( $statuses ) { return in_array( $this->get_status(), $statuses, true ); }
				public function get_total() { return self::$orders[ $this->id ]["total"]; }
				public function get_subtotal() { return $this->get_total(); }
				public function get_formatted_order_total() { return ""; }
				public function get_order_date() { return ""; }
				public function get_items() { return [ [ "course_id" => 15 ] ]; }
				public function set_data( $key, $value ) {}
				public function save() {}
				public function payment_complete() { self::$orders[ $this->id ]["status"] = "completed"; }
			}'
		);
		\LearnPress::$instance       = new \LearnPress();
		\LearnPress::$instance->cart = new \Test_Cart();

		Mockery::mock( 'alias:LearnPress\Models\UserModel' )->shouldReceive( 'find' )->andReturn( false );
		Mockery::mock( 'alias:LearnPress\Models\UserItems\UserCourseModel' )->shouldReceive( 'find' )->andReturn( false );

		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		Functions\when( 'rest_ensure_response' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'get_user_meta' )->justReturn( 17 );
		Functions\when( 'update_user_meta' )->justReturn( true );
		Functions\when( 'delete_user_meta' )->justReturn( true );
		Functions\when( 'learn_press_get_order' )->alias(
			static function ( $id ) {
				return new \LP_Order( $id );
			}
		);

		require_once LP_INC_PATH . 'jwt/rest-api/version1/class-lp-rest-checkout-v1-controller.php';
	}

	/**
	 * Student has order 17, then calls checkout again.
	 */
	private function checkout( bool $is_free, $cart_total, $order_total, string $payment_method = '', string $order_status = 'pending' ) {
		$course = Mockery::mock( 'alias:LearnPress\Models\CourseModel' );
		$course->shouldReceive( 'find' )->andReturn( $course );
		$course->shouldReceive( 'is_free' )->andReturn( $is_free );
		$course->shouldReceive( 'can_enroll', 'can_purchase' )->andReturn( true );

		\LearnPress::$instance->cart->total = $cart_total;
		\LP_Order::$orders[17]              = [
			'status' => $order_status,
			'total'  => $order_total,
		];

		return ( new \LP_Jwt_Checkout_V1_Controller() )->process_checkout(
			[
				'course_id'      => 15,
				'payment_method' => $payment_method,
			]
		);
	}

	public function test_process_checkout_paid_course_with_empty_cart_needs_payment_method(): void {
		$response = $this->checkout( false, 0, '99' );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( 'No payment method selected.', $response->message );
		$this->assertSame( 'pending', \LP_Order::$orders[17]['status'] );
	}

	public function test_process_checkout_free_course_does_not_reuse_paid_order(): void {
		$response = $this->checkout( true, 0, '99' );

		$this->assertSame( 'success', $response->status );
		$this->assertSame( 99, $response->data->order_id );
		$this->assertSame( 'completed', \LP_Order::$orders[99]['status'] );
		$this->assertSame( 'pending', \LP_Order::$orders[17]['status'] );
	}

	public function test_process_checkout_free_course_reuses_free_order(): void {
		$response = $this->checkout( true, 0, '0' );

		$this->assertSame( 17, $response->data->order_id );
		$this->assertSame( 0, \LP_Checkout::$created );
		$this->assertSame( 'completed', \LP_Order::$orders[17]['status'] );
	}

	/**
	 * @dataProvider data_paid_retry
	 */
	public function test_process_checkout_paid_retry( $cart_total, string $order_total, string $order_status, int $expected_order_id ): void {
		$response = $this->checkout( false, $cart_total, $order_total, 'paypal', $order_status );

		$this->assertSame( 'success', $response->status );
		$this->assertSame( $expected_order_id, $response->data->order_id );
		$this->assertSame( 'https://paypal.test/' . $expected_order_id, $response->data->redirect );
		$this->assertSame( 'pending', \LP_Order::$orders[ $expected_order_id ]['status'] );
		$this->assertSame( $order_status, \LP_Order::$orders[17]['status'] );
	}

	public static function data_paid_retry(): array {
		return [
			'same total reuses order'          => [ 99.0, '99', 'pending', 17 ],
			'total with VAT reuses order'      => [ 19.99 * 1.2, '23.988', 'pending', 17 ],
			'price changed creates new order'  => [ 99.0, '49', 'pending', 99 ],
			'cancelled order is not reused'    => [ 99.0, '99', 'cancelled', 99 ],
			'failed order is not reused'       => [ 99.0, '99', 'failed', 99 ],
		];
	}

	/**
	 * Add-on says no payment is needed by hook, but order has a price.
	 */
	public function test_process_checkout_never_completes_order_with_price(): void {
		\LearnPress::$instance->cart = new class() extends \Test_Cart {
			public function needs_payment() {
				return false;
			}
		};
		$response                    = $this->checkout( true, 99, '99' );

		$this->assertSame( 'error', $response->status );
		$this->assertSame( 'This order needs a payment.', $response->message );
		$this->assertSame( 'pending', \LP_Order::$orders[17]['status'] );
	}
}
