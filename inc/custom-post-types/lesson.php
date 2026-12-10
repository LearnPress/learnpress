<?php
/**
 * Class LP_Lesson_Post_Type
 *
 * @author  ThimPress
 * @package LearnPress/Classes
 * @version 3.0.0
 */

/**
 * Prevent loading this file directly
 */

use LearnPress\Databases\PostDB;
use LearnPress\Filters\LessonPostFilter;
use LearnPress\Filters\PostFilter;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\CourseSectionItemModel;
use LearnPress\Models\LessonPostModel;
use LearnPress\Models\WPTables\LessonsTable;

defined( 'ABSPATH' ) || exit();

if ( ! class_exists( 'LP_Lesson_Post_Type' ) ) {

	/**
	 * Class LP_Lesson_Post_Type
	 */
	final class LP_Lesson_Post_Type extends LP_Abstract_Post_Type {
		/**
		 * @var null
		 */
		protected static $_instance = null;

		/**
		 * @var string
		 */
		protected $_post_type = LP_LESSON_CPT;

		/**
		 * @var string
		 */
		protected $_screen_list = 'edit-' . LP_LESSON_CPT;

		/**
		 * LP_Lesson_Post_Type constructor.
		 *
		 * @param $post_type
		 */
		public function __construct() {

			// $this->add_map_method( 'before_delete', 'before_delete_lesson' );
			// hide View Lesson link if not assigned to course

			add_filter( 'views_edit-' . LP_LESSON_CPT, array( $this, 'views_pages' ), 10 );
			add_filter( 'posts_pre_query', array( $this, 'posts_pre_query' ), 999, 2 );

			parent::__construct();
		}

		/**
		 * Handle when save post.
		 *
		 * @param int $post_id
		 * @param WP_Post|null $post
		 * @param bool $is_update
		 *
		 * @return void
		 * @throws Exception
		 * @version 1.0.1
		 * @since 4.2.7.6
		 */
		public function save_post( int $post_id, ?WP_Post $post = null, bool $is_update = false ) {
			// Clear cache
			$lpCache = new LP_Cache();
			$lpCache->clear( "lessonPostModel/find/{$post_id}" );
			$lpCache->clear( "lessonModel/find/{$post_id}" );

			// Find courses have this lesson
			$obj_course_ids = CourseSectionItemModel::get_courses_from_item_id( $post_id, LP_LESSON_CPT );
			if ( ! empty( $obj_course_ids ) ) {
				foreach ( $obj_course_ids as $obj_course_id ) {
					$course_id       = $obj_course_id->section_course_id;
					$coursePostModel = CoursePostModel::find( $course_id, true );
					if ( $coursePostModel ) {
						$coursePostModel->save();
					}
				}
			}
		}

		/**
		 * Declare class name of table list lessons.
		 *
		 * @param string $class_name
		 * @param array  $args
		 *
		 * @return string
		 * @since 4.2.9.5
		 */
		public function wp_list_table_class_name( $class_name, $args ) {
			if ( $this->check_class_name_handle_table( $args['screen'] ) ) {
				$class_name = LessonsTable::class;
			}

			return $class_name;
		}

		/**
		 * Query lp lessons in admin via Post DB
		 *
		 * @param array    $posts
		 * @param WP_Query $wp_query
		 *
		 * @return array
		 * @since 4.4.8
		 * @version 1.0.1
		 */
		public function posts_pre_query( $posts, $wp_query ) {
			try {
				// Only replace main query, not other queries (get_posts...) on this screen.
				if ( ! is_admin() || ! $wp_query->is_main_query() ) {
					return $posts;
				}

				// Check screen
				if ( ! function_exists( 'get_current_screen' ) ) {
					return $posts;
				}

				$curren_screen = get_current_screen();
				if ( ! $curren_screen || $curren_screen->id !== 'edit-' . LP_LESSON_CPT ) {
					return $posts;
				}

				$post_type = $wp_query->get( 'post_type' );
				if ( empty( $post_type ) || $post_type !== LP_LESSON_CPT ) {
					return $posts;
				}

				$post_db   = PostDB::getInstance();
				$filter    = $this->init_list_posts_filter( $wp_query, new LessonPostFilter() );
				$preview   = LP_Request::get_param( 'preview', '', 'key' );
				$course_id = LP_Request::get_param( 'course', 0, 'int' );
				$order_by  = array();

				// Find lesson assign by course_id
				if ( ! empty( $course_id ) ) {
					$filter->where[] = $post_db->wpdb->prepare(
						"AND EXISTS (
							SELECT 1 FROM {$post_db->tb_lp_section_items} si_course
							INNER JOIN {$post_db->tb_lp_sections} s_course ON s_course.section_id = si_course.section_id
							WHERE si_course.item_id = p.ID AND s_course.section_course_id = %d
						)",
						$course_id
					);
				}

				// Join sections/courses when sorting by course-name
				if ( $wp_query->get( 'orderby' ) === 'course-name' ) {
					$filter->join[]          = "LEFT JOIN {$post_db->tb_lp_section_items} si ON p.ID = si.item_id";
					$filter->join[]          = "LEFT JOIN {$post_db->tb_lp_sections} s ON s.section_id = si.section_id";
					$filter->join[]          = "LEFT JOIN {$post_db->wpdb->posts} c ON c.ID = s.section_course_id";
					$filter->group_by        = 'p.ID';
					$order_by['course-name'] = 'c.post_title';
				}

				// Filter unassigned
				if ( 'yes' === LP_Request::get_param( 'unassigned', '', 'key' ) ) {
					$filter->where[] = "AND p.ID NOT IN(
						SELECT si.item_id
						FROM {$post_db->wpdb->learnpress_section_items} si
					)";
				}

				// Filter preview.
				// Non-preview lessons include those that do not have `_lp_preview` meta key.
				if ( $preview ) {
					$filter_preview                      = new LessonPostFilter();
					$filter_preview->limit               = -1;
					$filter_preview->only_fields         = [ PostFilter::COL_ID ];
					$filter_preview->join[]              = "INNER JOIN {$post_db->wpdb->postmeta} pm ON p.ID = pm.post_id";
					$filter_preview->where[]             = $post_db->wpdb->prepare(
						'AND pm.meta_key = %s AND pm.meta_value = %s',
						'_lp_preview',
						'yes'
					);
					$filter_preview->return_string_query = true;

					$preview_rows = $post_db->get_posts( $filter_preview );

					$in              = 'no' === $preview ? 'NOT' : '';
					$filter->where[] = "AND p.ID {$in} IN({$preview_rows})";
				}

				$posts = $this->query_list_posts( $wp_query, $filter, $order_by );
			} catch ( Throwable $e ) {
				LP_Debug::error_log( $e );
			}

			return $posts;
		}

		/**
		 * Add filters to lesson view.
		 *
		 * @param array $views
		 *
		 * @return array
		 * @throws Exception
		 * @since 3.0.0
		 * @editor tungnx
		 * @version 1.0.2
		 */
		public function views_pages( array $views ): array {
			$count_unassigned_lesson = LP_Course_DB::getInstance()->get_total_item_unassigned( LP_LESSON_CPT );

			if ( $count_unassigned_lesson > 0 ) {
				$views['unassigned'] = sprintf(
					'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
					admin_url( 'edit.php?post_type=' . LP_LESSON_CPT . '&unassigned=yes' ),
					isset( $_GET['unassigned'] ) ? 'current' : '',
					__( 'Unassigned', 'learnpress' ),
					$count_unassigned_lesson
				);
			}

			$total_preview_items = LP_Lesson_DB::getInstance()->get_total_preview_items();
			if ( $total_preview_items > 0 ) {
				$views['lesson-preview'] = sprintf(
					'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
					admin_url( 'edit.php?post_type=' . LP_LESSON_CPT . '&preview=yes' ),
					isset( $_GET['preview'] ) && $_GET['preview'] === 'yes' ? 'current' : '',
					__( 'Preview', 'learnpress' ),
					$total_preview_items
				);
			}

			$total_no_preview_items = LP_Lesson_DB::getInstance()->get_total_no_preview_items( $total_preview_items );
			if ( $total_no_preview_items > 0 ) {
				$views['lesson-no-preview'] = sprintf(
					'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
					admin_url( 'edit.php?post_type=' . LP_LESSON_CPT . '&preview=no' ),
					isset( $_GET['preview'] ) && $_GET['preview'] === 'no' ? 'current' : '',
					__( 'No Preview', 'learnpress' ),
					$total_no_preview_items
				);
			}

			return $views;
		}

		/**
		 * Register lesson post type.
		 */
		public function args_register_post_type(): array {
			$lessonPostModel = new LessonPostModel();

			return array(
				'labels'              => array(
					'name'               => esc_html__( 'Lessons', 'learnpress' ),
					'menu_name'          => esc_html__( 'Lessons', 'learnpress' ),
					'singular_name'      => esc_html__( 'Lesson', 'learnpress' ),
					'add_new_item'       => esc_html__( 'Add A New Lesson', 'learnpress' ),
					'all_items'          => esc_html__( 'Lessons', 'learnpress' ),
					'view_item'          => esc_html__( 'View Lesson', 'learnpress' ),
					'add_new'            => esc_html__( 'Add New', 'learnpress' ),
					'edit_item'          => esc_html__( 'Edit Lesson', 'learnpress' ),
					'update_item'        => esc_html__( 'Update Lesson', 'learnpress' ),
					'search_items'       => esc_html__( 'Search Lessons', 'learnpress' ),
					'not_found'          => esc_html__( 'No lesson found', 'learnpress' ),
					'not_found_in_trash' => esc_html__( 'There was no lesson found in the trash', 'learnpress' ),
				),
				/**
				 * Set false to hide from:
				 * - Frontend: single URLs, archive pages, search results, author archives
				 * - Feeds: RSS/Atom feeds
				 * - Sitemaps: WordPress default and SEO plugin sitemaps
				 * - Nav menus: cannot add to Appearance > Menus
				 * Still visible in admin because show_ui and show_in_menu are true.
				 */
				'public'              => true,
				/**
				 * Allow frontend URL queries (e.g., example.com/lesson/slug) even when public is false.
				 * LearnPress uses this for course item URLs, but has additional 404 protection logic.
				 */
				'publicly_queryable'  => true,
				'query_var'           => true,
				'taxonomies'          => array( 'lesson_tag' ),
				'show_ui'             => true,
				'has_archive'         => false,
				'capability_type'     => LP_LESSON_CPT,
				'map_meta_cap'        => true,
				'show_in_menu'        => 'learn_press',
				'show_in_admin_bar'   => true,
				'show_in_nav_menus'   => true,
				'show_in_rest'        => $lessonPostModel->check_capabilities_create(),
				'supports'            => array(
					'title',
					'editor',
					'revisions',
					'comments',
				),
				'hierarchical'        => false, // Lessons have no parent-child hierarchy.
				'rewrite'             => array(
					'slug'         => 'lessons',
					'hierarchical' => true,
					'with_front'   => false,
				),
				'exclude_from_search' => true,
			);
		}

		/**
		 * Remove lesson form course items.
		 *
		 * @param int $post_id
		 *
		 * @since 3.0.0
		 */
		/*public function before_delete( int $post_id = 0 ) {
			$curd = new LP_Lesson_CURD();
			$curd->delete( $post_id );
		}*/

		/**
		 * Lesson assigned view.
		 *
		 * @since 3.0.0
		 */
		public function lesson_assigned() {
			learn_press_admin_view( 'meta-boxes/course/assigned.php' );
		}

		public function meta_boxes() {
			return array(
				'lesson_assigned' => array(
					'title'    => esc_html__( 'Assigned', 'learnpress' ),
					'callback' => array( $this, 'lesson_assigned' ),
					'context'  => 'side',
					'priority' => 'high',
				),
			);
		}

		/**
		 * @return LP_Lesson_Post_Type|null
		 */
		public static function instance() {
			if ( ! self::$_instance ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}
	}

	$lesson_post_type = LP_Lesson_Post_Type::instance();
}
