<?php

namespace LearnPress\Filters\MiniApp;

use LearnPress\Filters\FilterBase;

defined( 'ABSPATH' ) || exit;

/**
 * Filter query for the learnpress_mini_app_messages table.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppMessageFilter extends FilterBase {
	const COL_MESSAGE_ID     = 'message_id';
	const COL_APP_ID         = 'app_id';
	const COL_USER_ID        = 'user_id';
	const COL_ROLE           = 'role';
	const COL_CONTENT        = 'content';
	const COL_ATTACHMENT_IDS = 'attachment_ids';
	const COL_CREATED_AT     = 'created_at';

	/**
	 * @var string[]
	 */
	public array $all_fields = array(
		self::COL_MESSAGE_ID,
		self::COL_APP_ID,
		self::COL_USER_ID,
		self::COL_ROLE,
		self::COL_CONTENT,
		self::COL_ATTACHMENT_IDS,
		self::COL_CREATED_AT,
	);

	/**
	 * @var int
	 */
	public $app_id = 0;

	/**
	 * @var string
	 */
	public $field_count = self::COL_MESSAGE_ID;
}
