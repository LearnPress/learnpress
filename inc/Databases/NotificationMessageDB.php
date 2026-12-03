<?php

namespace LearnPress\Databases;

use Exception;
use LearnPress\Filters\NotificationFilter;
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
	 * @param NotificationFilter $filter     Message query filter.
	 * @param int                $total_rows Total matching rows when count is requested.
	 *
	 * @return array|int|string|null
	 * @throws Exception
	 */
	public function get_messages( NotificationFilter $filter, int &$total_rows = 0 ) {
		$filter->all_fields = NotificationFilter::MESSAGE_FIELDS;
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

		$this->add_where_conditions( $filter );

		$filter = apply_filters( 'learn-press/notification/message-query/filter', $filter );

		return $this->execute( $filter, $total_rows );
	}

	/**
	 * Get a message row by primary key.
	 *
	 * @param int $notification_id Notification ID.
	 *
	 * @return object|null
	 * @throws Exception
	 */
	public function get_by_id( int $notification_id ) {
		if ( $notification_id <= 0 ) {
			return null;
		}

		$filter                  = NotificationFilter::for_messages();
		$filter->notification_id = $notification_id;
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$rows                    = $this->get_messages( $filter );

		return is_array( $rows ) && ! empty( $rows ) ? reset( $rows ) : null;
	}

	/**
	 * Get a message row by unique event_key.
	 *
	 * @param string $event_key Event dedupe key.
	 *
	 * @return object|null
	 * @throws Exception
	 */
	public function get_by_event_key( string $event_key ) {
		$event_key = trim( $event_key );
		if ( '' === $event_key ) {
			return null;
		}

		$filter                  = NotificationFilter::for_messages();
		$filter->event_key       = $event_key;
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$rows                    = $this->get_messages( $filter );

		return is_array( $rows ) && ! empty( $rows ) ? reset( $rows ) : null;
	}

	/**
	 * Insert a notification message row, preserving SQL NULL for optional columns
	 * and safely converging on an existing row if a concurrent event_key insert wins.
	 *
	 * @param array<string, mixed> $data Message data.
	 *
	 * @return int Notification ID.
	 * @throws Exception
	 */
	public function insert_message( array $data ): int {
		$type         = isset( $data[ NotificationFilter::COL_TYPE ] ) ? trim( (string) $data[ NotificationFilter::COL_TYPE ] ) : '';
		$payload      = isset( $data[ NotificationFilter::COL_PAYLOAD ] ) ? (string) $data[ NotificationFilter::COL_PAYLOAD ] : '';
		$content_html = isset( $data[ NotificationFilter::COL_CONTENT_HTML ] ) ? (string) $data[ NotificationFilter::COL_CONTENT_HTML ] : '';
		$created_at   = isset( $data[ NotificationFilter::COL_CREATED_AT ] ) && '' !== trim( (string) $data[ NotificationFilter::COL_CREATED_AT ] )
			? trim( (string) $data[ NotificationFilter::COL_CREATED_AT ] )
			: gmdate( 'Y-m-d H:i:s' );

		if ( '' === $type || '' === $payload ) {
			throw new Exception( 'Notification type and payload are required.' );
		}

		$event_key = null;
		if ( isset( $data[ NotificationFilter::COL_EVENT_KEY ] ) && '' !== trim( (string) $data[ NotificationFilter::COL_EVENT_KEY ] ) ) {
			$event_key = trim( (string) $data[ NotificationFilter::COL_EVENT_KEY ] );
		}

		$expires_at = null;
		if ( isset( $data[ NotificationFilter::COL_EXPIRES_AT ] ) && '' !== trim( (string) $data[ NotificationFilter::COL_EXPIRES_AT ] ) ) {
			$expires_at = trim( (string) $data[ NotificationFilter::COL_EXPIRES_AT ] );
		}

		if ( null !== $event_key ) {
			$existing = $this->get_by_event_key( $event_key );
			if ( $existing && ! empty( $existing->notification_id ) ) {
				return (int) $existing->notification_id;
			}
		}

		$columns      = array(
			NotificationFilter::COL_TYPE,
			NotificationFilter::COL_PAYLOAD,
			NotificationFilter::COL_CONTENT_HTML,
			NotificationFilter::COL_CREATED_AT,
		);
		$placeholders = array( '%s', '%s', '%s', '%s' );
		$values       = array( $type, $payload, $content_html, $created_at );

		if ( null !== $event_key ) {
			$columns[]      = NotificationFilter::COL_EVENT_KEY;
			$placeholders[] = '%s';
			$values[]       = $event_key;
		}

		if ( null !== $expires_at ) {
			$columns[]      = NotificationFilter::COL_EXPIRES_AT;
			$placeholders[] = '%s';
			$values[]       = $expires_at;
		}

		$insert_keyword = null !== $event_key ? 'INSERT IGNORE INTO' : 'INSERT INTO';
		$columns_sql    = implode( ', ', $columns );
		$formats_sql    = implode( ', ', $placeholders );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Columns and INSERT keyword are strictly whitelisted constants.
		$query = $this->wpdb->prepare( "{$insert_keyword} {$this->tb_lp_notification_messages} ({$columns_sql}) VALUES ({$formats_sql})", $values );

		$affected = $this->wpdb->query( $query );
		$this->check_execute_has_error();

		$insert_id = (int) ( $this->wpdb->insert_id ?? 0 );
		if ( $affected > 0 && $insert_id > 0 ) {
			return $insert_id;
		}

		// Concurrent insert won the unique event_key race; reuse its notification_id.
		if ( null !== $event_key ) {
			$existing = $this->get_by_event_key( $event_key );
			if ( $existing && ! empty( $existing->notification_id ) ) {
				return (int) $existing->notification_id;
			}
		}

		throw new Exception( 'Could not insert notification message.' );
	}

	/**
	 * Get expired notification IDs up to a bounded batch size.
	 *
	 * @param string $now_gmt Reference UTC datetime (`Y-m-d H:i:s`).
	 * @param int    $limit   Maximum rows to return (clamped to 1..500).
	 *
	 * @return int[]
	 * @throws Exception
	 */
	public function get_expired_ids( string $now_gmt = '', int $limit = self::MAX_BATCH_LIMIT ): array {
		$now_gmt = '' !== trim( $now_gmt ) ? trim( $now_gmt ) : gmdate( 'Y-m-d H:i:s' );
		$limit   = $this->clamp_batch_limit( $limit );

		$query = $this->wpdb->prepare(
			"SELECT notification_id
			FROM {$this->tb_lp_notification_messages}
			WHERE expires_at IS NOT NULL AND expires_at <= %s
			ORDER BY notification_id ASC
			LIMIT %d",
			$now_gmt,
			$limit
		);

		$rows = $this->wpdb->get_results( $query );
		$this->check_execute_has_error();

		return is_array( $rows ) ? array_map( 'intval', self::get_values_by_key( $rows, 'notification_id' ) ) : array();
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
		$ids = $this->sanitize_ids( $notification_ids );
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
		$limit = $this->clamp_batch_limit( $limit );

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
	 * Delete message rows by IDs in bounded chunks.
	 *
	 * @param int[] $notification_ids Notification IDs.
	 *
	 * @return int Total deleted rows.
	 * @throws Exception
	 */
	public function delete_by_ids( array $notification_ids ): int {
		$ids = $this->sanitize_ids( $notification_ids );
		if ( empty( $ids ) ) {
			return 0;
		}

		$total_deleted = 0;
		foreach ( array_chunk( $ids, self::MAX_BATCH_LIMIT ) as $chunk ) {
			$filter             = NotificationFilter::for_messages();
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

	/**
	 * Append WHERE clauses from filter properties.
	 *
	 * @param NotificationFilter $filter Message query filter.
	 *
	 * @return void
	 */
	protected function add_where_conditions( NotificationFilter $filter ): void {
		$alias = $filter->collection_alias;

		if ( isset( $filter->notification_id ) ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id = %d", (int) $filter->notification_id );
		}

		if ( ! empty( $filter->notification_ids ) ) {
			$ids = $this->sanitize_ids( $filter->notification_ids );
			if ( ! empty( $ids ) ) {
				$ids_format = LP_Helper::db_format_array( $ids, '%d' );
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholders generated from sanitized integer IDs.
				$filter->where[] = $this->wpdb->prepare( "AND {$alias}.notification_id IN ({$ids_format})", $ids );
			}
		}

		if ( isset( $filter->type ) && '' !== $filter->type ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.type = %s", (string) $filter->type );
		}

		if ( isset( $filter->event_key ) && '' !== $filter->event_key ) {
			$filter->where[] = $this->wpdb->prepare( "AND {$alias}.event_key = %s", (string) $filter->event_key );
		}

		if ( $filter->exclude_expired ) {
			$now_gmt         = '' !== trim( $filter->now_gmt ) ? trim( $filter->now_gmt ) : gmdate( 'Y-m-d H:i:s' );
			$filter->where[] = $this->wpdb->prepare(
				"AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > %s)",
				$now_gmt
			);
		}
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
}
