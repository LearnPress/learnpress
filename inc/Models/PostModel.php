<?php

/**
 * Class Course
 * To replace class LP_User_Item
 *
 * @package LearnPress/Classes
 * @version 1.0.8
 * @since 4.2.6.9
 */

namespace LearnPress\Models;

use Exception;
use LP_Helper;
use LearnPress;
use LearnPress\Cache\LPCache;
use LearnPress\Databases\PostDB;
use LearnPress\Filters\FilterBase;
use LearnPress\Filters\PostFilter;
use LearnPress\Services\CourseService;
use LP_Debug;
use LP_Post_Meta_DB;
use LP_Post_Meta_Filter;
use LP_Post_Type_Filter;

use stdClass;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit();

class PostModel {
	/**
	 * Auto increment, Primary key
	 *
	 * @var int
	 */
	public $ID                = 0;
	public $post_author       = 0;
	public $post_date         = null;
	public $post_date_gmt     = null;
	public $post_modified     = null;
	public $post_modified_gmt = null;
	public $post_content      = '';
	public $post_title        = '';
	public $post_excerpt      = '';
	public $post_status       = '';
	public $post_password     = '';
	public $post_name         = '';
	public $post_type         = 'post';
	public $post_parent       = 0;
	/**
	 * @var stdClass all meta data
	 */
	public $meta_data = null;
	/**
	 * @var stdClass all meta data
	 */
	public $is_got_meta_data;
	/**
	 * @var string only for set same property with class WP_Post
	 */
	public $filter;
	/**
	 * @var bool True to make wp_update_post() keep the date set on a draft, which it resets to now by default.
	 */
	public $edit_date = false;

	const STATUS_PUBLISH      = 'publish';
	const STATUS_TRASH        = 'trash';
	const STATUS_DRAFT        = 'draft';
	const STATUS_PRIVATE      = 'private';
	const STATUS_PENDING      = 'pending';
	const STATUS_FEATURE      = 'future';
	const STATUS_AUTO_DRAFT   = 'auto-draft';
	const VISIBILITY_PASSWORD = 'password';

	/**
	 * If data get from database, map to object.
	 * Else create new object to save data to database.
	 *
	 * @param array|object|mixed $data
	 */
	public function __construct( $data = null ) {
		if ( $data ) {
			$this->map_to_object( $data );
		}

		$this->get_metadata();
	}

	/**
	 * Get user model
	 *
	 * @return false|UserModel
	 * @since 4.2.6.9
	 * @version 1.0.1
	 */
	public function get_author_model() {
		if ( ! empty( $this->post_author ) ) {
			$author_id = $this->post_author;
		} else {
			$author_id = get_post_field( 'post_author', $this );
		}

		return UserModel::find( $author_id, true );
	}

	/**
	 * Map array, object data to PostModel.
	 * Use for data get from database.
	 *
	 * @param array|object|mixed $data
	 *
	 * @return PostModel|static
	 */
	public function map_to_object( $data ): PostModel {
		foreach ( $data as $key => $value ) {
			if ( property_exists( $this, $key ) ) {
				$this->{$key} = $value;
			}
		}

		return $this;
	}

	/**
	 * Get post course by ID
	 *
	 * @param int $post_id
	 * @param bool $check_cache
	 *
	 * @return false|PostModel
	 * @version 1.0.1
	 * @since 4.3.2
	 */
	public static function find_by_id( int $post_id, bool $check_cache = false ) {
		$filter            = new PostFilter();
		$filter->ID        = $post_id;
		$filter->post_type = ( new static() )->post_type;

		$type      = ( new static() )->post_type;
		$key_cache = "postModel/find/{$post_id}/" . $type;
		$lp_cache  = new LPCache();

		// Check cache
		if ( $check_cache ) {
			$postModel = $lp_cache->get_cache( $key_cache );
			if ( $postModel instanceof PostModel ) {
				return $postModel;
			}
		}

		$postModel = self::get_item_model_from_db( $filter );
		// Set cache
		if ( $postModel instanceof PostModel ) {
			$lp_cache->set_cache( $key_cache, $postModel );
		}

		return $postModel;
	}

	/**
	 * Get post from database.
	 * If not exists, return false.
	 * If exists, return PostModel.
	 *
	 * @param LP_Post_Type_Filter|FilterBase $filter
	 *
	 * @return PostModel|false|static
	 * @version 1.0.2
	 */
	public static function get_item_model_from_db( $filter ) {
		$lp_post_db = PostDB::getInstance();
		$post_model = false;

		try {
			if ( empty( $filter->post_type ) ) {
				$filter->post_type = ( new static() )->post_type;
			}

			$lp_post_db->get_query_single_row( $filter );
			$query_single_row = $lp_post_db->get_posts( $filter );
			$post_rs          = $lp_post_db->wpdb->get_row( $query_single_row );

			if ( $post_rs instanceof stdClass ) {
				$post_model = new static( $post_rs );
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $post_model;
	}

	/**
	 * Return object metadata
	 *
	 * @return stdClass
	 * @since 4.4.8.1
	 * @version 1.0.0
	 */
	public function get_metadata(): stdClass {
		if ( is_null( $this->meta_data ) ) {
			$this->meta_data = new stdClass();
		}

		return $this->meta_data;
	}

	/**
	 * Get all meta_data, all keys of a user it
	 *
	 * @return stdClass|null
	 * @throws Exception
	 * @version 1.0.1
	 * @since 4.2.6.9
	 */
	public function get_all_metadata() {
		if ( ! isset( $this->is_got_meta_data ) ) {
			$lp_item_meta_db         = LP_Post_Meta_DB::getInstance();
			$filter                  = new LP_Post_Meta_Filter();
			$filter->post_id         = $this->get_id();
			$filter->run_query_count = false;
			$filter->limit           = - 1;

			$metadata_rs = $lp_item_meta_db->get_post_metas( $filter );
			if ( ! $metadata_rs instanceof stdClass ) {
				$this->meta_data = new stdClass();
				foreach ( $metadata_rs as $value ) {
					$this->meta_data->{$value->meta_key} = maybe_unserialize( $value->meta_value );
				}
			}

			$this->is_got_meta_data = 1;
		}

		return $this->meta_data;
	}

	/**
	 * Check capabilities to create new post.
	 *
	 * @return bool
	 * @since 4.2.9.4
	 * @version 1.0.1
	 */
	public function check_capabilities_create(): bool {
		//return current_user_can( 'edit_' . $this->post_type . 's' );
		return true;
	}

	/**
	 * Check capabilities to update post.
	 *
	 * @return bool
	 * @since 4.2.9.4
	 * @version 1.0.1
	 */
	public function check_capabilities_update(): bool {
		//return current_user_can( 'edit_' . $this->post_type, $this->ID );
		return true;
	}

	/**
	 * Check capabilities of item's course.
	 * Check user current can edit it.
	 *
	 * @return void
	 * @throws Exception
	 * @version 1.0.1
	 * @since 4.2.9
	 */
	public function check_capabilities_create_item_course() {
		$user = wp_get_current_user();
		if ( ! user_can( $user, 'edit_' . LP_LESSON_CPT . 's' ) ) {
			throw new Exception( __( 'You do not have permission to create item.', 'learnpress' ) );
		}
	}

	/**
	 * Check capabilities of item's course.
	 * Check user current can edit it.
	 *
	 * @return void
	 * @throws Exception
	 * @version 1.0.1
	 * @since 4.2.9
	 */
	public function check_capabilities_update_item_course() {
		$user = wp_get_current_user();
		if ( ! user_can( $user, 'edit_' . LP_LESSON_CPT, $this->ID ) ) {
			throw new Exception( __( 'You do not have permission to edit this item.', 'learnpress' ) );
		}
	}

	/**
	 * Update data to database.
	 *
	 * If user_item_id is empty, insert new data, else update data.
	 *
	 * @throws Exception
	 * @since 4.2.5
	 * @version 1.0.6
	 */
	public function save( bool $force_save = false ) {
		$data = get_object_vars( $this );

		$metadata = $this->get_metadata();
		if ( ! empty( $metadata ) ) {
			$data['meta_input'] = [];
			foreach ( $metadata as $key_meta => $value_meta ) {
				$data['meta_input'][ $key_meta ] = $value_meta;
			}
		}

		// Check if exists course id.
		if ( empty( $this->ID ) ) { // Insert data.
			// Check permission
			if ( ! $force_save ) {
				if ( CourseService::check_is_item_type_of_course( $this->post_type )
					|| LP_QUESTION_CPT === $this->post_type ) {
					$this->check_capabilities_create_item_course();
				} elseif ( ! $this->check_capabilities_create() ) {
					throw new Exception( __( 'You do not have permission to create item.', 'learnpress' ) );
				}
			}

			unset( $data['ID'] );
			$post_id = wp_insert_post( $data, true );
		} else { // Update data.
			// Check permission
			if ( ! $force_save ) {
				if ( courseservice::check_is_item_type_of_course( $this->post_type )
					|| LP_QUESTION_CPT === $this->post_type ) {
					$this->check_capabilities_update_item_course();
				} elseif ( ! $this->check_capabilities_update() ) {
					throw new exception( __( 'you do not have permission to edit this item.', 'learnpress' ) );
				}
			}

			$post_id = wp_update_post( $data, true );
		}

		if ( is_wp_error( $post_id ) ) {
			throw new Exception( $post_id->get_error_message() );
		} else {
			$this->ID = $post_id;
		}

		$post = get_post( $this->ID );
		foreach ( get_object_vars( $post ) as $property => $value ) {
			// If property is not exists in PostModel, skip it.
			if ( ! property_exists( $this, $property ) ) {
				continue;
			}
			$this->{$property} = $value;
		}

		$this->clean_caches();
	}

	/**
	 * Delete row
	 *
	 * @throws Exception
	 * @since 4.3.6
	 * @version 1.0.1
	 */
	public function delete() {
		// Check permission
		if ( ! current_user_can( 'delete_post', $this->get_id() ) ) {
			throw new Exception( __( 'You do not have permission to delete this item.', 'learnpress' ) );
		}

		wp_delete_post( $this->get_id(), true );

		// Clear cache
		$this->clean_caches();
	}

	/**
	 * Clean caches.
	 *
	 * @return void
	 * @since 4.2.6.9
	 * @version 1.0.1
	 */
	public function clean_caches() {
		// Clear cache.
		$key_cache = "postModel/find/{$this->get_id()}/" . $this->post_type;
		$lp_cache  = new LPCache();
		$lp_cache->clear( $key_cache );
	}

	/**
	 * @return int
	 */
	public function get_id(): int {
		return (int) $this->ID;
	}

	/**
	 * Get image url of post.
	 *
	 * @param string|int[] $size
	 *
	 * @return string
	 * @since 4.2.6.9
	 * @version 1.0.3
	 */
	public function get_image_url( $size = 'post-thumbnail' ): string {
		$image_url = '';

		if ( has_post_thumbnail( $this ) ) {
			if ( is_string( $size ) ) {
				$image_url = get_the_post_thumbnail_url( $this, $size );
			} elseif ( is_array( $size ) && count( $size ) === 2 ) {
				// Check file crop is existing.
				$attachment_id = get_post_thumbnail_id( $this );
				$file_path     = get_attached_file( $attachment_id );
				$file_url      = wp_get_attachment_url( $attachment_id );
				$upload_dir    = wp_upload_dir();
				$base_dir      = $upload_dir['basedir'];

				// Get file path with size.
				$file_path_arr    = explode( '.', $file_path );
				$file_path_length = count( $file_path_arr );
				$extension        = end( $file_path_arr );
				unset( $file_path_arr[ $file_path_length - 1 ] );
				$file_path_join      = implode( '.', $file_path_arr );
				$file_path_with_size = $file_path_join . '-' . $size[0] . 'x' . $size[1] . '.' . $extension;
				if ( file_exists( $file_path_with_size ) ) {
					$file_url_arr    = explode( '.', $file_url );
					$file_url_length = count( $file_url_arr );
					$url_extension   = end( $file_url_arr );
					unset( $file_url_arr[ $file_url_length - 1 ] );
					$file_url_join = implode( '.', $file_url_arr );
					$image_url     = $file_url_join . '-' . $size[0] . 'x' . $size[1] . '.' . $url_extension;
				} else {
					// Custom crop size for image.
					$resized_file = wp_get_image_editor( $file_path );

					if ( ! is_wp_error( $resized_file ) ) {
						$resized_file->resize( $size[0], $size[1], true );
						$resized_image = $resized_file->save( $file_path_with_size );

						if ( ! is_wp_error( $resized_image ) ) {
							// Build the URL for the resized image
							$imag_dir  = $resized_image['path'];
							$imag_dir  = str_replace( $base_dir, '', $imag_dir );
							$image_url = $upload_dir['baseurl'] . $imag_dir;
						}
					}
				}
			}
		}

		if ( empty( $image_url ) ) {
			$image_url = LearnPress::instance()->image( 'no-image.png' );
		}

		return $image_url;
	}

	/**
	 * Get meta value by key.
	 *
	 * @param string $key
	 * @param mixed $default_value
	 * @param bool $single
	 *
	 * @return false|mixed
	 * @since 4.2.6.9
	 * @version 1.0.3
	 */
	public function get_meta_value_by_key( string $key, $default_value = false, bool $single = true ) {
		$metadata = $this->get_metadata();
		if ( isset( $metadata->{$key} ) ) {
			return LP_Helper::maybe_unserialize( $metadata->{$key} );
		}

		$value = get_post_meta( $this->ID, $key, $single );
		if ( empty( $value ) ) {
			$value = $default_value;
		}

		$value = LP_Helper::maybe_unserialize( $value );
		$this->set_meta_value_by_key( $key, $value );

		return $value;
	}

	/**
	 * Set meta value by key
	 *
	 * @param string $key
	 * @param mixed $value
	 *
	 * @since 4.4.8.1
	 * @version 1.0.0
	 * @return void
	 */
	public function set_meta_value_by_key( string $key, $value ) {
		$metadata         = $this->get_metadata();
		$metadata->{$key} = $value;

		$this->meta_data = $metadata;
	}

	/**
	 * Get meta value by key.
	 *
	 * @param string $key
	 * @param mixed $value
	 * @param bool $fore_update
	 *
	 * @return void
	 * @throws Exception
	 * @since 4.2.6.9
	 * @version 1.0.4
	 */
	public function save_meta_value_by_key( string $key, $value, bool $fore_update = false ) {
		// Check permission
		if ( ! $fore_update ) {
			// Check permission if is item type of course
			if ( CourseService::check_is_item_type_of_course( $this->post_type )
				|| LP_QUESTION_CPT === $this->post_type ) {
				$this->check_capabilities_update_item_course();
			} elseif ( ! $this->check_capabilities_update() ) {
				throw new Exception( __( 'You do not have permission to edit this item.', 'learnpress' ) );
			}
		}

		$this->set_meta_value_by_key( $key, $value );
		update_post_meta( $this->ID, $key, $value );
	}

	/**
	 * Get categories of course.
	 *
	 * @return array|WP_Term[]
	 * @version 1.0.1
	 * @since 4.2.3
	 */
	public function get_categories(): array {
		$wpPost     = new WP_Post( $this );
		$categories = get_the_terms( $wpPost, LP_COURSE_CATEGORY_TAX );
		if ( ! $categories || $categories instanceof WP_Error ) {
			$categories = array();
		}

		return $categories;
	}

	/**
	 * Get tags of course.
	 *
	 * @return array|WP_Term[]
	 * @version 1.0.1
	 * @since 4.2.7.2
	 */
	public function get_tags(): array {
		$wpPost = new WP_Post( $this );
		$tags   = get_the_terms( $wpPost, LP_COURSE_TAXONOMY_TAG );
		if ( ! $tags || $tags instanceof WP_Error ) {
			$tags = array();
		}

		return $tags;
	}

	/**
	 * Get permalink of post
	 *
	 * @return string
	 */
	public function get_permalink(): string {
		$permalink = get_permalink( $this );
		if ( empty( $permalink ) ) {
			$permalink = '';
		}

		return $permalink;
	}

	/**
	 * Get the content of WP
	 *
	 * @return string
	 */
	public function get_the_content(): string {
		global $post;
		$post_origin = $post;
		// Filters of the_content (Elementor...) read the global post, it can be another one, e.g. course of the quiz.
		$post = get_post( $this->get_id() );
		if ( $post ) {
			setup_postdata( $post );
		}

		try {
			$content = get_the_content( null, false, $this );
			$content = apply_filters( 'the_content', $content );
			$content = str_replace( ']]>', ']]&gt;', $content );
		} finally {
			$post = $post_origin;
			if ( $post ) {
				setup_postdata( $post );
			}
		}

		return $content;
	}

	/**
	 * Get excerpt of WP
	 *
	 * @return string
	 */
	public function get_the_excerpt(): string {
		$content = get_the_excerpt( $this );

		return $content;
	}

	/**
	 * Get title of course
	 *
	 * @return string
	 */
	public function get_the_title(): string {
		return get_the_title( $this );
	}

	/**
	 * Get edit link of post
	 *
	 * @return string|null
	 * @since 4.2.7.4
	 * @version 1.0.1
	 */
	public function get_edit_link() {
		return admin_url( "post.php?post=$this->ID&action=edit" );
		/**
		 * Not using get_edit_post_link() because it may not return the correct link in some cases
		 * get_post_type_object is null.
		 */
		//return get_edit_post_link( $this->get_id() );
	}

	/**
	 * Get i18n status
	 *
	 * @return string
	 */
	public function get_status_i18n(): string {
		switch ( $this->post_status ) {
			case self::STATUS_PUBLISH:
				return __( 'Published', 'learnpress' );
			case self::STATUS_FEATURE:
				return __( 'Scheduled', 'learnpress' );
			case self::STATUS_TRASH:
				return __( 'Trash', 'learnpress' );
			case self::STATUS_DRAFT:
				return __( 'Draft', 'learnpress' );
			case self::STATUS_PRIVATE:
				return __( 'Private', 'learnpress' );
			case self::STATUS_PENDING:
				return __( 'Pending', 'learnpress' );
			case self::STATUS_AUTO_DRAFT:
				return __( 'Auto Draft', 'learnpress' );
			case self::VISIBILITY_PASSWORD:
				return __( 'Protected', 'learnpress' );

			default:
				return ucfirst( $this->post_status );
		}
	}
}
