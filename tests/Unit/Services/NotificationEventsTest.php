<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Exception;
use LearnPress\Models\CourseModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserItems\UserQuizModel;
use LearnPress\Models\UserModel;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

if ( ! class_exists( 'LP_Debug', false ) ) {
	eval( 'class LP_Debug { public static $logged = array(); public static function error_log( $e ) { self::$logged[] = $e->getMessage(); } }' );
}

if ( ! class_exists( 'LP_Settings', false ) ) {
	// Options of Settings > Notifications, all on by default.
	eval( 'class LP_Settings { public static $options = array(); public static function get_option( $name = "", $default = false ) { return self::$options[ $name ] ?? $default; } }' );
}

if ( ! class_exists( 'LP_Request', false ) ) {
	eval( 'class LP_Request { public static $params = array(); public static function get_param( $key, $default = "", $type = "text", $method = "" ) { return self::$params[ $key ] ?? $default; } }' );
}

if ( ! class_exists( 'WP_Comment', false ) ) {
	eval( '#[AllowDynamicProperties] class WP_Comment { public function __construct( array $data ) { foreach ( $data as $k => $v ) { $this->$k = $v; } } }' );
}

/**
 * Recording subclass: records created notifications instead of writing to the DB.
 */
class TestableNotificationService extends NotificationService {

	/** @var array<int, array{type:string,payload:array,user_ids:array,args:array}> */
	public $created = array();

	/** @var Exception|null */
	public $create_exception = null;

	/** @var int[] */
	public $admin_ids = array();

	protected function get_admin_ids( string $type ): array {
		return $this->admin_ids;
	}

	public function create_notification( array $data = [] ): int {
		if ( $this->create_exception ) {
			throw $this->create_exception;
		}

		$this->created[] = array(
			'type'     => $data['type'] ?? '',
			'payload'  => $data['payload'] ?? array(),
			'user_ids' => $data['receiver_ids'] ?? array(),
			'args'     => array_intersect_key( $data, array_flip( array( 'event_key', 'created_at' ) ) ),
		);

		return 1;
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

	/** @var CourseModel|false|null What CourseModel::find() returns. */
	private $course = null;

	/** @var int Author ID of $course: get_author_model() returns false when 0. */
	private $author_id = 0;

	/** @var array<string, int> user_item_id by "user:course". */
	private $user_item_ids = array();

	/** @var array<string, int> ref_id (order ID) by "user:course", 0 when unset. */
	private $ref_ids = array();

	/** @var string[] "user:course" added by an admin (assign tool, manual order). */
	private $manual = array();

	/** @var int[] UserCourseModel::find() calls as ( user ID, course ID ). */
	private $find_user_item_calls = array();

	/** @var array<int, \WP_Comment> */
	private $comments = array();

	/** @var array<int, mixed> Comment meta (course ID) by comment ID. */
	private $comment_meta = array();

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

		// CourseModel::find() is static: overload the class (tests run in separate processes).
		$course_class = Mockery::mock( 'overload:' . CourseModel::class );
		$course_class->shouldReceive( 'find' )->andReturnUsing( fn() => $this->course );
		$course_class->shouldReceive( 'get_title' )->andReturn( 'PHP & MySQL' );
		$course_class->shouldReceive( 'get_image_url' )->andReturn( 'https://example.com/course.jpg' );
		$course_class->shouldReceive( 'get_permalink' )->andReturn( 'https://example.com/courses/php-mysql/' );
		// Course 30 has lesson 60 only.
		$course_class->shouldReceive( 'get_section_of_item' )->andReturnUsing( static fn( $item_id ) => 60 === $item_id ? 5 : 0 );
		$course_class->shouldReceive( 'get_author_model' )->andReturnUsing(
			fn() => $this->author_id > 0 ? new UserModel( array( 'ID' => $this->author_id ) ) : false
		);

		$user_course_class = Mockery::mock( 'overload:' . UserCourseModel::class );
		$user_course_class->shouldReceive( 'find' )->andReturnUsing( fn( $user_id, $course_id ) => $this->find_user_course( $user_id, $course_id ) );
	}

	private function make_service(): TestableNotificationService {
		return ( new ReflectionClass( TestableNotificationService::class ) )->newInstanceWithoutConstructor();
	}

	private function find_user_course( int $user_id, int $course_id ) {
		$this->find_user_item_calls[] = array( $user_id, $course_id );

		$key = "{$user_id}:{$course_id}";
		if ( empty( $this->user_item_ids[ $key ] ) ) {
			return false;
		}

		// Plain mock: an overloaded class cannot hold per-instance return values.
		$user_course = Mockery::mock();
		$user_course->shouldReceive( 'get_user_item_id' )->andReturn( $this->user_item_ids[ $key ] );
		$user_course->shouldReceive( 'is_add_via_manual' )->andReturn( in_array( $key, $this->manual, true ) );
		$user_course->ref_id = $this->ref_ids[ $key ] ?? 0;

		return $user_course;
	}

	private function make_course( int $author_id = 42 ): CourseModel {
		$course              = new CourseModel();
		$course->post_author = $author_id;
		$this->author_id     = $author_id;

		return $course;
	}

	private function make_order( float $total, array $users, bool $is_manual = false ) {
		$order = Mockery::mock();
		$order->shouldReceive( 'is_manual' )->andReturn( $is_manual );
		$order->shouldReceive( 'get_total' )->andReturn( $total );
		$order->shouldReceive( 'get_users' )->andReturn( $users );
		$order->shouldReceive( 'get_order_number' )->andReturn( '#0050' );
		$order->shouldReceive( 'get_view_order_url' )->andReturnUsing(
			static fn( $user_id = 0 ) => "https://example.com/profile/u{$user_id}/order-details/50/"
		);

		return $order;
	}

	public function test_init_registers_the_core_event_hooks(): void {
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

		Actions\expectAdded( 'learn-press/user/quiz-finished' )
			->once()
			->with( array( $service, 'on_quiz_finished' ), 10, 4 );
		Actions\expectAdded( 'comment_post' )
			->once()
			->with( array( $service, 'on_comment_post' ), 10, 2 );
		Actions\expectAdded( 'transition_comment_status' )
			->once()
			->with( array( $service, 'on_comment_status_changed' ), 10, 3 );

		$service->init();
	}

	public function test_course_enrolled_resolves_user_item_id_from_user_course_record(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();
		$this->user_item_ids['7:30'] = 88;

		// Hook fires with ( ref/order ID, course ID, user ID ) — not user_item_id.
		$service->on_course_enrolled( 55, 30, 7 );

		$this->assertSame( array( array( 7, 30 ) ), $this->find_user_item_calls );
		$this->assertCount( 1, $service->created );

		$call = $service->created[0];
		$this->assertSame( 'course_enrolled', $call['type'] );
		// Recipients: the enrolling student and the course author.
		$this->assertSame( array( 7, 42 ), $call['user_ids'] );
		// Scoped to the order, not the user_item (LearnPress recreates it when the order completes again).
		$this->assertSame( 'course_enrolled:55:30:7', $call['args']['event_key'] );
		$this->assertSame(
			array(
				'user_id'   => 7,
				'course_id' => 30,
			),
			$call['payload']
		);

		// No order ID from the hook: the user_item is the scope.
		$service->on_course_enrolled( 0, 30, 7 );
		$this->assertSame( 'course_enrolled:88', $service->created[1]['args']['event_key'] );
	}

	public function test_course_enrolled_skips_invalid_args_and_missing_enrollment(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();

		// Guest / invalid IDs.
		$service->on_course_enrolled( 55, 30, 0 );
		$service->on_course_enrolled( 55, 0, 7 );

		// No enrollment record resolved.
		$service->on_course_enrolled( 55, 30, 7 );

		// Author is the enrolling student (instructor self-enroll): still notifies.
		$this->user_item_ids['42:30'] = 77;
		$service->on_course_enrolled( 55, 30, 42 );

		// Course not found.
		$this->course                = null;
		$this->user_item_ids['9:30'] = 78;
		$service->on_course_enrolled( 55, 30, 9 );

		// Missing author: only the student.
		$this->course                = $this->make_course( 0 );
		$this->user_item_ids['9:30'] = 78;
		$service->on_course_enrolled( 55, 30, 9 );

		$this->assertCount( 2, $service->created );
		$this->assertSame( array( 42 ), $service->created[0]['user_ids'], 'student is the author: one row' );
		$this->assertSame( array( 9 ), $service->created[1]['user_ids'] );
		$this->assertSame(
			array( array( 7, 30 ), array( 42, 30 ), array( 9, 30 ), array( 9, 30 ) ),
			$this->find_user_item_calls
		);
	}

	public function test_course_enrolled_by_admin_notifies_only_the_student(): void {
		$service = $this->make_service();
		$this->user_item_ids['7:30'] = 88;
		$this->manual                = array( '7:30' );
		$this->course                = $this->make_course();

		// Assign tool (no order), then manual order.
		$service->on_course_enrolled( 0, 30, 7 );
		$service->on_course_enrolled( 55, 30, 7 );

		$this->assertCount( 2, $service->created );
		foreach ( $service->created as $call ) {
			$this->assertSame( array( 7 ), $call['user_ids'] );
			$this->assertSame(
				array(
					'user_id'   => 7,
					'course_id' => 30,
					'is_manual' => true,
				),
				$call['payload']
			);
		}
		$this->assertSame( 'course_enrolled:88', $service->created[0]['args']['event_key'] );
		$this->assertSame( 'course_enrolled:55:30:7', $service->created[1]['args']['event_key'] );
	}

	public function test_course_finished_normalizes_both_hook_variants(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();
		$this->user_item_ids['7:30'] = 66;
		$this->ref_ids['7:30']       = 55;

		// UserCourseModel variant: third arg is already the user_item_id.
		$service->on_course_finished( 30, 7, 88 );
		// LP_Abstract_User variant: third arg is the complete() result (bool) -> resolve.
		$service->on_course_finished( 30, 7, true );

		$this->assertCount( 2, $service->created );
		$this->assertSame( 'course_finished:88:55', $service->created[0]['args']['event_key'] );
		$this->assertSame( 'course_finished:66:55', $service->created[1]['args']['event_key'] );
		// Both variants read the record for its order ID.
		$this->assertSame( array( array( 7, 30 ), array( 7, 30 ) ), $this->find_user_item_calls );
		$this->assertSame( 'course_finished', $service->created[0]['type'] );
		$this->assertSame( array( 7, 42 ), $service->created[0]['user_ids'] );
		$this->assertSame(
			array(
				'user_id'   => 7,
				'course_id' => 30,
			),
			$service->created[0]['payload']
		);
	}

	public function test_order_completed_again_recreating_the_user_item_keeps_the_same_enrolled_key(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();

		// Order 55 completes: user_item 88. Set to processing, then completed again: LearnPress
		// deletes the user_item and creates 99, and fires the enrolled hook again.
		$this->user_item_ids['7:30'] = 88;
		$service->on_course_enrolled( 55, 30, 7 );
		$this->user_item_ids['7:30'] = 99;
		$service->on_course_enrolled( 55, 30, 7 );

		$event_keys = array_column( array_column( $service->created, 'args' ), 'event_key' );
		// Same event_key: create_notification() reuses the message and attaches nobody new.
		$this->assertSame( array( 'course_enrolled:55:30:7', 'course_enrolled:55:30:7' ), $event_keys );
	}

	public function test_repurchase_keeping_the_user_item_gets_new_enrolled_and_finished_keys(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();

		// First purchase (order 55) enrolls and finishes on user_item 88.
		$this->user_item_ids['7:30'] = 88;
		$this->ref_ids['7:30']       = 55;
		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		// Repurchase "keep progress" (order 70): same user_item 88, its ref_id becomes 70.
		$this->ref_ids['7:30'] = 70;
		$service->on_course_enrolled( 70, 30, 7 );
		$service->on_course_finished( 30, 7, true );

		$event_keys = array_column( array_column( $service->created, 'args' ), 'event_key' );
		$this->assertSame(
			array( 'course_enrolled:55:30:7', 'course_finished:88:55', 'course_enrolled:70:30:7', 'course_finished:88:70' ),
			$event_keys
		);
	}

	public function test_repurchase_resetting_the_user_item_gets_new_keys(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();

		$this->user_item_ids['7:30'] = 88;
		$this->ref_ids['7:30']       = 55;
		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		// Repurchase "reset" (order 70): new user_item 99.
		$this->user_item_ids['7:30'] = 99;
		$this->ref_ids['7:30']       = 70;
		$service->on_course_enrolled( 70, 30, 7 );
		$service->on_course_finished( 30, 7, 99 );

		$event_keys = array_column( array_column( $service->created, 'args' ), 'event_key' );
		$this->assertSame(
			array( 'course_enrolled:55:30:7', 'course_finished:88:55', 'course_enrolled:70:30:7', 'course_finished:99:70' ),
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

		// One message for buyers and admins; each change to completed makes a new message (time in event_key).
		$this->assertCount( 1, $service->created );
		$call = $service->created[0];
		$this->assertSame( 'order_completed', $call['type'] );
		$this->assertSame( array( 7, 8, 1, 3 ), array_values( $call['user_ids'] ) );
		$this->assertSame( array( 'event_key' ), array_keys( $call['args'] ) );
		$this->assertMatchesRegularExpression( '/^order_completed:50:\d+$/', $call['args']['event_key'] );
		$this->assertSame(
			array(
				'user_id'  => 7,
				'order_id' => 50,
			),
			$call['payload']
		);
	}

	public function test_order_completed_skips_admins_for_manual_orders(): void {
		$service            = $this->make_service();
		$service->admin_ids = array( 1 );

		Functions\when( 'learn_press_get_order' )->justReturn( $this->make_order( 19.99, array( 7 ), true ) );
		$service->on_order_completed( 50 );

		$this->assertCount( 1, $service->created );
		$this->assertSame( array( 7 ), array_values( $service->created[0]['user_ids'] ) );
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
		$this->assertSame( array( 1 ), array_values( $service->created[0]['user_ids'] ) );
		$this->assertSame( 0, $service->created[0]['payload']['user_id'] );

		// Free order never notifies admins either.
		$service->created = array();
		$GLOBALS['test_orders'][50] = $free_order;
		$service->on_order_completed( 50 );
		$this->assertSame( array(), $service->created );
	}

	public function test_settings_decide_the_recipients_of_course_events(): void {
		$service                     = $this->make_service();
		$this->course                = $this->make_course();
		$this->user_item_ids['7:30'] = 88;

		foreach ( array( 'course_enrolled', 'course_finished' ) as $type ) {
			$run = static fn() => 'course_enrolled' === $type
				? $service->on_course_enrolled( 55, 30, 7 )
				: $service->on_course_finished( 30, 7, 88 );

			$service->created      = array();
			\LP_Settings::$options = array( "noti_student_{$type}" => 'no' );
			$run();
			$this->assertSame( array( 42 ), $service->created[0]['user_ids'], "{$type}: instructor only" );

			\LP_Settings::$options = array( "noti_instructor_{$type}" => 'no' );
			$run();
			$this->assertSame( array( 7 ), $service->created[1]['user_ids'], "{$type}: student only" );

			\LP_Settings::$options["noti_student_{$type}"] = 'no';
			$run();
			$this->assertCount( 2, $service->created, "{$type}: nobody, no message" );
		}
	}

	public function test_setting_falls_back_to_its_default_until_saved(): void {
		$service = $this->make_service();

		$this->assertTrue( $service->is_setting_on( 'noti_bell_menu' ) );
		$this->assertFalse( $service->is_setting_on( 'noti_bell_course_player', 'no' ) );

		\LP_Settings::$options = array( 'noti_bell_course_player' => 'yes' );
		$this->assertTrue( $service->is_setting_on( 'noti_bell_course_player', 'no' ) );
	}

	public function test_admin_ids_filter_gets_the_type(): void {
		Functions\when( 'get_users' )->justReturn( array( '1', '3' ) );
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $ids, $type ) => 'learn-press/notification/admin-ids' === $hook && 'order_completed' === $type ? array( '9' ) : $ids
		);
		$method = new \ReflectionMethod( NotificationService::class, 'get_admin_ids' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$service = ( new ReflectionClass( NotificationService::class ) )->newInstanceWithoutConstructor();

		$this->assertSame( array( 9 ), $method->invoke( $service, 'order_completed' ) );
		$this->assertSame( array( 1, 3 ), $method->invoke( $service, 'quiz_finished' ) );
	}

	public function test_course_events_also_notify_all_admins(): void {
		$service                     = $this->make_service();
		$service->admin_ids          = array( 1, 42, 3 );
		$this->course                = $this->make_course();
		$this->user_item_ids['7:30'] = 88;
		$this->user_item_ids['3:30'] = 89;

		// Author 42 is an admin too: one row.
		$service->on_course_finished( 30, 7, 88 );
		$this->assertSame( array( 7, 42, 1, 3 ), $service->created[0]['user_ids'] );

		// Instructor setting off: no author, no admins.
		\LP_Settings::$options = array( 'noti_instructor_course_finished' => 'no' );
		$service->on_course_finished( 30, 7, 88 );
		$this->assertSame( array( 7 ), $service->created[1]['user_ids'] );

		// The student is an admin and the student setting is off.
		\LP_Settings::$options = array( 'noti_student_course_finished' => 'no' );
		$service->on_course_finished( 30, 3, 89 );
		$this->assertSame( array( 42, 1 ), $service->created[2]['user_ids'] );

		// Enrolled by an admin: only the student.
		$this->manual = array( '7:30' );
		$service->on_course_enrolled( 0, 30, 7 );
		$this->assertSame( array( 7 ), $service->created[3]['user_ids'] );
	}

	public function test_admin_order_setting_never_affects_buyers(): void {
		$service               = $this->make_service();
		$service->admin_ids    = array( 1 );
		\LP_Settings::$options = array( 'noti_admin_order_completed' => 'no' );
		Functions\when( 'learn_press_get_order' )->justReturn( $this->make_order( 19.99, array( 7 ) ) );

		$service->on_order_completed( 50 );

		$this->assertSame( array( 7 ), array_values( $service->created[0]['user_ids'] ) );
	}

	public function test_quiz_finished_handles_both_hook_variants_and_settings(): void {
		$service      = $this->make_service();
		$this->course = $this->make_course();

		$quiz_class = Mockery::mock( 'overload:' . UserQuizModel::class );
		$quiz_class->shouldReceive( 'get_user_item_id' )->andReturn( 91 );
		$find_calls = array();
		$quiz_class->shouldReceive( 'find_user_item' )->andReturnUsing(
			static function ( ...$args ) use ( &$find_calls ) {
				$find_calls[] = $args;

				return new UserQuizModel();
			}
		);

		$service->on_quiz_finished( 40, 30, 7, new UserQuizModel() );
		$service->on_quiz_finished( 40, 30, 7 );

		$this->assertSame( array( array( 7, 40, LP_QUIZ_CPT, 30, LP_COURSE_CPT ) ), $find_calls, 'loaded only when the hook has no model' );
		$this->assertCount( 2, $service->created );
		foreach ( $service->created as $call ) {
			$this->assertSame( 'quiz_finished', $call['type'] );
			$this->assertSame( array( 7, 42 ), $call['user_ids'] );
			$this->assertSame(
				array(
					'user_id'      => 7,
					'course_id'    => 30,
					'quiz_id'      => 40,
					'user_item_id' => 91,
				),
				$call['payload']
			);
			// The time makes a retake (same user_item) a new message.
			$this->assertMatchesRegularExpression( '/^quiz_finished:91:\d+$/', $call['args']['event_key'] );
		}

		\LP_Settings::$options = array( 'noti_instructor_quiz_finished' => 'no' );
		$service->on_quiz_finished( 40, 30, 7, new UserQuizModel() );
		$this->assertSame( array( 7 ), $service->created[2]['user_ids'] );

		// Guest, or no course: nothing.
		$service->on_quiz_finished( 40, 30, 0, new UserQuizModel() );
		$service->on_quiz_finished( 40, 0, 7, new UserQuizModel() );
		$this->assertCount( 3, $service->created );
	}

	private function stub_comments(): void {
		Functions\when( 'get_comment' )->alias( fn( $id ) => $this->comments[ (int) $id ] ?? null );
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => in_array( $id, array( 60, 61 ), true ) ? LP_LESSON_CPT : 'post' );
		Functions\when( 'get_comment_meta' )->alias( fn( $id ) => $this->comment_meta[ $id ] ?? '' );
		Functions\when( 'add_comment_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->comment_meta[ $id ] = $value;
			}
		);
	}

	private function add_comment( int $id, int $user_id, int $parent_id = 0, int $post_id = 60 ): \WP_Comment {
		$this->comments[ $id ] = new \WP_Comment(
			array(
				'comment_ID'      => (string) $id,
				'comment_post_ID' => (string) $post_id,
				'comment_parent'  => (string) $parent_id,
				'user_id'         => (string) $user_id,
			)
		);

		return $this->comments[ $id ];
	}

	public function test_comment_reply_notifies_the_parent_author(): void {
		$this->stub_comments();
		$service             = $this->make_service();
		$this->course        = $this->make_course();
		\LP_Request::$params = array( 'comment-post-item-course' => 30 );

		$this->add_comment( 1, 7 );
		$service->on_comment_post( 1, 1 );
		$this->assertSame( array(), $service->created, 'not a reply' );
		$this->assertSame( 30, $this->comment_meta[1] );

		// Approved at once.
		$this->add_comment( 2, 8, 1 );
		$service->on_comment_post( 2, 1 );
		$this->assertSame( array( 7 ), $service->created[0]['user_ids'] );
		$this->assertSame(
			array(
				'user_id'    => 8,
				'course_id'  => 30,
				'comment_id' => 2,
			),
			$service->created[0]['payload']
		);
		$this->assertSame( 'comment_reply:2', $service->created[0]['args']['event_key'] );

		// Pending, approved later in a request without the form field.
		$pending = $this->add_comment( 3, 0, 1 );
		$service->on_comment_post( 3, 0 );
		$this->assertCount( 1, $service->created );
		\LP_Request::$params = array();
		$service->on_comment_status_changed( 'spam', 'unapproved', $pending );
		$this->assertCount( 1, $service->created );
		$service->on_comment_status_changed( 'approved', 'unapproved', $pending );
		$this->assertCount( 2, $service->created );
		$this->assertSame( 0, $service->created[1]['payload']['user_id'], 'guest replies count too' );

		// Reply from wp-admin has no form field: course of the parent comment.
		$this->add_comment( 4, 42, 1 );
		$service->on_comment_post( 4, 1 );
		$this->assertSame( 30, $service->created[2]['payload']['course_id'] );
	}

	public function test_comment_reply_skips_what_must_not_notify(): void {
		$this->stub_comments();
		$service             = $this->make_service();
		$this->course        = $this->make_course();
		\LP_Request::$params = array( 'comment-post-item-course' => 30 );
		$this->add_comment( 1, 7 );
		$this->add_comment( 2, 0 );

		$this->add_comment( 10, 7, 1 );      // Reply to oneself.
		$this->add_comment( 11, 8, 2 );      // Parent is a guest.
		$this->add_comment( 12, 8, 1, 61 );  // Lesson not in the posted course.
		$this->add_comment( 13, 8, 1, 99 );  // Not a lesson.
		$this->add_comment( 14, 8, 1 );      // Spam.
		foreach ( array( 10, 11, 12, 13 ) as $id ) {
			$service->on_comment_post( $id, 1 );
		}
		$service->on_comment_post( 14, 'spam' );
		$this->assertArrayNotHasKey( 12, $this->comment_meta );
		$this->assertArrayNotHasKey( 13, $this->comment_meta );

		\LP_Settings::$options = array( 'noti_student_comment_reply' => 'no' );
		$this->add_comment( 15, 8, 1 );
		$service->on_comment_post( 15, 1 );

		$this->assertSame( array(), $service->created );
	}

	public function test_per_event_disable_filters_skip_notification_creation(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value ) => 'learn-press/notification/event/course_enrolled' === $hook ? false : $value
		);

		$service         = $this->make_service();
		$this->course = $this->make_course();
		$this->user_item_ids['7:30'] = 88;

		$service->on_course_enrolled( 55, 30, 7 ); // disabled
		$service->on_course_finished( 30, 7, 88 ); // still enabled

		$this->assertCount( 1, $service->created );
		$this->assertSame( 'course_finished', $service->created[0]['type'] );
	}

	public function test_handler_failures_are_logged_without_breaking_caller(): void {
		$service         = $this->make_service();
		$this->course = $this->make_course();
		$this->user_item_ids['7:30'] = 88;
		$service->create_exception      = new Exception( 'DB insert failed' );

		$service->on_course_enrolled( 55, 30, 7 );
		$service->on_course_finished( 30, 7, 88 );

		$this->assertSame( array(), $service->created );
		$this->assertSame( array( 'DB insert failed', 'DB insert failed' ), \LP_Debug::$logged );
	}
}
