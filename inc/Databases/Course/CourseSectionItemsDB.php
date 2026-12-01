<?php

namespace LearnPress\Databases\Course;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\Course\CourseSectionItemsFilter;
use LearnPress\Models\CourseModel;
use LP_Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class CourseSectionItemsDB
 *
 * Convert from LP_Section_Items_DB
 *
 * @package LearnPress/Databases/Course
 * @since  4.3.2
 * @version 1.0.0
 */
class CourseSectionItemsDB extends DataBase {
	public static $_instance;

	public function __construct() {
		parent::__construct();
	}

	public static function getInstance() {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Get section items
	 *
	 * @param CourseSectionItemsFilter $filter
	 *
	 * @return array|null|int|string
	 * @throws Exception
	 * @version 1.0.2
	 * @since 4.1.6
	 */
	public function get_section_items( $filter ) {
		$default_fields = $filter->all_fields;
		$filter->fields = array_merge( $default_fields, $filter->fields );

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_section_items;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'si';
		}

		foreach ( $filter->fields as $k => $field ) {
			$filter->fields[ $k ] = $filter->collection_alias . '.' . $field;
		}

		if ( ! empty( $filter->section_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND si.section_id = %d', $filter->section_id );
		}

		if ( ! empty( $filter->item_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND si.item_id = %d', $filter->item_id );
		}

		if ( ! empty( $filter->item_ids ) ) {
			$filter->where[] = $this->wpdb->prepare(
				'AND si.item_id IN(' . LP_Helper::db_format_array( $filter->item_ids, '%d' ) . ')',
				$filter->item_ids
			);
		}

		if ( ! empty( $filter->section_item_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND si.section_item_id = %d', $filter->section_item_id );
		}

		if ( ! empty( $filter->item_type ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND si.item_type = %s', $filter->item_type );
		}

		return $this->execute( $filter );
	}

	/**
	 * Update items position
	 * Update item_order of each item in section
	 *
	 * convert from LP_Section_Items_DB::update_items_position
	 *
	 * @throws Exception
	 * @since 4.3.2
	 * @version 1.0.0
	 */
	public function update_items_position( array $item_ids, $section_id ) {
		$filter             = new CourseSectionItemsFilter();
		$filter->collection = $this->tb_lp_section_items;
		$SET_SQL            = 'item_order = CASE';

		foreach ( $item_ids as $position => $item_id ) {
			++$position;
			$item_id = absint( $item_id );
			if ( empty( $item_id ) ) {
				continue;
			}

			$SET_SQL .= $this->wpdb->prepare( ' WHEN item_id = %d THEN %d', $item_id, $position );
		}

		$SET_SQL        .= ' ELSE item_order END';
		$filter->set[]   = $SET_SQL;
		$filter->where[] = $this->wpdb->prepare( 'AND section_id = %d', $section_id );

		$this->update_execute( $filter );
	}

	/**
	 * Get first item id of course
	 *
	 * @param int $course_id
	 *
	 * @return int
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public function get_first_item_id( int $course_id ): int {
		$filter                  = new CourseSectionItemsFilter();
		$filter->only_fields     = [ 'si.item_id' ];
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$filter->order_by        = 's.section_order ASC, si.item_order';
		$filter->order           = 'ASC';
		$filter->join[]          = "INNER JOIN $this->tb_lp_sections AS s ON si.section_id = s.section_id";
		$filter->join[]          = "INNER JOIN $this->tb_posts AS p ON si.item_id = p.ID";
		$filter->where[]         = $this->wpdb->prepare( 'AND s.section_course_id = %d', $course_id );
		$filter->where[]         = "AND p.post_status = 'publish'";

		$items = $this->get_section_items( $filter );

		return ! empty( $items ) ? (int) $items[0]->item_id : 0;
	}

	/**
	 * Get total items of course
	 *
	 * @param int $course_id
	 *
	 * @return array|null|object
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public function get_total_items( int $course_id = 0 ) {
		$item_types = CourseModel::item_types_support();

		$filter                   = new CourseSectionItemsFilter();
		$filter->collection       = $this->tb_lp_section_items;
		$filter->collection_alias = 'si';
		$filter->run_query_count  = false;
		$filter->join[]           = "INNER JOIN $this->tb_lp_sections AS s ON s.section_id = si.section_id";
		$filter->join[]           = "INNER JOIN $this->tb_posts AS p ON si.item_id = p.ID";
		$filter->where[]          = $this->wpdb->prepare( 'AND s.section_course_id = %d', $course_id );
		$filter->where[]          = "AND p.post_status = 'publish'";
		$filter->limit            = 1;

		$filter->fields[] = 'COUNT(si.item_id) AS count_items';
		foreach ( $item_types as $item_type ) {
			$item_type_safe = sanitize_key( (string) $item_type );
			if ( '' === $item_type_safe ) {
				continue;
			}

			$filter->fields[] = $this->wpdb->prepare(
				"SUM(si.item_type = %s) AS `{$item_type_safe}`",
				$item_type_safe
			);
		}

		$rows = $this->execute( $filter );

		return $rows[0] ?? null;
	}

	/**
	 * Delete items of course not in table posts (deleted permanently).
	 * Items not publish (draft, pending, private, future, trash) keep position in sections.
	 *
	 * @param int $course_id
	 *
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public function delete_item_not_in_tb_post( int $course_id ) {
		$filter                   = new CourseSectionItemsFilter();
		$filter->collection       = $this->tb_lp_section_items;
		$filter->collection_alias = 'si';
		$filter->join[]           = "INNER JOIN $this->tb_lp_sections AS s ON si.section_id = s.section_id";
		$filter->join[]           = "LEFT JOIN $this->tb_posts AS p ON si.item_id = p.ID";
		$filter->where[]          = $this->wpdb->prepare( 'AND s.section_course_id = %d', $course_id );
		$filter->where[]          = 'AND p.ID IS NULL';

		$this->delete_execute( $filter );
	}

	/**
	 * Update table
	 *
	 * @throws Exception
	 */
	public function update( CourseSectionItemsFilter $filter ) {
		$filter->collection = $this->tb_lp_section_items;
		$this->update_execute( $filter );
	}
}
