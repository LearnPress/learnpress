<?php

namespace LearnPress\Filters\Notification;

use LearnPress\Filters\FilterBase;

defined( 'ABSPATH' ) || exit;

/**
 * Filter query for the learnpress_notification_users table.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationUserFilter extends FilterBase {
	const COL_ID              = 'id';
	const COL_NOTIFICATION_ID = 'notification_id';
	const COL_USER_ID         = 'user_id';
	const COL_READ_AT         = 'read_at';
	const COL_ARCHIVED_AT     = 'archived_at';
	const COL_CREATED_AT      = 'created_at';
	const ALL_FIELDS          = array(
		self::COL_ID,
		self::COL_NOTIFICATION_ID,
		self::COL_USER_ID,
		self::COL_READ_AT,
		self::COL_ARCHIVED_AT,
		self::COL_CREATED_AT,
	);

	/**
	 * Whitelisted columns of the table.
	 *
	 * @var string[]
	 */
	public array $all_fields = self::ALL_FIELDS;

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
	 * Restrict recipient query to read rows (`read_at IS NOT NULL`).
	 *
	 * @var bool
	 */
	public bool $only_read = false;

	/**
	 * Search term for the course name. Needs `join_message`.
	 *
	 * @var string
	 */
	public string $search = '';

	/**
	 * Message type. Needs `join_message`.
	 *
	 * @var string
	 */
	public string $type = '';

	/**
	 * Rows about this course: the payload course, or an item of the payload order. Needs `join_message`.
	 *
	 * @var int
	 */
	public int $course_id = 0;

	/**
	 * Exclude archived recipient rows (`archived_at IS NULL`).
	 *
	 * @var bool
	 */
	public bool $exclude_archived = false;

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
	public $field_count = self::COL_ID;
}
