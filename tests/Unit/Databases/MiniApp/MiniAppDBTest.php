<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases\MiniApp;

use Brain\Monkey\Functions;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Databases\MiniApp\MiniAppMessageDB;
use LearnPress\Filters\MiniApp\MiniAppFilter;
use LearnPress\Models\MiniApp\MiniAppMessageModel;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * SQL of the Mini Apps tables, using a fake wpdb that records queries.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppDBTest extends BrainMonkeyTestCase {
	/**
	 * @var object Fake wpdb.
	 */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'wp_parse_id_list' )->alias(
			static fn( $v ) => array_unique( array_map( 'absint', is_array( $v ) ? $v : preg_split( '/[\s,]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY ) ) )
		);
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'current_time' )->justReturn( '2026-12-25 08:00:00' );

		$this->wpdb = new class() {
			public $prefix             = 'wp_';
			public $users              = 'wp_users';
			public $posts              = 'wp_posts';
			public $postmeta           = 'wp_postmeta';
			public $options            = 'wp_options';
			public $terms              = 'wp_terms';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $last_error         = '';
			public $insert_id          = 7;
			public $queries            = array();
			public $inserts            = array();
			public $results            = array();

			public function hide_errors() {}

			public function has_cap( $cap ) {
				return false;
			}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\' );
			}

			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), array_map( 'addslashes', array_map( 'strval', $args ) ) );
			}

			public function get_results( $query ) {
				$this->queries[] = $query;

				return $this->results;
			}

			public function get_var( $query ) {
				$this->queries[] = $query;

				return 3;
			}

			public function query( $query ) {
				$this->queries[] = $query;

				return 1;
			}

			public function insert( $table, $data ) {
				$this->inserts[] = array( $table, $data );

				return 1;
			}
		};

		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function last_query(): string {
		return preg_replace( '/\s+/', ' ', (string) end( $this->wpdb->queries ) );
	}

	public function test_get_apps_filters_by_title_and_status_without_json_columns(): void {
		$filter         = new MiniAppFilter();
		$filter->fields = MiniAppFilter::LIST_FIELDS;
		$filter->status = MiniAppModel::STATUS_PUBLISH;
		$filter->title  = "100% x' OR 1=1";
		$total          = 0;

		MiniAppDB::getInstance()->get_apps( $filter, $total );
		$sql = preg_replace( '/\s+/', ' ', $this->wpdb->queries[0] );

		$this->assertStringContainsString( 'FROM wp_learnpress_mini_apps AS', $sql );
		$this->assertStringContainsString( "AND status = 'publish'", $sql );
		$this->assertStringContainsString( "\\' OR 1=1%'", $sql );
		$this->assertStringNotContainsString( 'payload', $sql );
		$this->assertSame( 3, $total );
	}

	public function test_find_returns_decoded_app(): void {
		$this->wpdb->results = array(
			(object) array(
				'app_id'     => '7',
				'title'      => 'Orders',
				'author_id'  => '1',
				'status'     => 'draft',
				'payload'    => '{"version":1}',
				'access'     => 'broken json',
			),
		);

		$app = MiniAppModel::find( 7 );

		$this->assertStringContainsString( 'AND app_id = 7', $this->last_query() );
		$this->assertSame( 7, $app->get_id() );
		$this->assertSame( array( 'version' => 1 ), $app->payload );
		$this->assertSame( array(), $app->access );
	}

	public function test_find_returns_false_when_missing(): void {
		$this->assertFalse( MiniAppModel::find( 7 ) );
		$this->assertFalse( MiniAppModel::find( 0 ) );
	}

	public function test_save_inserts_then_updates(): void {
		$app             = new MiniAppModel();
		$app->title      = ' <b>Orders</b> ';
		$app->author_id  = 1;
		$app->payload    = array( 'title' => 'Báo cáo' );
		$app->save();

		list( $table, $data ) = $this->wpdb->inserts[0];
		$this->assertSame( 'wp_learnpress_mini_apps', $table );
		$this->assertSame( 'Orders', $data['title'] );
		$this->assertSame( '{"title":"Báo cáo"}', $data['payload'] );
		$this->assertNull( $data['published_payload'] );
		$this->assertArrayNotHasKey( 'app_id', $data );
		$this->assertSame( 7, $app->get_id() );

		$app->payload = array();
		$app->save();
		$this->assertStringContainsString( 'payload = null', $this->last_query() );
		$this->assertStringContainsString( 'app_id = 7', $this->last_query() );
	}

	public function test_save_app_loaded_for_a_list_keeps_its_json(): void {
		$app = new MiniAppModel(
			array(
				'app_id'    => 7,
				'title'     => 'Orders',
				'author_id' => 1,
				'access'    => '{"roles":["lp_teacher"]}',
			)
		);
		$app->access = array();
		$app->save();

		$this->assertStringContainsString( 'access = null', $this->last_query() );
		$this->assertStringNotContainsString( 'payload', $this->last_query() );
	}

	public function test_save_writes_only_changed_fields(): void {
		$app = new MiniAppModel(
			array(
				'app_id'            => 7,
				'title'             => 'Orders',
				'author_id'         => 1,
				'status'            => 'publish',
				'access'            => '{"user_ids":[36]}',
				'payload'           => '{"title":"Old"}',
				'published_payload' => '{"title":"Old"}',
			)
		);

		// Another request can unpublish the app while AI writes this answer.
		$app->payload = array( 'title' => 'New' );
		$app->save();
		$this->assertStringContainsString( 'payload = ', $this->last_query() );
		foreach ( array( 'status', 'access', 'published_payload', 'title =' ) as $field ) {
			$this->assertStringNotContainsString( $field, $this->last_query() );
		}

		// The next save compares with the values of the first one.
		$app->status = MiniAppModel::STATUS_DRAFT;
		$app->save();
		$this->assertStringContainsString( "status = 'draft'", $this->last_query() );
		$this->assertStringNotContainsString( 'payload', $this->last_query() );
	}

	public function test_save_and_delete_messages(): void {
		$message                 = new MiniAppMessageModel();
		$message->app_id         = 7;
		$message->user_id        = 1;
		$message->role           = MiniAppMessageModel::ROLE_ASSISTANT;
		$message->content        = ' Done ';
		$message->attachment_ids = array( 3, '4', 'x' );
		$message->save();

		list( $table, $data ) = $this->wpdb->inserts[0];
		$this->assertSame( 'wp_learnpress_mini_app_messages', $table );
		$this->assertSame( 'Done', $data['content'] );
		$this->assertSame( '3,4', $data['attachment_ids'] );

		MiniAppMessageDB::getInstance()->delete_messages( 7 );
		$this->assertStringContainsString( 'FROM wp_learnpress_mini_app_messages', $this->last_query() );
		$this->assertStringContainsString( 'AND app_id = 7', $this->last_query() );
	}

	public function test_get_by_app_returns_newest_messages_oldest_first(): void {
		$this->wpdb->results = array( (object) array( 'message_id' => 9 ), (object) array( 'message_id' => 8 ) );

		$messages = MiniAppMessageModel::get_by_app( 7, 2 );

		$this->assertStringContainsString( 'AND app_id = 7 ORDER BY message_id DESC LIMIT 0, 2', $this->last_query() );
		$this->assertSame( array( 8, 9 ), array_map( static fn( $m ) => $m->get_id(), $messages ) );
	}
}
