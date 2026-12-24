<?php

namespace LearnPress\Databases;

use Exception;
use LearnPress\Filters\UserItemsFilter;
use LearnPress\Models\CourseModel;
use LP_Helper;
use stdClass;

defined( 'ABSPATH' ) || exit();

/**
 * Class UserItemsDB
 *
 * @since 4.2.9.3
 * @version 1.0.1
 */
class UserItemsDB extends DataBase {
	private static $_instance;

	protected function __construct() {
		parent::__construct();
	}

	public static function getInstance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Get users items
	 *
	 * @return array|null|int|string
	 * @throws Exception
	 * @since 4.1.6.9
	 * @version 1.0.4
	 */
	public function get_user_items( UserItemsFilter $filter, int &$total_rows = 0 ) {
		$filter->fields = array_merge( $filter->all_fields, $filter->fields );

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_user_items;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'ui';
		}

		if ( isset( $filter->ref_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.ref_id = %d', $filter->ref_id );
		}

		if ( isset( $filter->ref_type ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.ref_type = %s', $filter->ref_type );
		}

		if ( isset( $filter->user_item_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.user_item_id = %d', $filter->user_item_id );
		}

		// Get by user_item_ids
		if ( ! empty( $filter->user_item_ids ) ) {
			$user_item_ids_format = LP_Helper::db_format_array( $filter->user_item_ids );
			$filter->where[]      = $this->wpdb->prepare( 'AND ui.user_item_id IN (' . $user_item_ids_format . ')', $filter->user_item_ids );
		}

		if ( isset( $filter->user_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.user_id = %d', $filter->user_id );
		}

		if ( isset( $filter->item_type ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.item_type = %s', $filter->item_type );
		}

		if ( ! empty( $filter->item_ids ) ) {
			$item_ids_format = LP_Helper::db_format_array( $filter->item_ids );
			$filter->where[] = $this->wpdb->prepare( 'AND ui.item_id IN (' . $item_ids_format . ')', $filter->item_ids );
		}

		if ( isset( $filter->item_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.item_id = %s', $filter->item_id );
		}

		if ( isset( $filter->status ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.status = %s', $filter->status );
		}

		if ( ! empty( $filter->statues ) ) {
			$statues_format  = LP_Helper::db_format_array( $filter->statues );
			$filter->where[] = $this->wpdb->prepare( 'AND ui.status IN (' . $statues_format . ')', $filter->statues );
		}

		if ( isset( $filter->graduation ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.graduation = %s', $filter->graduation );
		}

		if ( ! empty( $filter->graduations ) ) {
			$graduations_format = LP_Helper::db_format_array( $filter->graduations );
			$filter->where[]    = $this->wpdb->prepare( 'AND ui.graduation IN (' . $graduations_format . ')', $filter->graduations );
		}

		if ( isset( $filter->parent_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.parent_id = %s', $filter->parent_id );
		}

		$filter = apply_filters( 'lp/user_items/query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Count distinct students (exist in users table) who enrolled, finished or purchased a course.
	 *
	 * @param int $course_id
	 *
	 * @return int
	 * @throws Exception
	 * @since 4.5.0
	 * @version 1.0.0
	 */
	public function get_total_users_enrolled_by_course( int $course_id ): int {
		$filter              = new UserItemsFilter();
		$filter->only_fields = [ 'DISTINCT(user_id) AS user_id' ];
		$filter->item_id     = $course_id;
		$filter->item_type   = LP_COURSE_CPT;
		$filter->field_count = 'ui.user_id';
		$filter->join[]      = "INNER JOIN {$this->tb_users} AS u ON ui.user_id = u.ID";
		$filter->where[]     = 'AND ui.user_id > 0';
		$filter->where[]     = $this->wpdb->prepare(
			'AND ( ui.status = %s OR ui.status = %s OR ui.status = %s )',
			LP_COURSE_ENROLLED,
			LP_COURSE_FINISHED,
			LP_COURSE_PURCHASED
		);
		$filter->query_count = true;

		$total = 0;
		$this->get_user_items( $filter, $total );

		return $total;
	}

	/**
	 * Get SQL condition compare status of user item (alias table: ui).
	 * Item types can declare more statuses counted as completed, via hook.
	 *
	 * @param string $status
	 * @param string $item_type empty for all item types.
	 *
	 * @return string
	 * @since 4.5.3
	 * @version 1.0.0
	 */
	public static function sql_status_condition( string $status, string $item_type = '' ): string {
		global $wpdb;

		$condition = $wpdb->prepare( 'ui.status = %s', $status );

		if ( LP_ITEM_COMPLETED === $status ) {
			/**
			 * Statuses counted as completed, besides 'completed'.
			 *
			 * @param array $statuses [ item_type => [ status, ... ] ], e.g. [ 'lp_assignment' => [ 'evaluated' ] ]
			 *
			 * @since 4.5.3
			 */
			$statuses_by_type = (array) apply_filters( 'learn-press/user-items/completed-statuses', [] );
			foreach ( $statuses_by_type as $type => $statuses ) {
				if ( '' !== $item_type && $item_type !== $type ) {
					continue;
				}

				foreach ( (array) $statuses as $status_more ) {
					$condition .= $wpdb->prepare( ' OR (ui.item_type = %s AND ui.status = %s)', $type, $status_more );
				}
			}
		}

		if ( '' !== $item_type ) {
			$condition = "($condition)" . $wpdb->prepare( ' AND ui.item_type = %s', $item_type );
		}

		return $condition;
	}

	/**
	 * Count items of user course by status and graduation.
	 * Only count items currently assigned to the course's sections and having post_status = 'publish'.
	 *
	 * @param UserItemsFilter $filter {parent_id, ref_id|item_id, user_id, status, graduation}
	 *
	 * @return object|string|null
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.1
	 */
	public function count_items_of_course_with_status( UserItemsFilter $filter ) {
		if ( empty( $filter->parent_id ) ) {
			return new stdClass();
		}

		$item_types     = CourseModel::item_types_support();
		$course_id      = (int) ( $filter->ref_id ?: $filter->item_id );
		$status_raw     = (string) $filter->status;
		$graduation_raw = (string) $filter->graduation;
		$status_key     = sanitize_key( $status_raw );
		$graduation_key = sanitize_key( $graduation_raw );

		$only_fields   = [];
		$only_fields[] = 'SUM(' . self::sql_status_condition( $status_raw ) . ') AS count_status';

		foreach ( $item_types as $item_type ) {
			$item_type_safe = sanitize_key( (string) $item_type );
			if ( '' === $item_type_safe ) {
				continue;
			}

			if ( '' !== $status_key ) {
				$alias_status  = "{$item_type_safe}_status_{$status_key}";
				$only_fields[] = 'SUM(' . self::sql_status_condition( $status_raw, $item_type_safe ) . ") AS `{$alias_status}`";
			}

			if ( '' !== $graduation_key ) {
				$alias_grad    = "{$item_type_safe}_graduation_{$graduation_key}";
				$only_fields[] = $this->wpdb->prepare(
					"SUM(ui.graduation = %s AND ui.item_type = %s) AS `{$alias_grad}`",
					$graduation_raw,
					$item_type_safe
				);
			}
		}

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_user_items;
		}
		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'ui';
		}

		$filter->only_fields     = $only_fields;
		$filter->run_query_count = false;
		$filter->limit           = 1;

		$filter->join[]  = "INNER JOIN {$this->tb_lp_section_items} AS si ON ui.item_id = si.item_id";
		$filter->join[]  = "INNER JOIN {$this->tb_lp_sections} AS s ON si.section_id = s.section_id";
		$filter->join[]  = "INNER JOIN {$this->tb_posts} AS p ON ui.item_id = p.ID";
		$filter->where[] = $this->wpdb->prepare( 'AND ui.parent_id = %d', (int) $filter->parent_id );
		if ( $course_id > 0 ) {
			$filter->where[] = $this->wpdb->prepare( 'AND s.section_course_id = %d', $course_id );
		} else {
			$filter->where[] = 'AND s.section_course_id = ui.ref_id';
		}
		if ( ! empty( $filter->user_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND ui.user_id = %d', (int) $filter->user_id );
		}
		$filter->where[] = "AND p.post_status = 'publish'";

		$filter = apply_filters( 'lp/user_items/count_items_of_course/filter', $filter );

		$rows = $this->execute( $filter );
		if ( ! is_array( $rows ) ) {
			return $rows;
		}

		return $rows[0] ?? new stdClass();
	}
}
