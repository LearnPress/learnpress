<?php

namespace LearnPress\Services;

use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Helpers\LPDateTime;
use LearnPress\Helpers\Singleton;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserModel;
use LP_Debug;

defined( 'ABSPATH' ) || exit;

/**
 * Core service API for LearnPress in-app notifications.
 *
 * The payload stores only IDs (user, course, order); the text is built at render time
 * by NotificationTemplate. Every read/mutation method scopes strictly to the explicit
 * $user_id parameter.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationService {
	use Singleton;

	const CRON_HOOK           = 'learn-press/notification/cron-cleanup';
	const DELETED_USER_HOOK   = 'learn-press/notification/deleted-user-cleanup';
	const CLEANUP_BATCH_LIMIT = 500;
	const CLEANUP_MAX_BATCHES = 5;
	const DEFAULT_LIST_LIMIT  = 20;
	const MAX_LIST_LIMIT      = 50;
	const MAX_TYPE_LENGTH     = 100;
	const MAX_EVENT_KEY_LEN   = 191;

	/**
	 * Initialize hooks: core events creating notifications (Step 12 adds maintenance).
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'learnpress/user/course-enrolled', array( $this, 'on_course_enrolled' ), 10, 3 );
		add_action( 'learn-press/user-course-finished', array( $this, 'on_course_finished' ), 10, 3 );
		add_action( 'learn-press/order/status-completed', array( $this, 'on_order_completed' ), 10, 2 );

		// Maintenance: deleted-user cleanup and a bounded daily cron job.
		add_action( 'deleted_user', array( $this, 'on_deleted_user' ) );
		add_action( self::DELETED_USER_HOOK, array( $this, 'on_deleted_user' ) );
		add_action( 'learn-press/deactivate', array( $this, 'clear_cron_schedule' ) );

		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
		add_action( self::CRON_HOOK, array( $this, 'run_cleanup' ) );
	}

	/**
	 * Remove all recipient rows of a deleted user in bounded batches, then
	 * delete only the affected messages that became orphaned (never scans the
	 * whole messages table). Rows left after max batches are handled by a
	 * follow-up single cron event, so nothing stays behind.
	 *
	 * @param mixed $user_id Deleted user ID.
	 *
	 * @return void
	 */
	public function on_deleted_user( $user_id ) {
		try {
			$user_id = (int) $user_id;
			if ( $user_id <= 0 ) {
				return;
			}

			$user_db     = $this->get_user_db();
			$limit       = $this->cleanup_batch_limit();
			$max_batches = $this->cleanup_max_batches();
			$affected    = array();
			$has_more    = false;

			for ( $i = 0; $i < $max_batches; $i++ ) {
				$rows     = $user_db->get_user_rows_batch( $user_id, $limit );
				$has_more = count( $rows ) >= $limit;
				if ( empty( $rows ) ) {
					break;
				}

				$row_ids = array();
				foreach ( $rows as $row ) {
					$row_ids[]                               = (int) $row->id;
					$affected[ (int) $row->notification_id ] = (int) $row->notification_id;
				}

				$user_db->delete_by_ids( $row_ids );

				if ( ! $has_more ) {
					break;
				}
			}

			if ( $has_more ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::DELETED_USER_HOOK, array( $user_id ) );
			}

			if ( empty( $affected ) ) {
				return;
			}

			$this->delete_orphan_messages( array_values( $affected ) );
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Daily bounded cleanup: orphaned messages (no remaining recipients).
	 * Does at most `max_batches * batch_limit` rows per run.
	 *
	 * @return void
	 */
	public function run_cleanup() {
		try {
			$message_db  = $this->get_message_db();
			$limit       = $this->cleanup_batch_limit();
			$max_batches = $this->cleanup_max_batches();

			// Orphaned messages (no remaining recipients).
			for ( $i = 0; $i < $max_batches; $i++ ) {
				$orphans = $message_db->get_orphan_ids_batch( $limit );
				if ( empty( $orphans ) ) {
					break;
				}

				$message_db->delete_by_ids( $orphans );

				if ( count( $orphans ) < $limit ) {
					break;
				}
			}
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Clear the notification cleanup schedule on plugin deactivation.
	 *
	 * @return void
	 */
	public function clear_cron_schedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * @return int Rows per cleanup batch (filterable, clamped to the DB cap).
	 */
	protected function cleanup_batch_limit(): int {
		$limit = (int) apply_filters(
			'learn-press/notification/cleanup/batch-size',
			self::CLEANUP_BATCH_LIMIT
		);

		return max( 1, min( NotificationUserDB::MAX_BATCH_LIMIT, $limit ) );
	}

	/**
	 * @return int Maximum batches per cleanup run (filterable).
	 */
	protected function cleanup_max_batches(): int {
		return max(
			1,
			(int) apply_filters(
				'learn-press/notification/cleanup/max-batches',
				self::CLEANUP_MAX_BATCHES
			)
		);
	}

	/**
	 * @return NotificationUserDB
	 */
	protected function get_user_db(): NotificationUserDB {
		return NotificationUserDB::getInstance();
	}

	/**
	 * @return NotificationMessageDB
	 */
	protected function get_message_db(): NotificationMessageDB {
		return NotificationMessageDB::getInstance();
	}

	/**
	 * Create a `course_enrolled` notification for the course author/instructor, or only for
	 * the student when an admin added the course (assign tool or manual order).
	 *
	 * The hook arguments are ( ref/order ID, course ID, user ID ). Dedupe is per order:
	 * an order set to completed again (LearnPress then recreates the user_item) notifies
	 * nothing new, a repurchase with a new order notifies again (even when the repurchase
	 * keeps the old user_item). Without an order ID the user_item_id is the scope.
	 *
	 * @param mixed $order_id  Order/ref ID from the hook.
	 * @param mixed $course_id Course ID.
	 * @param mixed $user_id   User ID.
	 *
	 * @return void
	 */
	public function on_course_enrolled( $order_id, $course_id, $user_id ) {
		try {
			if ( ! $this->is_event_enabled( 'course_enrolled' ) ) {
				return;
			}

			$user_id   = (int) $user_id;
			$course_id = (int) $course_id;
			if ( $user_id <= 0 || $course_id <= 0 ) {
				return;
			}

			// Must not use the cache
			$userCourseModel = UserCourseModel::find( $user_id, $course_id );
			$user_item_id    = $userCourseModel ? $userCourseModel->get_user_item_id() : 0;
			if ( $user_item_id <= 0 ) {
				return;
			}

			$course = CourseModel::find( $course_id, true );
			if ( ! $course instanceof CourseModel ) {
				return;
			}

			$order_id  = (int) $order_id;
			$event_key = $order_id > 0
				? "course_enrolled:{$order_id}:{$course_id}:{$user_id}"
				: "course_enrolled:{$user_item_id}";

			$payload = array(
				'user_id'   => $user_id,
				'course_id' => $course_id,
			);
			if ( $userCourseModel->is_add_via_manual() ) {
				// An admin added the course: tell only the student.
				$payload['is_manual'] = true;
				$recipient_id         = $user_id;
			} else {
				// Notify the course author/instructor, not the enrolling student.
				$recipient_id = $this->get_course_author_id( $course, $course_id );
			}

			if ( $recipient_id <= 0 ) {
				return;
			}

			$this->create(
				'course_enrolled',
				$payload,
				array( $recipient_id ),
				array( 'event_key' => $event_key )
			);
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Create a `course_finished` notification for the course author/instructor.
	 *
	 * Core fires this hook twice with different third arguments: UserCourseModel
	 * passes the user_item_id (int), LP_Abstract_User passes the complete() result
	 * (bool). Non-positive values fall back to the user-course record.
	 * Dedupe is per user_item and order (`ref_id`): a repurchase that keeps the old
	 * user_item gets a new order, so finishing again notifies again.
	 *
	 * @param mixed $course_id Course ID.
	 * @param mixed $user_id   User ID.
	 * @param mixed $result    user_item_id (int) or complete() result (bool).
	 *
	 * @return void
	 */
	public function on_course_finished( $course_id, $user_id, $result = null ) {
		try {
			if ( ! $this->is_event_enabled( 'course_finished' ) ) {
				return;
			}

			$user_id   = (int) $user_id;
			$course_id = (int) $course_id;
			if ( $user_id <= 0 || $course_id <= 0 ) {
				return;
			}

			$userCourseModel = UserCourseModel::find( $user_id, $course_id );
			$user_item_id    = is_numeric( $result ) && (int) $result > 0
				? (int) $result
				: ( $userCourseModel ? $userCourseModel->get_user_item_id() : 0 );
			if ( $user_item_id <= 0 ) {
				return;
			}
			$ref_id = $userCourseModel ? (int) $userCourseModel->ref_id : 0;

			$course = CourseModel::find( $course_id, true );
			if ( ! $course instanceof CourseModel ) {
				return;
			}

			$author_id = $this->get_course_author_id( $course, $course_id );
			if ( $author_id <= 0 ) {
				return;
			}

			$this->create(
				'course_finished',
				array(
					'user_id'   => $user_id,
					'course_id' => $course_id,
				),
				array( $author_id ),
				array( 'event_key' => "course_finished:{$user_item_id}:{$ref_id}" )
			);
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Course author ID. post_author on learnpress_courses can be stale/0 for courses
	 * created before the table was synced — fall back to the post record.
	 *
	 * @param CourseModel $course    Course.
	 * @param int         $course_id Course ID.
	 *
	 * @return int
	 */
	protected function get_course_author_id( CourseModel $course, int $course_id ): int {
		$author_id = (int) $course->post_author;

		return $author_id > 0 ? $author_id : (int) get_post_field( 'post_author', $course_id );
	}

	/**
	 * Create one `order_completed` message per completion of a paid order (event_key `order_completed:{order_id}:{time}`)
	 * for the order's valid users and the administrators (admins get it for guest orders too,
	 * but not for manual orders: an admin created those).
	 * The template words it and links it per recipient: buyers see their profile order, others
	 * the order edit screen. Each change to completed creates a new message (time in
	 * event_key), so completed -> processing -> completed notifies twice. Free orders (total <= 0) create nothing.
	 *
	 * @param mixed $order_id Order ID.
	 *
	 * @return void
	 */
	public function on_order_completed( $order_id ) {
		try {
			if ( ! $this->is_event_enabled( 'order_completed' ) ) {
				return;
			}

			$order_id = (int) $order_id;
			if ( $order_id <= 0 ) {
				return;
			}

			$order = learn_press_get_order( $order_id );
			if ( ! $order || (float) $order->get_total() <= 0 ) {
				return;
			}

			$user_ids = array_filter(
				array_map( 'intval', $order->get_users() ),
				static fn( $id ) => $id > 0
			);

			$recipient_ids = $order->is_manual() ? $user_ids : array_merge( $user_ids, $this->get_admin_ids() );
			if ( empty( $recipient_ids ) ) {
				return;
			}

			$this->create(
				'order_completed',
				array(
					// Buyer (0 for a guest order).
					'user_id'  => $user_ids ? (int) reset( $user_ids ) : 0,
					'order_id' => $order_id,
				),
				$recipient_ids,
				array(
					// Time suffix: each change to completed is a new event, hence a new message.
					'event_key' => 'order_completed:' . $order_id . ':' . time(),
				)
			);
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Administrators notified about completed orders.
	 * Filter `learn-press/notification/order-completed/admin-ids` to change the list.
	 *
	 * @return int[]
	 */
	protected function get_admin_ids(): array {
		$ids = (array) apply_filters(
			'learn-press/notification/order-completed/admin-ids',
			get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
				)
			)
		);

		return $this->sanitize_positive_ids( $ids );
	}

	/**
	 * Whether a core event may create notifications.
	 * Return false from `learn-press/notification/event/{type}` to disable it.
	 *
	 * @param string $type Notification type (course_enrolled, course_finished, order_completed).
	 *
	 * @return bool
	 */
	protected function is_event_enabled( string $type ): bool {
		return (bool) apply_filters( "learn-press/notification/event/{$type}", true );
	}

	/**
	 * Create a notification (or reuse an existing message matching event_key)
	 * and attach recipients in bounded batches.
	 *
	 * A user already attached to the message gets no new row (UNIQUE user + notification).
	 * For an event that can repeat, put a time suffix in `event_key` to get a new message.
	 *
	 * Fires `learn-press/notification/created` after recipient attachment with
	 * `( int $notification_id, int[] $inserted_user_ids, array $payload, string $type )`
	 * only when at least one new recipient row was inserted.
	 *
	 * @param string               $type     Notification type slug (e.g. course_enrolled).
	 * @param array<string, mixed> $payload  IDs the type needs, e.g. user_id, course_id.
	 * @param array<int, mixed>    $user_ids Recipient user IDs.
	 * @param array<string, mixed> $args     Optional: event_key, created_at.
	 *
	 * @return int Notification ID, or 0 when no valid recipients remain.
	 * @throws Exception When type, payload, URLs, or optional args are invalid or DB fails.
	 */
	public function create( string $type, array $payload, array $user_ids, array $args = array() ): int {
		$normalized_type    = $this->validate_type( $type );
		$normalized_payload = $this->sanitize_data_tree( $payload );
		if ( empty( $normalized_payload ) ) {
			throw new Exception( 'Notification payload cannot be empty.' );
		}

		$event_key  = $this->validate_event_key( $args['event_key'] ?? null );
		$created_at = $this->validate_optional_utc_datetime( $args['created_at'] ?? null, 'created_at' )
			?? gmdate( LPDateTime::FORMAT_MYSQL );

		$normalized_users = $this->sanitize_positive_ids( $user_ids );
		if ( empty( $normalized_users ) ) {
			return 0;
		}

		/**
		 * Filter the data used to build the notification message model.
		 *
		 * Only `event_key` and `created_at` are read back (and validated); `type` is fixed.
		 *
		 * @param array<string, mixed> $message_data Keys: type, event_key, created_at.
		 * @param array<string, mixed> $payload      Normalized payload.
		 * @param int[]                $user_ids     Normalized recipient user IDs.
		 * @param array<string, mixed> $args         Args passed to create().
		 */
		$message_data = apply_filters(
			'learn-press/notification/message-data',
			array(
				'type'       => $normalized_type,
				'event_key'  => $event_key,
				'created_at' => $created_at,
			),
			$normalized_payload,
			$normalized_users,
			$args
		);

		if ( ! is_array( $message_data ) ) {
			throw new Exception( 'Invalid notification message data.' );
		}

		$message = new NotificationMessageModel(
			array(
				'type'       => $normalized_type,
				'event_key'  => $event_key,
				'created_at' => $created_at,
			)
		);
		$message->set_payload_data( $normalized_payload );
		$notification_id = $message->save()->get_notification_id();

		$inserted_user_ids = NotificationUserDB::getInstance()->insert_recipients(
			$notification_id,
			$normalized_users,
			$created_at
		);

		if ( ! empty( $inserted_user_ids ) ) {
			do_action(
				'learn-press/notification/created',
				$notification_id,
				$inserted_user_ids,
				$normalized_payload,
				$normalized_type
			);
		}

		return $notification_id;
	}

	/**
	 * Get cursor-paginated inbox notifications for a user (newest first by recipient ID).
	 *
	 * Never reads `user_id` from `$args` so forged request params cannot cross user boundaries.
	 *
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $args    Optional: before_id (int), limit (int, 1..50), only_unread (bool).
	 *
	 * @return array{items: NotificationUserModel[], has_more: bool, next_cursor: int|null}
	 * @throws Exception
	 */
	public function get_list( int $user_id, array $args = array() ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'       => array(),
				'has_more'    => false,
				'next_cursor' => null,
			);
		}

		$limit = isset( $args['limit'] ) && is_numeric( $args['limit'] )
			? (int) $args['limit']
			: self::DEFAULT_LIST_LIMIT;
		$limit = max( 1, min( self::MAX_LIST_LIMIT, $limit ) );

		$before_id = isset( $args['before_id'] ) && is_numeric( $args['before_id'] ) && (int) $args['before_id'] > 0
			? (int) $args['before_id']
			: 0;

		$rows     = NotificationUserDB::getInstance()->get_inbox_rows(
			$user_id,
			$limit + 1,
			$before_id,
			! empty( $args['only_unread'] )
		);
		$has_more = count( $rows ) > $limit;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		$items = array_map( array( self::class, 'item_from_row' ), $rows );

		$this->prime_display_cache( $items );

		$last_item   = ! empty( $items ) ? end( $items ) : null;
		$next_cursor = $has_more && $last_item instanceof NotificationUserModel ? $last_item->get_id() : null;

		return array(
			'items'       => $items,
			'has_more'    => $has_more,
			'next_cursor' => $next_cursor,
		);
	}

	/**
	 * One numbered page of the inbox for the Profile table.
	 *
	 * @param int   $user_id User ID.
	 * @param array $args    See NotificationUserDB::get_notifications_by_user().
	 *
	 * @return array{items:NotificationUserModel[], total:int}
	 * @throws Exception
	 */
	public function get_notifications_by_user( int $user_id, array $args ): array {
		$total = 0;
		$rows  = NotificationUserDB::getInstance()->get_notifications_by_user( $user_id, $args, $total );

		$items = array_map( array( self::class, 'item_from_row' ), $rows );
		$this->prime_display_cache( $items );

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Recipient model from an inbox row joined with its message columns (type, payload, event_key,
	 * message_created_at): the message is embedded so the list needs no query per row.
	 *
	 * @param array<string, mixed>|object $row Joined row.
	 *
	 * @return NotificationUserModel
	 */
	public static function item_from_row( $row ): NotificationUserModel {
		$raw  = (array) $row;
		$item = new NotificationUserModel( $raw );

		if ( array_key_exists( 'type', $raw ) || array_key_exists( 'payload', $raw ) ) {
			$item->message = new NotificationMessageModel(
				array(
					'notification_id' => $item->notification_id,
					'type'            => $raw['type'] ?? '',
					'payload'         => $raw['payload'] ?? '',
					'event_key'       => $raw['event_key'] ?? null,
					'created_at'      => $raw['message_created_at'] ?? ( $raw['created_at'] ?? '' ),
				)
			);
		}

		return $item;
	}

	/**
	 * Notification types and their labels, used by the type filter and the item labels.
	 *
	 * @return array<string, string> [ 'key_type' => 'label_type' ]
	 */
	public static function get_types(): array {
		return (array) apply_filters(
			'learn-press/notification/types',
			array(
				'course_enrolled'       => __( 'Student Enrolled', 'learnpress' ),
				'course_finished'       => __( 'Course Completed', 'learnpress' ),
				'order_completed'       => __( 'Order Completed', 'learnpress' ),
			)
		);
	}

	/**
	 * @param int $user_id User ID.
	 *
	 * @return string Avatar URL, '' when the user is gone.
	 */
	public function get_avatar( int $user_id ): string {
		$user = UserModel::find( $user_id, true );

		return $user ? $user->get_avatar_url() : '';
	}

	/**
	 * Load the users and posts of one page in one query each.
	 * shortcut: covers WordPress caches only, not LearnPress model or order item reads.
	 *
	 * @param NotificationUserModel[] $items Page rows.
	 *
	 * @return void
	 * @throws Exception
	 */
	protected function prime_display_cache( array $items ): void {
		if ( ! function_exists( 'cache_users' )
			|| ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$user_ids = array();
		$post_ids = array();
		foreach ( $items as $item ) {
			$message    = $item->get_message_model();
			$payload    = $message ? $message->get_payload_data() : array();
			$user_ids[] = (int) ( $payload['user_id'] ?? 0 );
			$post_ids[] = (int) ( $payload['course_id'] ?? 0 );
			$post_ids[] = (int) ( $payload['order_id'] ?? 0 );
		}

		cache_users( $this->sanitize_positive_ids( $user_ids ) );
		_prime_post_caches( $this->sanitize_positive_ids( $post_ids ) );
	}

	/**
	 * Count notifications of a user: all (`total`) and `unread`.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array{total:int, unread:int}
	 * @throws Exception
	 */
	public function count_inbox( int $user_id ): array {
		return NotificationUserDB::getInstance()->count_inbox( $user_id );
	}

	/**
	 * Count unread notifications for a user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int
	 * @throws Exception
	 */
	public function count_unread( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		return NotificationUserDB::getInstance()->count_unread( $user_id );
	}

	/**
	 * Mark a single inbox notification as read, strictly scoped to $user_id.
	 * Idempotent when the user's notification is already read; returns false for forged/missing IDs.
	 *
	 * @param int $user_id User ID.
	 * @param int $id      Recipient row ID.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function mark_read( int $user_id, int $id ): bool {
		if ( $user_id <= 0 || $id <= 0 ) {
			return false;
		}

		$item = NotificationUserModel::find_by_user( $user_id, $id );
		if ( ! $item ) {
			return false;
		}

		if ( ! $item->is_read() ) {
			$item->read_at = gmdate( 'Y-m-d H:i:s' );
			$item->save();
		}

		return true;
	}

	/**
	 * Mark a single notification as unread again for $user_id.
	 * Idempotent when already unread; returns false for forged/missing IDs.
	 *
	 * @param int $user_id User ID.
	 * @param int $id      Recipient row ID.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function mark_unread( int $user_id, int $id ): bool {
		if ( $user_id <= 0 || $id <= 0 ) {
			return false;
		}

		$item = NotificationUserModel::find_by_user( $user_id, $id );
		if ( ! $item ) {
			return false;
		}

		if ( $item->is_read() ) {
			$item->read_at = null;
			$item->save();
		}

		return true;
	}

	/**
	 * Mark all unread notifications as read for $user_id.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int Number of newly marked rows.
	 * @throws Exception
	 */
	public function mark_all_read( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		return NotificationUserDB::getInstance()->mark_all_read( $user_id );
	}

	/**
	 * Delete one recipient row of $user_id; the message goes too when this was its last recipient.
	 * Returns false for forged/missing IDs (other users' rows are never touched).
	 *
	 * @param int $user_id User ID.
	 * @param int $id      Recipient row ID.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function delete( int $user_id, int $id ): bool {
		if ( $user_id <= 0 || $id <= 0 ) {
			return false;
		}

		$user_db = $this->get_user_db();
		$row     = $user_db->get_by_id( $id );
		if ( ! $row || (int) $row->user_id !== $user_id || $user_db->delete( $user_id, $id ) <= 0 ) {
			return false;
		}

		// The row is gone; a failure here must not fail the user's action, the daily cron retries.
		try {
			$this->delete_orphan_messages( array( (int) $row->notification_id ) );
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}

		return true;
	}

	/**
	 * Delete the messages among $notification_ids that have no recipient left.
	 *
	 * @param int[] $notification_ids Notification IDs that just lost a recipient row.
	 *
	 * @return void
	 * @throws Exception
	 */
	protected function delete_orphan_messages( array $notification_ids ): void {
		$message_db = $this->get_message_db();
		$orphans    = $message_db->get_orphan_ids_among( $notification_ids );
		if ( ! empty( $orphans ) ) {
			$message_db->delete_by_ids( $orphans );
		}
	}

	/**
	 * Validate notification type slug.
	 *
	 * @param string $type Raw type.
	 *
	 * @return string
	 * @throws Exception
	 */
	protected function validate_type( string $type ): string {
		$trimmed = strtolower( trim( $type ) );
		if ( '' === $trimmed || strlen( $trimmed ) > self::MAX_TYPE_LENGTH || ! preg_match( '/^[a-z0-9_.:-]+$/', $trimmed ) ) {
			throw new Exception( 'Invalid notification type.' );
		}

		return $trimmed;
	}

	/**
	 * Validate optional event_key (max 191 chars for utf8mb4 unique index).
	 *
	 * @param mixed $event_key Raw event_key.
	 *
	 * @return string|null
	 * @throws Exception
	 */
	protected function validate_event_key( $event_key ): ?string {
		if ( null === $event_key ) {
			return null;
		}

		if ( ! is_scalar( $event_key ) ) {
			throw new Exception( 'Invalid notification event_key.' );
		}

		$trimmed = trim( (string) $event_key );
		if ( '' === $trimmed ) {
			return null;
		}

		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $trimmed ) : strlen( $trimmed );
		if ( $len > self::MAX_EVENT_KEY_LEN ) {
			throw new Exception( 'Notification event_key exceeds maximum length of 191 characters.' );
		}

		return $trimmed;
	}

	/**
	 * Validate optional UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @param mixed  $datetime   Raw datetime or null.
	 * @param string $field_name Field label.
	 *
	 * @return string|null
	 * @throws Exception
	 */
	protected function validate_optional_utc_datetime( $datetime, string $field_name ): ?string {
		if ( null === $datetime ) {
			return null;
		}

		if ( ! is_scalar( $datetime ) ) {
			throw new Exception( sprintf( 'Invalid %s datetime.', $field_name ) );
		}

		$trimmed = trim( (string) $datetime );
		if ( '' === $trimmed ) {
			return null;
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $trimmed ) || false === strtotime( $trimmed . ' UTC' ) ) {
			throw new Exception( sprintf( 'Invalid %s format; expected UTC Y-m-d H:i:s.', $field_name ) );
		}

		return $trimmed;
	}

	/**
	 * Recursively normalize payload values so only JSON-safe scalars/arrays are stored.
	 *
	 * @param array<mixed> $data Raw data array.
	 * @param int          $depth Recursion depth.
	 *
	 * @return array<mixed>
	 * @throws Exception When nested depth is excessive or unsupported values are passed.
	 */
	protected function sanitize_data_tree( array $data, int $depth = 0 ): array {
		if ( $depth > 5 ) {
			throw new Exception( 'Notification payload data nesting exceeds maximum depth.' );
		}

		$result = array();
		foreach ( $data as $key => $value ) {
			$clean_key = is_int( $key ) ? $key : sanitize_text_field( (string) $key );
			if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
				$result[ $clean_key ] = $value;
			} elseif ( is_float( $value ) ) {
				if ( is_nan( $value ) || is_infinite( $value ) ) {
					throw new Exception( 'Invalid float in notification payload data.' );
				}
				$result[ $clean_key ] = $value;
			} elseif ( is_string( $value ) ) {
				$result[ $clean_key ] = function_exists( 'wp_check_invalid_utf8' )
					? wp_check_invalid_utf8( $value, true )
					: $value;
			} elseif ( is_array( $value ) ) {
				$result[ $clean_key ] = $this->sanitize_data_tree( $value, $depth + 1 );
			} else {
				throw new Exception( 'Unsupported value type in notification payload data.' );
			}
		}

		return $result;
	}

	/**
	 * Normalize positive unique integers (never converting negative IDs to positive).
	 *
	 * @param array<int, mixed> $ids Raw IDs.
	 *
	 * @return int[]
	 */
	protected function sanitize_positive_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) ) {
				$val = (int) $id;
				if ( $val > 0 ) {
					$clean[ $val ] = $val;
				}
			}
		}

		return array_values( $clean );
	}
}
