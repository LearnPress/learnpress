<?php
/**
 * Class CourseMapper
 *
 * Maps CourseModel/UserCourseModel to plain response arrays for REST API v2.
 * No WP_Error leaking: can_enroll/can_purchase use strict true === comparison.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\REST\Mappers;

use LearnPress\Models\CourseModel;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserModel;

defined( 'ABSPATH' ) || exit();

class CourseMapper {
	/**
	 * Course summary for list responses.
	 *
	 * @param CourseModel $course
	 *
	 * @return array
	 */
	public static function summary( CourseModel $course ): array {
		$author    = $course->get_author_model();
		$author_id = $author instanceof UserModel ? $author->get_id() : 0;

		return array(
			'id'             => $course->get_id(),
			'title'          => (string) $course->get_title(),
			'slug'           => (string) ( $course->post_name ?? '' ),
			'permalink'      => (string) $course->get_permalink(),
			'image'          => (string) $course->get_image_url(),
			'excerpt'        => (string) $course->get_short_description(),
			'price'          => (float) $course->get_price(),
			'regular_price'  => (float) $course->get_regular_price(),
			'sale_price'     => (float) $course->get_sale_price(),
			'is_free'        => $course->is_free(),
			'duration'       => (string) $course->get_duration(),
			'level'          => (string) $course->get_meta_value_by_key( CoursePostModel::META_KEY_LEVEL, '' ),
			'count_students' => (int) $course->count_students(),
			'count_items'    => (int) $course->count_items(),
			'instructor'     => array(
				'id'           => $author_id,
				'display_name' => $author instanceof UserModel ? (string) $author->get_display_name() : '',
				'avatar'       => $author_id ? (string) get_avatar_url( $author_id ) : '',
			),
			'categories'     => self::map_terms( $course->get_categories() ),
			'tags'           => self::map_terms( $course->get_tags() ),
		);
	}

	/**
	 * Full course detail: summary + content meta + curriculum + user_course.
	 *
	 * @param CourseModel $course
	 * @param UserModel|null $user null for guests
	 *
	 * @return array
	 */
	public static function detail( CourseModel $course, ?UserModel $user = null ): array {
		$detail = self::summary( $course );

		$detail['description']      = (string) $course->get_description();
		$detail['requirements']     = $course->get_meta_value_by_key( CoursePostModel::META_KEY_REQUIREMENTS, '' );
		$detail['target_audiences'] = $course->get_meta_value_by_key( CoursePostModel::META_KEY_TARGET, '' );
		$detail['key_features']     = $course->get_meta_value_by_key( CoursePostModel::META_KEY_FEATURES, '' );
		$detail['faqs']             = $course->get_meta_value_by_key( CoursePostModel::META_KEY_FAQS, '' );
		$detail['curriculum']       = self::map_curriculum( $course, $user );
		$detail['user_course']      = self::user_course( $course, $user );

		return $detail;
	}

	/**
	 * Enrollment/progress block of the current user for a course.
	 *
	 * @param CourseModel $course
	 * @param UserModel|null $user null for guests
	 *
	 * @return array|null null for guests
	 */
	public static function user_course( CourseModel $course, ?UserModel $user = null ) {
		if ( ! $user instanceof UserModel ) {
			return null;
		}

		$can_enroll   = true === $course->can_enroll( $user );
		$can_purchase = true === $course->can_purchase( $user );

		$user_course = UserCourseModel::find( $user->get_id(), $course->get_id(), true );

		if ( ! $user_course instanceof UserCourseModel ) {
			return array(
				'status'       => '',
				'graduation'   => '',
				'enrolled'     => false,
				'finished'     => false,
				'can_enroll'   => $can_enroll,
				'can_purchase' => $can_purchase,
				'progress'     => null,
			);
		}

		$progress = null;
		try {
			$results  = $user_course->calculate_course_results();
			$progress = array(
				'percent'         => isset( $results['result'] ) ? (float) $results['result'] : 0.0,
				'completed_items' => isset( $results['completed_items'] ) ? (int) $results['completed_items'] : 0,
				'count_items'     => isset( $results['count_items'] ) ? (int) $results['count_items'] : 0,
			);
		} catch ( \Throwable $e ) {
			$progress = null;
		}

		return array(
			'status'       => (string) ( $user_course->status ?? '' ),
			'graduation'   => (string) $user_course->get_graduation(),
			'enrolled'     => $user_course->has_enrolled(),
			'finished'     => $user_course->has_finished(),
			'can_enroll'   => $can_enroll,
			'can_purchase' => $can_purchase,
			'progress'     => $progress,
		);
	}

	/**
	 * Terms (categories/tags) to plain arrays.
	 *
	 * @param array $terms
	 *
	 * @return array
	 */
	private static function map_terms( array $terms ): array {
		$out = array();
		foreach ( $terms as $term ) {
			$out[] = array(
				'term_id' => (int) ( $term->term_id ?? 0 ),
				'name'    => (string) ( $term->name ?? '' ),
				'slug'    => (string) ( $term->slug ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Curriculum sections with items (id, type, title, preview, duration).
	 * Lesson/quiz content is not included.
	 * For logged-in users each item also has user_status and user_graduation ('' if not started).
	 *
	 * @param CourseModel $course
	 * @param UserModel|null $user null for guests
	 *
	 * @return array
	 */
	private static function map_curriculum( CourseModel $course, ?UserModel $user = null ): array {
		$sections    = array();
		$user_course = $user ? UserCourseModel::find( $user->get_id(), $course->get_id(), true ) : false;

		foreach ( $course->get_section_items() as $section ) {
			$items = array();
			foreach ( (array) ( $section->items ?? array() ) as $item ) {
				$item_id = absint( $item->item_id ?? $item->id ?? 0 );

				$type = (string) ( $item->item_type ?? $item->type ?? '' );
				$data = array(
					'id'       => $item_id,
					'type'     => $type,
					'title'    => (string) ( $item->title ?? '' ),
					'preview'  => ! empty( $item->preview ),
					'duration' => $item_id ? (string) get_post_meta( $item_id, '_lp_duration', true ) : '',
				);

				if ( $user ) {
					// shortcut: one lookup per item, batch the query if large curriculums get slow.
					$user_item = $user_course instanceof UserCourseModel ? $user_course->get_item_attend( $item_id, $type ) : false;

					$data['user_status']     = $user_item ? (string) ( $user_item->status ?? '' ) : '';
					$data['user_graduation'] = $user_item ? (string) ( $user_item->graduation ?? '' ) : '';
				}

				$items[] = $data;
			}

			$sections[] = array(
				'id'          => absint( $section->section_id ?? $section->id ?? 0 ),
				'title'       => (string) ( $section->section_name ?? $section->title ?? '' ),
				'description' => (string) ( $section->section_description ?? $section->description ?? '' ),
				'items'       => $items,
			);
		}

		return array(
			'sections'    => $sections,
			'items_count' => (int) $course->count_items(),
		);
	}
}
