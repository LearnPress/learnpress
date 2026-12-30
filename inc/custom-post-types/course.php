<?php
/**
 * Class LP_Course_Post_Type
 *
 * @author  ThimPress
 * @package LearnPress/Classes
 * @version 3.0.3
 */

use LearnPress\Databases\PostDB;
use LearnPress\Filters\CoursePostFilter;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CoursePostModel;
use LearnPress\Models\WPTables\CoursesTable;

defined( 'ABSPATH' ) || exit();

if ( ! class_exists( 'LP_Course_Post_Type' ) ) {

	/**
	 * Class LP_Course_Post_Type
	 */
	final class LP_Course_Post_Type extends LP_Abstract_Post_Type {
		/**
		 * @var null
		 */
		protected static $_instance = null;
		protected $_post_type       = LP_COURSE_CPT;
		protected $_screen_list     = 'edit-' . LP_COURSE_CPT;

		/**
		 * Constructor
		 */
		public function __construct() {
			parent::__construct();

			add_action( 'init', array( $this, 'register_taxonomy' ) );
			add_action( 'posts_pre_query', array( $this, 'posts_pre_query' ), 999, 2 );
			add_action( 'transition_post_status', array( $this, 'sync_status_without_save_post' ), 10, 3 );
		}

		/**
		 * Register course post type.
		 */
		public function args_register_post_type(): array {
			// Support Quick Edit multiple courses change author
			add_post_type_support( LP_COURSE_CPT, 'author' );

			$labels           = array(
				'name'               => _x( 'Courses', 'Post Type General Name', 'learnpress' ),
				'singular_name'      => _x( 'Course', 'Post Type Singular Name', 'learnpress' ),
				'menu_name'          => __( 'Courses', 'learnpress' ),
				'parent_item_colon'  => __( 'Parent Item:', 'learnpress' ),
				'all_items'          => __( 'Courses', 'learnpress' ),
				'view_item'          => __( 'View Course', 'learnpress' ),
				'add_new_item'       => __( 'Add a New Course', 'learnpress' ),
				'add_new'            => __( 'Add New', 'learnpress' ),
				'edit_item'          => __( 'Edit Course', 'learnpress' ),
				'update_item'        => __( 'Update Course', 'learnpress' ),
				'search_items'       => __( 'Search Courses', 'learnpress' ),
				'not_found'          => sprintf(
					__( 'You have not had any courses yet. Click <a href="%s">Add new</a> to start', 'learnpress' ),
					admin_url( 'post-new.php?post_type=lp_course' )
				),
				'not_found_in_trash' => __( 'There was no course found in the trash', 'learnpress' ),
			);
			$course_base      = LP_Settings::get_option( 'course_base', 'courses' );
			$course_permalink = empty( $course_base ) ? 'courses' : $course_base;

			// Set to $has_archive return link to courses page, is_archive will check is true
			$courses_page_id = learn_press_get_page_id( 'courses' );
			$has_archive     = $courses_page_id ? urldecode( get_page_uri( $courses_page_id ) ) : 'courses';

			$args = array(
				'labels'             => $labels,
				'public'             => true,
				'query_var'          => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'has_archive'        => $has_archive,
				'capability_type'    => $this->_post_type,
				'map_meta_cap'       => true,
				'show_in_menu'       => 'learn_press',
				'show_in_admin_bar'  => true,
				'show_in_nav_menus'  => true,
				'show_in_rest'       => true,
				'taxonomies'         => array( 'course_category', 'course_tag' ),
				'supports'           => array( 'title', 'editor', 'thumbnail', 'revisions', 'comments', 'excerpt' ),
				'hierarchical'       => false,
				'rewrite'            => ! empty( $course_permalink ) ? array(
					'slug'       => untrailingslashit( $course_permalink ),
					'with_front' => false,
				) : false,
			);

			return $args;
		}

		/**
		 * Register course taxonomy.
		 */
		public function register_taxonomy() {
			$category_base = LP_Settings::get_option( 'course_category_base' );
			register_taxonomy(
				'course_category',
				array( LP_COURSE_CPT ),
				array(
					'label'             => __( 'Course Categories', 'learnpress' ),
					'labels'            => array(
						'name'          => __( 'Course Categories', 'learnpress' ),
						'menu_name'     => __( 'Course Category', 'learnpress' ),
						'singular_name' => __( 'Category', 'learnpress' ),
						'add_new_item'  => __( 'Add A New Course Category', 'learnpress' ),
						'all_items'     => __( 'All Categories', 'learnpress' ),
					),
					'query_var'         => true,
					'public'            => true,
					'hierarchical'      => true,
					'show_ui'           => true,
					'show_in_menu'      => 'learn_press',
					'show_admin_column' => true,
					'show_in_admin_bar' => true,
					'show_in_nav_menus' => true,
					'show_in_rest'      => true,
					'rewrite'           => array(
						'slug'         => empty( $category_base ) ? 'course-category' : $category_base,
						'hierarchical' => true,
						'with_front'   => false,
					),
				)
			);

			$tag_base = LP_Settings::get_option( 'course_tag_base' );
			register_taxonomy(
				'course_tag',
				array( LP_COURSE_CPT ),
				array(
					'labels'                => array(
						'name'                       => __( 'Course Tags', 'learnpress' ),
						'singular_name'              => __( 'Tag', 'learnpress' ),
						'search_items'               => __( 'Search Course Tags', 'learnpress' ),
						'popular_items'              => __( 'Popular Course Tags', 'learnpress' ),
						'all_items'                  => __( 'All Course Tags', 'learnpress' ),
						'parent_item'                => null,
						'parent_item_colon'          => null,
						'edit_item'                  => __( 'Edit Course Tag', 'learnpress' ),
						'update_item'                => __( 'Update Course Tag', 'learnpress' ),
						'add_new_item'               => __( 'Add A New Course Tag', 'learnpress' ),
						'new_item_name'              => __( 'New Course Tag Name', 'learnpress' ),
						'separate_items_with_commas' => __( 'Separate tags with commas', 'learnpress' ),
						'add_or_remove_items'        => __( 'Add or remove tags', 'learnpress' ),
						'choose_from_most_used'      => __( 'Choose from the most used tags', 'learnpress' ),
						'menu_name'                  => __( 'Course Tags', 'learnpress' ),
					),
					'public'                => true,
					'hierarchical'          => false,
					'show_ui'               => true,
					'show_in_menu'          => 'learn_press',
					'update_count_callback' => '_update_post_term_count',
					'query_var'             => true,
					'show_in_rest'          => true,
					'rewrite'               => array(
						'slug'       => empty( $tag_base ) ? 'course-tag' : $tag_base,
						'with_front' => false,
					),
				)
			);
		}

		/**
		 * Declare class name of table list courses.
		 *
		 * @param string $class_name
		 * @param array  $args
		 *
		 * @return string
		 * @since 4.2.9.5
		 */
		public function wp_list_table_class_name( $class_name, $args ) {
			if ( $this->check_class_name_handle_table( $args['screen'] ) ) {
				$class_name = CoursesTable::class;
			}

			return $class_name;
		}

		/**
		 * Delete course sections before delete course.
		 *
		 * @param int $post_id
		 *
		 * @throws Exception
		 * @since modify 4.0.9
		 * @since 3.0.0
		 * @editor tungnx
		 */
		public function before_delete( int $post_id ) {
			// Delete course from table learnpress_courses
			$courseModel = CourseModel::find( $post_id, true );
			if ( $courseModel ) {
				$courseModel->delete();
			}

			$course = learn_press_get_course( $post_id );
			if ( ! $course ) {
				return;
			}
			$course->delete_relate_data_when_delete_course();
		}

		/**
		 * Query lp courses in admin via Post DB
		 *
		 * @param array    $posts
		 * @param WP_Query $wp_query
		 *
		 * @return array
		 * @since 4.4.8
		 * @version 1.0.3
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
				if ( ! $curren_screen || $curren_screen->id !== 'edit-' . LP_COURSE_CPT ) {
					return $posts;
				}

				$post_type = $wp_query->get( 'post_type' );

				if ( empty( $post_type ) || $post_type !== LP_COURSE_CPT ) {
					return $posts;
				}

				$post_db = PostDB::getInstance();
				$filter  = $this->init_list_posts_filter( $wp_query, new CoursePostFilter() );

				$order_by = array();

				// Join price when sorting by price
				if ( $wp_query->get( 'orderby' ) === 'price' ) {
					$filter->join[] = "LEFT JOIN {$post_db->wpdb->postmeta} pm_price
						ON pm_price.post_id = p.ID
						AND pm_price.meta_key = '_lp_price'";
					// Course can have duplicate meta rows.
					$filter->group_by  = 'p.ID';
					$order_by['price'] = 'CAST(pm_price.meta_value AS DECIMAL(19,4))';
				}

				$posts = $this->query_list_posts( $wp_query, $filter, $order_by );
			} catch ( Throwable $e ) {
				LP_Debug::error_log( $e );
			}

			return $posts;
		}

		/**
		 * Save course post
		 *
		 * @param int $post_id
		 * @param WP_Post|null $post
		 * @param bool $is_update
		 *
		 * @since 4.2.6.9
		 * @version 1.0.4
		 */
		public function save_post( int $post_id, ?WP_Post $post = null, bool $is_update = false ) {
			try {
				$wp_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				// Save to table learnpress_courses
				if ( empty( $post ) ) {
					$post = get_post( $post_id );
				}

				$courseModel = CourseModel::find( $post_id, true );
				if ( ! $courseModel ) {
					$courseModel = new CourseModel( $post );
				}

				// Get all metadata of post
				$all_metadata           = $courseModel->get_post_model()->get_all_metadata();
				$courseModel->meta_data = $all_metadata;

				// Merge object post and courseModel
				$new_obj     = (array) $post;
				$old_obj     = (array) $courseModel;
				$old_now     = array_merge( $old_obj, $new_obj );
				$courseModel = new CourseModel( $old_now );

				// Save option single course
				include_once LP_PLUGIN_PATH . 'inc/admin/class-lp-admin.php';
				$lp_meta_box_course = new LP_Meta_Box_Course();
				$ground_fields      = $lp_meta_box_course->metabox( $courseModel->ID );
				// Save meta fields
				foreach ( $ground_fields as $tab_key => $fields ) {
					if ( ! isset( $fields['content'] ) ) {
						continue;
					}
					// Tab not rendered (AdminEditSettingTemplate), saving it would erase its values.
					if ( 'author' === $tab_key && ! is_super_admin() ) {
						continue;
					}
					foreach ( $fields['content'] as $meta_key => $option ) {
						$option->id = $meta_key;
						if ( ! $option instanceof LP_Meta_Box_Field ) {
							continue;
						}

						if ( isset( $_POST[ $meta_key ] ) && ! empty( $wp_screen ) && LP_COURSE_CPT === $wp_screen->id ) {
							$value_saved = $option->save( $courseModel->ID );
							if ( ! empty( $value_saved ) ) {
								$courseModel->meta_data->{$meta_key} = $value_saved;
							} else {
								$courseModel->meta_data->{$meta_key} = get_post_meta( $courseModel->ID, $meta_key, true );
							}
						} elseif ( ! $is_update ) {
							if ( isset( $courseModel->meta_data->{$meta_key} ) ) {
								continue;
							}
							$courseModel->meta_data->{$meta_key} = $option->default ?? '';
						} elseif ( ! empty( $wp_screen ) && LP_COURSE_CPT === $wp_screen->id ) {
							$value_saved                         = $option->save( $courseModel->ID );
							$courseModel->meta_data->{$meta_key} = $value_saved;
						}
					}
				}

				// Change author, only for user can edit others courses (same as WP core).
				$post_type_object  = get_post_type_object( LP_COURSE_CPT );
				$can_change_author = $post_type_object
					&& current_user_can( $post_type_object->cap->edit_others_posts );
				if ( $can_change_author ) {
					$bulk_edit          = LP_Request::get_param( 'bulk_edit', false );
					$post_author_single = LP_Request::get_param( '_post_author', 0, 'int' );
					$post_author_quick  = LP_Request::get_param( 'post_author', 0, 'int', 'post' );
					$screen_quick       = LP_Request::get_param( 'screen', '', 'key', 'post' );

					if ( ! empty( $bulk_edit ) ) {
						// For case bulk edit multiple courses change author
						$post_author = LP_Request::get_param( 'post_author', 0, 'int' );
						// -1 is for no change author, 0 when form not send author (WP large user count).
						if ( $post_author > 0 ) {
							$courseModel->post_author = $post_author;
						}
					} elseif ( ! empty( $post_author_single ) ) {
						// Not use key 'post_author' on single edit course, it special key of WP, Gutenberg save will not submit this key.
						$courseModel->post_author = $post_author_single;
						/**
						 * Save author to post table
						 * Not use PostModel::save() or CoursePostModel::save() here
						 * because it calls wp_update_post(), has hook 'save_post', it will cause infinite loop
						 */
						$lp_db                     = LP_Database::getInstance();
						$filter_update             = new LP_Post_Type_Filter();
						$filter_update->collection = $lp_db->tb_posts;
						$filter_update->set[]      = $lp_db->wpdb->prepare( 'post_author = %d', $courseModel->post_author );
						$filter_update->where[]    = $lp_db->wpdb->prepare( 'AND ID = %d', $courseModel->ID );
						$lp_db->update_execute( $filter_update );
						clean_post_cache( $post->ID );
					} elseif ( ! empty( $post_author_quick ) && $screen_quick === 'edit-' . LP_COURSE_CPT ) {
						// For case quick edit change author.
						$courseModel->post_author = $post_author_quick;
					}
				}

				$this->save_price( $courseModel );
				$courseModel->save();
				// End save to table learnpress_courses

				// Save extra info course
				// Save in background.
				$bg = LP_Background_Single_Course::instance();
				$bg->data(
					array(
						'handle_name' => 'save_post',
						'course_id'   => $post_id,
						'data'        => $_POST ?? [],
					)
				)->dispatch();
			} catch ( Throwable $e ) {
				LP_Debug::error_log( $e );
			}
		}

		/**
		 * Course changes status when save_post() is not called: sync status to table learnpress_courses.
		 * Ex: WP-Cron publishes scheduled course, it runs without user so check_post() fails.
		 *
		 * @param string $new_status
		 * @param string $old_status
		 * @param WP_Post $post
		 *
		 * @return void
		 * @since 4.5.3
		 * @version 1.0.0
		 */
		public function sync_status_without_save_post( $new_status, $old_status, $post ) {
			if ( LP_COURSE_CPT !== $post->post_type
				|| $new_status === $old_status
				|| in_array( $old_status, array( 'new', 'auto-draft' ), true )
				|| $this->check_post( $post->ID ) ) {
				return;
			}

			try {
				$courseModel = CourseModel::find( $post->ID );
				if ( ! $courseModel instanceof CourseModel ) {
					return;
				}

				$courseModel->post_status = $new_status;
				$courseModel->save( true );
				LP_Background_Single_Course::clean_cache_courses();
			} catch ( Throwable $e ) {
				LP_Debug::error_log( $e );
			}
		}

		/**
		 * Save price course
		 *
		 * @return void
		 * @throws Exception
		 */
		protected function save_price( CourseModel &$courseObj ) {
			$coursePost = new CoursePostModel( $courseObj );

			$regular_price = $courseObj->get_regular_price();
			$sale_price    = $courseObj->get_sale_price();
			if ( (float) $regular_price < 0 ) {
				$courseObj->meta_data->{CoursePostModel::META_KEY_REGULAR_PRICE} = '';
				$regular_price = $courseObj->get_regular_price();
			}

			if ( $sale_price !== '' && (float) $sale_price > (float) $regular_price ) {
				$courseObj->meta_data->{CoursePostModel::META_KEY_SALE_PRICE} = '';
				$sale_price = $courseObj->get_sale_price();
			}

			// Save sale regular price and sale price to table postmeta
			$coursePost->save_meta_value_by_key( CoursePostModel::META_KEY_REGULAR_PRICE, $regular_price );
			$coursePost->save_meta_value_by_key( CoursePostModel::META_KEY_SALE_PRICE, $sale_price );

			$has_sale = $courseObj->has_sale_price();
			if ( $has_sale ) {
				$courseObj->is_sale = 1;
				$coursePost->save_meta_value_by_key( CoursePostModel::META_KEY_IS_SALE, 1 );
			} else {
				$courseObj->is_sale = 0;
				delete_post_meta( $courseObj->get_id(), CoursePostModel::META_KEY_IS_SALE );
			}

			// Set price to sort on lists.
			$courseObj->price_to_sort = $courseObj->get_price();
			$coursePost->save_meta_value_by_key( CoursePostModel::META_KEY_PRICE, $courseObj->price_to_sort );
		}

		/**
		 * Instance LP_Course_Post_Type.
		 *
		 * @return LP_Course_Post_Type|null
		 */
		public static function instance() {
			if ( ! self::$_instance ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}
	}

	$course_post_type = LP_Course_Post_Type::instance();
}
