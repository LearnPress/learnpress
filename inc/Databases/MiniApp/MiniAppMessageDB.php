<?php

namespace LearnPress\Databases\MiniApp;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\MiniApp\MiniAppMessageFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Database access for the learnpress_mini_app_messages table.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppMessageDB extends DataBase {
	/**
	 * @var self|null
	 */
	private static $_instance;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function getInstance(): self {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Query message rows of an app.
	 *
	 * @param MiniAppMessageFilter $filter     app_id is required.
	 * @param int                  $total_rows Total matching rows.
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 */
	public function get_messages( MiniAppMessageFilter $filter, int &$total_rows = 0 ) {
		$filter->fields     = $filter->all_fields;
		$filter->collection = $this->tb_lp_mini_app_messages;
		$filter->where[]    = $this->wpdb->prepare( 'AND app_id = %d', $filter->app_id );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Insert a message row.
	 *
	 * @param array $data
	 *
	 * @return int
	 * @throws Exception
	 */
	public function insert_message( array $data ): int {
		return $this->insert_data(
			array(
				'data'               => $data,
				'filter'             => new MiniAppMessageFilter(),
				'table_name'         => $this->tb_lp_mini_app_messages,
				'key_auto_increment' => MiniAppMessageFilter::COL_MESSAGE_ID,
			)
		);
	}

	/**
	 * Delete all messages of an app.
	 *
	 * @param int $app_id
	 *
	 * @return int Number of deleted rows.
	 * @throws Exception
	 */
	public function delete_messages( int $app_id ): int {
		$filter             = new MiniAppMessageFilter();
		$filter->collection = $this->tb_lp_mini_app_messages;
		$filter->where[]    = $this->wpdb->prepare( 'AND app_id = %d', $app_id );

		return (int) $this->delete_execute( $filter );
	}
}
