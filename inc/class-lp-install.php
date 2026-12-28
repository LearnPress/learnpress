<?php
/**
 * Install and update functions.
 *
 * @author  ThimPress
 * @package LearnPress/Classes
 * @version 3.0.1
 */

use LearnPress\Databases\DataBase;
use LearnPress\Helpers\Config;

defined( 'ABSPATH' ) || exit();

if ( ! function_exists( 'LP_Install' ) ) {

	/**
	 * Class LP_Install
	 */
	class LP_Install {
		protected static $instance;
		protected $lp_db;
		/**
		 * Default pages used by LP
		 *
		 * @var array
		 */
		private static $_pages = array(
			'checkout',
			'profile',
			'courses',
			'instructors',
			'single_instructor',
			'become_a_teacher',
			'term_conditions',
		);

		protected function __construct() {
			$tables = Config::instance()->get( 'tables-v5', 'table' );

			$this->lp_db = DataBase::getInstance();
			ini_set( 'max_execution_time', HOUR_IN_SECONDS );
			// From LP v4.2.2 temporary run create table thim_cache.
			// After a long time, will remove this code. Only run create table when activate plugin LP.
			if ( ! LP_Settings::is_created_tb_thim_cache() ) {
				$this->create_table_thim_cache();
			}

			// From LP v4.2.6.9 temporary run create table learnpress_files.
			// After a long time, will remove this code. Only run create table when activate plugin LP.
			if ( ! LP_Settings::is_created_tb_courses() ) {
				$this->create_table_courses();
			}

			// From LP v4.2.6.6 temporary run create table learnpress_files.
			// After a long time, will remove this code. Only run create table when activate plugin LP.
			if ( ! LP_Settings::is_created_tb_material_files() ) {
				$this->create_table_learnpress_files();
			}

			// Runtime migration for MCP API keys table.
			if ( ! LP_Settings::is_created_tb_mcp_api_keys() ) {
				$this->create_table_mcp_api_keys();
			}

			// Runtime migration for Webhooks table.
			if ( ! LP_Settings::is_created_tb_webhooks() ) {
				$this->create_table_webhooks();
			}

			// Runtime migration for Student Notes table.
			if ( ! LP_Settings::is_created_tb_notes() ) {
				$this->create_table_notes();
			}

			// Since v4.5.0 - Create table question_answer_config if not exits.
			$question_answer_config_table = $tables[ $this->lp_db->tb_lp_question_answer_config ];
			$this->lp_db->wpdb->query( $question_answer_config_table );

			// Since v4.5.2 - Create notification tables once; the autoloaded flag avoids 2 DDL queries per request.
			if ( 'yes' !== get_option( 'learn_press_tb_notifications_created' ) ) {
				$created_messages = $this->lp_db->wpdb->query( $tables[ $this->lp_db->tb_lp_notification_messages ] );
				$created_users    = $this->lp_db->wpdb->query( $tables[ $this->lp_db->tb_lp_notification_users ] );
				if ( false !== $created_messages && false !== $created_users ) {
					update_option( 'learn_press_tb_notifications_created', 'yes', true );
				}
			}

			// Since v4.5.3 - Create Mini Apps tables once.
			if ( 'yes' !== get_option( 'learn_press_tb_mini_apps_created' ) ) {
				$created_apps     = $this->lp_db->wpdb->query( $tables[ $this->lp_db->tb_lp_mini_apps ] );
				$created_messages = $this->lp_db->wpdb->query( $tables[ $this->lp_db->tb_lp_mini_app_messages ] );
				if ( false !== $created_apps && false !== $created_messages ) {
					update_option( 'learn_press_tb_mini_apps_created', 'yes', true );
				}
			}

			// Since v4.5.0 - Check and add missing columns to user_item_results table.
			// On fresh install the tables do not exist yet, create_tables() creates them with all columns.
			if ( 'yes' === get_option( 'learn_press_check_tables', 'no' ) ) {
				$this->check_and_add_columns_user_item_results();
				$this->check_and_add_columns_user_items();
			}

			// Set roles and capabilities.
			learn_press_add_user_roles();

			ini_set( 'max_execution_time', LearnPress::$time_limit_default_of_sever );
		}

		/**
		 * Get instance
		 *
		 * @return LP_Install
		 */
		public static function instance(): self {
			if ( ! self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Run installation tasks when LearnPress is activated.
		 *
		 * 1. Create required database tables.
		 * 2. Stop here if table creation failed.
		 * 3. Save the current database version.
		 * 4. Register LearnPress custom post types and taxonomies.
		 * 5. Create default pages (courses, profile, checkout, become a teacher, etc.).
		 * 6. Set permalink structure to post name if not configured.
		 * 7. Soft flush rewrite rules so WordPress rebuilds them with LP CPTs and pages on the next request.
		 *
		 * @since 4.0.0
		 */
		public function on_activate() {
			$this->create_tables();

			if ( ! $this->tables_install_done() ) {
				return;
			}

			// Check if LP install before has db version
			if ( ! get_option( LP_KEY_DB_VERSION, false ) ) {
				// Save database version of LP
				update_option( LP_KEY_DB_VERSION, LearnPress::instance()->db_version );
			}

			// Register custom post type and taxonomies .
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/abstract.php';
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/course.php';
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/lesson.php';
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/quiz.php';
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/question.php';
			include_once LP_PLUGIN_PATH . 'inc/custom-post-types/order.php';

			// Create pages default.
			self::create_pages();

			// Set permalink is "Post name".
			if ( ! get_option( 'permalink_structure' ) ) {
				update_option( 'permalink_structure', '/%postname%/' );
				// flush_rewrite_rules();
			}

			// Set roles and capabilities.
			learn_press_add_user_roles();

			// Rebuilds them with LP CPTs and pages on next request.
			flush_rewrite_rules();

			// Force option users_can_register to ON.
			/*if ( ! get_option( 'users_can_register' ) ) {
				update_option( 'users_can_register', 1 );
			}*/
		}

		/**
		 * Create tables required for LP
		 * @throws Exception
		 */
		private function create_tables() {
			$db     = $this->lp_db;
			$tables = Config::instance()->get( 'tables-v5', 'table' );
			foreach ( $tables as $table ) {
				$db->wpdb->query( $table );

				$db->check_execute_has_error();
			}

			if ( ! LP_Settings::is_created_tb_thim_cache() ) {
				$this->create_table_thim_cache();
			}

			if ( ! LP_Settings::is_created_tb_material_files() ) {
				$this->create_table_learnpress_files();
			}

			// Ensure MCP API keys table exists for activation/upgrade flows.
			// Keep this explicit guard in addition to tables-v4 config loading.
			if ( ! LP_Settings::is_created_tb_mcp_api_keys() ) {
				$this->create_table_mcp_api_keys();
			}

			// Ensure Webhooks table exists for activation/upgrade flows.
			// Keep this explicit guard in addition to tables-v4 config loading.
			if ( ! LP_Settings::is_created_tb_webhooks() ) {
				$this->create_table_webhooks();
			}

			// Ensure Student Notes table exists for activation/upgrade flows.
			// Keep this explicit guard in addition to tables-v4 config loading.
			if ( ! LP_Settings::is_created_tb_notes() ) {
				$this->create_table_notes();
			}

			update_option( 'learn_press_check_tables', 'yes' );
		}

		/**
		 * Create table thim_cache
		 *
		 * @since 4.2.2
		 */
		private function create_table_thim_cache() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_thim_cache} (
					key_cache VARCHAR (191) NOT NULL UNIQUE,
					value LONGTEXT NOT NULL,
					expiration VARCHAR (191),
					PRIMARY KEY (key_cache)
				) $collation";

				$rs = $wpdb->query( $sql );

				if ( $rs ) {
					update_option( 'thim_cache_tb_created', 'yes' );
				}
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create table learnpress_courses
		 *
		 * @since 4.2.6.9
		 */
		public function create_table_courses() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_lp_courses} (
					ID bigint(20) unsigned NOT NULL,
					json LONGTEXT NOT NULL,
					price_to_sort FLOAT,
					is_sale int(1) default 0,
					post_author bigint unsigned,
					post_date_gmt datetime,
					post_content LONGTEXT,
					post_title text not null,
					post_status varchar(20) default 'publish' not null,
					post_name varchar(200) default '',
					menu_order int default 0,
					lang varchar(20),
					PRIMARY KEY (ID),
					KEY post_title (post_title(191)),
					KEY post_status (post_status),
					KEY post_name (post_name(191)),
					KEY id_status (ID, post_status)
				) $collation";

				$rs = $wpdb->query( $sql );

				if ( $rs ) {
					update_option( 'tb_learnpress_courses', 'yes' );
				}
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create table learnpress_material_files
		 *
		 * @since 4.2.6.6
		 */
		private function create_table_learnpress_files() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_lp_files} (
					file_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					file_name varchar(191) NOT NULL DEFAULT '',
					file_type varchar(100) NOT NULL DEFAULT '',
					item_id bigint(20) unsigned NOT NULL DEFAULT '0',
					item_type varchar(100) NOT NULL DEFAULT '',
					method varchar(10) NOT NULL DEFAULT 'upload',
					file_path varchar(255) NOT NULL DEFAULT '',
					orders int(4) NOT NULL DEFAULT '0',
					created_at datetime NULL DEFAULT NULL,
					PRIMARY KEY (file_id),
					KEY file_name (file_name),
					KEY item_id (item_id),
					KEY item_type (item_type)
				) $collation";

				$rs = $wpdb->query( $sql );

				if ( $rs ) {
					update_option( 'table_learnpress_files_created', 'yes' );
				}
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create table learnpress_mcp_api_keys.
		 *
		 * @since 4.3.3
		 * @return void
		 */
		public function create_table_mcp_api_keys() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_lp_mcp_api_keys} (
					key_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					user_id bigint(20) unsigned NOT NULL,
					description varchar(200) NULL DEFAULT NULL,
					permissions varchar(10) NOT NULL DEFAULT 'read',
					consumer_key char(64) NOT NULL,
					consumer_secret char(64) NOT NULL,
					truncated_key char(7) NOT NULL,
					last_access datetime NULL DEFAULT NULL,
					call_count bigint(20) unsigned NOT NULL DEFAULT 0,
					created_at datetime NOT NULL,
					updated_at datetime NULL DEFAULT NULL,
					PRIMARY KEY (key_id),
					UNIQUE KEY consumer_key (consumer_key),
					KEY user_id (user_id)
				) $collation";

				$wpdb->query( $sql );
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create table learnpress_webhooks.
		 *
		 * @since 4.3.3
		 * @return void
		 */
		public function create_table_webhooks() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_lp_webhooks} (
					webhook_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					status varchar(20) NOT NULL DEFAULT 'active',
					name varchar(200) NOT NULL DEFAULT '',
					delivery_url longtext NOT NULL,
					secret text NOT NULL,
					events longtext NOT NULL,
					created_at datetime NOT NULL,
					updated_at datetime NULL DEFAULT NULL,
					PRIMARY KEY (webhook_id),
					KEY user_id (user_id),
					KEY status (status)
				) $collation";

				$wpdb->query( $sql );
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create table learnpress_notes.
		 *
		 * @since 4.4.9.2
		 * @return void
		 */
		public function create_table_notes() {
			global $wpdb;

			try {
				$collation = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

				$sql = "CREATE TABLE IF NOT EXISTS {$this->lp_db->tb_lp_notes} (
					note_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					user_id bigint(20) unsigned NOT NULL,
					course_id bigint(20) unsigned NOT NULL,
					item_id bigint(20) unsigned NOT NULL,
					item_type varchar(45) NOT NULL DEFAULT 'lp_lesson',
					note_type varchar(20) NOT NULL DEFAULT 'text',
					content longtext NULL,
					highlight_text text NULL,
					anchor longtext NULL,
					created_at datetime NOT NULL,
					updated_at datetime NULL DEFAULT NULL,
					PRIMARY KEY (note_id),
					KEY user_item (user_id, item_id),
					KEY user_course (user_id, course_id),
					KEY course_id (course_id),
					KEY item_id (item_id),
					KEY created_at (created_at)
				) $collation";

				$wpdb->query( $sql );
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Check and add missing columns to user_item_results table.
		 *
		 * @since 4.5.0
		 * @return void
		 */
		private function check_and_add_columns_user_item_results() {
			try {
				$table_name = $this->lp_db->tb_lp_user_item_results;

				// Define columns from tables-v5.php
				$columns = [
					'user_id'        => 'bigint(20) unsigned NOT NULL DEFAULT \'0\'',
					'guest_key'      => 'varchar(64) not null default \'\' COMMENT \'Key to identify users not logged in.\'',
					'item_id'        => 'bigint(20) unsigned NOT NULL DEFAULT \'0\'',
					'item_type'      => 'varchar(45) NOT NULL DEFAULT \'\'',
					'start_time'     => 'datetime NULL DEFAULT NULL',
					'end_time'       => 'datetime NULL DEFAULT NULL',
					'status'         => 'varchar(45) NOT NULL DEFAULT \'\'',
					'graduation'     => 'varchar(20) NULL DEFAULT NULL',
					'ref_id'         => 'bigint(20) unsigned NOT NULL DEFAULT \'0\'',
					'ref_type'       => 'varchar(45) DEFAULT \'\'',
					'parent_result_id' => 'bigint(20) unsigned NOT NULL DEFAULT \'0\'',
					'extra_data'     => 'longtext COMMENT \'Store more data type JSON.\'',
				];

				// Add each column if it doesn't exist
				foreach ( $columns as $column_name => $column_type ) {
					$this->lp_db->add_col_table( $table_name, $column_name, $column_type );
				}
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Check and add missing columns to user_items table.
		 * Fresh install creates table from tables-v4 (no column extra_data) and sets db_version = 6,
		 * so upgrade 6 (add column extra_data) is never run.
		 *
		 * @since 4.5.0
		 * @return void
		 */
		private function check_and_add_columns_user_items() {
			try {
				$this->lp_db->add_col_table(
					$this->lp_db->tb_lp_user_items,
					'extra_data',
					'longtext COMMENT \'Store more data type JSON.\''
				);
			} catch ( Throwable $e ) {
				error_log( $e->getMessage() );
			}
		}

		/**
		 * Create default pages for LP
		 */
		public static function create_pages() {
			$pages = self::$_pages;

			try {
				foreach ( $pages as $page ) {
					// Check if page has already existed
					$page_id = get_option( "learn_press_{$page}_page_id", false );

					if ( $page_id && get_post_type( $page_id ) === 'page' && get_post_status( $page_id ) == 'publish' ) {
						continue;
					}

					if ( $page === 'courses' ) {
						$page_title = 'Courses';
						//$page_slug  = $page;
					} elseif ( 'single_instructor' === $page ) {
						$page_title = 'Instructor';
						//$page_slug  = 'instructor';
					} elseif ( 'instructors' === $page ) {
						$page_title = 'Instructors';
						//$page_slug  = $page;
					} elseif ( 'become_a_teacher' === $page ) {
						$page_title = 'Become an Instructor';
						//$page_slug  = $page;
					} elseif ( 'term_conditions' === $page ) {
						$page_title = 'Terms and Conditions';
						//$page_slug  = $page;
					} else {
						$page_title = ucwords( str_replace( '_', ' ', $page ) );
						//$page_slug  = 'lp-' . str_replace( '_', '-', $page );
					}

					$data_create_page = array(
						'post_title' => $page_title,
						//'post_name'  => $page_slug,
					);
					LP_Helper::create_page( $data_create_page, "learn_press_{$page}_page_id" );
				}
			} catch ( Exception $ex ) {
				error_log( $ex->getMessage() );
			}
		}

		/**
		 * Check installed all tables required for LearnPress.
		 *
		 * @return bool
		 */
		public function tables_install_done(): bool {
			$install_done = 'yes' === get_option( 'learn_press_check_tables', 'no' );
			if ( ! $install_done ) {
				$this->create_tables();
				$install_done = 'yes' === get_option( 'learn_press_check_tables', 'no' );
			}

			return $install_done;
		}
	}
}
