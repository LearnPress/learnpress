<?php
/**
 * List tables for the database
 *
 * @version 4
 * @since 4.1.6.4
 * @version 1.0.1
 */

use LearnPress\Databases\DataBase;

$lp_db = DataBase::getInstance();

$collate = $lp_db->wpdb->has_cap( 'collation' ) ? $lp_db->wpdb->get_charset_collate() : '';

// Max DB index length. See wp_get_db_schema().
$max_index_length = 191;

return array(
	$lp_db->tb_lp_order_items         => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_order_items} (
			order_item_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_item_name longtext NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			item_type varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY (order_item_id),
		    KEY order_id (order_id),
		    KEY item_id (item_id),
		    KEY item_type (item_type)
		) $collate;
	",
	$lp_db->tb_lp_order_itemmeta      => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_order_itemmeta} (
			meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			learnpress_order_item_id bigint(20) unsigned NOT NULL DEFAULT '0',
			meta_key varchar(255) NOT NULL DEFAULT '',
			meta_value varchar(255) NULL,
			extra_value longtext,
			PRIMARY KEY (meta_id),
	        KEY learnpress_order_item_id (learnpress_order_item_id),
	        KEY meta_key (meta_key({$max_index_length})),
	        KEY meta_value (meta_value({$max_index_length}))
		) $collate;
	",
	$lp_db->tb_lp_question_answers    => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_question_answers} (
			question_answer_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			question_id bigint(20) unsigned NOT NULL DEFAULT '0',
			title text NOT NULL,
			`value` varchar(32) NOT NULL,
			`order` bigint(20) unsigned NOT NULL DEFAULT '1',
			is_true varchar(3),
			PRIMARY KEY (question_answer_id),
			KEY question_id (question_id)
		) $collate;
	",
	$lp_db->tb_lp_question_answer_config    => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_question_answer_config} (
			question_answer_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			question_id bigint(20) unsigned NOT NULL DEFAULT '0',
			answers longtext NOT NULL COMMENT 'Store answers of question in JSON format.',
			primary key (question_answer_id),
			KEY question_id (question_id)
		) $collate;
	",
	$lp_db->tb_lp_question_answermeta => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_question_answermeta} (
			meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			learnpress_question_answer_id bigint(20) unsigned NOT NULL,
			meta_key varchar(255) NOT NULL DEFAULT '',
			meta_value longtext NULL,
			PRIMARY KEY (meta_id),
			KEY question_answer_meta (learnpress_question_answer_id, meta_key(150))
		) $collate;
	",
	$lp_db->tb_lp_quiz_questions      => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_quiz_questions} (
			quiz_question_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			quiz_id bigint(20) unsigned NOT NULL DEFAULT '0',
			question_id bigint(20) unsigned NOT NULL DEFAULT '0',
			question_order bigint(20) unsigned NOT NULL DEFAULT '1',
			PRIMARY KEY (quiz_question_id),
			KEY quiz_id (quiz_id),
			KEY question_id (question_id)
		) $collate;
	",
	$lp_db->tb_lp_section_items       => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_section_items} (
			section_item_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			section_id bigint(20) unsigned NOT NULL DEFAULT '0',
			item_id bigint(20) unsigned NOT NULL DEFAULT '0',
			item_order bigint(20) unsigned NOT NULL DEFAULT '0',
			item_type varchar(45),
			PRIMARY KEY (section_item_id),
			KEY section_item (`section_id`, `item_id`)
		) $collate;
	",
	$lp_db->tb_lp_sections            => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_sections} (
			section_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			section_name varchar(255) NOT NULL DEFAULT '',
			section_course_id bigint(20) unsigned NOT NULL DEFAULT '0',
			section_order bigint(10) unsigned NOT NULL DEFAULT '1',
			section_description longtext NOT NULL,
			PRIMARY KEY (section_id),
			KEY section_course_id (section_course_id)
		) $collate;
	",
	$lp_db->tb_lp_sessions            => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_sessions} (
			session_id bigint(20) NOT NULL AUTO_INCREMENT,
			session_key char(32) NOT NULL,
			session_value longtext NOT NULL,
			session_expiry bigint(20) NOT NULL,
			UNIQUE KEY session_id (session_id),
			PRIMARY KEY (session_key)
		) $collate;
	",
	$lp_db->tb_lp_user_items          => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_user_items} (
			user_item_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT '0',
			item_id bigint(20) unsigned NOT NULL DEFAULT '0',
			start_time datetime NULL DEFAULT NULL,
			end_time datetime NULL DEFAULT NULL,
			item_type varchar(45) NOT NULL DEFAULT '',
			status varchar(45) NOT NULL DEFAULT '',
			graduation varchar(20) NULL DEFAULT NULL,
			access_level int(3) NOT NULL DEFAULT 50,
			ref_id bigint(20) unsigned NOT NULL DEFAULT '0',
			ref_type varchar(45) DEFAULT '',
			parent_id bigint(20) unsigned NOT NULL DEFAULT '0',
			extra_data longtext COMMENT 'Store more data type JSON.',
			PRIMARY KEY (user_item_id),
			KEY parent_id (parent_id),
			KEY user_id (user_id),
			KEY item_id (item_id),
			KEY item_type (item_type),
			KEY ref_id (ref_id),
			KEY ref_type (ref_type),
			KEY status (status)
		) $collate;
	",
	$lp_db->tb_lp_user_itemmeta       => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_user_itemmeta} (
			meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			learnpress_user_item_id bigint(20) unsigned NOT NULL,
			meta_key varchar(255) NOT NULL DEFAULT '',
			meta_value varchar(255) NULL,
			extra_value longtext NULL,
			PRIMARY KEY (meta_id),
			KEY learnpress_user_item_id (learnpress_user_item_id),
            KEY meta_key (meta_key({$max_index_length})),
            KEY meta_value (meta_value({$max_index_length}))
		) $collate;
	",
	$lp_db->tb_lp_user_item_results   => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_user_item_results} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_item_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT '0',
			guest_key varchar(64) not null default '' COMMENT 'Key to identify users not logged in.',
			item_id bigint(20) unsigned NOT NULL DEFAULT '0',
			item_type varchar(45) NOT NULL DEFAULT '',
			start_time datetime NULL DEFAULT NULL,
			end_time datetime NULL DEFAULT NULL,
			status varchar(45) NOT NULL DEFAULT '',
			graduation varchar(20) NULL DEFAULT NULL,
			ref_id bigint(20) unsigned NOT NULL DEFAULT '0',
			ref_type varchar(45) DEFAULT '',
			parent_result_id bigint(20) unsigned NOT NULL DEFAULT '0',
			`result` longtext COMMENT 'Store result of user item typ JSON.',
			extra_data longtext COMMENT 'Store more data type JSON.',
			PRIMARY KEY (id),
			KEY user_item_id (user_item_id)
		) $collate;
	",
	$lp_db->tb_lp_files               => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_files} (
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
		) $collate;
	",
	$lp_db->tb_lp_courses             => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_courses} (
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
		) $collate;
	",
	$lp_db->tb_lp_mcp_api_keys        => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_mcp_api_keys} (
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
		) $collate;
	",
	$lp_db->tb_lp_webhooks            => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_webhooks} (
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
		) $collate;
	",
	$lp_db->tb_lp_notes               => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_notes} (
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
		) $collate;
	",
	$lp_db->tb_lp_notification_messages => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_notification_messages} (
			notification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(100) NOT NULL DEFAULT '',
			payload longtext NOT NULL COMMENT 'JSON data.',
			event_key varchar(191) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY (notification_id),
			UNIQUE KEY event_key (event_key),
			KEY type (type),
			KEY created_at (created_at)
		) $collate;
	",
	$lp_db->tb_lp_notification_users  => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_notification_users} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			read_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY user_notification (user_id, notification_id),
			KEY user_inbox_list (user_id, id),
			KEY user_unread_count (user_id, read_at),
			KEY notification_id (notification_id)
		) $collate;
	",
	$lp_db->tb_lp_mini_apps           => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_mini_apps} (
			app_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(200) NOT NULL DEFAULT '',
			author_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			payload longtext NULL COMMENT 'JSON, working copy.',
			published_payload longtext NULL COMMENT 'JSON, what users run.',
			previous_payload longtext NULL COMMENT 'JSON, what users ran before published_payload.',
			published_version int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Number of published_payload, 0: never published.',
			access longtext NULL COMMENT 'JSON, roles and user IDs.',
			created_at datetime NOT NULL,
			updated_at datetime NULL DEFAULT NULL,
			published_at datetime NULL DEFAULT NULL,
			PRIMARY KEY (app_id),
			KEY status (status),
			KEY author_id (author_id)
		) $collate;
	",
	$lp_db->tb_lp_mini_app_messages   => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_lp_mini_app_messages} (
			message_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			app_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			role varchar(20) NOT NULL DEFAULT 'user',
			content longtext NOT NULL,
			attachment_ids varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY (message_id),
			KEY app_message (app_id, message_id)
		) $collate;
	",
	$lp_db->tb_thim_cache             => "
		CREATE TABLE IF NOT EXISTS {$lp_db->tb_thim_cache} (
			key_cache VARCHAR (100) NOT NULL UNIQUE,
			value LONGTEXT NOT NULL,
			expiration VARCHAR (50),
			PRIMARY KEY (key_cache)
		) $collate;
	",
);
