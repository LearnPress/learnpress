<?php

namespace LearnPress\Models\Notification;

use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Filters\Notification\NotificationMessageFilter;
use LearnPress\Helpers\LPDateTime;
use LP_Debug;
use LP_Helper;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Notification message (`learnpress_notification_messages`). Immutable once stored:
 * save() only inserts, per-user state (read, delete) lives in NotificationUserModel.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationMessageModel {
	/**
	 * Message primary key.
	 *
	 * @var int
	 */
	private int $notification_id = 0;

	/**
	 * Notification type slug (e.g. course_enrolled, course_finished, order_completed).
	 *
	 * @var string
	 */
	public string $type = '';

	/**
	 * JSON payload as stored: the IDs the type needs. Read with get_payload_data(), write with set_payload_data().
	 *
	 * @var string
	 */
	public string $payload = '';

	/**
	 * Optional unique dedupe key.
	 *
	 * @var string|null
	 */
	public ?string $event_key = null;

	/**
	 * UTC creation datetime (`Y-m-d H:i:s`).
	 *
	 * @var string
	 */
	public string $created_at = '';


	/**
	 * Initialize model from a DB row or associative array.
	 *
	 * @param array<string, mixed>|object|null $data Message data.
	 */
	public function __construct( $data = null ) {
		if ( is_array( $data ) || is_object( $data ) ) {
			$this->map_to_object( $data );
		}
	}

	/**
	 * Map raw row/array values onto typed properties.
	 *
	 * @param array<string, mixed>|object $data Message data.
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
	 * Get message primary key.
	 *
	 * @return int
	 */
	public function get_notification_id(): int {
		return $this->notification_id;
	}

	/**
	 * Decoded `payload`. Always an array, even for an empty or malformed one.
	 *
	 * @return array<string, mixed>
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function get_payload_data(): array {
		try {
			if ( empty( $this->payload ) ) {
				return array();
			}

			$data = LP_Helper::json_decode( $this->payload, true );

			return is_array( $data ) ? $data : array();
		} catch ( Throwable $e ) {
			return array();
		}
	}

	/**
	 * Read one key from decoded `payload`.
	 *
	 * @param string $key
	 * @param mixed  $default_value returned when key missing.
	 *
	 * @return mixed
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function get_payload_data_by_key( string $key, $default_value = null ) {
		return $this->get_payload_data()[ $key ] ?? $default_value;
	}

	/**
	 * Set `payload` from an array. Does not save().
	 *
	 * @param array<string, mixed> $data Payload data.
	 *
	 * @return void
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function set_payload_data( array $data = array() ) {
		$this->payload = (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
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
	 * Find message model by ID.
	 *
	 * @param int $notification_id Notification ID.
	 *
	 * @return NotificationMessageModel|false False when the ID is invalid or no row matches.
	 */
	public static function find( int $notification_id ) {
		if ( $notification_id <= 0 ) {
			return false;
		}

		$filter                  = new NotificationMessageFilter();
		$filter->notification_id = $notification_id;
		return self::get_item_model_from_db( $filter );
	}

	/**
	 * Find the message with this unique event_key.
	 *
	 * @param string $event_key Event key.
	 *
	 * @return NotificationMessageModel|false False when the key is empty or no row matches.
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public static function find_by_event_key( string $event_key ) {
		$event_key = trim( $event_key );
		if ( '' === $event_key ) {
			return false;
		}

		$filter            = new NotificationMessageFilter();
		$filter->event_key = $event_key;
		return self::get_item_model_from_db( $filter );
	}

	/**
	 * Get one message row matching $filter. DB errors are logged, not thrown.
	 *
	 * @param NotificationMessageFilter $filter Query filter.
	 *
	 * @return NotificationMessageModel|false False when no row matches or the query fails.
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public static function get_item_model_from_db( NotificationMessageFilter $filter ) {
		$db    = NotificationMessageDB::getInstance();
		$model = false;

		try {
			$db->get_query_single_row( $filter );
			$query_single_row = $db->get_messages( $filter );
			$row              = $db->wpdb->get_row( $query_single_row );

			if ( $row instanceof stdClass ) {
				$model = new static( $row );
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $model;
	}

	/**
	 * Insert this message. A message with an event_key already stored takes that row's ID
	 * instead of inserting a duplicate. A stored message (has a `notification_id`) is not saved again.
	 *
	 * @return self
	 * @throws Exception
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function save(): self {
		if ( $this->notification_id > 0 ) {
			throw new Exception( 'A stored notification message cannot be changed.' );
		}

		$this->type      = trim( $this->type );
		$this->event_key = self::normalize_nullable_string( $this->event_key );

		if ( '' === $this->type || empty( $this->get_payload_data() ) ) {
			throw new Exception( 'Notification type and non-empty payload are required.' );
		}

		if ( '' === trim( $this->created_at ) ) {
			$this->created_at = gmdate( LPDateTime::FORMAT_MYSQL, time() );
		}

		$db   = NotificationMessageDB::getInstance();
		$data = get_object_vars( $this );

		// No column for a null event_key: MySQL keeps its NULL default, which the unique key ignores.
		if ( null === $data['event_key'] ) {
			unset( $data['event_key'] );
		}

		$args = array(
			'data'               => $data,
			'filter'             => new NotificationMessageFilter(),
			'table_name'         => $db->tb_lp_notification_messages,
			'key_auto_increment' => NotificationMessageFilter::COL_NOTIFICATION_ID,
		);

		// Insert data, once per event_key.
		$id_new   = 0;
		$existing = null !== $this->event_key ? self::find_by_event_key( $this->event_key ) : false;
		if ( ! $existing ) {
			$id_new = $db->insert_data( $args );
		}

		$this->notification_id = $existing ? $existing->get_notification_id() : $id_new;
		if ( $this->notification_id <= 0 ) {
			throw new Exception( 'Could not persist notification message.' );
		}

		return $this;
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
