<?php

namespace LearnPress\Models\Notification;

use Exception;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Filters\Notification\NotificationUserFilter;
use LP_Debug;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Per-user notification recipient state (`learnpress_notification_users`).
 *
 * Strictly distinguishes recipient row PK (`id`, used as cursor) from
 * message FK (`notification_id`, used by read/delete mutations).
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationUserModel {
	/**
	 * Recipient row primary key (cursor ID).
	 *
	 * @var int
	 */
	private int $id = 0;

	/**
	 * Foreign key to learnpress_notification_messages.notification_id.
	 *
	 * @var int
	 */
	public int $notification_id = 0;

	/**
	 * Recipient WordPress user ID.
	 *
	 * @var int
	 */
	public int $user_id = 0;

	/**
	 * UTC datetime when marked read (`null` = unread).
	 *
	 * @var string|null
	 */
	public ?string $read_at = null;

	/**
	 * UTC datetime when attached to user.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Message of this row, set by get_message_model() or by NotificationService::item_from_row().
	 *
	 * @var NotificationMessageModel|null
	 */
	public ?NotificationMessageModel $message = null;

	/**
	 * Initialize model from a DB row or associative array.
	 *
	 * @param array<string, mixed>|object|null $data Recipient data.
	 */
	public function __construct( $data = null ) {
		if ( is_array( $data ) || is_object( $data ) ) {
			$this->map_to_object( $data );
		}
	}

	/**
	 * Map raw row/array values onto typed properties.
	 *
	 * @param array<string, mixed>|object $data Recipient data.
	 *
	 * @return self
	 */
	public function map_to_object( $data ): self {
		foreach ( $data as $key => $value ) {
			if ( property_exists( $this, $key ) ) {
				$this->{$key} = $value;
			}
		}

		return $this;
	}

	/**
	 * Get recipient primary key (`learnpress_notification_users.id`).
	 *
	 * @return int
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Get the message of this recipient row: the embedded one, else loaded by notification_id and kept.
	 *
	 * @return NotificationMessageModel|false
	 * @throws Exception
	 */
	public function get_message_model() {
		if ( null === $this->message ) {
			$message = NotificationMessageModel::find( $this->notification_id );
			if ( ! $message ) {
				return false;
			}

			$this->message = $message;
		}

		return $this->message;
	}

	/**
	 * Check whether this recipient record belongs to $user_id.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public function is_owner( int $user_id ): bool {
		return $user_id > 0 && $this->user_id === $user_id;
	}

	/**
	 * Whether this notification is unread.
	 *
	 * @return bool
	 */
	public function is_unread(): bool {
		return null === $this->read_at;
	}

	/**
	 * Whether this notification has been read.
	 *
	 * @return bool
	 */
	public function is_read(): bool {
		return null !== $this->read_at;
	}

	/**
	 * Creation time as Unix timestamp (created_at is stored in UTC).
	 *
	 * @return int
	 */
	public function get_created_timestamp(): int {
		if ( '' === trim( $this->created_at ) ) {
			return 0;
		}

		$timestamp = strtotime( $this->created_at . ' UTC' );

		return false !== $timestamp ? (int) $timestamp : 0;
	}

	/**
	 * Find recipient row by primary key `id`.
	 *
	 * @param int $id Recipient row ID.
	 *
	 * @return static|false
	 * @throws Exception
	 */
	public static function find( int $id ) {
		if ( $id <= 0 ) {
			return false;
		}

		$row = NotificationUserDB::getInstance()->get_by_id( $id );

		return $row ? new static( $row ) : false;
	}

	/**
	 * Find the recipient row of $user_id for $notification_id.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return NotificationUserModel|false False when an ID is invalid or no row matches.
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public static function find_notification_by_user( int $user_id, int $notification_id ) {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return false;
		}

		$filter                  = new NotificationUserFilter();
		$filter->user_id         = $user_id;
		$filter->notification_id = $notification_id;
		return self::get_item_model_from_db( $filter );
	}

	/**
	 * Get one recipient row matching $filter. DB errors are logged, not thrown.
	 *
	 * @param NotificationUserFilter $filter Query filter.
	 *
	 * @return NotificationUserModel|false False when no row matches or the query fails.
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public static function get_item_model_from_db( NotificationUserFilter $filter ) {
		$db    = NotificationUserDB::getInstance();
		$model = false;

		try {
			$db->get_query_single_row( $filter );
			$query_single_row = $db->get_user_notifications( $filter );
			$post_rs          = $db->wpdb->get_row( $query_single_row );

			if ( $post_rs instanceof stdClass ) {
				$model = new static( $post_rs );
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $model;
	}

	/**
	 * Insert this recipient row when it has no `id`, else update it by `id`.
	 *
	 * @return self
	 * @throws Exception
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function save(): self {
		$db   = NotificationUserDB::getInstance();
		$data = get_object_vars( $this );

		$args = array(
			'data'               => $data,
			'filter'             => new NotificationUserFilter(),
			'table_name'         => $db->tb_lp_notification_users,
			'key_auto_increment' => NotificationUserFilter::COL_ID,
			'where_key'          => NotificationUserFilter::COL_ID,
		);

		if ( empty( $this->id ) ) { // Insert data.
			if ( empty( $data['notification_id'] ) ) {
				throw new Exception( 'Notification ID is required.' );
			}
			if ( empty( $data['user_id'] ) ) {
				throw new Exception( 'User ID is required.' );
			}

			if ( empty( $this->created_at ) ) {
				$this->created_at           = gmdate( 'Y-m-d H:i:s' );
				$args['data']['created_at'] = $this->created_at;
			}

			$id_new = $db->insert_data( $args );
			if ( empty( $id_new ) ) {
				throw new Exception( 'Cannot insert data to database.' );
			}

			$this->id = $id_new;
		} else { // Update data.
			$db->update_data( $args );
		}

		return $this;
	}
}
