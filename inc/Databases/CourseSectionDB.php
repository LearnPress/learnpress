<?php

namespace LearnPress\Databases;

use Exception;
use LearnPress\Filters\CourseSectionFilter;
use LP_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Class CourseSectionDB
 *
 * Refactor of LP_Section_DB
 *
 * @since 4.3.0
 * @version 1.0.1
 */
class CourseSectionDB extends DataBase {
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
	 * Get sections
	 *
	 * @throws Exception
	 * @since 4.1.6
	 * @version 1.0.2
	 */
	public function get_sections( CourseSectionFilter $filter, &$total_rows = 0 ) {
		$default_fields = $filter->all_fields;
		$filter->fields = array_merge( $default_fields, $filter->fields );

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_sections;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'st';
		}

		$filter->field_count = 'st.section_id';

		if ( isset( $filter->section_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND st.section_id = %d', $filter->section_id );
		}

		if ( isset( $filter->section_course_id ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND st.section_course_id = %d', $filter->section_course_id );
		}

		if ( isset( $filter->section_name ) ) {
			$filter->where[] = $this->wpdb->prepare( 'AND st.section_name LIKE %s', '%' . $filter->section_name . '%' );
		}

		if ( ! empty( $filter->section_ids ) ) {
			$section_ids_format = LP_Helper::db_format_array( $filter->section_ids, '%d' );
			$filter->where[]    = $this->wpdb->prepare( 'AND st.section_id IN (' . $section_ids_format . ')', $filter->section_ids );
		}

		// Default Order
		if ( empty( $filter->order ) ) {
			$filter->order_by = 'st.section_order';
			$filter->order    = 'ASC';
		}

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Get all sections of course (include sections empty items), order by section_order.
	 *
	 * @param int $course_id
	 *
	 * @return array
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public function get_sections_of_course( int $course_id ): array {
		$filter                    = new CourseSectionFilter();
		$filter->section_course_id = $course_id;
		$filter->limit             = -1;
		$filter->run_query_count   = false;

		$sections = $this->get_sections( $filter );

		return is_array( $sections ) ? $sections : [];
	}

	/**
	 * Get sections join items of course, order by section_order, item_order.
	 * Each row has fields of section, item and post_status, post_title of item.
	 *
	 * @param int  $course_id
	 * @param bool $for_edit false: only items publish (frontend), true: items of all statuses (edit curriculum).
	 *
	 * @return array
	 * @throws Exception
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public function get_sections_items_of_course( int $course_id, bool $for_edit = false ): array {
		$filter                    = new CourseSectionFilter();
		$filter->section_course_id = $course_id;
		$filter->limit             = -1;
		$filter->run_query_count   = false;
		$filter->only_fields       = [
			'st.section_id',
			'st.section_course_id',
			'st.section_name',
			'st.section_order',
			'st.section_description',
			'si.item_id',
			'si.item_order',
			'si.item_type',
			'p.post_status',
			'p.post_title',
		];
		$filter->join[]            = "INNER JOIN {$this->tb_lp_section_items} AS si ON si.section_id = st.section_id";
		$filter->join[]            = "INNER JOIN {$this->tb_posts} AS p ON si.item_id = p.ID"
			. ( $for_edit ? '' : " AND p.post_status = 'publish'" );
		$filter->order_by          = 'st.section_order ASC, si.item_order';
		$filter->order             = 'ASC';

		$sections_items = $this->get_sections( $filter );

		return is_array( $sections_items ) ? $sections_items : [];
	}

	/**
	 * Get last section order of course
	 *
	 * @param int $course_id
	 *
	 * @return int
	 * @throws Exception
	 * @since 4.1.6.9
	 * @version 1.0.0
	 */
	public function get_last_number_order( int $course_id = 0 ): int {
		$query = $this->wpdb->prepare(
			"SELECT MAX(section_order)
			FROM $this->tb_lp_sections
			WHERE section_course_id = %d",
			$course_id
		);

		$number_order = intval( $this->wpdb->get_var( $query ) );

		$this->check_execute_has_error();

		return $number_order;
	}

	/**
	 * Update sections position
	 * Update section_order of each section in course
	 *
	 * @throws Exception
	 * @since 4.2.8.6
	 * @version 1.0.0
	 */
	public function update_sections_position( array $section_ids, $section_course_id ) {
		$filter             = new CourseSectionFilter();
		$filter->collection = $this->tb_lp_sections;
		$SET_SQL            = 'section_order = CASE';

		foreach ( $section_ids as $position => $section_id ) {
			++ $position;
			$section_id = absint( $section_id );
			if ( empty( $section_id ) ) {
				continue;
			}

			$SET_SQL .= $this->wpdb->prepare( ' WHEN section_id = %d THEN %d', $section_id, $position );
		}

		$SET_SQL        .= ' ELSE section_order END';
		$filter->set[]   = $SET_SQL;
		$filter->where[] = $this->wpdb->prepare( 'AND section_course_id = %d', $section_course_id );

		$this->update_execute( $filter );
	}
}
