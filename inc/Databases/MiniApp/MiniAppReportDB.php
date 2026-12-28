<?php

namespace LearnPress\Databases\MiniApp;

use Exception;
use InvalidArgumentException;
use LearnPress\Databases\DataBase;
use LearnPress\Filters\FilterBase;
use LP_Debug;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Reports of Mini Apps: the only data an app can get.
 *
 * SQL is written only here, in DATASETS. A query of an app only chooses names of it, and its values are prepared.
 * There is no method to write data.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppReportDB extends DataBase {
	const SCOPE_ALL     = 'all';
	const SCOPE_COURSES = 'courses';
	const SCOPE_USER    = 'user';

	const MAX_LIMIT = 500;
	/**
	 * Progress is calculated by PHP for each row.
	 */
	const MAX_LIMIT_PROGRESS = 100;

	const COMPUTED = 'computed';

	/**
	 * Conditions for each type of field.
	 */
	const OPERATORS = array(
		'text'         => array( 'eq', 'in', 'contains' ),
		'text_single'  => array( 'eq' ),
		'choice'       => array( 'eq', 'in' ),
		'number'       => array( 'eq', 'in', 'gte', 'lte' ),
		'day'          => array( 'eq', 'gte', 'lte' ),
		'month'        => array( 'eq', 'in', 'gte', 'lte' ),
		'year'         => array( 'eq', 'in', 'gte', 'lte' ),
		self::COMPUTED => array(),
	);

	/**
	 * - date: datetime column for the fields day, month, year. date_utc: it is stored in UTC, not in the site timezone.
	 * - scope_course: column with the course ID, for instructors.
	 * - scope_user: condition for students. A dataset without it returns nothing to them.
	 * - order_item_fields: fields of the items of an order. Without them, a list has one row for each order.
	 * - fields: name => [ type, sql, join (optional), values (type choice) ].
	 */
	const DATASETS = array(
		'enrollments'   => array(
			'description'  => 'One row for each student enrolled in a course. day, month and year are the enrolled date.',
			'table'        => '{user_items}',
			'alias'        => 'ui',
			'join'         => array(
				'INNER JOIN {posts} AS c ON c.ID = ui.item_id',
				'INNER JOIN {users} AS u ON u.ID = ui.user_id',
			),
			'where'        => "AND ui.item_type = 'lp_course' AND ui.status IN ('enrolled', 'finished')",
			'date'         => 'ui.start_time',
			'date_utc'     => true,
			'scope_course' => 'ui.item_id',
			'scope_user'   => 'ui.user_id = {user_id}',
			'measures'     => array(
				'count'          => 'COUNT(ui.user_item_id)',
				'finished'       => "SUM(ui.status = 'finished')",
				'passed'         => "SUM(COALESCE(ui.graduation, '') = 'passed')",
				'average_result' => "ROUND(AVG(CASE WHEN ui.status = 'finished' THEN ( SELECT CASE WHEN JSON_VALID(r.result) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(r.result, '$.result')) AS DECIMAL(6,2)) END FROM {user_item_results} AS r WHERE r.user_item_id = ui.user_item_id ORDER BY r.id DESC LIMIT 1 ) END), 2)",
			),
			'fields'       => array(
				'course_id'     => array(
					'type' => 'number',
					'sql'  => 'ui.item_id',
				),
				'course'        => array(
					'type' => 'text',
					'sql'  => 'c.post_title',
				),
				'student_name'  => array(
					'type' => 'text',
					'sql'  => "COALESCE(NULLIF(u.display_name, ''), u.user_login)",
				),
				'student_email' => array(
					'type' => 'text',
					'sql'  => 'u.user_email',
				),
				'status'        => array(
					'type'   => 'choice',
					'sql'    => 'ui.status',
					'values' => array( 'enrolled', 'finished' ),
				),
				'graduation'    => array(
					'type'   => 'choice',
					'sql'    => "COALESCE(ui.graduation, '')",
					'values' => array( 'in-progress', 'passed', 'failed' ),
				),
				'progress'      => array( 'type' => self::COMPUTED ),
			),
		),
		'orders'        => array(
			'description'  => 'Orders. revenue is the total of the ordered items; use status completed for real sales. Without measures, a row is one order, or one ordered course when course or course_id is selected.',
			'table'        => '{posts}',
			'alias'        => 'p',
			'join'         => array(
				'LEFT JOIN {order_items} AS oi ON oi.order_id = p.ID',
				"LEFT JOIN {order_itemmeta} AS oim ON oim.learnpress_order_item_id = oi.order_item_id AND oim.meta_key = '_total'",
			),
			'where'        => "AND p.post_type = 'lp_order' AND LEFT(p.post_status, 3) = 'lp-'",
			'date'         => 'p.post_date',
			'date_utc'     => false,
			'scope_course' => 'oi.item_id',
			'order_item_fields' => array( 'course_id', 'course' ),
			'scope_user'   => "EXISTS ( SELECT 1 FROM {postmeta} AS opm WHERE opm.post_id = p.ID AND opm.meta_key = '_user_id' AND opm.meta_value = '{user_id}' )",
			'measures'     => array(
				'count'   => 'COUNT(DISTINCT p.ID)',
				'revenue' => 'COALESCE(SUM(CAST(oim.meta_value AS DECIMAL(20,2))), 0)',
			),
			'fields'       => array(
				'order_id'  => array(
					'type' => 'number',
					'sql'  => 'p.ID',
				),
				'status'    => array(
					'type'   => 'choice',
					'sql'    => 'SUBSTRING(p.post_status, 4)',
					'values' => array( 'completed', 'processing', 'pending', 'cancelled', 'failed', 'refunded' ),
				),
				'course_id' => array(
					'type' => 'number',
					'sql'  => 'oi.item_id',
				),
				'course'    => array(
					'type' => 'text',
					'sql'  => 'c.post_title',
					'join' => array( 'LEFT JOIN {posts} AS c ON c.ID = oi.item_id' ),
				),
			),
		),
		'courses'       => array(
			'description'  => 'Courses. students is the number of enrolled students. day, month and year are the created date.',
			'table'        => '{posts}',
			'alias'        => 'c',
			'join'         => array(),
			'where'        => "AND c.post_type = 'lp_course' AND c.post_status IN ('publish', 'draft', 'pending', 'private', 'future')",
			'date'         => 'c.post_date',
			'date_utc'     => false,
			'scope_course' => 'c.ID',
			'scope_user'   => "EXISTS ( SELECT 1 FROM {user_items} AS sui WHERE sui.item_id = c.ID AND sui.item_type = 'lp_course' AND sui.status IN ('enrolled', 'finished') AND sui.user_id = {user_id} )",
			'measures'     => array(
				'count'    => 'COUNT(DISTINCT c.ID)',
				'students' => "SUM(( SELECT COUNT(DISTINCT cui.user_id) FROM {user_items} AS cui INNER JOIN {users} AS cu ON cu.ID = cui.user_id WHERE cui.item_id = c.ID AND cui.item_type = 'lp_course' AND cui.status IN ('enrolled', 'finished') AND ({user_id} = 0 OR cui.user_id = {user_id}) ))",
			),
			'fields'       => array(
				'course_id'  => array(
					'type' => 'number',
					'sql'  => 'c.ID',
				),
				'course'     => array(
					'type' => 'text',
					'sql'  => 'c.post_title',
				),
				'status'     => array(
					'type'   => 'choice',
					'sql'    => 'c.post_status',
					'values' => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				),
				'instructor' => array(
					'type' => 'text',
					'sql'  => 'a.display_name',
					'join' => array( 'LEFT JOIN {users} AS a ON a.ID = c.post_author' ),
				),
				// One value only: a course in two of the chosen categories would be counted twice.
				'category'   => array(
					'type' => 'text_single',
					'sql'  => 't.name',
					'join' => array(
						"INNER JOIN ( SELECT ctr.object_id, ctt.term_id FROM {term_relationships} AS ctr INNER JOIN {term_taxonomy} AS ctt ON ctt.term_taxonomy_id = ctr.term_taxonomy_id AND ctt.taxonomy = 'course_category' ) AS ct ON ct.object_id = c.ID",
						'INNER JOIN {terms} AS t ON t.term_id = ct.term_id',
					),
				),
			),
		),
		'quiz_attempts' => array(
			'description'  => 'One row for each completed quiz attempt, retakes included. day, month and year are the completed date.',
			'table'        => '{user_item_results}',
			'alias'        => 'r',
			'join'         => array(
				"INNER JOIN {user_items} AS ui ON ui.user_item_id = r.user_item_id AND ui.item_type = 'lp_quiz' AND ui.ref_type = 'lp_course'",
				'INNER JOIN {posts} AS q ON q.ID = ui.item_id',
				'INNER JOIN {posts} AS c ON c.ID = ui.ref_id',
				'INNER JOIN {users} AS u ON u.ID = ui.user_id',
			),
			// Attempts saved by old versions have no status.
			'where'        => "AND COALESCE(NULLIF(r.status, ''), ui.status) = 'completed'",
			'date'         => 'COALESCE(r.end_time, ui.end_time)',
			'date_utc'     => true,
			'scope_course' => 'ui.ref_id',
			'scope_user'   => 'ui.user_id = {user_id}',
			'measures'     => array(
				'count'          => 'COUNT(r.id)',
				'passed'         => "SUM(COALESCE(NULLIF(r.graduation, ''), ui.graduation, '') = 'passed')",
				'average_result' => "ROUND(AVG(CASE WHEN JSON_VALID(r.result) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(r.result, '$.result')) AS DECIMAL(6,2)) END), 2)",
			),
			'fields'       => array(
				'quiz_id'       => array(
					'type' => 'number',
					'sql'  => 'ui.item_id',
				),
				'quiz'          => array(
					'type' => 'text',
					'sql'  => 'q.post_title',
				),
				'course_id'     => array(
					'type' => 'number',
					'sql'  => 'ui.ref_id',
				),
				'course'        => array(
					'type' => 'text',
					'sql'  => 'c.post_title',
				),
				'student_name'  => array(
					'type' => 'text',
					'sql'  => "COALESCE(NULLIF(u.display_name, ''), u.user_login)",
				),
				'student_email' => array(
					'type' => 'text',
					'sql'  => 'u.user_email',
				),
				'graduation'    => array(
					'type'   => 'choice',
					'sql'    => "COALESCE(NULLIF(r.graduation, ''), ui.graduation, '')",
					'values' => array( 'passed', 'failed' ),
				),
			),
		),
	);

	/**
	 * Every dataset has them, from its date column.
	 */
	const DATE_FIELDS = array(
		'day'   => '%Y-%m-%d',
		'month' => '%Y-%m',
		'year'  => '%Y',
	);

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
	 * Fields of a dataset, with their type and values.
	 *
	 * @param string $dataset
	 *
	 * @return array name => [ type, values (optional), sql, join ]
	 */
	public static function get_fields( string $dataset ): array {
		$fields = self::DATASETS[ $dataset ]['fields'] ?? array();
		foreach ( array_keys( self::DATE_FIELDS ) as $name ) {
			$fields[ $name ] = array( 'type' => $name );
		}

		return $fields;
	}

	/**
	 * Run a query of an app.
	 *
	 * @param array $query A query validated by MiniAppPayload.
	 * @param array $scope [ 'type' => SCOPE_*, 'course_ids' => int[], 'user_id' => int ]
	 * @param int   $page
	 *
	 * @return array Rows, each one is field => value.
	 * @throws Exception
	 */
	public function get_rows( array $query, array $scope, int $page = 1 ): array {
		$filter       = $this->build_filter( $query, $scope );
		$filter->page = max( 1, $page );

		try {
			$rows = $this->execute( $filter );
		} catch ( Throwable $e ) {
			// The message has details of the database.
			LP_Debug::error_log( $e );
			throw new Exception( __( 'The data of this Mini App could not be loaded.', 'learnpress' ) );
		}

		$measures = array_flip( $query['measures'] );

		return array_map(
			static function ( $row ) use ( $measures ) {
				$row = (array) $row;
				foreach ( array_intersect_key( $row, $measures ) as $name => $value ) {
					$row[ $name ] = (float) $value;
				}

				return $row;
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Build SQL of a query.
	 *
	 * @param array $query
	 * @param array $scope
	 *
	 * @return FilterBase
	 * @throws InvalidArgumentException A name is not in DATASETS.
	 */
	private function build_filter( array $query, array $scope ): FilterBase {
		$dataset = self::DATASETS[ $query['dataset'] ] ?? null;
		if ( ! $dataset ) {
			throw new InvalidArgumentException( 'Unknown dataset.' );
		}

		$user_id  = self::SCOPE_USER === ( $scope['type'] ?? '' ) ? absint( $scope['user_id'] ?? 0 ) : 0;
		$filter   = new class() extends FilterBase {};
		$select   = array();
		$position = array();
		$join     = $dataset['join'];
		$computed = false;

		foreach ( $query['dimensions'] as $name ) {
			$field = $this->get_field( $query['dataset'], $name );
			if ( self::COMPUTED === $field['type'] ) {
				$computed = true;
				continue;
			}
			$select[]          = "{$field['sql']} AS `{$name}`";
			$position[ $name ] = count( $select );
			$join              = array_merge( $join, $field['join'] ?? array() );
		}
		$total_dimensions = count( $select );

		foreach ( $query['measures'] as $name ) {
			if ( ! isset( $dataset['measures'][ $name ] ) ) {
				throw new InvalidArgumentException( 'Unknown measure.' );
			}
			$select[]          = "{$dataset['measures'][ $name ]} AS `{$name}`";
			$position[ $name ] = count( $select );
		}

		if ( $computed ) {
			$select[] = 'ui.user_id AS `_user_id`';
			$select[] = 'ui.item_id AS `_course_id`';
		}

		// Names of tables are replaced before values are added, a value can have the same text.
		$where = array_map(
			fn( $sql ) => $this->replace_tables( $sql, $user_id ),
			array( $dataset['where'], $this->get_scope_condition( $dataset, $scope ) )
		);
		foreach ( $query['filters'] as $condition ) {
			$field        = $this->get_field( $query['dataset'], $condition['field'] );
			$field['sql'] = $this->replace_tables( $field['sql'] ?? '', $user_id );
			$where[]      = $this->get_condition( $field, $condition['op'], $condition['value'] );
			$join         = array_merge( $join, $field['join'] ?? array() );
		}

		// Numbers of columns: an alias can have the name of another column of the tables.
		$order = array();
		foreach ( $query['order_by'] as $order_by ) {
			if ( ! isset( $position[ $order_by['field'] ] ) ) {
				throw new InvalidArgumentException( 'Unknown order.' );
			}
			$order[] = $position[ $order_by['field'] ] . ( 'desc' === $order_by['dir'] ? ' DESC' : ' ASC' );
		}
		// Always the same order, so pages do not overlap.
		for ( $i = 1; $i <= $total_dimensions; $i++ ) {
			$order[] = "{$i} ASC";
		}
		if ( ! $query['measures'] ) {
			$order[] = $dataset['alias'] . ( '{user_items}' === $dataset['table'] ? '.user_item_id ASC' : '.ID ASC' );
		}

		$filter->collection       = $this->replace_tables( $dataset['table'], $user_id );
		$filter->collection_alias = $dataset['alias'];
		$filter->only_fields      = array_map( fn( $sql ) => $this->replace_tables( $sql, $user_id ), $select );
		$filter->join             = array_map( fn( $sql ) => $this->replace_tables( $sql, $user_id ), array_values( array_unique( $join ) ) );
		$filter->where            = $where;
		$filter->group_by         = $query['measures'] && $total_dimensions ? implode( ', ', range( 1, $total_dimensions ) ) : '';
		if ( isset( $dataset['order_item_fields'] ) && ! $query['measures'] && ! array_intersect( $query['dimensions'], $dataset['order_item_fields'] ) ) {
			$filter->group_by = $dataset['alias'] . '.ID';
		}
		$filter->limit           = min( max( 1, (int) $query['limit'] ), $computed ? self::MAX_LIMIT_PROGRESS : self::MAX_LIMIT );
		$filter->run_query_count = false;

		if ( $order ) {
			// execute() adds the direction of the last one.
			$last             = array_pop( $order );
			$filter->order    = substr( $last, strrpos( $last, ' ' ) + 1 );
			$filter->order_by = implode( ', ', array_merge( $order, array( substr( $last, 0, strrpos( $last, ' ' ) ) ) ) );
		}

		return $filter;
	}

	/**
	 * Rows a viewer can see. Fail closed: an unknown scope is an error.
	 *
	 * @param array $dataset
	 * @param array $scope
	 *
	 * @return string
	 * @throws InvalidArgumentException
	 */
	private function get_scope_condition( array $dataset, array $scope ): string {
		switch ( $scope['type'] ?? '' ) {
			case self::SCOPE_ALL:
				return '';
			case self::SCOPE_COURSES:
				$course_ids = array_filter( array_map( 'absint', $scope['course_ids'] ?? array() ) );

				return $course_ids
					? "AND {$dataset['scope_course']} IN (" . implode( ',', $course_ids ) . ')'
					: 'AND 1 = 0';
			case self::SCOPE_USER:
				return absint( $scope['user_id'] ?? 0 ) && ! empty( $dataset['scope_user'] )
					? "AND {$dataset['scope_user']}"
					: 'AND 1 = 0';
			default:
				throw new InvalidArgumentException( 'Unknown scope.' );
		}
	}

	/**
	 * @param string $dataset
	 * @param string $name
	 *
	 * @return array
	 * @throws InvalidArgumentException
	 */
	private function get_field( string $dataset, string $name ): array {
		$fields = self::get_fields( $dataset );
		if ( ! isset( $fields[ $name ] ) ) {
			throw new InvalidArgumentException( 'Unknown field.' );
		}

		$field = $fields[ $name ];
		if ( isset( self::DATE_FIELDS[ $name ] ) ) {
			$date = self::DATASETS[ $dataset ]['date'];
			if ( self::DATASETS[ $dataset ]['date_utc'] ) {
				$date = sprintf( 'DATE_ADD(%s, INTERVAL %d MINUTE)', $date, (int) round( (float) get_option( 'gmt_offset', 0 ) * 60 ) );
			}
			$field['sql'] = "DATE_FORMAT({$date}, '" . self::DATE_FIELDS[ $name ] . "')";
		}

		return $field;
	}

	/**
	 * @param array    $field
	 * @param string   $operator
	 * @param string[] $values
	 *
	 * @return string
	 * @throws InvalidArgumentException
	 */
	private function get_condition( array $field, string $operator, array $values ): string {
		if ( ! $values || ! in_array( $operator, self::OPERATORS[ $field['type'] ], true ) ) {
			throw new InvalidArgumentException( 'Unknown condition.' );
		}

		// Only values go through prepare(): SQL of a field has "%" in the format of dates.
		$value = $this->wpdb->prepare( '%s', $values[0] );
		switch ( $operator ) {
			case 'in':
				$values = array_map( fn( $item ) => $this->wpdb->prepare( '%s', $item ), $values );

				return "AND {$field['sql']} IN (" . implode( ',', $values ) . ')';
			case 'contains':
				$value = $this->wpdb->prepare( '%s', '%' . $this->wpdb->esc_like( $values[0] ) . '%' );

				return "AND {$field['sql']} LIKE {$value}";
			case 'gte':
				return "AND {$field['sql']} >= {$value}";
			case 'lte':
				return "AND {$field['sql']} <= {$value}";
			default:
				return "AND {$field['sql']} = {$value}";
		}
	}

	/**
	 * Names of tables in SQL of DATASETS.
	 *
	 * @param string $sql
	 * @param int    $user_id 0 when the viewer is not limited to their own rows.
	 *
	 * @return string
	 */
	private function replace_tables( string $sql, int $user_id ): string {
		return strtr(
			$sql,
			array(
				'{user_items}'         => $this->tb_lp_user_items,
				'{user_item_results}'  => $this->tb_lp_user_item_results,
				'{order_items}'        => $this->tb_lp_order_items,
				'{order_itemmeta}'     => $this->tb_lp_order_itemmeta,
				'{posts}'              => $this->tb_posts,
				'{postmeta}'           => $this->tb_postmeta,
				'{users}'              => $this->tb_users,
				'{terms}'              => $this->tb_terms,
				'{term_taxonomy}'      => $this->tb_term_taxonomy,
				'{term_relationships}' => $this->tb_term_relationships,
				'{user_id}'            => (string) $user_id,
			)
		);
	}
}
