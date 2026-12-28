<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services\MiniApp;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\MiniApp\MiniAppReportDB;
use LearnPress\Services\MiniApp\MiniAppPayload;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for MiniAppPayload: everything not in the catalog is rejected.
 */
class MiniAppPayloadTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
	}

	private function payload( array $query = array(), array $change = array() ): array {
		return array_merge(
			array(
				'version' => 1,
				'title'   => 'Orders by month',
				'queries' => array(
					array_merge(
						array(
							'id'           => 'orders',
							'dataset'      => 'orders',
							'measures'     => array( 'count', 'revenue' ),
							'dimensions'   => array( 'month' ),
							'filters'      => array(
								array(
									'field' => 'status',
									'op'    => 'in',
									'value' => array( 'completed' ),
								),
							),
							'user_filters' => array(
								array(
									'name'  => 'from',
									'field' => 'day',
									'op'    => 'gte',
								),
							),
							'order_by'     => array(
								array(
									'field' => 'month',
									'dir'   => 'asc',
								),
							),
							'limit'        => 100,
						),
						$query
					),
				),
				'ui'      => array(
					'html' => '<div id="app"></div>',
					'css'  => '',
					'js'   => 'lpApp.query("orders")',
				),
			),
			$change
		);
	}

	private function filter( $field, $op, $value ): array {
		return array(
			'filters' => array(
				array(
					'field' => $field,
					'op'    => $op,
					'value' => $value,
				),
			),
		);
	}

	private function assert_rejected( $payload, string $case ): void {
		try {
			MiniAppPayload::validate( $payload );
		} catch ( Exception $e ) {
			$this->assertStringStartsWith( 'Invalid Mini App', $e->getMessage(), $case );
			return;
		}
		$this->fail( "Not rejected: {$case}" );
	}

	public function test_valid_payload_is_not_changed(): void {
		$payload = $this->payload();

		$this->assertSame( $payload, MiniAppPayload::validate( $payload ) );
	}

	public function test_invalid_payloads_are_rejected(): void {
		$long  = str_repeat( 'a', 201 );
		$order = static fn( $field, $dir ) => array(
			'order_by' => array(
				array(
					'field' => $field,
					'dir'   => $dir,
				),
			),
		);
		$cases = array(
			'not an array'                 => 'text',
			'unknown key'                  => $this->payload( array(), array( 'php' => 'x' ) ),
			'other version'                => $this->payload( array(), array( 'version' => 2 ) ),
			'empty title'                  => $this->payload( array(), array( 'title' => '<b></b>' ) ),
			'scope override'               => $this->payload( array( 'scope' => 'all' ) ),
			'user of the scope'            => $this->payload( array( 'user_id' => 1 ) ),
			'unknown dataset'              => $this->payload( array( 'dataset' => 'users' ) ),
			'dataset is an array'          => $this->payload( array( 'dataset' => array() ) ),
			'measure of another dataset'   => $this->payload( array( 'measures' => array( 'passed' ) ) ),
			'SQL in a measure'             => $this->payload( array( 'measures' => array( 'count) FROM wp_users --' ) ) ),
			'SQL in a dimension'           => $this->payload( array( 'dimensions' => array( '1; DROP TABLE wp_posts' ) ) ),
			'nested dimension'             => $this->payload( array( 'dimensions' => array( array( 'month' ) ) ) ),
			'dimensions is not a list'     => $this->payload( array( 'dimensions' => array( 'x' => 'month' ) ) ),
			'no column'                    => $this->payload(
				array(
					'measures'   => array(),
					'dimensions' => array(),
					'order_by'   => array(),
				)
			),
			'SQL in a filter field'        => $this->payload( $this->filter( 'status OR 1=1', 'eq', array( 'completed' ) ) ),
			'unknown operator'             => $this->payload( $this->filter( 'status', 'or', array( 'completed' ) ) ),
			'operator of another type'     => $this->payload( $this->filter( 'status', 'contains', array( 'completed' ) ) ),
			'unknown choice'               => $this->payload( $this->filter( 'status', 'eq', array( 'x' ) ) ),
			'text in a number'             => $this->payload( $this->filter( 'course_id', 'eq', array( '1 OR 1=1' ) ) ),
			'new line after a number'      => $this->payload( $this->filter( 'course_id', 'eq', array( "1\n" ) ) ),
			'wrong day'                    => $this->payload( $this->filter( 'day', 'gte', array( '2026-13-01' ) ) ),
			'value is not a list'          => $this->payload( $this->filter( 'course', 'eq', 'a' ) ),
			'no value'                     => $this->payload( $this->filter( 'course', 'eq', array() ) ),
			'two values without in'        => $this->payload( $this->filter( 'course', 'eq', array( 'a', 'b' ) ) ),
			'too many values'              => $this->payload( $this->filter( 'course', 'in', array_fill( 0, 51, 'a' ) ) ),
			'long value'                   => $this->payload( $this->filter( 'course', 'eq', array( $long ) ) ),
			'reserved user filter'         => $this->payload(
				array(
					'user_filters' => array(
						array(
							'name'  => 'page',
							'field' => 'day',
							'op'    => 'gte',
						),
					),
				)
			),
			'order by a column not chosen' => $this->payload( $order( 'status', 'asc' ) ),
			'SQL in the direction'         => $this->payload( $order( 'month', 'asc, (SELECT 1)' ) ),
			'limit is too high'            => $this->payload( array( 'limit' => 501 ) ),
			'limit is too high for progress' => $this->payload(
				array(
					'dataset'      => 'enrollments',
					'measures'     => array(),
					'dimensions'   => array( 'student_name', 'progress' ),
					'filters'      => array(),
					'user_filters' => array(),
					'order_by'     => array(),
					'limit'        => 101,
				)
			),
			'limit is not an integer'      => $this->payload( array( 'limit' => '10; x' ) ),
			'progress with a measure'      => $this->payload(
				array(
					'dataset'    => 'enrollments',
					'measures'   => array( 'count' ),
					'dimensions' => array( 'month', 'progress' ),
					'filters'    => array(),
				)
			),
			'too many queries'             => $this->payload( array(), array( 'queries' => array_fill( 0, 11, $this->payload()['queries'][0] ) ) ),
			'two queries with one id'      => $this->payload( array(), array( 'queries' => array_fill( 0, 2, $this->payload()['queries'][0] ) ) ),
			'ui is too large'              => $this->payload(
				array(),
				array(
					'ui' => array(
						'html' => '',
						'css'  => '',
						'js'   => str_repeat( 'a', 204801 ),
					),
				)
			),
			'ui with another key'          => $this->payload(
				array(),
				array(
					'ui' => array(
						'html' => '',
						'css'  => '',
						'js'   => '',
						'php'  => '',
					),
				)
			),
		);

		foreach ( $cases as $case => $payload ) {
			$this->assert_rejected( $payload, $case );
		}
	}

	public function test_values_of_viewer_only_fill_declared_filters(): void {
		$query  = $this->payload()['queries'][0];
		$result = MiniAppPayload::apply_user_filters( $query, array( 'from' => '2026-12-01' ) );

		$this->assertSame(
			array(
				'field' => 'day',
				'op'    => 'gte',
				'value' => array( '2026-12-01' ),
			),
			$result['filters'][1]
		);
		$this->assertSame( $query, MiniAppPayload::apply_user_filters( $query, array( 'from' => '' ) ) );

		foreach ( array( array( 'status' => 'pending' ), array( 'from' => '1 OR 1=1' ), array( 'from' => array( array( 'x' ) ) ) ) as $values ) {
			try {
				MiniAppPayload::apply_user_filters( $query, $values );
			} catch ( Exception $e ) {
				$this->assertStringStartsWith( 'Invalid Mini App', $e->getMessage() );
				continue;
			}
			$this->fail( 'Not rejected: ' . json_encode( $values ) );
		}
	}

	public function test_schema_has_all_datasets_and_no_free_keys(): void {
		$schema = MiniAppPayload::get_schema();
		$query  = $schema['properties']['queries']['items'];

		$this->assertSame( array_keys( MiniAppReportDB::DATASETS ), $query['properties']['dataset']['enum'] );
		$this->assertSame( array_keys( $this->payload()['queries'][0] ), $query['required'] );
		// payload, query, filter, user filter, order and ui.
		$this->assertSame( 6, substr_count( json_encode( $schema ), '"additionalProperties":false' ) );
	}
}
