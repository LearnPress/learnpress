<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Exception;
use LearnPress\Models\CourseModel;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

if ( ! class_exists( 'LP_Debug', false ) ) {
	eval( 'class LP_Debug { public static $logged = array(); public static function error_log( $e ) { self::$logged[] = $e->getMessage(); } }' );
}

/**
 * Recording subclass: bypasses static Model/DB lookups so handlers can be tested in isolation.
 */
class TestableNotificationService extends NotificationService {

	/** @var array<int, array{type:string,payload:array,user_ids:array,args:array}> */
	public $created = array();

	/** @var array<int, int> */
	public $user_item_ids = array();

	/** @var int[] */
	public $find_user_item_calls = array();

	/** @var CourseModel|false|null */
	public $course = null;

	/** @var Exception|null */
	public $create_exception = null;

	/** @var int[] */
	public $admin_ids = array();

	protected function get_admin_ids(): array {
		return $this->admin_ids;
	}

	public function create( string $type, array $payload, array $user_ids, array $args = array() ): int {
		if ( $this->create_exception ) {
			throw $this->create_exception;
		}

		$this->created[] = array(
			'type'     => $type,
			'payload'  => $payload,
			'user_ids' => $user_ids,
			'args'     => $args,
		);

		return 1;
	}

	protected function find_user_item_id( int $user_id, int $course_id ): int {
		$this->find_user_item_calls[] = array( $user_id, $course_id );

		return $this->user_item_ids[ "{$user_id}:{$course_id}" ] ?? 0;
	}

	protected function find_course( int $course_id ) {
		return $this->course;
	}
}

/**
 * Unit tests for the core event adapters wired in NotificationService::init().
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationEventsTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		\LP_Debug::$logged = array();

		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'get_userdata' )->alias(
			static fn( $id ) => (object) array( 'display_name' => "Student #{$id}" )
		);
		Functions\when( 'get_post_field' )->alias( static fn() => '0' );
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.com/wp-admin/' . $path );
	}

	private function make_service(): TestableNotificationService {
		return ( new ReflectionClass( TestableNotificationService::class ) )->newInstanceWithoutConstructor();
	}

	private function make_course( int $author_id = 42 ): CourseModel {
		$course = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_title' )->andReturn( 'PHP & MySQL' );
		$course->shouldReceive( 'get_image_url' )->andReturn( 'https://example.com/course.jpg' );
		$course->shouldReceive( 'get_permalink' )->andReturn( 'https://example.com/courses/php-mysql/' );
		$course->post_author = $author_id;

		return $course;
	}

	private function make_order( float $total, array $users ) {
		$order = Mockery::mock();
		$order->shouldReceive( 'get_total' )->andReturn( $total );
		$order->shouldReceive( 'get_users' )->andReturn( $users );
		$order->shouldReceive( 'get_order_number' )->andReturn( '#0050' );
		$order->shouldReceive( 'get_view_order_url' )->andReturnUsing(
			static fn( $user_id = 0 ) => "https://example.com/profile/u{$user_id}/order-details/50/"
		);

		return $order;
	}

	public function test_init_registers_the_three_core_event_hooks(): void {
		$service = $this->make_service();

		Actions\expectAdded( 'learnpress/user/course-enrolled' )
			->once()
			->with( array( $service, 'on_course_enrolled' ), 10, 3 );
		Actions\expectAdded( 'learn-press/user-course-finished' )
			->once()
			->with( array( $service, 'on_course_finished' ), 10, 3 );
		Actions\expectAdded( 'learn-press/order/status-completed' )
			->once()
			->with( array( $service, 'on_order_completed' ), 10, 2 );

		$service->init();
	}

	public function test_course_enrolled_resolves_user_item_id_from_user_course_record(): void {
		$service         = $this->make_service();
		$service->course = $this->make_course();
		$service->user_item_ids['7:30'] = 88;

		// Hook fires with ( ref/order ID, course ID, user ID ) — not user_item_id.
		$service->on_course_enrolled( 55, 30, 7 );

		$this->assertSame( array( array( 7, 30 ) ), $service->find_user_item_calls );
		$this->assertCount( 1, $service->created );

		$call = $service->created[0];
		$this->assertSame( 'course_enrolled', $call['type'] );
		// Recipient is the course author, not the enrolling student.
		$this->assertSame( array( 42 ), $call['user_ids'] );
		$this->assertSame( 'course_enrolled:88', $call['args']['event_key'] );
		$this->assertSame( 'Student #7 has enrolled in PHP & MySQL', $call['payload']['title'] );
		$this->assertSame( 'https://example.com/course.jpg', $call['payload']['image'] );
		$this->assertSame( 'https://example.com/courses/php-mysql/', $call['payload']['action']['url'] );
		$this->assertSame( 30, $call['payload']['data']['course_id'] );
		$this->assertSame( 88, $call['payload']['data']['user_item_id'] );
		$this->assertSame( 7, $call['payload']['data']['student_id'] );
	}

	public function test_invalid_course_image_drops_the_image_not_the_notification(): void {
		$service = $this->make_service();
		$course  = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_title' )->andReturn( 'PHP & MySQL' );
		$course->shouldReceive( 'get_image_url' )->andReturn( '//cdn.example.com/course.jpg' ); // protocol-relative
		$course->shouldReceive( 'get_permalink' )->andReturn( 'https://example.com/courses/php-mysql/' );
		$course->post_author            = 42;
		$service->course                = $course;
		$service->user_item_ids['7:30'] = 88;

		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		$this->assertCount( 2, $service->created );
		$this->assertNull( $service->created[0]['payload']['image'] );
		$this->assertNull( $service->created[1]['payload']['image'] );
		$this->assertSame( array(), \LP_Debug::$logged );
	}

	public function test_course_enrolled_skips_invalid_args_and_missing_enrollment(): void {
		$service         = $this->make_service();
		$service->course = $this->make_course();

		// Guest / invalid IDs.
		$service->on_course_enrolled( 55, 30, 0 );
		$service->on_course_enrolled( 55, 0, 7 );

		// No enrollment record resolved.
		$service->on_course_enrolled( 55, 30, 7 );

		// Author is the enrolling student (instructor self-enroll): still notifies.
		$service->user_item_ids['42:30'] = 77;
		$service->on_course_enrolled( 55, 30, 42 );

		// Course not found.
		$service->course                = null;
		$service->user_item_ids['9:30'] = 78;
		$service->on_course_enrolled( 55, 30, 9 );

		// Missing author.
		$service->course                = $this->make_course( 0 );
		$service->user_item_ids['9:30'] = 78;
		$service->on_course_enrolled( 55, 30, 9 );

		$this->assertCount( 1, $service->created );
		$this->assertSame( array( 42 ), $service->created[0]['user_ids'] );
		$this->assertSame(
			array( array( 7, 30 ), array( 42, 30 ), array( 9, 30 ), array( 9, 30 ) ),
			$service->find_user_item_calls
		);
	}

	public function test_course_finished_normalizes_both_hook_variants(): void {
		$service         = $this->make_service();
		$service->course = $this->make_course();
		$service->user_item_ids['7:30'] = 66;

		// UserCourseModel variant: third arg is already the user_item_id.
		$service->on_course_finished( 30, 7, 88 );
		// LP_Abstract_User variant: third arg is the complete() result (bool) -> resolve.
		$service->on_course_finished( 30, 7, true );

		$this->assertCount( 2, $service->created );
		$this->assertSame( 'course_finished:88', $service->created[0]['args']['event_key'] );
		$this->assertSame( 'course_finished:66', $service->created[1]['args']['event_key'] );
		// Only the bool variant needed the lookup.
		$this->assertSame( array( array( 7, 30 ) ), $service->find_user_item_calls );
		$this->assertSame( 'course_finished', $service->created[0]['type'] );
		$this->assertSame( array( 7 ), $service->created[0]['user_ids'] );
	}

	public function test_retake_creates_new_enrolled_and_finished_notifications(): void {
		$service         = $this->make_service();
		$service->course = $this->make_course();

		// First enrollment: user_item 88. Retake: new record user_item 99.
		$service->user_item_ids['7:30'] = 88;
		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		$service->user_item_ids['7:30'] = 99;
		$service->on_course_enrolled( 70, 30, 7 );
		$service->on_course_finished( 30, 7, true );

		$event_keys = array_column( array_column( $service->created, 'args' ), 'event_key' );
		$this->assertSame(
			array( 'course_enrolled:88', 'course_finished:88', 'course_enrolled:99', 'course_finished:99' ),
			$event_keys
		);
	}

	public function test_order_completed_notifies_all_valid_users_of_paid_orders_only(): void {
		$service = $this->make_service();

		Functions\when( 'learn_press_get_order' )->alias(
			static fn( $id ) => 50 === $id ? $GLOBALS['test_order'] : false
		);

		// Paid order: guests/invalid IDs (0, -2) are skipped.
		$GLOBALS['test_order'] = $this->make_order( 19.99, array( 7, 0, -2, '8' ) );
		$service->admin_ids    = array( 1, 3 );
		$service->on_order_completed( 50 );

		// One message per recipient, each linking to the recipient's own profile, then one shared admin message.
		$this->assertCount( 3, $service->created );
		$admin = $service->created[2];
		$this->assertSame( 'order_completed_admin', $admin['type'] );
		$this->assertSame( array( 1, 3 ), $admin['user_ids'] );
		$this->assertSame( 'order_completed_admin:50', $admin['args']['event_key'] );
		$this->assertSame( 'https://example.com/wp-admin/post.php?post=50&action=edit', $admin['payload']['action']['url'] );
		$this->assertSame( 'Order #0050 has been completed.', $admin['payload']['title'] );
		foreach ( array( 7, 8 ) as $i => $user_id ) {
			$call = $service->created[ $i ];
			$this->assertSame( 'order_completed', $call['type'] );
			$this->assertSame( array( $user_id ), $call['user_ids'] );
			$this->assertSame( "order_completed:50:{$user_id}", $call['args']['event_key'] );
			$this->assertSame( "https://example.com/profile/u{$user_id}/order-details/50/", $call['payload']['action']['url'] );
			$this->assertStringContainsString( '#0050', $call['payload']['title'] );
			$this->assertSame( 50, $call['payload']['data']['order_id'] );
		}
	}

	public function test_order_completed_skips_free_guest_and_invalid_orders(): void {
		$service = $this->make_service();

		Functions\when( 'learn_press_get_order' )->alias(
			static fn( $id ) => $GLOBALS['test_orders'][ $id ] ?? false
		);

		// Free order (total = 0): no notification, users never read.
		$free_order = Mockery::mock();
		$free_order->shouldNotReceive( 'get_users' );
		$free_order->shouldReceive( 'get_total' )->andReturn( 0 );
		$GLOBALS['test_orders'] = array( 50 => $free_order );
		$service->on_order_completed( 50 );

		// Guest-only order.
		$GLOBALS['test_orders'] = array( 51 => $this->make_order( 10.0, array( 0, -1 ) ) );
		$service->on_order_completed( 51 );

		// Missing order.
		$service->on_order_completed( 52 );

		// Invalid id.
		$service->on_order_completed( 0 );

		$this->assertSame( array(), $service->created );

		// Paid guest order: no customer to notify, admins still are.
		$service->admin_ids = array( 1 );
		$service->on_order_completed( 51 );
		$this->assertCount( 1, $service->created );
		$this->assertSame( 'order_completed_admin', $service->created[0]['type'] );

		// Free order never notifies admins either.
		$service->created = array();
		$GLOBALS['test_orders'][50] = $free_order;
		$service->on_order_completed( 50 );
		$this->assertSame( array(), $service->created );
	}

	public function test_per_event_disable_filters_skip_notification_creation(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value ) => 'learn-press/notification/event/course_enrolled' === $hook ? false : $value
		);

		$service         = $this->make_service();
		$service->course = $this->make_course();
		$service->user_item_ids['7:30'] = 88;

		$service->on_course_enrolled( 55, 30, 7 ); // disabled
		$service->on_course_finished( 30, 7, 88 ); // still enabled

		$this->assertCount( 1, $service->created );
		$this->assertSame( 'course_finished', $service->created[0]['type'] );
	}

	public function test_handler_failures_are_logged_without_breaking_caller(): void {
		$service         = $this->make_service();
		$service->course = $this->make_course();
		$service->user_item_ids['7:30'] = 88;
		$service->create_exception      = new Exception( 'DB insert failed' );

		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		$this->assertSame( array(), $service->created );
		$this->assertSame( array( 'DB insert failed', 'DB insert failed' ), \LP_Debug::$logged );
	}
}
