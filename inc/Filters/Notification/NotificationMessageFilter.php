<?php

namespace LearnPress\Filters\Notification;

use LearnPress\Filters\FilterBase;

defined( 'ABSPATH' ) || exit;

/**
 * Filter query for the learnpress_notification_messages table.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationMessageFilter extends FilterBase {
	const COL_NOTIFICATION_ID = 'notification_id';
	const COL_TYPE            = 'type';
	const COL_PAYLOAD         = 'payload';
	const COL_EVENT_KEY       = 'event_key';
	const COL_CREATED_AT      = 'created_at';
	const ALL_FIELDS          = array(
		self::COL_NOTIFICATION_ID,
		self::COL_TYPE,
		self::COL_PAYLOAD,
		self::COL_EVENT_KEY,
		self::COL_CREATED_AT,
	);

	/**
	 * Whitelisted columns of the table.
	 *
	 * @var string[]
	 */
	public array $all_fields = self::ALL_FIELDS;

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
}
