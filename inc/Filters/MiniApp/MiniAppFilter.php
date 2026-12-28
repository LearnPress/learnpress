<?php

namespace LearnPress\Filters\MiniApp;

use LearnPress\Filters\FilterBase;

defined( 'ABSPATH' ) || exit;

/**
 * Filter query for the learnpress_mini_apps table.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppFilter extends FilterBase {
	const COL_APP_ID            = 'app_id';
	const COL_TITLE             = 'title';
	const COL_AUTHOR_ID         = 'author_id';
	const COL_STATUS            = 'status';
	const COL_PAYLOAD           = 'payload';
	const COL_PUBLISHED_PAYLOAD = 'published_payload';
	const COL_PREVIOUS_PAYLOAD  = 'previous_payload';
	const COL_PUBLISHED_VERSION = 'published_version';
	const COL_ACCESS            = 'access';
	const COL_CREATED_AT        = 'created_at';
	const COL_UPDATED_AT        = 'updated_at';
	const COL_PUBLISHED_AT      = 'published_at';

	/**
	 * Columns for lists: without the JSON of the app, which can be large.
	 */
	const LIST_FIELDS = array(
		self::COL_APP_ID,
		self::COL_TITLE,
		self::COL_AUTHOR_ID,
		self::COL_STATUS,
		self::COL_ACCESS,
		self::COL_PUBLISHED_VERSION,
		self::COL_CREATED_AT,
		self::COL_UPDATED_AT,
		self::COL_PUBLISHED_AT,
	);

	/**
	 * @var string[]
	 */
	public array $all_fields = array(
		self::COL_APP_ID,
		self::COL_TITLE,
		self::COL_AUTHOR_ID,
		self::COL_STATUS,
		self::COL_PAYLOAD,
		self::COL_PUBLISHED_PAYLOAD,
		self::COL_PREVIOUS_PAYLOAD,
		self::COL_ACCESS,
		self::COL_PUBLISHED_VERSION,
		self::COL_CREATED_AT,
		self::COL_UPDATED_AT,
		self::COL_PUBLISHED_AT,
	);

	/**
	 * @var int
	 */
	public $app_id;

	/**
	 * Search by title.
	 *
	 * @var string
	 */
	public $title = '';

	/**
	 * @var string
	 */
	public $status = '';

	/**
	 * @var string
	 */
	public $field_count = self::COL_APP_ID;
}
