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

namespace LearnPress\RestApi\Mappers;

use LearnPress\Helpers\LPDateTime;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\UserItems\UserCourseModel;
use LearnPress\Models\UserModel;
use Throwable;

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

		$level = $course->get_meta_value_by_key( CoursePostModel::META_KEY_LEVEL, '' );
		if ( empty( $level ) ) {
			$level = 'all';
		}

		$levels = lp_course_level();
		$level  = $levels[ $level ] ?? $levels['all'];

		$data = array(
			'id'              => $course->get_id(),
			'title'           => (string) $course->get_title(),
			'slug'            => (string) ( $course->post_name ?? '' ),
			'permalink'       => (string) $course->get_permalink(),
			'image'           => (string) $course->get_image_url(),
			'excerpt'         => (string) $course->get_short_description(), // Empty when the course needs a password.
			// Prices are formatted text (currency symbol, position, separators), not HTML.
			'price'           => self::format_price( $course->get_price() ),
			'regular_price'   => self::format_price( $course->get_regular_price() ),
			// null when no sale is running (not set, expired or not started).
			'sale_price'      => $course->has_sale_price() ? self::format_price( $course->get_sale_price() ) : null,
			'is_free'         => $course->is_free(),
			'duration'        => self::format_duration(
				(string) $course->get_meta_value_by_key( CoursePostModel::META_KEY_DURATION, '' ),
				__( 'Lifetime', 'learnpress' )
			),
			'level'           => $level,
			'count_students'  => (int) $course->count_students(),
			'count_items'     => (int) $course->count_items(),
			'instructor'      => array(
				'id'           => $author_id,
				'display_name' => $author instanceof UserModel ? (string) $author->get_display_name() : '',
				'avatar'       => $author instanceof UserModel ? (string) $author->get_avatar_url() : '',
			),
			'categories'      => self::map_terms( $course->get_categories() ),
			'tags'            => self::map_terms( $course->get_tags() ),
		);

		/**
		 * Course summary of REST API v2.
		 *
		 * @param array $data
		 * @param CourseModel $course
		 */
		$filtered = apply_filters( 'learn-press/rest-v2/course/summary', $data, $course );

		return is_array( $filtered ) ? $filtered : $data;
	}

	/**
	 * Full course detail: summary + content meta + curriculum + user_course.
	 * Content, meta and curriculum are empty when the course needs a password the caller has not supplied.
	 *
	 * @param CourseModel $course
	 * @param UserModel|null $user null for guests
	 *
	 * @return array
	 */
	public static function detail( CourseModel $course, ?UserModel $user = null ): array {
		$detail = self::summary( $course );

		$is_blocked = $course->is_item_blocked_by_password( LP_COURSE_CPT, false );
		$get_meta   = static function ( string $key ) use ( $course, $is_blocked ) {
			return $is_blocked ? '' : $course->get_meta_value_by_key( $key, '' );
		};

		$detail['description']      = (string) $course->get_description();
		$detail['requirements']     = $get_meta( CoursePostModel::META_KEY_REQUIREMENTS );
		$detail['target_audiences'] = $get_meta( CoursePostModel::META_KEY_TARGET );
		$detail['key_features']     = $get_meta( CoursePostModel::META_KEY_FEATURES );
		$detail['faqs']             = $get_meta( CoursePostModel::META_KEY_FAQS );
		$detail['curriculum']       = $is_blocked
			? array(
				'sections'    => array(),
				'items_count' => $detail['count_items'] ?? 0,
			)
			: self::map_curriculum( $course, $user );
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
		} catch ( Throwable $e ) {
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
	 * Price formatted by LearnPress settings, HTML entities decoded for JSON clients.
	 *
	 * @param float|string $price
	 *
	 * @return string
	 */
	private static function format_price( $price ): string {
		return html_entity_decode( learn_press_format_price( $price ) );
	}

	/**
	 * Raw duration meta ("10 week") to translated label, same as SingleCourseTemplate.
	 *
	 * @param string $duration
	 * @param string $empty_label returned when duration is empty or zero
	 *
	 * @return string
	 */
	private static function format_duration( string $duration, string $empty_label = '' ): string {
		$parts  = explode( ' ', $duration );
		$number = (int) $parts[0];

		return $number > 0 ? LPDateTime::get_string_plural_duration( $number, $parts[1] ?? '' ) : $empty_label;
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
					'duration' => $item_id ? self::format_duration( (string) get_post_meta( $item_id, '_lp_duration', true ) ) : '',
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
