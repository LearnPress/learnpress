<?php

namespace LearnPress\Models\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppMessageDB;
use LearnPress\Filters\MiniApp\MiniAppMessageFilter;

defined( 'ABSPATH' ) || exit;

/**
 * A message in the chat of a Mini App.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppMessageModel {
	const ROLE_USER      = 'user';
	const ROLE_ASSISTANT = 'assistant';

	/**
	 * @var int
	 */
	private $message_id = 0;

	/**
	 * @var int
	 */
	public $app_id = 0;

	/**
	 * Administrator who sent the prompt, also for the answer of AI.
	 *
	 * @var int
	 */
	public $user_id = 0;

	/**
	 * @var string
	 */
	public $role = self::ROLE_USER;

	/**
	 * Plain text, escape it on output.
	 *
	 * @var string
	 */
	public $content = '';

	/**
	 * Images uploaded with the message.
	 *
	 * @var int[]
	 */
	public $attachment_ids = array();

	/**
	 * @var string
	 */
	public $created_at = '';

	/**
	 * @param array|object|null $row DB row.
	 */
	public function __construct( $row = null ) {
		foreach ( (array) $row as $key => $value ) {
			if ( ! in_array( $key, ( new MiniAppMessageFilter() )->all_fields, true ) ) {
				continue;
			}

			if ( 'attachment_ids' === $key ) {
				$value = wp_parse_id_list( $value );
			} elseif ( in_array( $key, array( 'message_id', 'app_id', 'user_id' ), true ) ) {
				$value = absint( $value );
			}

			$this->{$key} = $value;
		}
	}

	/**
	 * @return int
	 */
	public function get_id(): int {
		return $this->message_id;
	}

	/**
	 * Get messages of an app, oldest first.
	 *
	 * @param int $app_id
	 * @param int $limit  Only the newest messages, -1 for all.
	 *
	 * @return self[]
	 * @throws Exception
	 */
	public static function get_by_app( int $app_id, int $limit = -1 ): array {
		$filter                  = new MiniAppMessageFilter();
		$filter->app_id          = $app_id;
		$filter->limit           = $limit;
		$filter->order_by        = MiniAppMessageFilter::COL_MESSAGE_ID;
		$filter->order           = MiniAppMessageFilter::ORDER_DESC;
		$filter->run_query_count = false;
		$rows                    = MiniAppMessageDB::getInstance()->get_messages( $filter );

		return is_array( $rows ) ? array_map( static fn( $row ) => new self( $row ), array_reverse( $rows ) ) : array();
	}

	/**
	 * Add the message to the chat.
	 *
	 * @return self
	 * @throws Exception
	 */
	public function save(): self {
		$this->content = trim( wp_check_invalid_utf8( (string) $this->content, true ) );
		if ( ! $this->app_id || ! $this->user_id || '' === $this->content
			|| ! in_array( $this->role, array( self::ROLE_USER, self::ROLE_ASSISTANT ), true ) ) {
			throw new Exception( __( 'Invalid message of the Mini App.', 'learnpress' ) );
		}

		$this->attachment_ids = array_filter( wp_parse_id_list( $this->attachment_ids ) );
		$this->created_at     = current_time( 'mysql', true );
		$this->message_id     = MiniAppMessageDB::getInstance()->insert_message(
			array(
				'app_id'         => $this->app_id,
				'user_id'        => $this->user_id,
				'role'           => $this->role,
				'content'        => $this->content,
				'attachment_ids' => implode( ',', $this->attachment_ids ),
				'created_at'     => $this->created_at,
			)
		);

		return $this;
	}
}
