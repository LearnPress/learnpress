<?php

namespace LearnPress\Databases\Notification;

use Exception;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\Notification\NotificationMessageFilter;
use LP_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Database access for the learnpress_notification_messages table.
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationMessageDB extends DataBase {
	const MAX_BATCH_LIMIT = 500;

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
	 * Query notification message rows.
	 *
	 * @param NotificationMessageFilter $filter     Message query filter.
	 * @param int                $total_rows Total matching rows when count is requested.
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 */
	public function get_messages( NotificationMessageFilter $filter, int &$total_rows = 0 ) {
		$filter->all_fields = NotificationMessageFilter::ALL_FIELDS;
		$filter->fields     = array_merge( $filter->all_fields, $filter->fields );

		if ( empty( $filter->collection ) ) {
			$filter->collection = $this->tb_lp_notification_messages;
		}

		if ( empty( $filter->collection_alias ) ) {
			$filter->collection_alias = 'm';
		}

		$alias          = $filter->collection_alias;
		$filter->fields = array_map(
			static function ( $field ) use ( $alias ) {
				return false === strpos( $field, '.' ) && false === strpos( $field, '(' ) ? "{$alias}.{$field}" : $field;
			},
			$filter->fields
		);

		if ( isset( $filter->notification_id ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id = %d", (int) $filter->notification_id );
		}

		if ( ! empty( $filter->notification_ids ) ) {
			$ids        = array_map( 'intval', $filter->notification_ids );
			$ids_format = LP_Helper::db_format_array( $ids, '%d' );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id IN ({$ids_format})", $ids );
		}

		if ( ! empty( $filter->type ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.type = %s", (string) $filter->type );
		}

		if ( ! empty( $filter->event_key ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.event_key = %s", (string) $filter->event_key );
		}

		$filter = apply_filters( 'learn-press/notification/message-query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Check which of the given notification IDs have no remaining recipients.
	 * Scoped strictly to $notification_ids (never scans the full table).
	 *
	 * @param int[] $notification_ids Candidate notification IDs.
	 *
	 * @return int[]
	 * @throws Exception
	 */
	public function get_orphan_ids_among( array $notification_ids ): array {
		$ids = array_map( 'intval', $notification_ids );
		if ( empty( $ids ) ) {
			return array();
		}

		$orphan_ids = array();
		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$ids_format = LP_Helper::db_format_array( $chunk, '%d' );
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
			$query = $this->wpdb->prepare(
				"SELECT m.notification_id
				FROM {$this->tb_lp_notification_messages} AS m
				LEFT JOIN {$this->tb_lp_notification_users} AS u ON u.notification_id = m.notification_id
				WHERE m.notification_id IN ({$ids_format}) AND u.id IS NULL",
				$chunk
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			$rows = $this->wpdb->get_results( $query );
			$this->check_execute_has_error();

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$orphan_ids[] = (int) $row->notification_id;
				}
			}
		}

		return array_values( array_unique( $orphan_ids ) );
	}

	/**
	 * Get orphaned notification message IDs in a bounded batch (for scheduled cron cleanup).
	 *
	 * @param int $limit Maximum rows to return (clamped to 1..500).
	 *
	 * @return int[]
	 * @throws Exception
	 */
	public function get_orphan_ids_batch( int $limit = self::MAX_BATCH_LIMIT ): array {
		$limit = max( 1, min( $limit, self::MAX_BATCH_LIMIT ) );

		$query = $this->wpdb->prepare(
			"SELECT m.notification_id
			FROM {$this->tb_lp_notification_messages} AS m
			LEFT JOIN {$this->tb_lp_notification_users} AS u ON u.notification_id = m.notification_id
			WHERE u.id IS NULL
			ORDER BY m.notification_id ASC
			LIMIT %d",
			$limit
		);

		$rows = $this->wpdb->get_results( $query );
		$this->check_execute_has_error();

		return is_array( $rows ) ? array_map( 'intval', self::get_values_by_key( $rows, 'notification_id' ) ) : array();
	}

	/**
	 * Delete every message. Not TRUNCATE: it restarts the IDs, so a recipient row being inserted
	 * at that moment would later point to someone else's message.
	 *
	 * @throws Exception
	 */
	public function empty_table(): void {
		$this->wpdb->query( "DELETE FROM {$this->tb_lp_notification_messages}" );
		$this->check_execute_has_error();
	}

	/**
	 * Delete message rows by IDs in bounded chunks.
	 *
	 * @param int[] $notification_ids Notification IDs.
	 *
	 * @return int Total deleted rows.
	 * @throws Exception
	 */
	public function delete_by_ids( array $notification_ids ): int {
		$ids = array_map( 'intval', $notification_ids );
		if ( empty( $ids ) ) {
			return 0;
		}

		$total_deleted = 0;
		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$filter             = new NotificationMessageFilter();
			$filter->collection = $this->tb_lp_notification_messages;
			$ids_format         = LP_Helper::db_format_array( $chunk, '%d' );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
			$filter->where[] = $this->wpdb->prepare( "AND notification_id IN ({$ids_format})", $chunk );
			$deleted         = $this->delete_execute( $filter );
			if ( $deleted > 0 ) {
				$total_deleted += (int) $deleted;
			}
		}

		return $total_deleted;
	}
}
