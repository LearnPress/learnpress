<?php

namespace LearnPress\Databases\Course;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Filters\FilterBase;
use LP_Helper;
use LP_Settings;

defined( 'ABSPATH' ) || exit();

/**
 * Class CourseJsonDB
 *
 * Move from LP_Course_JSON_DB to here
 *
 * @since 4.3.2.3
 * @version 1.0.1
 */
class CourseJsonDB extends DataBase {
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
	 * Get Courses
	 *
	 * @param CourseJsonFilter $filter
	 * @param int $total_rows return total_rows
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 * @version 1.0.3
	 * @since 4.2.6.9
	 */
	public function get_courses( CourseJsonFilter $filter, int &$total_rows = 0 ) {
		$filter->fields = array_merge( $filter->all_fields, $filter->fields );

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_courses;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'c';
		}

		$ca = $filter->collection_alias;

		// Find ID
		if ( ! empty( $filter->ID ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND $ca.ID = %d", $filter->ID );
		}

		// Status
		$filter->post_status = (array) $filter->post_status;
		if ( ! empty( $filter->post_status ) ) {
			$post_status_format = LP_Helper::db_format_array( $filter->post_status, '%s' );
			$filter->where[]    = $this->wpdb->prepare( "AND $ca.post_status IN (" . $post_status_format . ')', $filter->post_status );
		}

		// Exclude status auto-draft on list queries, because Admin of WP not show auto-draft in list post, so all front-end and back-end of LP also not show auto-draft.
		// Keep auto-draft reachable when looking up directly by ID (e.g. CourseModel::find/save checking row existence).
		if ( empty( $filter->ID )
			&& ! in_array( 'auto-draft', $filter->post_status, true ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND $ca.post_status != %s", 'auto-draft' );
		}

		// Term ids
		if ( ! empty( $filter->term_ids ) ) {
			$term_ids = array_values( array_filter( array_unique( array_map( 'absint', $filter->term_ids ) ) ) );
			if ( ! empty( $term_ids ) ) {
				$taxonomy = ! empty( $filter->taxonomy ) ? $filter->taxonomy : LP_COURSE_CATEGORY_TAX;
				if ( LP_Settings::get_option( 'get_courses_of_subcategory' ) === 'yes' ) {
					$term_ids = $this->recursion_sub_categories( $term_ids, $taxonomy );
				}

				$term_ids_format = LP_Helper::db_format_array( $term_ids, '%d' );
				$filter->where[] = $this->wpdb->prepare(
					"AND EXISTS (
						SELECT 1 FROM {$this->tb_term_relationships} AS r_term
						INNER JOIN {$this->tb_term_taxonomy} AS tx
							ON r_term.term_taxonomy_id = tx.term_taxonomy_id
						WHERE r_term.object_id = {$ca}.ID
							AND tx.taxonomy = %s
							AND tx.term_id IN ($term_ids_format)
					)",
					array_merge( [ $taxonomy ], $term_ids )
				);
			}
		}

		// Tag ids
		if ( ! empty( $filter->tag_ids ) ) {
			$tag_ids = array_values( array_filter( array_unique( array_map( 'absint', $filter->tag_ids ) ) ) );
			if ( ! empty( $tag_ids ) ) {
				$tag_ids_format  = LP_Helper::db_format_array( $tag_ids, '%d' );
				$filter->where[] = $this->wpdb->prepare(
					"AND EXISTS (
						SELECT 1 FROM {$this->tb_term_relationships} AS r_tag
						INNER JOIN {$this->tb_term_taxonomy} AS tag
							ON r_tag.term_taxonomy_id = tag.term_taxonomy_id
						WHERE r_tag.object_id = {$ca}.ID
							AND tag.taxonomy = %s
							AND tag.term_id IN ($tag_ids_format)
					)",
					array_merge( [ LP_COURSE_TAXONOMY_TAG ], $tag_ids )
				);
			}
		}

		// Course ids
		if ( ! empty( $filter->ids ) ) {
			$ids             = array_map( 'absint', $filter->ids );
			$ids_format      = join( ',', $ids );
			$filter->where[] = "AND $ca.ID IN ($ids_format)";
		}

		// Title
		if ( ! empty( $filter->post_title ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND $ca.post_title LIKE %s", '%' . $filter->post_title . '%' );
		}

		// Name(slug)
		if ( ! empty( $filter->post_name ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND $ca.post_name = %s", $filter->post_name );
		}

		// Author
		if ( ! empty( $filter->post_author ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND $ca.post_author = %d", $filter->post_author );
		}

		// Authors
		if ( ! empty( $filter->post_authors ) ) {
			$post_authors_format = LP_Helper::db_format_array( $filter->post_authors, '%d' );
			$filter->where[]     = $this->wpdb->prepare( "AND $ca.post_author IN (" . $post_authors_format . ')', $filter->post_authors );
		}

		/**
		 * Type price
		 *
		 * If both 'free' and 'paid' are in the array, do not filter by price.
		 */
		if ( ! empty( $filter->type_price ) &&
			( ! in_array( 'free', $filter->type_price, true )
				|| ! in_array( 'paid', $filter->type_price, true ) ) ) {
			foreach ( $filter->type_price as $type_price ) {
				switch ( $type_price ) {
					case 'free':
						$filter->where[] = "AND ($ca.price_to_sort = 0 OR $ca.price_to_sort IS NULL)";
						break;
					case 'paid':
						$filter->where[] = "AND $ca.price_to_sort > 0";
						break;
				}
			}
		}

		// Is sale
		if ( ! empty( $filter->is_sale ) ) {
			$filter->where[] = "AND $ca.is_sale = 1";
		}

		// Is feature
		if ( ! empty( $filter->is_feature ) ) {
			$filter = $this->get_courses_in_feature( $filter );
		}

		// Levels
		if ( ! empty( $filter->levels ) ) {
			$filter->join[]  = "INNER JOIN $this->tb_postmeta AS pml ON c.ID = pml.post_id";
			$filter->where[] = $this->wpdb->prepare( 'AND pml.meta_key = %s', '_lp_level' );
			$levels_format   = LP_Helper::db_format_array( $filter->levels, '%s' );
			$filter->where[] = $this->wpdb->prepare( 'AND pml.meta_value IN (' . $levels_format . ')', $filter->levels );
		}

		// Course type
		if ( ! empty( $filter->type ) && $filter->type !== 'all' ) {
			if ( $filter->type === 'offline' ) {
				$filter->join[]  = "INNER JOIN $this->tb_postmeta AS pm_off ON c.ID = pm_off.post_id";
				$filter->where[] = $this->wpdb->prepare( 'AND pm_off.meta_key = %s', '_lp_offline_course' );
				$filter->where[] = $this->wpdb->prepare( 'AND pm_off.meta_value = %s', 'yes' );
			} else {
				$filter->where[] = $this->wpdb->prepare(
					"AND c.ID NOT IN
					( SELECT id FROM $this->tb_posts as p1
					INNER JOIN $this->tb_postmeta as pm_ol on p1.ID = pm_ol.post_id
					WHERE pm_ol.meta_key = %s AND pm_ol.meta_value = %s )",
					'_lp_offline_course',
					'yes'
				);
			}
		}

		$filter = apply_filters( 'lp/courses-json/query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Get list courses is on popular
	 * Count users attended (enrolled/purchased/finished) per course via LEFT JOIN,
	 * so courses without any user item still appear with total = 0.
	 *
	 * @param CourseJsonFilter $filter
	 *
	 * @return  CourseJsonFilter
	 * @throws Exception
	 * @version 1.1.0
	 * @since 4.3.2.3
	 */
	public function get_courses_order_by_popular( CourseJsonFilter &$filter ): CourseJsonFilter {
		$filter->join[] = $this->wpdb->prepare(
			"LEFT JOIN {$this->tb_lp_user_items} AS ui
				ON c.ID = ui.item_id
				AND ui.item_type = %s
				AND ui.status IN (%s, %s, %s)",
			LP_COURSE_CPT,
			LP_COURSE_ENROLLED,
			LP_COURSE_PURCHASED,
			LP_COURSE_FINISHED
		);

		$field_total = 'COUNT(ui.item_id) AS total';
		if ( ! empty( $filter->only_fields ) ) {
			$filter->only_fields = array_unique(
				array_merge( $filter->only_fields, array( $field_total ) )
			);
		} else {
			$filter->fields[] = $field_total;
		}

		$filter->group_by = 'c.ID';
		$filter->order_by = 'total';
		$filter->order    = 'DESC, c.ID DESC';

		return $filter;
	}

	/**
	 * Get list courses is on feature
	 *
	 * @param CourseJsonFilter $filter
	 *
	 * @return  CourseJsonFilter
	 * @author tungnx
	 * @version 1.0.0
	 * @since 4.1.5
	 */
	public function get_courses_in_feature( CourseJsonFilter &$filter ): CourseJsonFilter {
		$filter->join[]  = "INNER JOIN $this->tb_postmeta AS pmf ON c.ID = pmf.post_id";
		$filter->where[] = $this->wpdb->prepare( 'AND pmf.meta_key = %s', '_lp_featured' );
		$filter->where[] = $this->wpdb->prepare( 'AND pmf.meta_value = %s', 'yes' );

		return $filter;
	}

	/**
	 * Get total courses of Author
	 *
	 * @param int $author_id
	 * @param array $status
	 *
	 * @return CourseJsonFilter
	 * @since 4.3.4 Clone from LP_Course_DB::count_courses_of_author
	 * @version 1.0.0
	 */
	public function count_courses_of_author( int $author_id, array $status = [] ): CourseJsonFilter {
		$filter              = new CourseJsonFilter();
		$filter->only_fields = array( 'ID' );
		$filter->post_author = $author_id;
		$filter->post_status = $status;
		if ( empty( $status ) ) {
			$filter->post_status = [];
		}
		$filter->field_count = 'ID';
		$filter->query_count = true;

		return apply_filters( 'lp/user/course/query/filter/count-courses-of-author', $filter );
	}

	/**
	 * Get child categories of category
	 *
	 * @param array $term_ids
	 * @param string $taxonomy
	 *
	 * @return int[]
	 * @throws Exception
	 * @version 1.0.0
	 * @since 4.5.2
	 */
	public function recursion_sub_categories( array $term_ids, string $taxonomy = LP_COURSE_CATEGORY_TAX ): array {
		$term_ids = array_values( array_filter( array_unique( array_map( 'absint', $term_ids ) ) ) );
		if ( empty( $term_ids ) ) {
			return [];
		}

		$all_term_ids = $term_ids;
		$parent_ids   = $term_ids;

		while ( ! empty( $parent_ids ) ) {
			$parent_ids_format                     = LP_Helper::db_format_array( $parent_ids, '%d' );
			$filter_sub_category                   = new FilterBase();
			$filter_sub_category->collection       = $this->tb_term_taxonomy;
			$filter_sub_category->collection_alias = 'tx';
			$filter_sub_category->only_fields      = [ 'tx.term_id' ];
			$filter_sub_category->run_query_count  = false;
			$filter_sub_category->limit            = -1;
			$filter_sub_category->where[]          = $this->wpdb->prepare(
				"AND tx.taxonomy = %s AND tx.parent IN ($parent_ids_format)",
				array_merge( [ $taxonomy ], $parent_ids )
			);

			$sub_categories = $this->execute( $filter_sub_category );
			if ( empty( $sub_categories ) || ! is_array( $sub_categories ) ) {
				break;
			}

			$sub_ids = [];
			foreach ( $sub_categories as $sub_cat ) {
				$sub_ids[] = absint( $sub_cat->term_id );
			}

			$sub_ids    = array_values( array_diff( array_filter( array_unique( $sub_ids ) ), $all_term_ids ) );
			$parent_ids = $sub_ids;
			if ( ! empty( $sub_ids ) ) {
				$all_term_ids = array_merge( $all_term_ids, $sub_ids );
			}
		}

		return $all_term_ids;
	}
}
