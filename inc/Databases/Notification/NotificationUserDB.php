<?php

namespace LearnPress\Databases\Notification;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\FilterBase;
use LearnPress\Filters\Notification\NotificationUserFilter;
use LearnPress\Helpers\LPDateTime;
use LP_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Database access for the learnpress_notification_users table.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationUserDB extends DataBase {
	const MAX_BATCH_LIMIT = 500;
	const MAX_INBOX_LIMIT = 100;

	/**
	 * @var self|null
	 */
	private static $_instance;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function getInstance(): self {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}

		return self::$_instance;
	}

	/**
	 * Query notification recipient rows.
	 *
	 * @param NotificationUserFilter $filter     Recipient query filter.
	 * @param int                $total_rows Total matching rows when count is requested.
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 */
	public function get_user_notifications( NotificationUserFilter $filter, int &$total_rows = 0 ) {
		$filter->all_fields = NotificationUserFilter::ALL_FIELDS;

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_notification_users;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'u';
		}

		$alias = $filter->collection_alias;

		if ( empty( $filter->only_fields ) ) {
			$filter->fields = array_merge( $filter->all_fields, $filter->fields );
			$filter->fields = array_map(
				static function ( $field ) use ( $alias ) {
					return false === strpos( $field, '.' ) && false === strpos( $field, '(' ) ? "{$alias}.{$field}" : $field;
				},
				$filter->fields
			);
		}

		if ( isset( $filter->id ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.id = %d", (int) $filter->id );
		}

		if ( ! empty( $filter->ids ) ) {
			$ids = $this->sanitize_ids( $filter->ids );
			if ( ! empty( $ids ) ) {
				$ids_format = LP_Helper::db_format_array( $ids, '%d' );
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
				$filter->where[] = $this->wpdb->prepare( "AND {$alias}.id IN ({$ids_format})", $ids );
			}
		}

		if ( isset( $filter->user_id ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.user_id = %d", (int) $filter->user_id );
		}

		if ( ! empty( $filter->user_ids ) ) {
			$user_ids = $this->sanitize_ids( $filter->user_ids );
			if ( ! empty( $user_ids ) ) {
				$ids_format = LP_Helper::db_format_array( $user_ids, '%d' );
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
				$filter->where[] = $this->wpdb->prepare( "AND {$alias}.user_id IN ({$ids_format})", $user_ids );
			}
		}

		if ( isset( $filter->notification_id ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id = %d", (int) $filter->notification_id );
		}

		if ( ! empty( $filter->notification_ids ) ) {
			$notification_ids = $this->sanitize_ids( $filter->notification_ids );
			if ( ! empty( $notification_ids ) ) {
				$ids_format = LP_Helper::db_format_array( $notification_ids, '%d' );
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
				$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id IN ({$ids_format})", $notification_ids );
			}
		}

		if ( $filter->only_unread ) {
			$filter->where[] = "AND {$alias}.read_at IS NULL";
		}

		if ( $filter->only_read ) {
			$filter->where[] = "AND {$alias}.read_at IS NOT NULL";
		}

		$filter = apply_filters( 'learn-press/notification/user-query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Attach recipients in bounded batches, returning the number of new rows.
	 *
	 * A user holds one row per message (UNIQUE `user_notification`): `INSERT IGNORE`
	 * skips users already attached, so no lookup is needed.
	 *
	 * @param array<string, mixed> $data Keys:
	 *                                   - notification_id (int): notification ID.
	 *                                   - receiver_ids (int[]): recipient user IDs.
	 *                                   - created_at (string, optional): UTC `Y-m-d H:i:s`.
	 *
	 * @return int Number of new rows.
	 * @throws Exception
	 */
	public function insert_recipients( array $data = [] ): int {
		$notification_id = (int) ( $data['notification_id'] ?? 0 );
		$ids             = $this->sanitize_ids( (array) ( $data['receiver_ids'] ?? [] ) );
		if ( $notification_id <= 0 || empty( $ids ) ) {
			return 0;
		}

		$created_at = trim( (string) ( $data['created_at'] ?? '' ) );
		$created_at = '' !== $created_at ? $created_at : gmdate( LPDateTime::FORMAT_MYSQL );
		$inserted   = 0;

		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$tuples = array();
			$values = array();
			foreach ( $chunk as $uid ) {
				$tuples[] = '(%d, %d, %s)';
				$values[] = $notification_id;
				$values[] = $uid;
				$values[] = $created_at;
			}

			$tuples_sql = implode( ', ', $tuples );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Each tuple uses fixed (%d, %d, %s) placeholders.
			$query = $this->wpdb->prepare(
				"INSERT IGNORE INTO {$this->tb_lp_notification_users} (notification_id, user_id, created_at) VALUES {$tuples_sql}",
				$values
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $this->wpdb->query( $query );
			$this->check_execute_has_error();

			$inserted += (int) $rows;
		}

		return $inserted;
	}

	/**
	 * Fetch the newest inbox rows for a user, ordered by recipient ID.
	 *
	 * @param int  $user_id     User ID.
	 * @param int  $limit       Maximum rows to fetch (clamped to 1..100).
	 * @param bool $only_unread Only unread rows (the "Unread" tab).
	 *
	 * @return object[]
	 * @throws Exception
	 */
	public function get_inbox_rows( int $user_id, int $limit = 20, bool $only_unread = false ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$limit = $this->clamp_inbox_limit( $limit );

		$filter                   = new NotificationUserFilter();
		$filter->collection       = $this->tb_lp_notification_users;
		$filter->collection_alias = 'u';
		$filter->join[]           = "INNER JOIN {$this->tb_lp_notification_messages} AS m ON m.notification_id = u.notification_id";
		$filter->user_id          = $user_id;
		$filter->only_unread      = $only_unread;
		$filter->only_fields      = array(
			'u.id',
			'u.notification_id',
			'u.user_id',
			'u.read_at',
			'u.created_at',
			'm.type',
			'm.payload',
			'm.event_key',
			'm.created_at AS message_created_at',
		);

		$filter->order_by        = 'u.id';
		$filter->order           = FilterBase::ORDER_DESC;
		$filter->limit           = $limit;
		$filter->page            = 1;
		$filter->run_query_count = false;

		$rows = $this->get_user_notifications( $filter );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One numbered page of a user's inbox with status, search and type (Profile table).
	 *
	 * @param int    $user_id    User ID.
	 * @param array  $args       status: all|unread|read, type, course_id, course_search (name contains), paged, per_page.
	 * @param int    $total_rows Total matching rows.
	 *
	 * @return object[]
	 * @throws Exception
	 */
	public function get_notifications_by_user( int $user_id, array $args, int &$total_rows = 0 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$type          = (string) ( $args['type'] ?? '' );
		$course_id     = max( 0, (int) ( $args['course_id'] ?? 0 ) );
		$course_search = (string) ( $args['course_search'] ?? '' );

		$filter                   = new NotificationUserFilter();
		$filter->collection       = $this->tb_lp_notification_users;
		$filter->collection_alias = 'u';
		$filter->join[]           = "INNER JOIN {$this->tb_lp_notification_messages} AS m ON m.notification_id = u.notification_id";
		$filter->user_id          = $user_id;
		$filter->only_unread      = 'unread' === ( $args['status'] ?? '' );
		$filter->only_read        = 'read' === ( $args['status'] ?? '' );
		$filter->only_fields      = array(
			'u.id',
			'u.notification_id',
			'u.user_id',
			'u.read_at',
			'u.created_at',
			'm.type',
			'm.payload',
			'm.event_key',
			'm.created_at AS message_created_at',
		);

		if ( '' !== $type ) {
			$filter->where[] = $this->wpdb->prepare( 'AND m.type = %s', $type );
		}

		if ( $course_id > 0 ) {
			$course_id_sql = $this->payload_id_sql( 'course_id' );
			$order_id_sql  = $this->payload_id_sql( 'order_id' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed SQL fragments, values are placeholders.
			$filter->where[] = $this->wpdb->prepare(
				"AND ( {$course_id_sql} = %d
				OR EXISTS ( SELECT 1 FROM {$this->tb_lp_order_items} AS oi WHERE oi.order_id = {$order_id_sql} AND oi.item_id = %d ) )",
				$course_id,
				$course_id
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( '' !== $course_search ) {
			// shortcut: parses JSON per row of the user, add indexed ID columns if inboxes get large.
			$like          = '%' . $this->wpdb->esc_like( $course_search ) . '%';
			$course_id_sql = $this->payload_id_sql( 'course_id' );
			$order_id_sql  = $this->payload_id_sql( 'order_id' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed SQL fragments, values are placeholders.
			$filter->where[] = $this->wpdb->prepare(
				"AND ( EXISTS ( SELECT 1 FROM {$this->tb_posts} AS p WHERE p.ID = {$course_id_sql} AND p.post_type = 'lp_course' AND p.post_title LIKE %s )
				OR EXISTS ( SELECT 1 FROM {$this->tb_lp_order_items} AS oi WHERE oi.order_id = {$order_id_sql} AND oi.order_item_name LIKE %s ) )",
				$like,
				$like
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$filter->order_by = 'u.id';
		$filter->order    = FilterBase::ORDER_DESC;

		$filter->limit           = $this->clamp_inbox_limit( (int) ( $args['per_page'] ?? 20 ) );
		$filter->page            = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$filter->run_query_count = true;

		$rows = $this->get_user_notifications( $filter, $total_rows );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count notifications of a user: all and unread, in one index-only
	 * query on `user_unread_count` (user_id, read_at).
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array{total:int, unread:int}
	 * @throws Exception
	 */
	public function count_inbox( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array(
				'total'  => 0,
				'unread' => 0,
			);
		}

		$query = $this->wpdb->prepare(
			"SELECT COUNT(*) AS total, COALESCE(SUM(read_at IS NULL), 0) AS unread
			FROM {$this->tb_lp_notification_users}
			WHERE user_id = %d",
			$user_id
		);

		$row = $this->wpdb->get_row( $query );
		$this->check_execute_has_error();

		return array(
			'total'  => max( 0, (int) ( $row->total ?? 0 ) ),
			'unread' => max( 0, (int) ( $row->unread ?? 0 ) ),
		);
	}

	/**
	 * Count unread notifications for a user.
	 * Index-only on `user_unread_count`: no join to the messages table.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int
	 * @throws Exception
	 */
	public function count_unread( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		$query = $this->wpdb->prepare(
			"SELECT COUNT(*)
			FROM {$this->tb_lp_notification_users}
			WHERE user_id = %d
				AND read_at IS NULL",
			$user_id
		);

		$count = $this->wpdb->get_var( $query );
		$this->check_execute_has_error();

		return max( 0, (int) $count );
	}

	/**
	 * Mark all unread notifications as read for $user_id.
	 *
	 * @param int    $user_id User ID.
	 * @param string $read_at UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return int Number of updated rows.
	 * @throws Exception
	 */
	public function mark_all_read( int $user_id, string $read_at = '' ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		$read_at = '' !== trim( $read_at ) ? trim( $read_at ) : gmdate( 'Y-m-d H:i:s' );

		$filter             = new NotificationUserFilter();
		$filter->collection = $this->tb_lp_notification_users;
		$filter->set[]      = $this->wpdb->prepare( 'read_at = %s', $read_at );
		$filter->where[]    = $this->wpdb->prepare( 'AND user_id = %d', $user_id );
		$filter->where[]    = 'AND read_at IS NULL';

		$updated = $this->update_execute( $filter );

		return $updated > 0 ? (int) $updated : 0;
	}

	/**
	 * Delete one recipient row of $user_id, strictly scoped to the user.
	 *
	 * @param int $user_id User ID.
	 * @param int $id      Recipient row ID.
	 *
	 * @return int Number of deleted rows (0 or 1).
	 * @throws Exception
	 */
	public function delete( int $user_id, int $id ): int {
		if ( $user_id <= 0 || $id <= 0 ) {
			return 0;
		}

		$filter             = new NotificationUserFilter();
		$filter->collection = $this->tb_lp_notification_users;
		$filter->where[]    = $this->wpdb->prepare( 'AND user_id = %d', $user_id );
		$filter->where[]    = $this->wpdb->prepare( 'AND id = %d', $id );

		$deleted = $this->delete_execute( $filter );

		return $deleted > 0 ? (int) $deleted : 0;
	}

	/**
	 * Fetch a bounded batch of recipient rows (`id`, `notification_id`) for a user (for deleted_user cleanup).
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Batch limit (clamped to 1..500).
	 *
	 * @return object[]
	 * @throws Exception
	 */
	public function get_user_rows_batch( int $user_id, int $limit = self::MAX_BATCH_LIMIT ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$limit = max( 1, min( $limit, self::MAX_BATCH_LIMIT ) );

		$query = $this->wpdb->prepare(
			"SELECT id, notification_id
			FROM {$this->tb_lp_notification_users}
			WHERE user_id = %d
			ORDER BY id ASC
			LIMIT %d",
			$user_id,
			$limit
		);

		$rows = $this->wpdb->get_results( $query );
		$this->check_execute_has_error();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch a bounded batch of recipient rows, read or unread, of messages created before a date.
	 * Uses KEY created_at of the messages table.
	 *
	 * @param string $before UTC `Y-m-d H:i:s`.
	 * @param int    $limit  Batch limit (clamped to 1..500).
	 *
	 * @return object[] Rows with `id` and `notification_id`.
	 * @throws Exception
	 */
	public function get_expired_rows_batch( string $before, int $limit = self::MAX_BATCH_LIMIT ): array {
		$query = $this->wpdb->prepare(
			"SELECT u.id, u.notification_id
			FROM {$this->tb_lp_notification_messages} AS m
			INNER JOIN {$this->tb_lp_notification_users} AS u ON u.notification_id = m.notification_id
			WHERE m.created_at < %s
			LIMIT %d",
			$before,
			max( 1, min( $limit, self::MAX_BATCH_LIMIT ) )
		);

		$rows = $this->wpdb->get_results( $query );
		$this->check_execute_has_error();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fetch a bounded batch of read recipient rows of all users.
	 * shortcut: no index on read_at alone, add one if the manual cleanup gets slow on large tables.
	 *
	 * @param int $limit Batch limit (clamped to 1..500).
	 *
	 * @return object[] Rows with `id` and `notification_id`.
	 * @throws Exception
	 */
	public function get_read_rows_batch( int $limit = self::MAX_BATCH_LIMIT ): array {
		$query = $this->wpdb->prepare(
			"SELECT id, notification_id
			FROM {$this->tb_lp_notification_users}
			WHERE read_at IS NOT NULL
			LIMIT %d",
			max( 1, min( $limit, self::MAX_BATCH_LIMIT ) )
		);

		$rows = $this->wpdb->get_results( $query );
		$this->check_execute_has_error();

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete every recipient row.
	 *
	 * @throws Exception
	 */
	public function empty_table(): void {
		$this->wpdb->query( "TRUNCATE TABLE {$this->tb_lp_notification_users}" );
		$this->check_execute_has_error();
	}

	/**
	 * Delete recipient rows by primary key `id` in bounded chunks.
	 *
	 * @param int[] $ids Recipient row IDs.
	 *
	 * @return int Total deleted rows.
	 * @throws Exception
	 */
	public function delete_by_ids( array $ids ): int {
		$ids = $this->sanitize_ids( $ids );
		if ( empty( $ids ) ) {
			return 0;
		}

		$total_deleted = 0;
		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$filter             = new NotificationUserFilter();
			$filter->collection = $this->tb_lp_notification_users;
			$ids_format         = LP_Helper::db_format_array( $chunk, '%d' );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
			$filter->where[] = $this->wpdb->prepare( "AND id IN ({$ids_format})", $chunk );
			$deleted         = $this->delete_execute( $filter );
			if ( $deleted > 0 ) {
				$total_deleted += (int) $deleted;
			}
		}

		return $total_deleted;
	}

	/**
	 * SQL reading a numeric ID of the message payload, NULL when the payload has no such key.
	 * Not use JSON_EXTRACT: it needs MySQL 5.7.8+. CAST reads the digits right after the key,
	 * so the ID must be saved as int, not string.
	 *
	 * @param string $key Fixed payload key, never user input.
	 *
	 * @return string
	 */
	protected function payload_id_sql( string $key ): string {
		return "NULLIF( CAST( SUBSTRING_INDEX( m.payload, '\"{$key}\":', -1 ) AS UNSIGNED ), 0 )";
	}

	/**
	 * Normalize an array of positive unique integers.
	 *
	 * @param array $ids Raw IDs.
	 *
	 * @return int[]
	 */
	protected function sanitize_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) ) {
				$val = (int) $id;
				if ( $val > 0 ) {
					$clean[ $val ] = $val;
				}
			}
		}

		return array_values( $clean );
	}

	/**
	 * Clamp inbox query limit to 1..MAX_INBOX_LIMIT.
	 *
	 * @param int $limit Requested limit.
	 *
	 * @return int
	 */
	protected function clamp_inbox_limit( int $limit ): int {
		if ( $limit <= 0 ) {
			return 1;
		}

		return min( $limit, self::MAX_INBOX_LIMIT );
	}
}
