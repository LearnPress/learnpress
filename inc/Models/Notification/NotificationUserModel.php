<?php

namespace LearnPress\Models\Notification;

use Exception;
use LearnPress\Databases\NotificationUserDB;

defined( 'ABSPATH' ) || exit;

/**
 * Per-user notification recipient state (`learnpress_notification_users`).
 *
 * Strictly distinguishes recipient row PK (`id`, used as cursor) from
 * message FK (`notification_id`, used by read/archive mutations).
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
	 * UTC datetime when archived (`null` = in inbox).
	 *
	 * @var string|null
	 */
	public ?string $archived_at = null;

	/**
	 * UTC datetime when attached to user.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Embedded message model when loaded from a joined inbox query.
	 *
	 * @var NotificationMessageModel|null
	 */
	public ?NotificationMessageModel $message = null;

	/**
	 * Initialize model from a DB row or associative array.
	 *
	 * @param array<string, mixed>|object|null $data Recipient data (optionally joined with message columns).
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
		$raw = (array) $data;

		foreach ( $raw as $key => $value ) {
			if ( 'message' === $key && $value instanceof NotificationMessageModel ) {
				$this->message = $value;
				continue;
			}

			if ( ! property_exists( $this, $key ) ) {
				continue;
			}

			switch ( $key ) {
				case 'id':
					$this->id = is_numeric( $value ) && (int) $value > 0 ? (int) $value : 0;
					break;
				case 'notification_id':
				case 'user_id':
					$this->{$key} = is_numeric( $value ) && (int) $value > 0 ? (int) $value : 0;
					break;
				case 'read_at':
				case 'archived_at':
					$this->{$key} = self::normalize_nullable_string( $value );
					break;
				case 'created_at':
					$this->created_at = is_scalar( $value ) ? trim( (string) $value ) : '';
					break;
			}
		}

		// Populate embedded NotificationMessageModel when joined message columns exist.
		if ( null === $this->message && ( array_key_exists( 'type', $raw ) || array_key_exists( 'payload', $raw ) || array_key_exists( 'content_html', $raw ) ) ) {
			$this->message = new NotificationMessageModel(
				array(
					'notification_id' => $this->notification_id,
					'type'            => $raw['type'] ?? '',
					'payload'         => $raw['payload'] ?? array(),
					'content_html'    => $raw['content_html'] ?? '',
					'event_key'       => $raw['event_key'] ?? null,
					'created_at'      => $raw['message_created_at'] ?? ( $raw['created_at'] ?? '' ),
					'expires_at'      => $raw['expires_at'] ?? null,
				)
			);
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
	 * Whether this notification has been archived.
	 *
	 * @return bool
	 */
	public function is_archived(): bool {
		return null !== $this->archived_at;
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
	 * Find recipient row scoped to both $user_id and $notification_id.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return static|false
	 * @throws Exception
	 */
	public static function find_for_user( int $user_id, int $notification_id ) {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return false;
		}

		$row = NotificationUserDB::getInstance()->get_by_user_and_notification( $user_id, $notification_id );

		return $row ? new static( $row ) : false;
	}

	/**
	 * Mark this recipient row as read via NotificationUserDB.
	 *
	 * @param string $read_at Optional UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function mark_read( string $read_at = '' ): bool {
		if ( $this->user_id <= 0 || $this->notification_id <= 0 || $this->is_archived() ) {
			return false;
		}

		if ( $this->is_read() ) {
			return true;
		}

		$read_at = '' !== trim( $read_at ) ? trim( $read_at ) : gmdate( 'Y-m-d H:i:s' );
		$updated = NotificationUserDB::getInstance()->mark_read( $this->user_id, $this->notification_id, $read_at );
		if ( $updated > 0 ) {
			$this->read_at = $read_at;

			return true;
		}

		return false;
	}

	/**
	 * Archive this recipient row via NotificationUserDB.
	 *
	 * @param string $archived_at Optional UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function archive( string $archived_at = '' ): bool {
		if ( $this->user_id <= 0 || $this->notification_id <= 0 ) {
			return false;
		}

		if ( $this->is_archived() ) {
			return true;
		}

		$archived_at = '' !== trim( $archived_at ) ? trim( $archived_at ) : gmdate( 'Y-m-d H:i:s' );
		$updated     = NotificationUserDB::getInstance()->archive( $this->user_id, $this->notification_id, $archived_at );
		if ( $updated > 0 ) {
			$this->archived_at = $archived_at;

			return true;
		}

		return false;
	}

	/**
	 * Convert recipient state (and embedded message if present) to array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$result = array(
			'id'              => $this->id,
			'notification_id' => $this->notification_id,
			'user_id'         => $this->user_id,
			'is_read'         => $this->is_read(),
			'read_at'         => $this->read_at,
			'archived_at'     => $this->archived_at,
			'created_at'      => $this->created_at,
		);

		if ( null !== $this->message ) {
			$result['type']         = $this->message->type;
			$result['payload']      = $this->message->payload;
			$result['content_html'] = $this->message->content_html;
			$result['expires_at']   = $this->message->expires_at;
		}

		return $result;
	}

	/**
	 * Normalize nullable string columns (preserving SQL NULL when empty).
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return string|null
	 */
	protected static function normalize_nullable_string( $value ): ?string {
		if ( null === $value || ! is_scalar( $value ) ) {
			return null;
		}

		$trimmed = trim( (string) $value );

		return '' !== $trimmed ? $trimmed : null;
	}
}
