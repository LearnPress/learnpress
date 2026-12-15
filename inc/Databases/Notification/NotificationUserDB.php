<?php

namespace LearnPress\Databases\Notification;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\FilterBase;
use LearnPress\Filters\Notification\NotificationUserFilter;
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

		if ( empty( $filter->only_fields ) ) {
			$filter->fields = array_merge( $filter->all_fields, $filter->fields );
			$alias          = $filter->collection_alias;
			$filter->fields = array_map(
				static function ( $field ) use ( $alias ) {
					return false === strpos( $field, '.' ) && false === strpos( $field, '(' ) ? "{$alias}.{$field}" : $field;
				},
				$filter->fields
			);
		}

		$this->add_where_conditions( $filter );

		$filter = apply_filters( 'learn-press/notification/user-query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Get a recipient row by its primary key.
	 *
	 * @param int $id Recipient row ID.
	 *
	 * @return object|null
	 * @throws Exception
	 */
	public function get_by_id( int $id ) {
		if ( $id <= 0 ) {
			return null;
		}

		$filter                  = new NotificationUserFilter();
		$filter->id              = $id;
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$rows                    = $this->get_user_notifications( $filter );

		return is_array( $rows ) && ! empty( $rows ) ? reset( $rows ) : null;
	}

	/**
	 * Get a recipient row scoped to both user_id and notification_id.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return object|null
	 * @throws Exception
	 */
	public function get_by_user_and_notification( int $user_id, int $notification_id ) {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return null;
		}

		$filter                  = new NotificationUserFilter();
		$filter->user_id         = $user_id;
		$filter->notification_id = $notification_id;
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$rows                    = $this->get_user_notifications( $filter );

		return is_array( $rows ) && ! empty( $rows ) ? reset( $rows ) : null;
	}

	/**
	 * Find which candidate user IDs are already attached to a notification.
	 *
	 * @param int   $notification_id Notification ID.
	 * @param int[] $user_ids        Candidate user IDs.
	 *
	 * @return int[] Existing user IDs.
	 * @throws Exception
	 */
	public function get_existing_user_ids( int $notification_id, array $user_ids ): array {
		$ids = $this->sanitize_ids( $user_ids );
		if ( $notification_id <= 0 || empty( $ids ) ) {
			return array();
		}

		$existing = array();
		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$ids_format = LP_Helper::db_format_array( $chunk, '%d' );
			$params     = array_merge( array( $notification_id ), $chunk );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
			$query = $this->wpdb->prepare(
				"SELECT user_id
				FROM {$this->tb_lp_notification_users}
				WHERE notification_id = %d AND user_id IN ({$ids_format})",
				$params
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$rows = $this->wpdb->get_results( $query );
			$this->check_execute_has_error();

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$existing[] = (int) $row->user_id;
				}
			}
		}

		return array_values( array_unique( $existing ) );
	}

	/**
	 * Attach recipients in bounded batches using INSERT IGNORE so existing read/archive state
	 * is never reset on retries, returning only the newly inserted user IDs.
	 *
	 * @param int    $notification_id Notification ID.
	 * @param int[]  $user_ids        Recipient user IDs.
	 * @param string $created_at      UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return int[] Newly inserted user IDs.
	 * @throws Exception
	 */
	public function insert_recipients_ignore( int $notification_id, array $user_ids, string $created_at = '' ): array {
		$ids = $this->sanitize_ids( $user_ids );
		if ( $notification_id <= 0 || empty( $ids ) ) {
			return array();
		}

		$created_at = '' !== trim( $created_at ) ? trim( $created_at ) : gmdate( 'Y-m-d H:i:s' );
		$inserted   = array();

		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$existing  = $this->get_existing_user_ids( $notification_id, $chunk );
			$to_insert = array_values( array_diff( $chunk, $existing ) );

			if ( empty( $to_insert ) ) {
				continue;
			}

			$tuples = array();
			$values = array();
			foreach ( $to_insert as $uid ) {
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
			$affected = (int) $this->wpdb->query( $query );
			$this->check_execute_has_error();

			if ( $affected <= 0 ) {
				continue;
			}

			if ( $affected === count( $to_insert ) ) {
				foreach ( $to_insert as $uid ) {
					$inserted[] = $uid;
				}
			} else {
				// Partial concurrent race: verify which of $to_insert are now present, capped cleanly.
				$now_present = $this->get_existing_user_ids( $notification_id, $to_insert );
				foreach ( array_slice( $now_present, 0, $affected ) as $uid ) {
					$inserted[] = $uid;
				}
			}
		}

		return array_values( array_unique( $inserted ) );
	}

	/**
	 * Fetch inbox rows for a user (non-archived), ordered newest-first by recipient ID
	 * with cursor pagination (`u.id < before_id`).
	 *
	 * @param int  $user_id     User ID.
	 * @param int  $limit       Maximum rows to fetch (clamped to 1..100).
	 * @param int  $before_id   Cursor recipient ID (`0` = first page).
	 * @param bool $only_unread Only unread rows (the "Unread" tab).
	 *
	 * @return object[]
	 * @throws Exception
	 */
	public function get_inbox_rows( int $user_id, int $limit = 20, int $before_id = 0, bool $only_unread = false ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$limit = $this->clamp_inbox_limit( $limit );

		$filter                   = new NotificationUserFilter();
		$filter->collection       = $this->tb_lp_notification_users;
		$filter->collection_alias = 'u';
		$filter->join_message     = true;
		$filter->user_id          = $user_id;
		$filter->exclude_archived = true;
		$filter->only_unread      = $only_unread;
		$filter->only_fields      = array(
			'u.id',
			'u.notification_id',
			'u.user_id',
			'u.read_at',
			'u.archived_at',
			'u.created_at',
			'm.type',
			'm.payload',
			'm.event_key',
			'm.created_at AS message_created_at',
		);

		if ( $before_id > 0 ) {
			$filter->before_id = $before_id;
		}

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
	 * @param array  $args       status: all|unread|read, search, type, paged, per_page.
	 * @param int    $total_rows Total matching rows.
	 *
	 * @return object[]
	 * @throws Exception
	 */
	public function get_inbox_page( int $user_id, array $args, int &$total_rows = 0 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$filter                   = new NotificationUserFilter();
		$filter->collection       = $this->tb_lp_notification_users;
		$filter->collection_alias = 'u';
		$filter->join_message     = true;
		$filter->user_id          = $user_id;
		$filter->course_id        = max( 0, (int) ( $args['course_id'] ?? 0 ) );
		$filter->exclude_archived = true;
		$filter->type             = (string) ( $args['type'] ?? '' );
		$filter->only_unread      = 'unread' === ( $args['status'] ?? '' );
		$filter->only_read        = 'read' === ( $args['status'] ?? '' );
		$filter->search           = (string) ( $args['search'] ?? '' );
		$filter->only_fields      = array(
			'u.id',
			'u.notification_id',
			'u.user_id',
			'u.read_at',
			'u.archived_at',
			'u.created_at',
			'm.type',
			'm.payload',
			'm.event_key',
			'm.created_at AS message_created_at',
		);

		$filter->order_by = 'u.id';
		$filter->order    = NotificationUserFilter::ORDER_DESC;

		$filter->limit           = $this->clamp_inbox_limit( (int) ( $args['per_page'] ?? 20 ) );
		$filter->page            = max( 1, (int) ( $args['paged'] ?? 1 ) );
		$filter->run_query_count = true;

		$rows = $this->get_user_notifications( $filter, $total_rows );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count non-archived notifications of a user: all and unread, in one index-only
	 * query on `user_unread_count` (user_id, archived_at, read_at).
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
			WHERE user_id = %d
				AND archived_at IS NULL",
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
	 * Count unread, non-archived notifications for a user.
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
				AND archived_at IS NULL
				AND read_at IS NULL",
			$user_id
		);

		$count = $this->wpdb->get_var( $query );
		$this->check_execute_has_error();

		return max( 0, (int) $count );
	}

	/**
	 * Mark a single inbox notification as read, strictly scoped to $user_id.
	 *
	 * @param int    $user_id         User ID.
	 * @param int    $notification_id Notification ID.
	 * @param string $read_at         UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return int Number of updated rows (0 or 1).
	 * @throws Exception
	 */
	public function mark_read( int $user_id, int $notification_id, string $read_at = '' ): int {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return 0;
		}

		$read_at = '' !== trim( $read_at ) ? trim( $read_at ) : gmdate( 'Y-m-d H:i:s' );

		$filter             = new NotificationUserFilter();
		$filter->collection = $this->tb_lp_notification_users;
		$filter->set[]      = $this->wpdb->prepare( 'read_at = %s', $read_at );
		$filter->where[]    = $this->wpdb->prepare( 'AND user_id = %d', $user_id );
		$filter->where[]    = $this->wpdb->prepare( 'AND notification_id = %d', $notification_id );
		$filter->where[]    = 'AND archived_at IS NULL';
		$filter->where[]    = 'AND read_at IS NULL';

		$updated = $this->update_execute( $filter );

		return $updated > 0 ? (int) $updated : 0;
	}

	/**
	 * Mark one read, non-archived notification as unread again for $user_id.
	 *
	 * @param int $user_id         User ID.
	 * @param int $notification_id Notification ID.
	 *
	 * @return int Number of updated rows.
	 * @throws Exception
	 */
	public function mark_unread( int $user_id, int $notification_id ): int {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return 0;
		}

		$filter             = new NotificationUserFilter();
		$filter->collection = $this->tb_lp_notification_users;
		$filter->set[]      = 'read_at = NULL';
		$filter->where[]    = $this->wpdb->prepare( 'AND user_id = %d', $user_id );
		$filter->where[]    = $this->wpdb->prepare( 'AND notification_id = %d', $notification_id );
		$filter->where[]    = 'AND archived_at IS NULL';
		$filter->where[]    = 'AND read_at IS NOT NULL';

		$updated = $this->update_execute( $filter );

		return $updated > 0 ? (int) $updated : 0;
	}

	/**
	 * Mark all unread, non-archived notifications as read for $user_id.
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
		$filter->where[]    = 'AND archived_at IS NULL';
		$filter->where[]    = 'AND read_at IS NULL';

		$updated = $this->update_execute( $filter );

		return $updated > 0 ? (int) $updated : 0;
	}

	/**
	 * Archive a single inbox notification, strictly scoped to $user_id.
	 *
	 * @param int    $user_id         User ID.
	 * @param int    $notification_id Notification ID.
	 * @param string $archived_at     UTC datetime (`Y-m-d H:i:s`).
	 *
	 * @return int Number of updated rows (0 or 1).
	 * @throws Exception
	 */
	public function archive( int $user_id, int $notification_id, string $archived_at = '' ): int {
		if ( $user_id <= 0 || $notification_id <= 0 ) {
			return 0;
		}

		$archived_at = '' !== trim( $archived_at ) ? trim( $archived_at ) : gmdate( 'Y-m-d H:i:s' );

		$filter             = new NotificationUserFilter();
		$filter->collection = $this->tb_lp_notification_users;
		$filter->set[]      = $this->wpdb->prepare( 'archived_at = %s', $archived_at );
		$filter->where[]    = $this->wpdb->prepare( 'AND user_id = %d', $user_id );
		$filter->where[]    = $this->wpdb->prepare( 'AND notification_id = %d', $notification_id );
		$filter->where[]    = 'AND archived_at IS NULL';

		$updated = $this->update_execute( $filter );

		return $updated > 0 ? (int) $updated : 0;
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

		$limit = $this->clamp_batch_limit( $limit );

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
	 * Delete archived recipient rows older than $cutoff_gmt in a single bounded batch.
	 * ORDER BY archived_at, id follows KEY archived_at (InnoDB appends the PK), so
	 * MySQL reads only $limit rows, and the order is deterministic for
	 * statement-based replication (LIMIT without ORDER BY is "unsafe").
	 *
	 * @param string $cutoff_gmt UTC datetime (`Y-m-d H:i:s`); rows with archived_at <= cutoff are removed.
	 * @param int    $limit      Batch limit (clamped to 1..500).
	 *
	 * @return int Deleted rows.
	 * @throws Exception
	 */
	public function delete_old_archived_batch( string $cutoff_gmt, int $limit = self::MAX_BATCH_LIMIT ): int {
		$cutoff_gmt = trim( $cutoff_gmt );
		if ( '' === $cutoff_gmt ) {
			return 0;
		}

		$limit = $this->clamp_batch_limit( $limit );

		$query = $this->wpdb->prepare(
			"DELETE FROM {$this->tb_lp_notification_users}
			WHERE archived_at IS NOT NULL AND archived_at <= %s
			ORDER BY archived_at, id
			LIMIT %d",
			$cutoff_gmt,
			$limit
		);

		$deleted = $this->wpdb->query( $query );
		$this->check_execute_has_error();

		return $deleted > 0 ? (int) $deleted : 0;
	}

	/**
	 * Append WHERE/JOIN clauses from filter properties.
	 *
	 * @param NotificationUserFilter $filter Recipient query filter.
	 *
	 * @return void
	 */
	protected function add_where_conditions( NotificationUserFilter $filter ): void {
		$alias = $filter->collection_alias;

		if ( $filter->join_message ) {
			$filter->join[] = "INNER JOIN {$this->tb_lp_notification_messages} AS m ON m.notification_id = {$alias}.notification_id";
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

		if ( isset( $filter->before_id ) && (int) $filter->before_id > 0 ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.id < %d", (int) $filter->before_id );
		}

		if ( $filter->exclude_archived ) {
			$filter->where[] = "AND {$alias}.archived_at IS NULL";
		}

		if ( $filter->only_unread ) {
			$filter->where[] = "AND {$alias}.read_at IS NULL";
		}

		if ( $filter->only_read ) {
			$filter->where[] = "AND {$alias}.read_at IS NOT NULL";
		}

		if ( '' !== $filter->type && $filter->join_message ) {
			$filter->where[] = $this->wpdb->prepare( 'AND m.type = %s', $filter->type );
		}

		if ( $filter->course_id > 0 && $filter->join_message ) {
			$course_id = $this->payload_id_sql( 'course_id' );
			$order_id  = $this->payload_id_sql( 'order_id' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed SQL fragments, values are placeholders.
			$filter->where[] = $this->wpdb->prepare(
				"AND ( {$course_id} = %d
				OR EXISTS ( SELECT 1 FROM {$this->tb_lp_order_items} AS oi WHERE oi.order_id = {$order_id} AND oi.item_id = %d ) )",
				$filter->course_id,
				$filter->course_id
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		if ( '' !== $filter->search && $filter->join_message ) {
			// shortcut: parses JSON per row of the user, add indexed ID columns if inboxes get large.
			$like      = '%' . $this->wpdb->esc_like( $filter->search ) . '%';
			$course_id = $this->payload_id_sql( 'course_id' );
			$order_id  = $this->payload_id_sql( 'order_id' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed SQL fragments, values are placeholders.
			$filter->where[] = $this->wpdb->prepare(
				"AND ( EXISTS ( SELECT 1 FROM {$this->tb_posts} AS p WHERE p.ID = {$course_id} AND p.post_type = 'lp_course' AND p.post_title LIKE %s )
				OR EXISTS ( SELECT 1 FROM {$this->tb_lp_order_items} AS oi WHERE oi.order_id = {$order_id} AND oi.order_item_name LIKE %s ) )",
				$like,
				$like
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * SQL reading a numeric ID of the message payload.
	 *
	 * @param string $key Fixed payload key, never user input.
	 *
	 * @return string
	 */
	protected function payload_id_sql( string $key ): string {
		return "CAST( JSON_UNQUOTE( JSON_EXTRACT( m.payload, '$.{$key}' ) ) AS UNSIGNED )";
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
	 * Clamp batch limit to 1..MAX_BATCH_LIMIT.
	 *
	 * @param int $limit Requested limit.
	 *
	 * @return int
	 */
	protected function clamp_batch_limit( int $limit ): int {
		if ( $limit <= 0 ) {
			return 1;
		}

		return min( $limit, self::MAX_BATCH_LIMIT );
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
