<?php

/**
 * @class LP_Polylang
 *
 * @since 4.1.5
 * @version 1.0.2
 * @author tungnx
 */

use LearnPress\Filters\Course\CourseJsonFilter;
use LearnPress\Filters\PostFilter;
use LearnPress\Filters\UserItemsFilter;
use LearnPress\Models\CourseModel;
use LearnPress\Models\QuizPostModel;
use LearnPress\Helpers\Singleton;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accesDsed directly
}

class LP_Polylang {
	use Singleton;

	public function init() {
		$this->hooks();
	}

	public function hooks() {
		add_filter( 'learn-press/general-settings-fields', [ $this, 'general_settings_fields' ], 10, 2 );
		add_filter( 'lp/settings/permalinks', [ $this, 'permalink_settings_fields' ], 10, 2 );
		add_filter( 'learn_press_get_page_id', [ $this, 'get_page_id' ], 10, 2 );
		add_filter( 'lp/template/archive-course/skeleton/args', [ $this, 'lang_arg_query_course' ] );
		add_filter( 'lp/profile/args/user_courses_attend', [ $this, 'lang_arg_query_course' ] );
		add_filter( 'lp/profile/args/user_courses_created', [ $this, 'lang_arg_query_course' ] );
		add_filter( 'lp/profile/args/user_courses_statistic', [ $this, 'lang_arg_query_course' ] );
		add_filter( 'learnpress/rest/frontend/profile/course_tab/query', [ $this, 'args_query_user_courses' ], 10, 2 );
		add_action( 'learn-press/courses/handle_params_for_query_courses', [ $this, 'filter_query_courses' ], 10, 2 );
		// Query on table learnpress_courses (CourseService/Courses::get_list_courses).
		add_action( 'learn-press/services/courses/handle_params_for_query_list_courses', [ $this, 'filter_query_json_courses' ], 10, 2 );
		add_action( 'learn-press/courses/handle_params_for_query_list_courses', [ $this, 'filter_query_json_courses' ], 10, 2 );
		add_filter( 'lp/user/course/query/filter', [ $this, 'filter_query_user_courses' ], 10 );
		add_filter( 'pll_the_language_link', [ $this, 'get_link_switcher' ], 10, 3 );
		add_filter( 'learn-press/rewrite/rules', [ $this, 'pll_rewrite_rules' ] );
		add_filter( 'learn-press/shortcode/list-courses/attrs', [ $this, 'lang_arg_query_course' ] );
		add_filter( 'lp/api/profile/courses/purchased/filter', [ $this, 'filter_query_user_purchased_courses' ], 10, 2 );
		add_filter( 'lp/course-builder/dashboard/recent-courses/query/filter', [ $this, 'filter_query_courses_current_lang' ] );
		add_filter( 'learn-press/filter-list-items-not-assign-course', [ $this, 'filter_items_not_assign_by_lang' ], 10, 3 );
		add_filter( 'learn-press/filter-list-questions-not-assign-quiz', [ $this, 'filter_items_not_assign_by_lang' ], 10, 3 );
		add_filter( 'learn-press/course-builder/link', [ $this, 'course_builder_link' ] );
	}

	/**
	 * Add current language to link of Course Builder.
	 * Course Builder is not content, Polylang not filter home_url() of it, so link not has language.
	 *
	 * @param string $link
	 *
	 * @return string
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function course_builder_link( string $link ): string {
		$lang = pll_current_language();
		if ( empty( $lang ) ) {
			return $link;
		}

		$pll_options = $this->get_pll_options();
		// Language set from content: URL not has language, Polylang detect via param lang.
		if ( 0 === (int) ( $pll_options['force_lang'] ?? 1 ) ) {
			if ( ! empty( $pll_options['hide_default'] ) && pll_default_language() === $lang ) {
				return $link;
			}

			return add_query_arg( 'lang', $lang, $link );
		}

		// Directory, subdomain, domain.
		$pll = function_exists( 'PLL' ) ? PLL() : null;
		if ( empty( $pll->links_model ) ) {
			return $link;
		}

		return $pll->links_model->switch_language_in_link( $link, $lang );
	}

	/**
	 * Get page_id config on LP Settings
	 *
	 * @param int $page_id
	 * @param string $name
	 *
	 * @return int
	 */
	public function get_page_id( int $page_id = 0, string $name = '' ): int {
		if ( ! is_callable( 'pll_default_language' ) ) {
			return $page_id;
		}

		$lang_default = pll_default_language();
		$lang_current = pll_current_language();
		if ( ! $lang_current ) {
			$lang_current = LP_Request::get_param( 'pll-current-lang' ); // Param this send via lp_archive_skeleton_get_args
		}

		if ( $lang_current && $lang_current != $lang_default ) {
			$page_id_trans = absint( LP_Settings::get_option( "{$name}_page_id_{$lang_current}" ) );
			if ( $page_id_trans ) {
				$page_id = $page_id_trans;
			}
		}

		return $page_id;
	}

	/**
	 * @param array $args
	 *
	 * @return array
	 */
	public function lang_arg_query_course( array $args ): array {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return $args;
		}

		$args['pll-current-lang'] = pll_current_language();

		return $args;
	}

	/**
	 * Query get course by current language
	 *
	 * @param LP_Course_Filter $filter
	 * @param array $param
	 *
	 * @return LP_Course_Filter
	 * @since 4.1.4
	 * @version 1.0.4
	 */
	public function filter_query_courses( LP_Course_Filter $filter, array $param ): LP_Course_Filter {
		$pll_current_lang = $this->get_lang_from_params( $param );
		if ( empty( $pll_current_lang ) ) {
			return $filter;
		}

		$filter->where[] = $this->sql_where_object_has_lang( 'p.ID', $pll_current_lang );

		return $filter;
	}

	/**
	 * Query get course by current language on table learnpress_courses.
	 * Clone of filter_query_courses() but for CourseJsonFilter (alias c).
	 *
	 * @param CourseJsonFilter $filter
	 * @param array $param
	 *
	 * @return CourseJsonFilter
	 * @since 4.5.2
	 * @version 1.0.1
	 */
	public function filter_query_json_courses( CourseJsonFilter $filter, array $param ): CourseJsonFilter {
		$pll_current_lang = $this->get_lang_from_params( $param );
		if ( empty( $pll_current_lang ) ) {
			return $filter;
		}

		$filter->where[] = $this->sql_where_object_has_lang( 'c.ID', $pll_current_lang );

		return $filter;
	}

	/**
	 * Get language from params query, param 'lang' is sent by REST (mobile app, filter course).
	 *
	 * @param array $param
	 *
	 * @return string
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	protected function get_lang_from_params( array $param ): string {
		$lang = $param['pll-current-lang'] ?? '';
		if ( empty( $lang ) ) {
			$lang = $param['lang'] ?? '';
		}

		if ( empty( $lang ) ) {
			$lang = LP_Request::get_param( 'pll-current-lang' );
		}

		return is_string( $lang ) ? $lang : '';
	}

	/**
	 * SQL where object (post) has language.
	 *
	 * @param string $col_object_id column ID of object, ex: p.ID, not value from user.
	 * @param string $lang slug of language.
	 *
	 * @return string
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	protected function sql_where_object_has_lang( string $col_object_id, string $lang ): string {
		$lp_db = LP_Database::getInstance();

		return $lp_db->wpdb->prepare(
			"AND EXISTS (
				SELECT 1 FROM $lp_db->tb_term_relationships AS r_term_pll
				INNER JOIN $lp_db->tb_term_taxonomy AS pll_term_taxonomy
					ON r_term_pll.term_taxonomy_id = pll_term_taxonomy.term_taxonomy_id
				INNER JOIN $lp_db->tb_terms AS pll_terms
					ON pll_term_taxonomy.term_id = pll_terms.term_id
				WHERE r_term_pll.object_id = $col_object_id
					AND pll_term_taxonomy.taxonomy = 'language'
					AND pll_terms.slug = %s
			)",
			$lang
		);
	}

	/**
	 * Query courses by current language, for list render on load page (not via AJAX/REST).
	 * Ex: recent courses of Course Builder dashboard.
	 * Not use for single instructor page, it has not page/route for each language yet, will hide courses of other languages.
	 *
	 * @param LP_Course_Filter $filter
	 *
	 * @return LP_Course_Filter
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function filter_query_courses_current_lang( LP_Course_Filter $filter ): LP_Course_Filter {
		$pll_current_lang = pll_current_language();
		if ( empty( $pll_current_lang ) ) {
			return $filter;
		}

		return $this->filter_query_courses( $filter, [ 'pll-current-lang' => $pll_current_lang ] );
	}

	/**
	 * Popup select items to add, only show items same language with course/quiz.
	 *
	 * @param PostFilter $filter
	 * @param array $data
	 * @param CourseModel|QuizPostModel $item_parent course or quiz is editing.
	 *
	 * @return PostFilter
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function filter_items_not_assign_by_lang( $filter, $data, $item_parent ) {
		if ( ! is_object( $item_parent ) || empty( $item_parent->ID ) ) {
			return $filter;
		}

		$item_types = (array) $filter->post_type;
		foreach ( $item_types as $item_type ) {
			if ( ! pll_is_translated_post_type( $item_type ) ) {
				return $filter;
			}
		}

		$lang = pll_get_post_language( $item_parent->ID );
		if ( empty( $lang ) ) {
			return $filter;
		}

		$filter->where[] = $this->sql_where_object_has_lang( 'p.ID', $lang );

		return $filter;
	}

	/**
	 * Profile tab "My Courses" (purchased) query by language.
	 * Same as filter_query_user_courses, default language show all.
	 *
	 * @param UserItemsFilter $filter
	 * @param array $args
	 *
	 * @return UserItemsFilter
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	public function filter_query_user_purchased_courses( $filter, $args ) {
		$pll_current_lang = $args['pll-current-lang'] ?? '';
		if ( empty( $pll_current_lang ) ) {
			$pll_current_lang = pll_current_language();
		}

		if ( empty( $pll_current_lang ) || ! is_string( $pll_current_lang ) || pll_default_language() === $pll_current_lang ) {
			return $filter;
		}

		$filter->where[] = $this->sql_where_object_has_lang( 'ui.item_id', $pll_current_lang );

		return $filter;
	}

	/**
	 * Profile filter query get user course by current language
	 *
	 * @param LP_User_Items_Filter|UserItemsFilter $filter
	 *
	 * @return LP_User_Items_Filter
	 */
	public function filter_query_user_courses( $filter ): LP_User_Items_Filter {
		$pll_current_lang = pll_current_language(); // For query load page
		if ( ! $pll_current_lang ) { // For query call API
			$pll_current_lang = LP_Request::get_param( 'pll-current-lang' );
		}

		if ( empty( $pll_current_lang ) ) {
			return $filter;
		}

		if ( $pll_current_lang == pll_default_language() ) {
			return $filter;
		}

		$filter->where[] = $this->sql_where_object_has_lang( 'ui.item_id', $pll_current_lang );

		return $filter;
	}

	/**
	 * Profile filter query get course by current language
	 *
	 * @param LP_Course_Filter $filter
	 * @param array $args
	 *
	 * @return LP_Course_Filter
	 */
	/*public function profile_filter_query_courses( LP_Course_Filter $filter, array $args ): LP_Course_Filter {
		$pll_current_lang = $args['pll-current-lang'] ?? '';

		if ( empty( $pll_current_lang ) ) {
			return $filter;
		}

		$lp_db = LP_Database::getInstance();

		$filter->join[]  = "INNER JOIN $lp_db->tb_term_relationships AS r_term ON p.ID = r_term.object_id";
		$filter->join[]  = "INNER JOIN $lp_db->tb_terms AS term ON r_term.term_taxonomy_id = term.term_id";
		$filter->where[] = $lp_db->wpdb->prepare( 'AND term.slug = %s', $pll_current_lang );

		return $filter;
	}*/

	/**
	 * Args get course by current language
	 *
	 * @param array $args
	 * @param WP_REST_Request $request
	 *
	 * @return array
	 */
	public function args_query_user_courses( array $args, WP_REST_Request $request ): array {
		$pll_current_lang = LP_Helper::sanitize_params_submitted( $request['pll-current-lang'] ?? '' );

		if ( empty( $pll_current_lang ) ) {
			return $args;
		}

		$args['pll-current-lang'] = $pll_current_lang;

		return $args;
	}

	/**
	 * Create new fields of languages not default
	 */
	public function general_settings_fields( array $fields ): array {
		$default_lang = pll_default_language();
		$current_lang = pll_current_language();

		$field_arr = [
			'courses_page_id',
			'profile_page_id',
			'checkout_page_id',
			'become_a_teacher_page_id',
			'term_conditions_page_id',
			'instructors_page_id',
			'single_instructor_page_id',
		];
		$field_arr = apply_filters( 'lp_pll/settings/name-fields', $field_arr );

		if ( $default_lang != $current_lang ) {
			// Set name field with lang
			foreach ( $fields as $k => $field ) {
				if ( isset( $field['id'] ) && in_array( $field['id'], $field_arr ) ) {
					$fields[ $k ]['id'] = $field['id'] . '_' . $current_lang;
				}
			}
		}

		return $fields;
	}

	/**
	 * Create new fields of languages not default
	 *
	 * @param array $fields
	 *
	 * @return array
	 * @version 1.0.0
	 * @since 4.2.3.3
	 */
	public function permalink_settings_fields( array $fields ): array {
		$default_lang = pll_default_language();
		$current_lang = pll_current_language();

		$field_arr = [
			//'lesson_slug',
		];
		$field_arr = apply_filters( 'lp_pll/settings/permalink/name-fields', $field_arr );

		if ( $default_lang != $current_lang ) {
			// Set name field with lang
			foreach ( $fields as $k => $field ) {
				if ( isset( $field['id'] ) && in_array( $field['id'], $field_arr ) ) {
					$fields[ $k ]['id'] = $field['id'] . '_' . $current_lang;
				}
			}
		}

		return $fields;
	}

	/**
	 * Handle link swither
	 *
	 * @param $url
	 * @param $slug
	 * @param $locale
	 *
	 * @return false|mixed|string
	 * @version 1.0.1
	 * @since 4.1.5
	 */
	public function get_link_switcher( $url, $slug, $locale ) {
		$slug_lang = '';
		if ( $slug !== pll_default_language() ) {
			$slug_lang = '_' . $slug;
		}

		$arr_page = array( LP_PAGE_COURSES, LP_PAGE_PROFILE );
		if ( in_array( LP_Page_Controller::page_current(), $arr_page )
			&& ! learn_press_is_course_tax()
			&& ! learn_press_is_course_tag() ) {
			$name_page = str_replace( 'lp_page_', '', LP_Page_Controller::page_current() );
			$url       = get_permalink( LP_Settings::get_option( $name_page . '_page_id' . $slug_lang ) );
		}

		return $url;
	}

	/**
	 * Rewrite url with Polylang
	 *
	 * @param array $rules
	 *
	 * @return array
	 * @since 4.2.3.3
	 * @version 1.0.2
	 * @uses LP_Query::add_rewrite_rules
	 */
	public function pll_rewrite_rules( array $rules ): array {
		if ( ! is_callable( 'pll_default_language' )
			|| ! is_callable( 'pll_languages_list' ) ) {
			return $rules;
		}

		$lang_default  = pll_default_language();
		$pll_options   = $this->get_pll_options();
		$all_lang      = (array) pll_languages_list();
		$hide_default  = $pll_options['hide_default'] ?? 1;
		$force_lang    = (int) ( $pll_options['force_lang'] ?? 1 );
		$force_rewrite = $pll_options['rewrite'] ?? 1;

		// Only mode "language code in URL path" (force_lang = 1) needs prefixed rules.
		// Other modes: set from content (0), subdomain (2), domain (3) keep original rules.
		if ( 1 !== $force_lang || empty( $all_lang ) ) {
			return $rules;
		}

		$lang_prefix = '';
		if ( 0 == $force_rewrite ) {
			$lang_prefix = 'language/';
		}

		// Keep original rules: hidden default language and flush context have no lang prefix on URL.
		$rules_new = $rules;
		foreach ( $all_lang as $lang ) {
			if ( $hide_default && $lang === $lang_default ) {
				continue;
			}

			$lang_slug = $lang_prefix . $lang . '/';

			// Add language-prefixed variant for each rule.
			foreach ( $rules as $key_group => $group_rule ) {
				foreach ( $group_rule as $key => $rule ) {
					$new_key = array_key_first( $rule );
					$value   = $rule[ $new_key ];
					$new_key = '^' . $lang_slug . substr( $new_key, 1 );
					$rules_new[ $key_group ][ $key . '_' . $lang ] = [ $new_key => $value ];
				}
			}
		}

		$rules = $rules_new;

		return apply_filters( 'learn-press/polylang-rewrite-url', $rules );
	}

	/**
	 * Add rewrite rules for profile page.
	 *
	 * @param $rules
	 * @param $lang_slug
	 * @param $lang_get_option
	 * @param $lang
	 *
	 * @return void
	 */
	public function add_rewrite_rules_profile( &$rules, $lang_slug, $lang_get_option, $lang ) {
		$profile_page_id_lang = LP_Settings::get_option( 'profile_page_id' . $lang_get_option, false );
		if ( $profile_page_id_lang ) {
			// Rule view profile of user (self or another)
			$page_profile_slug                   = get_post_field( 'post_name', $profile_page_id_lang );
			$rules['profile'][ 'user_' . $lang ] = [
				"^{$lang_slug}{$page_profile_slug}/([^/]*)/?$" =>
					"index.php?page_id={$profile_page_id_lang}&user=" . '$matches[1]',
			];

			// Rule view profile of user (self or another) with tab
			$tabs = LP_Profile::get_tabs_arr();
			if ( $tabs ) {
				/**
				 * @var LP_Profile_Tab $args
				 */
				foreach ( $tabs as $tab_key => $args ) {
					$tab_slug                                   = $args['slug'] ?? $tab_key;
					$rules['profile'][ $tab_key . '_' . $lang ] = [
						"^{$lang_slug}{$page_profile_slug}/([^/]*)/({$tab_slug})/?([0-9]*)/?$" =>
							'index.php?page_id=' . $profile_page_id_lang . '&user=$matches[1]&view=$matches[2]&view_id=$matches[3]',
					];

					if ( ! empty( $args['sections'] ) ) {
						foreach ( $args['sections'] as $section_key => $section ) {
							$section_slug                                   = $section['slug'] ?? $section_key;
							$rules['profile'][ $section_key . '_' . $lang ] = [
								"^{$lang_slug}{$page_profile_slug}/([^/]*)/({$tab_slug})/({$section_slug})/?([0-9]*)?$" =>
									'index.php?page_id=' . $profile_page_id_lang . '&user=$matches[1]&view=$matches[2]&section=$matches[3]&view_id=$matches[4]',
							];
						}
					}
				}
			}
		}

		//apply_filters( 'learn-press/rewrite-rules/profile', $rules['profile'], $profile_id );
	}

	/**
	 * Get polylang settings
	 *
	 * @return array
	 * @version 1.0.1
	 * @since 4.2.3.3
	 */
	public function get_pll_options(): array {
		// Not use PLL()->options because it is incorrect.
		return maybe_unserialize( get_option( 'polylang' ) );
	}
}
