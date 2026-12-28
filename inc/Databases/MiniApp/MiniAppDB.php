<?php

namespace LearnPress\Databases\MiniApp;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\MiniApp\MiniAppFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Database access for the learnpress_mini_apps table.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppDB extends DataBase {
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
	 * Query app rows.
	 *
	 * @param MiniAppFilter $filter     Set fields to MiniAppFilter::LIST_FIELDS when the JSON of the apps is not needed.
	 * @param int           $total_rows Total matching rows.
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 */
	public function get_apps( MiniAppFilter $filter, int &$total_rows = 0 ) {
		if ( empty( $filter->fields ) ) {
			$filter->fields = $filter->all_fields;
		}

		$filter->collection = $this->tb_lp_mini_apps;

		if ( isset( $filter->app_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND app_id = %d', $filter->app_id );
		}

		if ( '' !== $filter->status ) {
			$filter->where[] = $this->wpdb->prepare( 'AND status = %s', $filter->status );
		}

		if ( '' !== $filter->title ) {
			$filter->where[] = $this->wpdb->prepare( 'AND title LIKE %s', '%' . $this->wpdb->esc_like( $filter->title ) . '%' );
		}

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Insert an app row.
	 *
	 * @param array $data
	 *
	 * @return int
	 * @throws Exception
	 */
	public function insert_app( array $data ): int {
		return $this->insert_data(
			array(
				'data'               => $data,
				'filter'             => new MiniAppFilter(),
				'table_name'         => $this->tb_lp_mini_apps,
				'key_auto_increment' => MiniAppFilter::COL_APP_ID,
			)
		);
	}

	/**
	 * Update an app row.
	 *
	 * @param array $data Must contain app_id.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function update_app( array $data ): bool {
		return $this->update_data(
			array(
				'data'       => $data,
				'filter'     => new MiniAppFilter(),
				'table_name' => $this->tb_lp_mini_apps,
				'where_key'  => MiniAppFilter::COL_APP_ID,
			)
		);
	}

	/**
	 * Delete an app row.
	 *
	 * @param int $app_id
	 *
	 * @return int Number of deleted rows.
	 * @throws Exception
	 */
	public function delete_app( int $app_id ): int {
		$filter             = new MiniAppFilter();
		$filter->collection = $this->tb_lp_mini_apps;
		$filter->where[]    = $this->wpdb->prepare( 'AND app_id = %d', $app_id );

		return (int) $this->delete_execute( $filter );
	}
}
