<?php

namespace LearnPress\Services;

use Exception;
use LearnPress\Databases\NotificationMessageDB;
use LearnPress\Databases\NotificationUserDB;
use LearnPress\Helpers\Singleton;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Notification\NotificationMessageModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LP_Debug;

defined( 'ABSPATH' ) || exit;

/**
 * Core service API for LearnPress in-app notifications.
 *
 * Payload (version 1) is the single source of truth; content_html is rendered
 * and sanitized at creation time. Every read/mutation method scopes strictly
 * to the explicit $user_id parameter.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationService {
	use Singleton;

	const CRON_HOOK               = 'learn-press/notification/cron-cleanup';
	const DELETED_USER_HOOK       = 'learn-press/notification/deleted-user-cleanup';
	const CLEANUP_BATCH_LIMIT     = 500;
	const CLEANUP_MAX_BATCHES     = 5;
	const ARCHIVED_RETENTION_DAYS = 30;
	const PAYLOAD_VERSION         = 1;
	const DEFAULT_LIST_LIMIT      = 20;
	const MAX_LIST_LIMIT          = 50;
	const MAX_TYPE_LENGTH         = 100;
	const MAX_EVENT_KEY_LEN       = 191;
	const MAX_TITLE_LENGTH        = 500;
	const MAX_DESC_LENGTH         = 2000;
	const MAX_LABEL_LENGTH        = 120;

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

			$orphans = $this->get_message_db()->get_orphan_ids_among( array_values( $affected ) );
			if ( ! empty( $orphans ) ) {
				$this->get_message_db()->delete_by_ids( $orphans );
			}
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Daily bounded cleanup: expired messages (with their recipients),
	 * archived recipients past retention, and orphaned messages.
	 * Each phase does at most `max_batches * batch_limit` rows per run.
	 *
	 * @return void
	 */
	public function run_cleanup() {
		try {
			$user_db     = $this->get_user_db();
			$message_db  = $this->get_message_db();
			$limit       = $this->cleanup_batch_limit();
			$max_batches = $this->cleanup_max_batches();

			// 1) Expired messages: remove recipients first, then the messages.
			for ( $i = 0; $i < $max_batches; $i++ ) {
				$expired = $message_db->get_expired_ids( '', $limit );
				if ( empty( $expired ) ) {
					break;
				}

				$user_db->delete_by_notification_ids( $expired );
				$message_db->delete_by_ids( $expired );

				if ( count( $expired ) < $limit ) {
					break;
				}
			}

			// 2) Archived recipients older than the retention period.
			$retention_days = (int) apply_filters(
				'learn-press/notification/cleanup/archived-retention-days',
				self::ARCHIVED_RETENTION_DAYS
			);
			$cutoff         = gmdate( 'Y-m-d H:i:s', time() - max( 0, $retention_days ) * DAY_IN_SECONDS );
			for ( $i = 0; $i < $max_batches; $i++ ) {
				if ( $user_db->delete_old_archived_batch( $cutoff, $limit ) < $limit ) {
					break;
				}
			}

			// 3) Orphaned messages (no remaining recipients).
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
	 * Create a `course_enrolled` notification for the student.
	 *
	 * The hook arguments are ( ref/order ID, course ID, user ID ), so the
	 * user_item_id dedupe scope is resolved from the user-course record.
	 *
	 * @param mixed $ref_id    Order/ref ID from the hook (unused for the notification).
	 * @param mixed $course_id Course ID.
	 * @param mixed $user_id   User ID.
	 *
	 * @return void
	 */
	public function on_course_enrolled( $ref_id, $course_id, $user_id ) {
		try {
			if ( ! $this->is_event_enabled( 'course_enrolled' ) ) {
				return;
			}

			$user_id   = (int) $user_id;
			$course_id = (int) $course_id;
			if ( $user_id <= 0 || $course_id <= 0 ) {
				return;
			}

			$user_item_id = $this->find_user_item_id( $user_id, $course_id );
			if ( $user_item_id <= 0 ) {
				return;
			}

			$course = $this->find_course( $course_id );
			if ( ! $course instanceof CourseModel ) {
				return;
			}

			// Notify the course author/instructor, not the enrolling student.
			// post_author on learnpress_courses can be stale/0 for courses created
			// before the table was synced — fall back to the post record.
			$author_id = (int) $course->post_author;
			if ( $author_id <= 0 ) {
				$author_id = (int) get_post_field( 'post_author', $course_id );
			}
			if ( $author_id <= 0 ) {
				return;
			}

			$student      = get_userdata( $user_id );
			$student_name = $student ? $student->display_name : '';

			$this->create(
				'course_enrolled',
				array(
					'title'       => sprintf(
						// translators: 1: student display name, 2: course title.
						__( 'User %1$s have just enroll course %2$s', 'learnpress' ),
						$student_name,
						$course->get_title()
					),
					'description' => '',
					'image'       => $course->get_image_url(),
					'action'      => array(
						'label' => __( 'View course', 'learnpress' ),
						'url'   => $course->get_permalink(),
					),
					'data'        => array(
						'course_id'    => $course_id,
						'user_item_id' => $user_item_id,
						'student_id'   => $user_id,
					),
				),
				array( $author_id ),
				array( 'event_key' => 'course_enrolled:' . $user_item_id )
			);
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Create a `course_finished` notification for the student.
	 *
	 * Core fires this hook twice with different third arguments: UserCourseModel
	 * passes the user_item_id (int), LP_Abstract_User passes the complete() result
	 * (bool). Non-positive values fall back to the user-course record.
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

			$user_item_id = is_numeric( $result ) && (int) $result > 0
				? (int) $result
				: $this->find_user_item_id( $user_id, $course_id );
			if ( $user_item_id <= 0 ) {
				return;
			}

			$course = $this->find_course( $course_id );

			$this->create(
				'course_finished',
				array(
					'title'       => sprintf(
						// translators: %s: course title.
						__( 'You have finished the course "%s".', 'learnpress' ),
						$course ? $course->get_title() : ''
					),
					'description' => '',
					'image'       => $course ? $course->get_image_url() : null,
					'action'      => array(
						'label' => __( 'Review course', 'learnpress' ),
						'url'   => $course ? $course->get_permalink() : null,
					),
					'data'        => array(
						'course_id'    => $course_id,
						'user_item_id' => $user_item_id,
					),
				),
				array( $user_id ),
				array( 'event_key' => 'course_finished:' . $user_item_id )
			);
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
	}

	/**
	 * Create an `order_completed` notification for every valid user of a paid order,
	 * one message per user (event_key `order_completed:{order_id}:{user_id}`) so each
	 * "View order" link targets the recipient's profile, not the user completing the order.
	 * Free orders (total <= 0) never create order notifications.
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
			if ( empty( $user_ids ) ) {
				return;
			}

			// One message per recipient: the order link points to that user's own profile.
			foreach ( $user_ids as $user_id ) {
				$this->create(
					'order_completed',
					array(
						'title'       => sprintf(
							// translators: %s: order number.
							__( 'Your order %s has been completed.', 'learnpress' ),
							$order->get_order_number()
						),
						'description' => '',
						'image'       => null,
						'action'      => array(
							'label' => __( 'View order', 'learnpress' ),
							'url'   => $order->get_view_order_url( $user_id ),
						),
						'data'        => array( 'order_id' => $order_id ),
					),
					array( $user_id ),
					array( 'event_key' => 'order_completed:' . $order_id . ':' . $user_id )
				);
			}
		} catch ( Exception $e ) {
			LP_Debug::error_log( $e );
		}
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
	 * Resolve the user_item_id of a user's course enrollment record.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 *
	 * @return int 0 when no enrollment record exists.
	 */
	protected function find_user_item_id( int $user_id, int $course_id ): int {
		// Must not use the cache (3rd arg): the enrollment flow looks up the
		// user-course earlier and caches `false` for first-time enrollments, so
		// a cached lookup here would miss the row just inserted and silently
		// skip the notification.
		$user_course = UserCourseModel::find( $user_id, $course_id );

		return $user_course instanceof UserCourseModel ? $user_course->get_user_item_id() : 0;
	}

	/**
	 * @param int $course_id Course ID.
	 *
	 * @return CourseModel|false
	 */
	protected function find_course( int $course_id ) {
		return $course_id > 0 ? CourseModel::find( $course_id, true ) : false;
	}

	/**
	 * Create a notification (or reuse an existing message matching event_key)
	 * and attach recipients idempotently in bounded batches.
	 *
	 * Fires `learn-press/notification/created` after recipient attachment with
	 * `( int $notification_id, int[] $inserted_user_ids, array $payload, string $type )`
	 * only when at least one new recipient row was inserted.
	 *
	 * @param string               $type     Notification type slug (e.g. course_enrolled).
	 * @param array<string, mixed> $payload  Version-1 payload data.
	 * @param array<int, mixed>    $user_ids Recipient user IDs.
	 * @param array<string, mixed> $args     Optional: event_key, expires_at, created_at.
	 *
	 * @return int Notification ID, or 0 when no valid recipients remain.
	 * @throws Exception When type, payload, URLs, or optional args are invalid or DB fails.
	 */
	public function create( string $type, array $payload, array $user_ids, array $args = array() ): int {
		$normalized_type    = $this->validate_type( $type );
		$normalized_payload = $this->normalize_payload( $payload );
		$event_key          = $this->validate_event_key( $args['event_key'] ?? null );
		$expires_at         = $this->validate_optional_utc_datetime( $args['expires_at'] ?? null, 'expires_at' );
		$created_at         = $this->validate_optional_utc_datetime( $args['created_at'] ?? null, 'created_at' )
			?? gmdate( 'Y-m-d H:i:s' );

		$normalized_users = $this->sanitize_positive_ids( $user_ids );
		if ( empty( $normalized_users ) ) {
			return 0;
		}

		$content_html = $this->render_content_html( $normalized_payload, $normalized_type );
		$payload_json = $this->encode_json( $normalized_payload );

		$notification_id = NotificationMessageDB::getInstance()->insert_message(
			array(
				'type'         => $normalized_type,
				'payload'      => $payload_json,
				'content_html' => $content_html,
				'event_key'    => $event_key,
				'created_at'   => $created_at,
				'expires_at'   => $expires_at,
			)
		);

		if ( $notification_id <= 0 ) {
			throw new Exception( 'Could not create notification message.' );
		}

		$inserted_user_ids = NotificationUserDB::getInstance()->insert_recipients_ignore(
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
	 * @param array<string, mixed> $args    Optional: before_id (int), limit (int, 1..50).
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

		$rows     = NotificationUserDB::getInstance()->get_inbox_rows( $user_id, $limit + 1, $before_id );
		$has_more = count( $rows ) > $limit;

		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		$items = array_map(
			static fn( $row ) => new NotificationUserModel( $row ),
			$rows
		);

		$last_item   = ! empty( $items ) ? end( $items ) : null;
		$next_cursor = $has_more && $last_item instanceof NotificationUserModel ? $last_item->get_id() : null;

		return array(
			'items'       => $items,
			'has_more'    => $has_more,
			'next_cursor' => $next_cursor,
		);
	}

	/**
	 * Count unread, non-archived, non-expired notifications for a user.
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
	 * Idempotent when the user's non-archived notification is already read; returns false for forged/missing/archived IDs.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function mark_read( int $user_id, int $notification_id ): bool {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return false;
		}

		$updated = NotificationUserDB::getInstance()->mark_read( $user_id, $notification_id );
		if ( $updated > 0 ) {
			return true;
		}

		$existing = NotificationUserModel::find_for_user( $user_id, $notification_id );

		return $existing instanceof NotificationUserModel && ! $existing->is_archived() && $existing->is_read();
	}

	/**
	 * Mark all unread, non-archived notifications as read for $user_id.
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
	 * Archive a single notification for $user_id.
	 * Idempotent when already archived by $user_id; returns false for forged/missing IDs.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function archive( int $user_id, int $notification_id ): bool {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return false;
		}

		$updated = NotificationUserDB::getInstance()->archive( $user_id, $notification_id );
		if ( $updated > 0 ) {
			return true;
		}

		$existing = NotificationUserModel::find_for_user( $user_id, $notification_id );

		return $existing instanceof NotificationUserModel && $existing->is_archived();
	}

	/**
	 * Validate and normalize version-1 payload structure.
	 *
	 * @param array<string, mixed> $payload Raw payload.
	 *
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	public function normalize_payload( array $payload ): array {
		if ( isset( $payload['version'] ) ) {
			if ( ! is_numeric( $payload['version'] ) || (int) $payload['version'] !== self::PAYLOAD_VERSION ) {
				throw new Exception( 'Unsupported notification payload version.' );
			}
		}

		if ( ! isset( $payload['title'] ) || ! is_scalar( $payload['title'] ) ) {
			throw new Exception( 'Notification payload title is required.' );
		}

		$title = $this->sanitize_plain_text( (string) $payload['title'], self::MAX_TITLE_LENGTH );
		if ( '' === $title ) {
			throw new Exception( 'Notification payload title cannot be empty.' );
		}

		$description = '';
		if ( isset( $payload['description'] ) ) {
			if ( ! is_scalar( $payload['description'] ) ) {
				throw new Exception( 'Notification payload description must be plain text.' );
			}
			$description = $this->sanitize_plain_text( (string) $payload['description'], self::MAX_DESC_LENGTH );
		}

		$image = $this->validate_http_url( $payload['image'] ?? null, 'image' );

		$action_label = '';
		$action_url   = null;
		if ( array_key_exists( 'action', $payload ) && null !== $payload['action'] ) {
			if ( ! is_array( $payload['action'] ) ) {
				throw new Exception( 'Notification payload action must be an associative array or null.' );
			}

			if ( isset( $payload['action']['label'] ) ) {
				if ( ! is_scalar( $payload['action']['label'] ) ) {
					throw new Exception( 'Notification payload action.label must be plain text.' );
				}
				$action_label = $this->sanitize_plain_text( (string) $payload['action']['label'], self::MAX_LABEL_LENGTH );
			}

			$action_url = $this->validate_http_url( $payload['action']['url'] ?? null, 'action.url' );
		}

		$data = array();
		if ( array_key_exists( 'data', $payload ) && null !== $payload['data'] ) {
			if ( ! is_array( $payload['data'] ) ) {
				throw new Exception( 'Notification payload data must be an array.' );
			}
			$data = $this->sanitize_data_tree( $payload['data'] );
		}

		return array(
			'version'     => self::PAYLOAD_VERSION,
			'title'       => $title,
			'description' => $description,
			'image'       => $image,
			'action'      => array(
				'label' => $action_label,
				'url'   => $action_url,
			),
			'data'        => $data,
		);
	}

	/**
	 * Render sanitized HTML snapshot from normalized version-1 payload.
	 *
	 * @param array<string, mixed> $payload Normalized version-1 payload.
	 * @param string               $type    Normalized notification type.
	 *
	 * @return string
	 */
	public function render_content_html( array $payload, string $type ): string {
		$title        = (string) ( $payload['title'] ?? '' );
		$description  = (string) ( $payload['description'] ?? '' );
		$image        = $payload['image'] ?? null;
		$action_label = (string) ( $payload['action']['label'] ?? '' );
		$action_url   = $payload['action']['url'] ?? null;

		$parts = array();

		if ( is_string( $image ) && '' !== $image ) {
			$parts[] = sprintf(
				'<div class="lp-notification-item__thumb"><img src="%s" alt="" loading="lazy" /></div>',
				esc_url( $image, array( 'http', 'https' ) )
			);
		}

		$body_parts = array();
		if ( is_string( $action_url ) && '' !== $action_url ) {
			$body_parts[] = sprintf(
				'<div class="lp-notification-item__title"><a class="lp-notification-item__link" href="%s">%s</a></div>',
				esc_url( $action_url, array( 'http', 'https' ) ),
				esc_html( $title )
			);
		} else {
			$body_parts[] = sprintf(
				'<div class="lp-notification-item__title">%s</div>',
				esc_html( $title )
			);
		}

		if ( '' !== $description ) {
			$body_parts[] = sprintf(
				'<div class="lp-notification-item__desc">%s</div>',
				esc_html( $description )
			);
		}

		if ( '' !== $action_label && is_string( $action_url ) && '' !== $action_url ) {
			$body_parts[] = sprintf(
				'<div class="lp-notification-item__cta"><a class="lp-notification-item__cta-link" href="%s">%s</a></div>',
				esc_url( $action_url, array( 'http', 'https' ) ),
				esc_html( $action_label )
			);
		}

		$parts[] = '<div class="lp-notification-item__body">' . implode( '', $body_parts ) . '</div>';

		$html = '<div class="lp-notification-item__inner">' . implode( '', $parts ) . '</div>';
		$html = (string) apply_filters( 'learn-press/notification/content-html', $html, $payload, $type );

		return $this->sanitize_snapshot_html( $html );
	}

	/**
	 * Strictly validate an optional absolute http/https URL.
	 * Rejects missing schemes, relative URLs, protocol-relative URLs, and non-http(s) schemes (javascript:, data:, etc.).
	 *
	 * @param mixed  $url        Raw URL or null.
	 * @param string $field_name Field label for error reporting.
	 *
	 * @return string|null Validated URL or null.
	 * @throws Exception When a non-empty URL is not a valid absolute http/https URL.
	 */
	public function validate_http_url( $url, string $field_name = 'url' ): ?string {
		if ( null === $url ) {
			return null;
		}

		if ( ! is_scalar( $url ) ) {
			throw new Exception( sprintf( 'Invalid notification %s: must be a string or null.', $field_name ) );
		}

		$raw = trim( (string) $url );
		if ( '' === $raw ) {
			return null;
		}

		// Reject embedded ASCII control characters or whitespace.
		if ( preg_match( '/[\x00-\x20\x7f]/', $raw ) ) {
			throw new Exception( sprintf( 'Invalid notification %s: contains unsafe characters.', $field_name ) );
		}

		$parsed = function_exists( 'wp_parse_url' ) ? wp_parse_url( $raw ) : parse_url( $raw );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			throw new Exception( sprintf( 'Invalid notification %s: must be an absolute http/https URL.', $field_name ) );
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			throw new Exception( sprintf( 'Invalid notification %s: only http and https URLs are allowed.', $field_name ) );
		}

		$sanitized = esc_url_raw( $raw, array( 'http', 'https' ) );
		if ( '' === $sanitized || ! preg_match( '#^https?://#i', $sanitized ) ) {
			throw new Exception( sprintf( 'Invalid notification %s.', $field_name ) );
		}

		return $sanitized;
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
	 * Normalize plain text string, stripping HTML tags and capping length.
	 *
	 * @param string $text       Raw text.
	 * @param int    $max_length Maximum characters.
	 *
	 * @return string
	 */
	protected function sanitize_plain_text( string $text, int $max_length ): string {
		$cleaned = wp_strip_all_tags( $text, true );
		$cleaned = trim( preg_replace( '/\s+/u', ' ', $cleaned ) ?? $cleaned );

		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $cleaned ) : strlen( $cleaned );
		if ( $len > $max_length ) {
			$cleaned = function_exists( 'mb_substr' )
				? mb_substr( $cleaned, 0, $max_length )
				: substr( $cleaned, 0, $max_length );
		}

		return $cleaned;
	}

	/**
	 * Sanitize snapshot HTML with strict tag/attribute allow-list and http/https protocols only.
	 *
	 * @param string $html Raw HTML.
	 *
	 * @return string
	 */
	protected function sanitize_snapshot_html( string $html ): string {
		$allowed_tags = array(
			'div'    => array( 'class' => true ),
			'span'   => array( 'class' => true ),
			'p'      => array( 'class' => true ),
			'strong' => array( 'class' => true ),
			'em'     => array( 'class' => true ),
			'a'      => array(
				'href'   => true,
				'class'  => true,
				'target' => true,
				'rel'    => true,
			),
			'img'    => array(
				'src'     => true,
				'alt'     => true,
				'class'   => true,
				'loading' => true,
				'width'   => true,
				'height'  => true,
			),
		);

		return wp_kses( $html, $allowed_tags, array( 'http', 'https' ) );
	}

	/**
	 * Recursively normalize `payload.data` values so only JSON-safe scalars/arrays are stored.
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

	/**
	 * Encode array to JSON string safely.
	 *
	 * @param array<string, mixed> $data Data to encode.
	 *
	 * @return string
	 * @throws Exception
	 */
	protected function encode_json( array $data ): string {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $data )
			: json_encode( $data );

		if ( ! is_string( $json ) || '' === $json ) {
			throw new Exception( 'Failed to encode notification payload to JSON.' );
		}

		return $json;
	}
}
