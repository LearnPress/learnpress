<?php

namespace LearnPress\Services\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppReportDB;

defined( 'ABSPATH' ) || exit;

/**
 * The JSON an app is made of: queries (names of MiniAppReportDB::DATASETS) and ui (runs only in the iframe).
 *
 * It is written by AI, so everything not known here is rejected.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppPayload {
	const VERSION = 1;

	const MAX_QUERIES       = 10;
	const MAX_ITEMS         = 10;
	const MAX_VALUES        = 50;
	const MAX_VALUE_LENGTH  = 200;
	const MAX_UI_BYTES      = 204800;
	const MAX_PAGE          = 1000;
	const PATTERN_NAME      = '/^[a-z][a-z0-9_]{0,39}$/D';
	const USER_FILTER_PAGE  = 'page';
	const PATTERNS_OF_VALUE = array(
		'number' => '/^\d{1,18}$/D',
		'day'    => '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D',
		'month'  => '/^\d{4}-(0[1-9]|1[0-2])$/D',
		'year'   => '/^\d{4}$/D',
	);

	/**
	 * Check a payload and return it with values in their right type.
	 *
	 * Messages are also sent to AI to fix its answer, so they name what is wrong.
	 *
	 * @param mixed $payload
	 *
	 * @return array
	 * @throws Exception
	 */
	public static function validate( $payload ): array {
		self::check_keys( $payload, array( 'version', 'title', 'queries', 'ui' ), 'payload' );

		if ( self::VERSION !== $payload['version'] ) {
			self::fail( 'version' );
		}

		$title = is_string( $payload['title'] ) ? trim( sanitize_text_field( $payload['title'] ) ) : '';
		if ( '' === $title ) {
			self::fail( 'title' );
		}

		$queries = array();
		foreach ( self::get_list( $payload['queries'], 'queries', self::MAX_QUERIES ) as $query ) {
			$query = self::validate_query( $query );
			if ( isset( $queries[ $query['id'] ] ) ) {
				self::fail( "duplicate query id {$query['id']}" );
			}
			$queries[ $query['id'] ] = $query;
		}

		self::check_keys( $payload['ui'], array( 'html', 'css', 'js' ), 'ui' );
		if ( array_filter( $payload['ui'], static fn( $code ) => ! is_string( $code ) ) ) {
			self::fail( 'ui' );
		}
		if ( strlen( implode( '', $payload['ui'] ) ) > self::MAX_UI_BYTES ) {
			self::fail( 'ui is larger than 200 KB' );
		}

		return array(
			'version' => self::VERSION,
			'title'   => $title,
			'queries' => array_values( $queries ),
			'ui'      => $payload['ui'],
		);
	}

	/**
	 * Add the values chosen by the viewer to a query.
	 *
	 * @param array $query  A validated query.
	 * @param array $values [ name of user filter => value or list of values ]
	 *
	 * @return array Query with more filters.
	 * @throws Exception
	 */
	public static function apply_user_filters( array $query, array $values ): array {
		$user_filters = array_column( $query['user_filters'], null, 'name' );

		foreach ( $values as $name => $value ) {
			if ( ! isset( $user_filters[ $name ] ) ) {
				self::fail( 'filter ' . $name );
			}

			// Empty: the viewer did not choose anything.
			$value = array_values( array_filter( (array) $value, static fn( $item ) => null !== $item && '' !== $item ) );
			if ( ! $value ) {
				continue;
			}

			$query['filters'][] = self::validate_filter(
				$query['dataset'],
				array(
					'field' => $user_filters[ $name ]['field'],
					'op'    => $user_filters[ $name ]['op'],
					'value' => $value,
				)
			);
		}

		return $query;
	}

	/**
	 * JSON schema of a payload, for AI.
	 *
	 * @return array
	 */
	public static function get_schema(): array {
		$datasets = MiniAppReportDB::DATASETS;
		$fields   = array();
		$measures = array();
		foreach ( $datasets as $name => $dataset ) {
			$fields   = array_merge( $fields, array_keys( MiniAppReportDB::get_fields( $name ) ) );
			$measures = array_merge( $measures, array_keys( $dataset['measures'] ) );
		}
		$fields    = array_values( array_unique( $fields ) );
		$measures  = array_values( array_unique( $measures ) );
		$operators = array_values( array_unique( array_merge( ...array_values( MiniAppReportDB::OPERATORS ) ) ) );

		$string = array( 'type' => 'string' );
		$enum   = static fn( array $values ) => array(
			'type' => 'string',
			'enum' => $values,
		);
		$list   = static fn( array $items ) => array(
			'type'  => 'array',
			'items' => $items,
		);
		$object = static fn( array $properties ) => array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);

		return $object(
			array(
				'version' => array(
					'type' => 'integer',
					'enum' => array( self::VERSION ),
				),
				'title'   => $string,
				'queries' => $list(
					$object(
						array(
							'id'           => $string,
							'dataset'      => $enum( array_keys( $datasets ) ),
							'measures'     => $list( $enum( $measures ) ),
							'dimensions'   => $list( $enum( $fields ) ),
							'filters'      => $list(
								$object(
									array(
										'field' => $enum( $fields ),
										'op'    => $enum( $operators ),
										'value' => $list( $string ),
									)
								)
							),
							'user_filters' => $list(
								$object(
									array(
										'name'  => $string,
										'field' => $enum( $fields ),
										'op'    => $enum( $operators ),
									)
								)
							),
							'order_by'     => $list(
								$object(
									array(
										'field' => $enum( array_values( array_unique( array_merge( $fields, $measures ) ) ) ),
										'dir'   => $enum( array( 'asc', 'desc' ) ),
									)
								)
							),
							'limit'        => array( 'type' => 'integer' ),
						)
					)
				),
				'ui'      => $object(
					array(
						'html' => $string,
						'css'  => $string,
						'js'   => $string,
					)
				),
			)
		);
	}

	/**
	 * @param mixed $query
	 *
	 * @return array
	 * @throws Exception
	 */
	private static function validate_query( $query ): array {
		self::check_keys( $query, array( 'id', 'dataset', 'measures', 'dimensions', 'filters', 'user_filters', 'order_by', 'limit' ), 'query' );

		$id      = self::get_name( $query['id'], 'query id' );
		$dataset = $query['dataset'];
		if ( ! is_string( $dataset ) || ! isset( MiniAppReportDB::DATASETS[ $dataset ] ) ) {
			self::fail( "dataset of {$id}" );
		}

		$fields     = MiniAppReportDB::get_fields( $dataset );
		$measures   = self::get_known_names( $query['measures'], array_keys( MiniAppReportDB::DATASETS[ $dataset ]['measures'] ), "measures of {$id}" );
		$dimensions = self::get_known_names( $query['dimensions'], array_keys( $fields ), "dimensions of {$id}" );
		$computed   = array_filter( $dimensions, static fn( $name ) => MiniAppReportDB::COMPUTED === $fields[ $name ]['type'] );
		$columns    = array_merge( $measures, array_diff( $dimensions, $computed ) );
		if ( ! $columns ) {
			self::fail( "{$id} needs a measure or a dimension" );
		}
		if ( $computed && $measures ) {
			self::fail( implode( ', ', $computed ) . " cannot be used with measures in {$id}" );
		}

		$filters = array();
		foreach ( self::get_list( $query['filters'], "filters of {$id}" ) as $filter ) {
			$filters[] = self::validate_filter( $dataset, $filter );
		}

		$user_filters = array();
		foreach ( self::get_list( $query['user_filters'], "user_filters of {$id}" ) as $filter ) {
			self::check_keys( $filter, array( 'name', 'field', 'op' ), "user_filters of {$id}" );
			$name = self::get_name( $filter['name'], "user_filters of {$id}" );
			if ( self::USER_FILTER_PAGE === $name || isset( $user_filters[ $name ] ) ) {
				self::fail( "user filter name {$name}" );
			}
			self::check_operator( $dataset, $filter );
			$user_filters[ $name ] = $filter;
		}

		$order_by = self::get_list( $query['order_by'], "order_by of {$id}" );
		foreach ( $order_by as $order ) {
			self::check_keys( $order, array( 'field', 'dir' ), "order_by of {$id}" );
			if ( ! in_array( $order['field'], $columns, true ) || ! in_array( $order['dir'], array( 'asc', 'desc' ), true ) ) {
				self::fail( "order_by of {$id}" );
			}
		}

		$max_limit = $computed ? MiniAppReportDB::MAX_LIMIT_PROGRESS : MiniAppReportDB::MAX_LIMIT;
		if ( ! is_int( $query['limit'] ) || $query['limit'] < 1 || $query['limit'] > $max_limit ) {
			self::fail( "limit of {$id} must be 1 to {$max_limit}" );
		}

		return array(
			'id'           => $id,
			'dataset'      => $dataset,
			'measures'     => $measures,
			'dimensions'   => $dimensions,
			'filters'      => $filters,
			'user_filters' => array_values( $user_filters ),
			'order_by'     => $order_by,
			'limit'        => $query['limit'],
		);
	}

	/**
	 * @param string $dataset
	 * @param mixed  $filter
	 *
	 * @return array [ field, op, value => string[] ]
	 * @throws Exception
	 */
	private static function validate_filter( string $dataset, $filter ): array {
		self::check_keys( $filter, array( 'field', 'op', 'value' ), 'filter' );
		$field  = self::check_operator( $dataset, $filter );
		$values = self::get_list( $filter['value'], "value of {$filter['field']}", self::MAX_VALUES );
		if ( ! $values || ( 'in' !== $filter['op'] && count( $values ) > 1 ) ) {
			self::fail( "value of {$filter['field']}" );
		}

		foreach ( $values as $key => $value ) {
			$value = is_int( $value ) ? (string) $value : $value;
			if ( ! is_string( $value )
				|| strlen( $value ) > self::MAX_VALUE_LENGTH
				|| ( isset( $field['values'] ) && ! in_array( $value, $field['values'], true ) )
				|| ( isset( self::PATTERNS_OF_VALUE[ $field['type'] ] ) && ! preg_match( self::PATTERNS_OF_VALUE[ $field['type'] ], $value ) ) ) {
				self::fail( "value of {$filter['field']}" );
			}
			$values[ $key ] = $value;
		}

		return array(
			'field' => $filter['field'],
			'op'    => $filter['op'],
			'value' => $values,
		);
	}

	/**
	 * @param string $dataset
	 * @param array  $filter
	 *
	 * @return array The field.
	 * @throws Exception
	 */
	private static function check_operator( string $dataset, array $filter ): array {
		$fields = MiniAppReportDB::get_fields( $dataset );
		if ( ! is_string( $filter['field'] ) || ! isset( $fields[ $filter['field'] ] ) ) {
			self::fail( "filter field of {$dataset}" );
		}

		$field = $fields[ $filter['field'] ];
		if ( ! in_array( $filter['op'], MiniAppReportDB::OPERATORS[ $field['type'] ], true ) ) {
			self::fail( "filter op of {$filter['field']}" );
		}

		return $field;
	}

	/**
	 * @param mixed    $value
	 * @param string[] $known
	 * @param string   $label
	 *
	 * @return string[]
	 * @throws Exception
	 */
	private static function get_known_names( $value, array $known, string $label ): array {
		$names = self::get_list( $value, $label );
		foreach ( $names as $name ) {
			if ( ! in_array( $name, $known, true ) ) {
				self::fail( $label );
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * @param mixed  $value
	 * @param string $label
	 *
	 * @return string
	 * @throws Exception
	 */
	private static function get_name( $value, string $label ): string {
		if ( ! is_string( $value ) || ! preg_match( self::PATTERN_NAME, $value ) ) {
			self::fail( $label );
		}

		return $value;
	}

	/**
	 * @param mixed  $value
	 * @param string $label
	 * @param int    $max
	 *
	 * @return array
	 * @throws Exception
	 */
	private static function get_list( $value, string $label, int $max = self::MAX_ITEMS ): array {
		if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > $max ) {
			self::fail( $label );
		}

		return $value;
	}

	/**
	 * Exactly these keys, no more and no less.
	 *
	 * @param mixed    $value
	 * @param string[] $keys
	 * @param string   $label
	 *
	 * @return void
	 * @throws Exception
	 */
	private static function check_keys( $value, array $keys, string $label ): void {
		if ( ! is_array( $value ) ) {
			self::fail( $label );
		}

		$wrong = array_merge( array_diff( array_keys( $value ), $keys ), array_diff( $keys, array_keys( $value ) ) );
		if ( $wrong ) {
			self::fail( "{$label}, keys: " . implode( ', ', $wrong ) );
		}
	}

	/**
	 * @param string $detail
	 *
	 * @return void
	 * @throws Exception
	 */
	private static function fail( string $detail ): void {
		throw new Exception(
			sprintf(
				/* translators: %s: invalid part of the Mini App. */
				__( 'Invalid Mini App: %s', 'learnpress' ),
				sanitize_text_field( $detail )
			)
		);
	}
}
