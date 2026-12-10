<?php

/**
 * Class LP_Abstract_Post_Type
 *
 * @author  ThimPress
 * @package LearnPress/Classes
 * @version 1.0
 */

use LearnPress\Cache\LPSettingsCache;
use LearnPress\Databases\PostDB;
use LearnPress\Filters\PostFilter;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CourseSectionItemModel;
use LearnPress\Models\UserModel;
use LearnPress\TemplateHooks\UserTemplate;

defined( 'ABSPATH' ) || exit();

abstract class LP_Abstract_Post_Type {
	/**
	 * Type of post
	 *
	 * @var string
	 */
	protected $_post_type = '';

	/**
	 * Screen list post type
	 * Ex: edit-{post_type}
	 *
	 * @var string
	 */
	protected $_screen_list = '';

	/**
	 * Metaboxes registered
	 *
	 * @var array
	 */
	protected $_meta_boxes = array();

	/**
	 * @var null
	 */
	protected $_current_meta_box = null;

	/**
	 * Columns display on list table
	 *
	 * @var array
	 */
	protected $_columns = array();

	/**
	 * Sortable columns
	 *
	 * @var array
	 */
	protected $_sortable_columns = array();

	/**
	 * Map default method to a new method
	 *
	 * @var array
	 */
	// protected $_map_methods = array();

	/**
	 * @var array
	 */
	protected $_default_metas = array();

	/**
	 * @var array
	 */
	protected $_remove_features = array();

	/**
	 * Constructor
	 *
	 * @param string
	 * @param mixed
	 */
	public function __construct( $post_type = '', $args = '' ) {

		if ( ! empty( $post_type ) ) {
			$this->_post_type = $post_type;
		}

		$this->_do_register();

		add_filter( 'wp_list_table_class_name', [ $this, 'wp_list_table_class_name' ], 10, 2 );
		add_action( 'save_post', array( $this, '_do_save_post' ), - 1, 3 );
		add_action( 'wp_after_insert_post', [ $this, 'wp_after_insert_post' ], - 1, 3 );
		add_action( 'before_delete_post', array( $this, '_before_delete_post' ) );
		add_action( 'deleted_post', array( $this, '_deleted_post' ) );
		add_action( 'wp_trash_post', array( $this, '_before_trash_post' ) );
		add_action( 'trashed_post', array( $this, '_trashed_post' ) );

		//add_filter( 'manage_posts_columns', array( $this, '_manage_columns_head_title' ), 11, 2 );
		//add_action( 'manage_posts_custom_column', array( $this, '_manage_column_value' ), 11, 2 );
		add_filter( 'manage_edit-' . $this->_post_type . '_sortable_columns', array( $this, 'sortable_columns' ) );
		add_filter( 'manage_' . $this->_post_type . '_posts_columns', array( $this, 'columns_head' ) );
		add_filter( 'manage_' . $this->_post_type . '_posts_custom_column', array( $this, 'columns_content' ), 10, 2 );

		add_filter( 'posts_fields', array( $this, '_posts_fields' ) );
		add_filter( 'posts_join_paged', array( $this, '_posts_join_paged' ) );
		add_filter( 'posts_where_paged', array( $this, '_posts_where_paged' ) );
		add_filter( 'posts_orderby', array( $this, '_posts_orderby' ) );

		// Show actions link on list post admin.
		add_filter( 'post_row_actions', array( $this, '_post_row_actions' ), 10, 2 );

		// New metabox: Nhamdv
		add_action( 'add_meta_boxes', array( $this, 'render_meta_box' ), 0 );

		// After update h5p and withdraw will remove it.
		add_action( 'load-post.php', array( $this, 'add_meta_boxes' ), 0 );
		add_action( 'load-post-new.php', array( $this, 'add_meta_boxes' ), 0 );
		// End

		// Comment by tungnx
		// add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
		// add_action( 'admin_enqueue_scripts', array( $this, 'admin_styles' ) );

		// Comment by tungnx
		// add_action( 'admin_footer-post.php', array( $this, 'print_js_template' ) );
		// add_action( 'admin_footer-post-new.php', array( $this, 'print_js_template' ) );

		// Comment by tungnx - not use
		// add_action( 'pre_get_posts', array( $this, 'update_default_meta' ) );
		add_action( 'admin_footer', array( $this, 'admin_footer_scripts' ) );

		// Remove wp-auth-check and heartbeat script on post type of LearnPress
		add_action(
			'admin_enqueue_scripts',
			function ( $page ) {
				if ( $page !== 'post.php' && $page !== 'post-new.php' ) {
					return;
				}

				if ( get_post_type() !== $this->_post_type ) {
					return;
				}

				// autosave depends on heartbeat, so dequeue it before WP resolves dependencies.
				wp_dequeue_script( 'autosave' );
				wp_deregister_script( 'wp-auth-check' );
				wp_deregister_script( 'heartbeat' );
			},
			1
		);
	}

	/**
	 * This function is invoked along with 'init' action to register
	 * new post type with WP.
	 *
	 * @editor tungnx
	 * @since modify 4.1.0
	 */
	public function _do_register() {
		$args = $this->args_register_post_type();

		/*
		 * Todo: This is function old, still has on some addons, so need replace "register" function to args_register_post_type
		 * When replace all will delete this function - long ago will delete, for some user didn't updated new addon version fix
		 */
		if ( method_exists( $this, 'register' ) ) {
			$args = $this->register();
		}

		if ( $args ) {
			register_post_type( $this->_post_type, $args );

			// Todo: tungnx review this code.
			//flush_rewrite_rules();
		}
	}

	/**
	 * Args to register custom post type.
	 *
	 * @return array
	 */
	public function args_register_post_type(): array {
		return array();
	}

	/**
	 * Check screen list post type
	 *
	 * @param WP_Screen|null $screen
	 *
	 * @return bool
	 */
	public function check_class_name_handle_table( $screen ): bool {
		if ( $screen instanceof WP_Screen
			&& $screen->id === $this->_screen_list ) {
			return true;
		}

		return false;
	}

	/**
	 * Declare class name of table
	 *
	 * @param $class_name
	 * @param $args
	 *
	 * @return mixed
	 */
	public function wp_list_table_class_name( $class_name, $args ) {
		return $class_name;
	}

	/**
	 * Hook save post of WP
	 *
	 * In child-class use function save()
	 *
	 * @param int $post_id
	 * @param WP_Post|null|mixed $post
	 * @param bool $is_update
	 *
	 * @editor tungnx
	 * @since modify 4.0.9
	 * @version 4.0.3
	 */
	final public function _do_save_post( int $post_id = 0, ?WP_Post $post = null, bool $is_update = false ) {
		// Maybe remove
		$this->maybe_remove_assigned( $post );

		if ( ! $this->check_post( $post_id ) ) {
			return;
		}

		$this->save( $post_id, $post );
		$this->save_post( $post_id, $post, $is_update );
	}

	/**
	 * Function for child class handle when post has just saved
	 *
	 * @editor tungnx
	 * @docs Class post type extend need override this function if want to handle when save
	 */
	public function save( int $post_id, WP_Post $post ) {
		// Implement from child
	}

	/**
	 * Function for child class handle when post has just saved
	 * This function provides the argument `$update` to determine whether a post is updated or new.
	 * Replace for function save only has two args
	 *
	 * @param int $post_id
	 * @param WP_Post|null $post
	 * @param bool $is_update
	 *
	 * @since 4.2.6.9
	 * @version 1.0.1
	 */
	public function save_post( int $post_id, ?WP_Post $post = null, bool $is_update = false ) {
		// Implement from child
	}

	/**
	 * Callback hook 'wp_after_insert_post'
	 *
	 * @param $post_id
	 * @param $post
	 * @param $update
	 *
	 * @return void
	 * @since 4.2.6.9
	 * @version 1.0.1
	 */
	final public function wp_after_insert_post( $post_id, $post, $update ) {
		if ( ! $this->check_post( $post_id ) ) {
			return;
		}

		$this->after_insert_post( $post_id, $post, $update );
	}

	/**
	 * Function for child class handle when post has just saved
	 *
	 * @param int $post_id
	 * @param WP_Post|null $post
	 * @param bool $update
	 */
	public function after_insert_post( int $post_id, ?WP_Post $post = null, bool $update = false ) {
		// Implement from child
	}

	/**
	 * Hook before delete post
	 * Only on receiver 1 param $post_id, can't get param $post - don't know why
	 *
	 * @param int $post_id
	 * @param WP_Post|null $post
	 *
	 * @editor tungnx
	 * @since modify 4.0.9
	 */
	final public function _before_delete_post( int $post_id, ?WP_Post $post = null ) {
		try {
			// Todo: check is pages of LP
			if ( 'page' === get_post_type( $post_id ) ) {
				// Clear cache LP settings
				$lp_settings_cache = new LPSettingsCache( true );
				$lp_settings_cache->clean_lp_settings();
			}

			if ( ! $this->check_post( $post_id ) ) {
				return;
			}

			$this->before_delete( $post_id );
		} catch ( Throwable $e ) {
			error_log( __METHOD__ . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Function for child class handle before post deleted
	 *
	 * @param int $post_id
	 *
	 * @editor tungnx
	 * @since modify 4.0.9
	 */
	public function before_delete( int $post_id ) {
		// Implement from child
	}

	/**
	 * Hook deleted post
	 *
	 * @param int $post_id
	 */
	final public function _deleted_post( int $post_id ) {
		$this->deleted_post( $post_id );
	}

	/**
	 * Function for child class handle when post has just deleted
	 *
	 * @editor tungnx
	 * @docs Class post type extend need override this function if want to handle when post deleted
	 */
	public function deleted_post( int $post_id ) {
		// Implement from child
	}

	protected $course_of_item_trashed = 0;

	/**
	 * Hook before delete post
	 *
	 * @param int $post_id
	 *
	 * @author tungnx
	 * @since 4.1.6.9
	 * @version 1.0.1
	 */
	final public function _before_trash_post( int $post_id ) {
		if ( ! $this->check_post( $post_id ) ) {
			return;
		}

		$this->before_trash_post( $post_id );
	}

	/**
	 * Before trash post
	 *
	 * @param int $post_id
	 *
	 * @return void
	 * @author tungnx
	 * @since 4.1.6.9
	 * @version 1.0.3
	 */
	public function before_trash_post( int $post_id ) {
		// Implement from child.
		// Course item trashed keep position in sections, courses refreshed by CourseItemStatusService, since 4.5.1.
	}

	/**
	 * Hook Trashed post
	 *
	 * @param int $post_id
	 *
	 * @return void
	 * @author tungnx
	 * @since 4.1.6.9
	 * @version 1.0.1
	 */
	final public function _trashed_post( int $post_id ) {
		if ( ! $this->check_post( $post_id ) ) {
			return;
		}

		$this->trashed_post( $post_id );
	}

	/**
	 * Method handle Trashed post
	 *
	 * @param int $post_id
	 *
	 * @return void
	 * @since 4.1.6.9
	 * @version 1.0.0
	 * @author tungnx
	 */
	public function trashed_post( int $post_id ) {
		// Implement from child.
		// Course item trashed keep position in sections, courses refreshed by CourseItemStatusService, since 4.3.3.
	}

	public function column_instructor( $post_id = 0 ) {
		$post    = get_post( $post_id );
		$user_id = $post->post_author;

		$user = UserModel::find( $user_id, true );
		if ( ! $user ) {
			return;
		}

		$args = array(
			'post_type' => $post->post_type,
			'author'    => $user_id,
		);

		$author_link  = esc_url_raw( add_query_arg( $args, 'edit.php' ) );
		$userTemplate = new UserTemplate();
		echo sprintf(
			'<span class="post-author">%s<a href="%s">%s</a></span>',
			$userTemplate->html_avatar(
				$user,
				[
					'width'  => 32,
					'height' => 32,
				]
			),
			$author_link,
			get_the_author()
		);
	}

	/**
	 * Get column author
	 *
	 * @param $post
	 *
	 * @return void
	 * @since 4.2.9.5
	 * @version 1.0.0
	 */
	public static function column_author( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$user_id   = $post->post_author;
		$userModel = UserModel::find( $user_id, true );
		if ( ! $userModel ) {
			return;
		}

		$args = array(
			'post_type' => $post->post_type,
			'author'    => $user_id,
		);

		$author_link  = esc_url_raw( add_query_arg( $args, 'edit.php' ) );
		$userTemplate = new UserTemplate();
		echo sprintf(
			'<span class="post-author">%s<a href="%s">%s</a></span>',
			$userTemplate->html_avatar(
				$userModel,
				[
					'width'  => 32,
					'height' => 32,
				]
			),
			$author_link,
			$userModel->get_display_name()
		);
	}

	public function get_post_type() {
		$post_type = get_post_type();
		if ( ! $post_type ) {
			$post_type = LP_Request::get_param( 'post_type' );
		}

		return $post_type;
	}

	public function admin_footer_scripts() {

		global $pagenow;

		if ( $this->get_post_type() !== $this->_post_type ) {
			return;
		}

		$user = learn_press_get_current_user();

		if ( ! $user->is_admin() ) {
			return;
		}

		// Comment by tungnx - not use on here, wrote on js
		/*
		if ( $pagenow === 'edit.php' ) {
			$option = sprintf( '<option value="">%s</option>', __( 'Search by user', 'learnpress' ) );
			$user   = get_user_by( 'id', LP_Request::get_int( 'author' ) );

			if ( $user ) {
				$option = sprintf( '<option value="%d" selected="selected">%s</option>', $user->ID, $user->user_login );
			}
		}*/

		// Todo: write this code on file js
		if ( $pagenow === 'post.php' ) {
			?>
			<script>
				jQuery(function ($) {
					var isAssigned = '<?php echo esc_js( $this->is_assigned() ); ?>',
						$postStatus = $('#post_status'),
						$message = $('<p class="learn-press-notice-assigned-item"></p>').html(isAssigned),
						currentStatus = $postStatus.val();

					(currentStatus === 'publish') && isAssigned && $postStatus.on('change', function () {
						if (this.value !== 'publish') {
							$message.insertBefore($('#post-status-select'));
						} else {
							$message.remove();
						}
					});

				})
			</script>
			<?php
		}
	}

	public function is_assigned() {
		global $wpdb;
		$post_type = $this->get_post_type();
		if ( learn_press_is_support_course_item_type( $post_type ) ) {
			$query = $wpdb->prepare(
				"
                SELECT s.section_course_id
                FROM {$wpdb->learnpress_section_items} si
                INNER JOIN {$wpdb->learnpress_sections} s ON s.section_id = si.section_id
                INNER JOIN {$wpdb->posts} p ON p.ID = si.item_id
                WHERE p.ID = %d
	        ",
				get_the_ID()
			);

			$course_id = $wpdb->get_var( $query );
			if ( $course_id ) {
				return __( 'This item has already been assigned to the course. It will be hidden on the frontend if it is not published.', 'learnpress' );
			}
		} elseif ( LP_QUESTION_CPT === $post_type ) {
			$query = $wpdb->prepare(
				"
		        SELECT p.ID
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->learnpress_quiz_questions} qq ON p.ID = qq.quiz_id
                WHERE qq.question_id = %d
		    ",
				get_the_ID()
			);

			$quiz_id = $wpdb->get_var( $query );
			if ( $quiz_id ) {
				return __( 'This question has already been assigned to the quiz. It will be removed from the quiz if it is not published.', 'learnpress' );
			}
		}

		return 0;
	}

	/**
	 * Maybe remove assigned item
	 *
	 * @param WP_Post $post
	 *
	 * @editor tungnx
	 */
	public function maybe_remove_assigned( $post = null ) {
		// Implement from child.
	}

	/**
	 * @deprecated v4.2.9.4
	 */
	protected function _get_quizzes_by_question( $question_id ) {
		_deprecated_function( __METHOD__, '4.2.9.4' );
		return [];

		global $wpdb;
		$query = $wpdb->prepare(
			"
	        SELECT quiz_id
            FROM {$wpdb->learnpress_quiz_questions}
            WHERE question_id = %d
	    ",
			$question_id
		);

		return $wpdb->get_col( $query );
	}

	/**
	 * @deprecated v4.2.9.4
	 */
	protected function _get_courses_by_item( $item_id ) {
		_deprecated_function( __METHOD__, '4.2.9.4' );
		return [];

		global $wpdb;
		$query = $wpdb->prepare(
			"
	        SELECT section_course_id
            FROM {$wpdb->learnpress_sections} s
            INNER JOIN {$wpdb->learnpress_section_items} si ON s.section_id = si.section_id
            WHERE si.item_id = %d
	    ",
			$item_id
		);

		return $wpdb->get_col( $query );
	}

	/**
	 * Ouput meta boxes.
	 *
	 * @param WP_Post $post
	 * @param mixed $box
	 */
	public function _do_output_meta_box( $post, $box ) {
		$callback = $this->_meta_boxes[ $box['id'] ][2];
		if ( is_array( $callback ) ) {
			if ( $callback[0] instanceof LP_Abstract_Post_Type ) {
				if ( $callback[1] != __FUNCTION__ ) {
					call_user_func_array( $callback, array( $post, $box ) );
				}
			} else {
				call_user_func_array( $callback, array( $post, $box ) );
			}
		} else {
			if ( is_callable( array( $this, $callback ) ) ) {
				call_user_func_array( array( $this, $callback ), array( $post, $box ) );
			} else {
				call_user_func_array( $callback, array( $post, $box ) );
			}
		}
	}

	/**
	 * @editor tungnx
	 * @reason not use
	 */
	/*
	private function _is_archive() {
		global $pagenow, $post_type;
		if ( ! is_admin() || ( $pagenow != 'edit.php' ) || ( $this->_post_type != LP_Request::get_string( 'post_type' ) ) ) {
			return false;
		}

		return true;
	}*/

	protected function _flush_cache() {
		// LP_Hard_Cache::flush();
		// wp_cache_flush();
	}

	public function _posts_fields( $fields ) {
		if ( ! $this->_check_post() ) {
			return $fields;
		}

		return $this->posts_fields( $fields );
	}

	public function _posts_join_paged( $join ) {
		if ( ! $this->_check_post() ) {
			return $join;
		}

		return $this->posts_join_paged( $join );
	}

	public function posts_join_paged( $join ) {
		return $join;
	}

	final public function _posts_where_paged( $where ) {
		if ( ! $this->_check_post() ) {
			return $where;
		}

		return $this->posts_where_paged( $where );
	}

	public function posts_where_paged( $where ) {
		return $where;
	}

	public function _posts_orderby( $orderby ) {
		if ( ! $this->_check_post() ) {
			return $orderby;
		}

		return $this->posts_orderby( $orderby );
	}

	public function posts_orderby( $orderby ) {
		return $orderby;
	}

	/**
	 * Check post valid
	 *
	 * @return bool
	 */
	public function _check_post(): bool {
		global $pagenow, $post_type;

		if ( ! is_admin() || ( ! in_array(
			$pagenow,
			array(
				'edit.php',
				'post.php',
			)
		) ) || ( $this->_post_type != $post_type ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check post is valid to handle
	 *
	 * @param int $post_id
	 *
	 * @return bool
	 * @since 4.1.6.9
	 * @version 1.0.1
	 */
	public function check_post( int $post_id = 0 ): bool {
		$can_save = true;

		try {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return false;
			}

			if ( $this->_post_type !== $post->post_type ) {
				//throw new Exception( 'Post type is invalid' );
				return false;
			}

			// Course: also users granted edit_post, e.g. co-instructor.
			if ( ! current_user_can( ADMIN_ROLE ) &&
				get_current_user_id() !== (int) $post->post_author &&
				! ( LP_COURSE_CPT === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) ) {
				$can_save = false;
			}

			$can_save = apply_filters( 'lp/custom-post-type/can-save', $can_save, $post );
		} catch ( Throwable $e ) {
			$can_save = false;
		}

		return $can_save;
	}

	/**
	 * Check is page list posts valid
	 *
	 * @return bool
	 */
	protected function is_page_list_posts_on_backend(): bool {
		global $pagenow, $post_type;

		if ( ! is_admin() || $pagenow != 'edit.php' || ( $this->_post_type != $post_type ) ) {
			return false;
		}

		return true;
	}

	/**
	 * New Metabox instance
	 *
	 * @return array
	 * @author Nhamdv
	 */
	public function meta_boxes() {
		return array();
	}

	/**
	 * Render Metabox.
	 *
	 * @return void
	 * @author Nhamdv
	 */
	public function render_meta_box() {
		$add_meta_box = $this->meta_boxes();
		$metaboxes    = ! empty( $add_meta_box ) && is_array( $add_meta_box ) ? $add_meta_box : array();

		$metaboxes = apply_filters( 'learnpress/custom-post-type/add-meta-box', $metaboxes, $this->_post_type );

		if ( ! empty( $metaboxes ) ) {
			foreach ( $metaboxes as $metabox_id => $metabox ) {
				if ( isset( $metabox['callback'] ) ) {
					add_meta_box( $metabox_id, $metabox['title'] ?? esc_html__( 'Unknown', 'learnpress' ), $metabox['callback'], $metabox['post_type'] ?? $this->_post_type, $metabox['context'] ?? 'normal', $metabox['priority'] ?? 'high' );
				}
			}
		}
	}

	// Todo: after update metabox in h5p and withdraw will remove this function
	public function add_meta_box( $id, $title, $callback = null, $context = 'advanced', $priority = 'default', $callback_args = null ) {
		$this->_meta_boxes[ $id ] = func_get_args();

		return $this;
	}

	// Todo: after update metabox in h5p and withdraw will remove this function
	public function add_meta_boxes() {
		if ( $this->_post_type != learn_press_get_requested_post_type() ) {
			return;
		}

		do_action( 'learn_press_add_meta_boxes', $this->_post_type, $this );
		do_action( "learn_press_{$this->_post_type}_add_meta_boxes", $this );

		if ( ! $this->_meta_boxes ) {
			return;
		}

		foreach ( $this->_meta_boxes as $k => $meta_box ) {
			$size = sizeof( $meta_box );

			if ( ( $size == 2 ) || ( $size == 3 && ! $meta_box[2] ) ) {
				$func        = 'output_' . preg_replace( '/[-]+/', '_', $meta_box[0] );
				$meta_box[2] = array( $this, $func );
			}
			array_splice( $meta_box, 3, 0, array( $this->_post_type ) );
			$this->_meta_boxes[ $k ] = $meta_box;

			$meta_box[2] = array( $this, '_do_output_meta_box' );
			call_user_func_array( 'add_meta_box', $meta_box );
		}
	}

	/**
	 * Filter item by the course selected.
	 *
	 * @return bool|int
	 * @Todo move to course LP_Course_Post_Type
	 * @since 3.0.7
	 */
	protected function _filter_items_by_course() {
		$course_id = ! empty( $_REQUEST['course'] ) ? absint( $_REQUEST['course'] ) : false;

		if ( ! $course_id ) {
			global $post_type;
			if ( ! learn_press_is_support_course_item_type( $post_type ) ) {
				$course_id = false;
			}
		}

		return $course_id;
	}

	/**
	 * @return mixed
	 * @Todo move to course LP_Course_Post_Type
	 */
	protected function _get_course_column_title() {
		global $post_type;

		if ( ! learn_press_is_support_course_item_type( $post_type ) ) {
			return false;
		}

		$title     = esc_html__( 'Course', 'learnpress' );
		$course_id = $this->_filter_items_by_course();

		if ( $course_id ) {
			$course = learn_press_get_course( $course_id );

			if ( $course ) {
				$count       = $course->count_items( $this->_post_type );
				$post_object = get_post_type_object( $post_type );
				$title       = sprintf( _n( 'Course (%1$d %2$s)', 'Course (%1$d %2$s)', $count, 'learnpress' ), $count, $count > 1 ? $post_object->label : $post_object->labels->singular_name );
			}
		}

		return $title;
	}

	/**
	 * Get course that the items is contained.
	 *
	 * @param $post_id
	 */
	protected function get_courses_of_item( $post_id ) {
		$courses = CourseSectionItemModel::get_courses_from_item_id(
			$post_id, get_post_type( $post_id )
		);
		if ( $courses ) {
			foreach ( $courses as $course ) {
				$course_id = $course->section_course_id;
				echo '<div><a href="' . esc_url_raw( remove_query_arg( 'orderby', add_query_arg( array( 'course' => $course_id ) ) ) ) . '">' . get_the_title( $course_id ) . '</a>';
				echo '<div class="row-actions">';
				printf( '<a href="%s">%s</a>', admin_url( sprintf( 'post.php?post=%d&action=edit', $course_id ) ), __( 'Edit', 'learnpress' ) );
				echo '&nbsp;|&nbsp;';
				printf( '<a href="%s">%s</a>', get_the_permalink( $course_id ), __( 'View', 'learnpress' ) );

				if ( $this->_filter_items_by_course() ) {
					echo '&nbsp;|&nbsp;';
					printf(
						'<a href="%s">%s</a>',
						esc_url_raw( remove_query_arg( array( 'course', 'orderby' ) ) ),
						__( 'Remove Filter', 'learnpress' )
					);
				}
				echo '</div></div>';
			}
		} else {
			_e( 'Not assigned yet', 'learnpress' );
		}
	}

	/**
	 * @param string $fields
	 *
	 * @return mixed
	 */
	public function posts_fields( $fields ) {
		return $fields;
	}

	/**
	 * Get sortable columns for list table
	 *
	 * @return mixed
	 */
	public function sortable_columns( $columns ) {
		return $columns;
	}

	public function columns_head( $columns ) {
		return $columns;
	}

	public function columns_content( $column, $post_id = 0 ) {
		// Implement from child
	}

	/**
	 * Get string for searching
	 *
	 * @return string
	 */
	protected function get_search(): string {
		return LP_Request::get( 's' );
	}

	/**
	 * @return string
	 */
	protected function get_order_sort(): string {
		return strtolower( LP_Request::get_param( 'order' ) ) === 'desc' ? 'DESC' : 'ASC';
	}

	/**
	 * @return mixed
	 */
	protected function get_order_by(): string {
		return LP_Request::get_param( 'orderby' );
	}

	/**
	 * Convert params of WP_Query on admin list posts to PostFilter.
	 * wp_edit_posts_query() already set WP defaults (posts_per_page, orderby, order),
	 * and plugins (post order, co-instructor...) may change them via pre_get_posts.
	 *
	 * @param WP_Query $wp_query
	 * @param PostFilter $filter
	 *
	 * @return PostFilter
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	protected function init_list_posts_filter( WP_Query $wp_query, PostFilter $filter ): PostFilter {
		$post_db          = PostDB::getInstance();
		$post_type_object = get_post_type_object( $this->_post_type );
		$posts_per_page   = (int) $wp_query->get( 'posts_per_page' );
		$author           = $wp_query->get( 'author' );
		$author__in       = $wp_query->get( 'author__in' );
		$post__in         = $wp_query->get( 'post__in' );
		$status           = $wp_query->get( 'post_status' );
		$search           = $wp_query->get( 's' );
		$month            = $wp_query->get( 'm' );

		$filter->page        = max( 1, (int) $wp_query->get( 'paged' ) );
		$filter->limit       = $posts_per_page < 1 ? 20 : $posts_per_page;
		$filter->only_fields = array_map(
			function ( $field ) {
				return "p.{$field}";
			},
			$filter->all_fields
		);
		$filter->field_count = 'p.ID';

		if ( empty( $status ) ) {
			// Same as tab "All" of WP: not show trash, auto-draft.
			$filter->post_status = array_values( array_diff( get_post_stati( array( 'show_in_admin_all_list' => true ) ), array( 'trash' ) ) );
		} elseif ( 'any' === $status || ( is_array( $status ) && in_array( 'any', $status, true ) ) ) {
			// Same as WP_Query 'any': all statuses not excluded from search.
			$filter->post_status = array_values( get_post_stati( array( 'exclude_from_search' => false ) ) );
		} else {
			$filter->post_status = (array) $status;
		}

		// Same as WP 'perm' => 'readable': private posts of other users only show for user has cap read private.
		if ( $post_type_object && ! current_user_can( $post_type_object->cap->read_private_posts ) ) {
			$filter->where[] = $post_db->wpdb->prepare(
				'AND ( p.post_status != %s OR p.post_author = %d )',
				'private',
				get_current_user_id()
			);
		}

		if ( ! empty( $author ) ) {
			$filter->post_author = absint( $author );
		}

		// Set via pre_get_posts by plugins (co-instructor...).
		if ( ! empty( $author__in ) ) {
			$filter->post_authors = (array) $author__in;
		}

		if ( ! empty( $post__in ) ) {
			$filter->post_ids = (array) $post__in;
		}

		if ( ! empty( $search ) ) {
			$filter->post_title = sanitize_text_field( wp_unslash( $search ) );
		}

		if ( ! empty( $month ) && is_numeric( $month ) && strlen( (string) $month ) === 6 ) {
			$filter->where[] = $post_db->wpdb->prepare(
				'AND YEAR(p.post_date) = %d AND MONTH(p.post_date) = %d',
				substr( $month, 0, 4 ),
				substr( $month, 4, 2 )
			);
		}

		// Filter by taxonomies of post type (question_tag...).
		foreach ( get_object_taxonomies( $this->_post_type ) as $taxonomy ) {
			$term_slugs = $wp_query->get( $taxonomy );
			if ( empty( $term_slugs ) || ! is_string( $term_slugs ) ) {
				continue;
			}

			$term_ids = array();
			foreach ( explode( ',', $term_slugs ) as $slug ) {
				$term = get_term_by( 'slug', sanitize_title( $slug ), $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					// Same as WP: include child terms.
					$children = get_term_children( $term->term_id, $taxonomy );
					$term_ids = array_merge(
						$term_ids,
						array( (int) $term->term_id ),
						is_array( $children ) ? array_map( 'intval', $children ) : array()
					);
				}
			}

			if ( empty( $term_ids ) ) {
				// Term not exists: no result, not show all.
				$filter->where[] = 'AND 1=0';
				continue;
			}

			$term_ids_format = LP_Helper::db_format_array( $term_ids, '%d' );
			$filter->where[] = $post_db->wpdb->prepare(
				"AND EXISTS (
					SELECT 1 FROM {$post_db->wpdb->term_relationships} AS r_term
					INNER JOIN {$post_db->wpdb->term_taxonomy} AS tx
						ON r_term.term_taxonomy_id = tx.term_taxonomy_id
					WHERE r_term.object_id = p.ID
						AND tx.taxonomy = %s
						AND tx.term_id IN ($term_ids_format)
				)",
				array_merge( [ $taxonomy ], $term_ids )
			);
		}

		return $filter;
	}

	/**
	 * Set order by, query posts and set pagination info to WP_Query.
	 *
	 * @param WP_Query $wp_query
	 * @param PostFilter $filter
	 * @param array $order_by_columns More columns can sort, format [ orderby => sql column ]
	 *
	 * @return array
	 * @throws Exception
	 * @since 4.5.2
	 * @version 1.0.0
	 */
	protected function query_list_posts( WP_Query $wp_query, PostFilter $filter, array $order_by_columns = array() ): array {
		$post_db = PostDB::getInstance();
		$orderby = $wp_query->get( 'orderby' );
		$order   = $wp_query->get( 'order' );

		// WP_Query accepts orderby as array( 'field' => 'order' ), use the first pair.
		if ( is_array( $orderby ) ) {
			$order   = reset( $orderby );
			$orderby = key( $orderby );
		}
		$orderby = is_scalar( $orderby ) ? sanitize_key( (string) $orderby ) : '';
		$order   = is_scalar( $order ) ? sanitize_key( (string) $order ) : '';

		$order_by_columns += array(
			'title'      => 'p.post_title',
			'author'     => 'p.post_author',
			'menu_order' => 'p.menu_order',
			'modified'   => 'p.post_modified',
		);

		// Same as WP default: order by post_date.
		$filter->order_by = $order_by_columns[ $orderby ] ?? 'p.post_date';
		$filter->order    = $order === 'asc' ? 'ASC' : 'DESC';

		// Apply WP standard filter `posts_orderby`, for plugins (post order...) can change order.
		if ( ! $wp_query->get( 'suppress_filters' ) ) {
			$order_by_wp = preg_replace( '/\bp\./', "{$post_db->wpdb->posts}.", $filter->order_by ) . ' ' . $filter->order;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$order_by_filtered = apply_filters_ref_array( 'posts_orderby', array( $order_by_wp, &$wp_query ) );
			if ( is_string( $order_by_filtered ) && $order_by_filtered !== $order_by_wp ) {
				$order_by_parsed  = $post_db->parse_wp_order_by( $order_by_filtered );
				$filter->order_by = $order_by_parsed['order_by'];
				$filter->order    = $order_by_parsed['order'];
			}
		}

		$total_rows = 0;
		$posts      = $post_db->get_posts( $filter, $total_rows );

		$wp_query->post_count    = count( $posts );
		$wp_query->found_posts   = $total_rows;
		$wp_query->max_num_pages = (int) ceil( $total_rows / $filter->limit );

		return $posts;
	}

	/**
	 * Show actions on list post
	 *
	 * @param string[] $actions
	 * @param WP_Post $post
	 *
	 * @return array|false|mixed
	 */
	public function _post_row_actions( $actions, $post ) {
		if ( ! $this->_check_post() ) {
			return $actions;
		}

		return $this->row_actions( $actions, $post );
	}

	public function row_actions( $actions, $post ) {
		return $actions;
	}
}
