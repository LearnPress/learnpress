<?php

namespace LearnPress\Models\Notification;

use Exception;
use LearnPress\Databases\NotificationMessageDB;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable notification message snapshot (`learnpress_notification_messages`).
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationMessageModel {
	const PAYLOAD_VERSION = 1;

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
	 * Decoded JSON payload contract (version 1).
	 *
	 * @var array<string, mixed>
	 */
	public array $payload = array();

	/**
	 * Pre-rendered sanitized HTML snapshot for web consumers.
	 *
	 * @var string
	 */
	public string $content_html = '';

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
	 * Optional UTC expiration datetime (`Y-m-d H:i:s`).
	 *
	 * @var string|null
	 */
	public ?string $expires_at = null;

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
		foreach ( (array) $data as $key => $value ) {
			if ( ! property_exists( $this, $key ) ) {
				continue;
			}

			switch ( $key ) {
				case 'notification_id':
					$this->notification_id = is_numeric( $value ) && (int) $value > 0 ? (int) $value : 0;
					break;
				case 'payload':
					$this->payload = self::decode_payload( $value );
					break;
				case 'event_key':
				case 'expires_at':
					$this->{$key} = self::normalize_nullable_string( $value );
					break;
				case 'type':
				case 'content_html':
				case 'created_at':
					$this->{$key} = is_scalar( $value ) ? (string) $value : '';
					break;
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
	 * Encode payload to JSON string.
	 *
	 * @return string
	 * @throws Exception When payload cannot be encoded.
	 */
	public function get_payload_json(): string {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $this->payload )
			: json_encode( $this->payload );

		if ( ! is_string( $json ) || '' === $json ) {
			throw new Exception( 'Invalid notification payload JSON.' );
		}

		return $json;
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
	 * Check whether the message has expired at the given UTC datetime.
	 *
	 * @param string $now_gmt Reference UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return bool
	 */
	public function is_expired( string $now_gmt = '' ): bool {
		if ( null === $this->expires_at || '' === $this->expires_at ) {
			return false;
		}

		$now_gmt = '' !== trim( $now_gmt ) ? trim( $now_gmt ) : gmdate( 'Y-m-d H:i:s' );

		return $this->expires_at <= $now_gmt;
	}

	/**
	 * Find message model by ID.
	 *
	 * @param int $notification_id Notification ID.
	 *
	 * @return static|false
	 * @throws Exception
	 */
	public static function find( int $notification_id ) {
		if ( $notification_id <= 0 ) {
			return false;
		}

		$row = NotificationMessageDB::getInstance()->get_by_id( $notification_id );

		return $row ? new static( $row ) : false;
	}

	/**
	 * Find message model by unique event_key.
	 *
	 * @param string $event_key Event key.
	 *
	 * @return static|false
	 * @throws Exception
	 */
	public static function find_by_event_key( string $event_key ) {
		$event_key = trim( $event_key );
		if ( '' === $event_key ) {
			return false;
		}

		$row = NotificationMessageDB::getInstance()->get_by_event_key( $event_key );

		return $row ? new static( $row ) : false;
	}

	/**
	 * Persist a notification message snapshot via NotificationMessageDB.
	 *
	 * @return self
	 * @throws Exception
	 */
	public function save(): self {
		$this->type       = trim( $this->type );
		$this->event_key  = self::normalize_nullable_string( $this->event_key );
		$this->expires_at = self::normalize_nullable_string( $this->expires_at );

		if ( '' === $this->type || empty( $this->payload ) ) {
			throw new Exception( 'Notification type and non-empty payload are required.' );
		}

		if ( '' === trim( $this->created_at ) ) {
			$this->created_at = gmdate( 'Y-m-d H:i:s' );
		}

		$payload_json = $this->get_payload_json();

		$inserted_id = NotificationMessageDB::getInstance()->insert_message(
			array(
				'type'         => $this->type,
				'payload'      => $payload_json,
				'content_html' => $this->content_html,
				'event_key'    => $this->event_key,
				'created_at'   => $this->created_at,
				'expires_at'   => $this->expires_at,
			)
		);

		if ( $inserted_id <= 0 ) {
			throw new Exception( 'Could not persist notification message.' );
		}

		$this->notification_id = $inserted_id;

		return $this;
	}

	/**
	 * Convert model to array representation.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'notification_id' => $this->notification_id,
			'type'            => $this->type,
			'payload'         => $this->payload,
			'content_html'    => $this->content_html,
			'event_key'       => $this->event_key,
			'created_at'      => $this->created_at,
			'expires_at'      => $this->expires_at,
		);
	}

	/**
	 * Decode JSON payload safely into an associative array.
	 *
	 * @param mixed $payload Raw JSON string or array.
	 *
	 * @return array<string, mixed>
	 */
	public static function decode_payload( $payload ): array {
		if ( is_array( $payload ) ) {
			return $payload;
		}

		if ( is_object( $payload ) ) {
			return (array) $payload;
		}

		if ( is_string( $payload ) && '' !== trim( $payload ) ) {
			$decoded = json_decode( $payload, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return array();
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
