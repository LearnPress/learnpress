<?php

namespace LearnPress\Filters;

defined( 'ABSPATH' ) || exit;

/**
 * Filter query for learnpress_notification_messages and learnpress_notification_users tables.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationFilter extends FilterBase {
	const COL_NOTIFICATION_ID = 'notification_id';
	const COL_TYPE            = 'type';
	const COL_PAYLOAD         = 'payload';
	const COL_CONTENT_HTML    = 'content_html';
	const COL_EVENT_KEY       = 'event_key';
	const COL_CREATED_AT      = 'created_at';
	const COL_EXPIRES_AT      = 'expires_at';

	const COL_ID          = 'id';
	const COL_USER_ID     = 'user_id';
	const COL_READ_AT     = 'read_at';
	const COL_ARCHIVED_AT = 'archived_at';

	const MESSAGE_FIELDS = array(
		self::COL_NOTIFICATION_ID,
		self::COL_TYPE,
		self::COL_PAYLOAD,
		self::COL_CONTENT_HTML,
		self::COL_EVENT_KEY,
		self::COL_CREATED_AT,
		self::COL_EXPIRES_AT,
	);

	const USER_FIELDS = array(
		self::COL_ID,
		self::COL_NOTIFICATION_ID,
		self::COL_USER_ID,
		self::COL_READ_AT,
		self::COL_ARCHIVED_AT,
		self::COL_CREATED_AT,
	);

	/**
	 * Whitelisted columns for the active table context.
	 *
	 * @var string[]
	 */
	public array $all_fields = self::MESSAGE_FIELDS;

	/**
	 * Recipient primary key.
	 *
	 * @var int|null
	 */
	public $id;

	/**
	 * Recipient primary keys.
	 *
	 * @var int[]
	 */
	public array $ids = array();

	/**
	 * Message primary key.
	 *
	 * @var int|null
	 */
	public $notification_id;

	/**
	 * Message primary keys.
	 *
	 * @var int[]
	 */
	public array $notification_ids = array();

	/**
	 * Recipient user ID.
	 *
	 * @var int|null
	 */
	public $user_id;

	/**
	 * Recipient user IDs.
	 *
	 * @var int[]
	 */
	public array $user_ids = array();

	/**
	 * Notification type slug.
	 *
	 * @var string|null
	 */
	public $type;

	/**
	 * Unique event dedupe key.
	 *
	 * @var string|null
	 */
	public $event_key;

	/**
	 * Cursor for recipient pagination (`u.id < before_id`).
	 *
	 * @var int|null
	 */
	public $before_id;

	/**
	 * Restrict recipient query to unread rows (`read_at IS NULL`).
	 *
	 * @var bool
	 */
	public bool $only_unread = false;

	/**
	 * Exclude archived recipient rows (`archived_at IS NULL`).
	 *
	 * @var bool
	 */
	public bool $exclude_archived = false;

	/**
	 * Exclude expired messages (`expires_at IS NULL OR expires_at > now_gmt`).
	 *
	 * @var bool
	 */
	public bool $exclude_expired = false;

	/**
	 * Reference UTC datetime (`Y-m-d H:i:s`) for expiration comparisons.
	 *
	 * @var string
	 */
	public string $now_gmt = '';

	/**
	 * Join message table onto recipient queries.
	 *
	 * @var bool
	 */
	public bool $join_message = false;

	/**
	 * Disable automatic total-row count subquery by default (cursor pagination is used).
	 *
	 * @var bool
	 */
	public $run_query_count = false;

	/**
	 * Default count column.
	 *
	 * @var string
	 */
	public $field_count = self::COL_NOTIFICATION_ID;

	/**
	 * Build a filter scoped to the messages table whitelist.
	 *
	 * @return self
	 */
	public static function for_messages(): self {
		$filter              = new self();
		$filter->all_fields  = self::MESSAGE_FIELDS;
		$filter->field_count = self::COL_NOTIFICATION_ID;

		return $filter;
	}

	/**
	 * Build a filter scoped to the recipient users table whitelist.
	 *
	 * @return self
	 */
	public static function for_users(): self {
		$filter              = new self();
		$filter->all_fields  = self::USER_FIELDS;
		$filter->field_count = self::COL_ID;

		return $filter;
	}
}
