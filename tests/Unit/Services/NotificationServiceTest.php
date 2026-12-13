<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Exception;
use LearnPress\Databases\Notification\NotificationMessageDB;
use LearnPress\Databases\Notification\NotificationUserDB;
use LearnPress\Services\NotificationService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;

/**
 * Unit tests for NotificationService core API, security validation, retries, and pagination.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationServiceTest extends BrainMonkeyTestCase {

	private $msg_db;
	private $user_db;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );

				return trim( strip_tags( (string) $text ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $text ) => trim( strip_tags( (string) $text ) )
		);
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn( $text ) => (string) $text );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url ) => parse_url( (string) $url ) );
		Functions\when( 'esc_html' )->alias(
			static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_url' )->alias(
			static fn( $url ) => htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' )
		);
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url, $protocols = null ) {
				$raw    = trim( (string) $url );
				$parsed = parse_url( $raw );
				if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) ) {
					return '';
				}
				if ( is_array( $protocols ) && ! in_array( strtolower( $parsed['scheme'] ), $protocols, true ) ) {
					return '';
				}

				return filter_var( $raw, FILTER_SANITIZE_URL ) ?: '';
			}
		);
		Functions\when( 'wp_kses' )->alias(
			static function ( $html, $allowed_html ) {
				$allowed = '<' . implode( '><', array_keys( $allowed_html ) ) . '>';

				return strip_tags( (string) $html, $allowed );
			}
		);

		$this->msg_db  = Mockery::mock( NotificationMessageDB::class );
		$this->user_db = Mockery::mock( NotificationUserDB::class );

		$this->set_singleton( NotificationMessageDB::class, '_instance', $this->msg_db );
		$this->set_singleton( NotificationUserDB::class, '_instance', $this->user_db );
		$this->set_singleton( NotificationService::class, 'instance', null );
	}

	protected function tearDown(): void {
		$this->set_singleton( NotificationMessageDB::class, '_instance', null );
		$this->set_singleton( NotificationUserDB::class, '_instance', null );
		$this->set_singleton( NotificationService::class, 'instance', null );
		$this->msg_db  = null;
		$this->user_db = null;
		parent::tearDown();
	}

	private function set_singleton( string $class_name, string $prop_name, $instance ): void {
		$prop = new ReflectionProperty( $class_name, $prop_name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $instance );
	}

	public function test_create_persists_sanitized_snapshot_and_fires_created_hook_for_inserted_users(): void {
		$service = NotificationService::instance();

		$this->msg_db->shouldReceive( 'insert_message' )
			->once()
			->with(
				Mockery::on(
					static function ( array $data ): bool {
						$decoded = json_decode( $data['payload'], true );

						return 'course_enrolled' === $data['type']
							&& 'course_enrolled:55' === $data['event_key']
							&& '2026-12-02 10:00:00' === $data['created_at']
							&& ! array_key_exists( 'expires_at', $data )
							&& 1 === $decoded['version']
							&& 'Enrolled in PHP & MySQL' === $decoded['title']
							&& ! array_key_exists( 'content_html', $data )
							&& false === strpos( $data['payload'], '<script>' );
					}
				)
			)
			->andReturn( 101 );

		$this->user_db->shouldReceive( 'insert_recipients_ignore' )
			->once()
			->with( 101, array( 7, 8 ), '2026-12-02 10:00:00' )
			->andReturn( array( 7, 8 ) );

		Actions\expectDone( 'learn-press/notification/created' )
			->once()
			->with(
				101,
				array( 7, 8 ),
				Mockery::on( static fn( array $p ) => 1 === $p['version'] && 'Enrolled in PHP & MySQL' === $p['title'] ),
				'course_enrolled'
			);

		$id = $service->create(
			'course_enrolled',
			array(
				'title'       => '<b>Enrolled</b> in PHP & MySQL <script>alert(1)</script>',
				'description' => 'Start learning today!',
				'image'       => 'https://example.com/thumb.jpg',
				'action'      => array(
					'label' => 'Continue Course',
					'url'   => 'https://example.com/courses/php-mysql/',
				),
				'data'        => array( 'course_id' => 77 ),
			),
			array( 7, '8', 7, 0, -3 ),
			array(
				'event_key'  => 'course_enrolled:55',
				'created_at' => '2026-12-02 10:00:00',
			)
		);

		$this->assertSame( 101, $id );
	}

	public function test_create_rejects_unsafe_urls_and_malformed_payloads(): void {
		$service = NotificationService::instance();

		$unsafe_urls = array(
			'javascript:alert(1)',
			'data:text/html;base64,PHNjcmlwdD4=',
			'vbscript:msgbox(1)',
			'/relative/course/link',
			'//evil.example.com/phish',
			'example.com/missing-scheme',
			'ftp://files.example.com/archive.zip',
			"https://example.com/bad\nheader",
		);

		foreach ( $unsafe_urls as $bad_url ) {
			try {
				$service->create(
					'custom',
					array(
						'title'  => 'Test',
						'action' => array(
							'label' => 'Open',
							'url'   => $bad_url,
						),
					),
					array( 5 )
				);
				$this->fail( "Expected exception for unsafe action.url: {$bad_url}" );
			} catch ( Exception $e ) {
				$this->assertStringContainsString( 'action.url', $e->getMessage() );
			}

			try {
				$service->create(
					'custom',
					array(
						'title' => 'Test',
						'image' => $bad_url,
					),
					array( 5 )
				);
				$this->fail( "Expected exception for unsafe image: {$bad_url}" );
			} catch ( Exception $e ) {
				$this->assertStringContainsString( 'image', $e->getMessage() );
			}
		}

		// Unsupported payload version.
		try {
			$service->create(
				'custom',
				array(
					'version' => 2,
					'title'   => 'Future',
				),
				array( 5 )
			);
			$this->fail( 'Expected exception for version 2.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'version', $e->getMessage() );
		}

		// Empty title after stripping tags.
		try {
			$service->create( 'custom', array( 'title' => '<script></script>   ' ), array( 5 ) );
			$this->fail( 'Expected exception for empty title.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'title', $e->getMessage() );
		}

		// Oversized event_key (> 191 chars).
		try {
			$service->create(
				'custom',
				array( 'title' => 'Valid' ),
				array( 5 ),
				array( 'event_key' => str_repeat( 'a', 192 ) )
			);
			$this->fail( 'Expected exception for oversized event_key.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'event_key', $e->getMessage() );
		}
	}

	public function test_create_with_empty_recipients_returns_zero_without_writing_orphan_message(): void {
		$service = NotificationService::instance();

		Actions\expectDone( 'learn-press/notification/created' )->never();

		$result = $service->create(
			'custom',
			array( 'title' => 'No valid users' ),
			array( 0, -10, '', 'guest' )
		);

		$this->assertSame( 0, $result );
	}

	public function test_create_retry_semantics_only_emit_hook_for_newly_inserted_users_and_propagate_partial_failures(): void {
		$service = NotificationService::instance();

		// Full duplicate retry: insert_recipients_ignore returns [] -> created hook MUST NOT fire.
		$this->msg_db->shouldReceive( 'insert_message' )->once()->andReturn( 200 );
		$this->user_db->shouldReceive( 'insert_recipients_ignore' )
			->once()
			->andReturn( array() );

		Actions\expectDone( 'learn-press/notification/created' )->never();

		$this->assertSame(
			200,
			$service->create(
				'order_completed',
				array( 'title' => 'Order #50' ),
				array( 10, 11 ),
				array( 'event_key' => 'order_completed:50' )
			)
		);

		// Partial-batch retry: users 10 & 11 existed, 12 newly attached -> hook fires with [12] only.
		$this->msg_db->shouldReceive( 'insert_message' )->once()->andReturn( 200 );
		$this->user_db->shouldReceive( 'insert_recipients_ignore' )
			->once()
			->andReturn( array( 12 ) );

		Actions\expectDone( 'learn-press/notification/created' )
			->once()
			->with( 200, array( 12 ), Mockery::type( 'array' ), 'order_completed' );

		$this->assertSame(
			200,
			$service->create(
				'order_completed',
				array( 'title' => 'Order #50' ),
				array( 10, 11, 12 ),
				array( 'event_key' => 'order_completed:50' )
			)
		);

		// Partial failure during recipient attachment: propagates exception without firing created hook.
		$this->msg_db->shouldReceive( 'insert_message' )->once()->andReturn( 201 );
		$this->user_db->shouldReceive( 'insert_recipients_ignore' )
			->once()
			->andThrow( new Exception( 'Batch recipient insert failed' ) );

		$this->expectException( Exception::class );
		$service->create( 'custom', array( 'title' => 'Failure' ), array( 10 ) );
	}

	public function test_get_list_cursor_pagination_ignores_forged_args_and_stays_stable_under_arrivals_and_archives(): void {
		$service = NotificationService::instance();

		$this->assertSame(
			array(
				'items'       => array(),
				'has_more'    => false,
				'next_cursor' => null,
			),
			$service->get_list( 0, array( 'user_id' => 7 ) )
		);

		// Page 1 with limit = 2 -> queries limit + 1 = 3 rows; ignores forged $args['user_id'] = 999.
		$this->user_db->shouldReceive( 'get_inbox_rows' )
			->once()
			->with( 7, 3, 0, false )
			->andReturn(
				array(
					(object) array(
						'id'              => 30,
						'notification_id' => 300,
						'user_id'         => 7,
						'read_at'         => null,
						'archived_at'     => null,
						'created_at'      => '2026-12-02 10:03:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N30"}',
					),
					(object) array(
						'id'              => 20,
						'notification_id' => 200,
						'user_id'         => 7,
						'read_at'         => null,
						'archived_at'     => null,
						'created_at'      => '2026-12-02 10:02:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N20"}',
					),
					(object) array(
						'id'              => 10,
						'notification_id' => 100,
						'user_id'         => 7,
						'read_at'         => '2026-12-02 10:05:00',
						'archived_at'     => null,
						'created_at'      => '2026-12-02 10:01:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N10"}',
					),
				)
			);

		$page1 = $service->get_list(
			7,
			array(
				'limit'   => 2,
				'user_id' => 999,
			)
		);
		$this->assertCount( 2, $page1['items'] );
		$this->assertTrue( $page1['has_more'] );
		$this->assertSame( 20, $page1['next_cursor'] );
		$this->assertSame( 30, $page1['items'][0]->get_id() );
		$this->assertSame( 20, $page1['items'][1]->get_id() );

		// Even if new item id=31 arrives and item id=30 is archived before Page 2 loads,
		// before_id = 20 fetches strictly < 20 without duplicating 20 or skipping 10!
		$this->user_db->shouldReceive( 'get_inbox_rows' )
			->once()
			->with( 7, 3, 20, false )
			->andReturn(
				array(
					(object) array(
						'id'              => 10,
						'notification_id' => 100,
						'user_id'         => 7,
						'read_at'         => '2026-12-02 10:05:00',
						'archived_at'     => null,
						'created_at'      => '2026-12-02 10:01:00',
						'type'            => 'course_enrolled',
						'payload'         => '{"version":1,"title":"N10"}',
					),
				)
			);

		$page2 = $service->get_list(
			7,
			array(
				'limit'     => 2,
				'before_id' => $page1['next_cursor'],
			)
		);
		$this->assertCount( 1, $page2['items'] );
		$this->assertFalse( $page2['has_more'] );
		$this->assertNull( $page2['next_cursor'] );
		$this->assertSame( 10, $page2['items'][0]->get_id() );
	}

	public function test_get_list_only_unread_and_count_inbox(): void {
		$service = NotificationService::instance();

		$this->user_db->shouldReceive( 'get_inbox_rows' )->once()->with( 7, 21, 0, true )->andReturn( array() );
		$this->assertSame( array(), $service->get_list( 7, array( 'only_unread' => true ) )['items'] );

		$this->user_db->shouldReceive( 'count_inbox' )->once()->with( 7 )->andReturn(
			array(
				'total'  => 4,
				'unread' => 1,
			)
		);
		$this->assertSame(
			array(
				'total'  => 4,
				'unread' => 1,
			),
			$service->count_inbox( 7 )
		);
	}

	public function test_count_and_mutations_enforce_ownership_and_reject_forged_notification_ids(): void {
		$service = NotificationService::instance();

		$this->assertSame( 0, $service->count_unread( 0 ) );
		$this->assertFalse( $service->mark_read( 0, 100 ) );
		$this->assertFalse( $service->mark_read( 7, -5 ) );
		$this->assertSame( 0, $service->mark_all_read( 0 ) );
		$this->assertFalse( $service->archive( 0, 100 ) );

		$this->user_db->shouldReceive( 'count_unread' )->once()->with( 7 )->andReturn( 3 );
		$this->assertSame( 3, $service->count_unread( 7 ) );

		// Forged notification_id 999 (belongs to user 8, not user 7): mark_read updates 0 rows, find returns null -> false.
		$this->user_db->shouldReceive( 'mark_read' )->once()->with( 7, 999 )->andReturn( 0 );
		$this->user_db->shouldReceive( 'get_by_user_and_notification' )->once()->with( 7, 999 )->andReturn( null );
		$this->assertFalse( $service->mark_read( 7, 999 ) );

		// Forged notification_id 999 on archive -> false.
		$this->user_db->shouldReceive( 'archive' )->once()->with( 7, 999 )->andReturn( 0 );
		$this->user_db->shouldReceive( 'get_by_user_and_notification' )->once()->with( 7, 999 )->andReturn( null );
		$this->assertFalse( $service->archive( 7, 999 ) );

		// Owned unread notification 100 -> mark_read updates 1 row -> true.
		$this->user_db->shouldReceive( 'mark_read' )->once()->with( 7, 100 )->andReturn( 1 );
		$this->assertTrue( $service->mark_read( 7, 100 ) );

		// Idempotent repeat mark_read on already-read owned non-archived notification 100 -> true.
		$this->user_db->shouldReceive( 'mark_read' )->once()->with( 7, 100 )->andReturn( 0 );
		$this->user_db->shouldReceive( 'get_by_user_and_notification' )
			->once()
			->with( 7, 100 )
			->andReturn(
				(object) array(
					'id'              => 10,
					'notification_id' => 100,
					'user_id'         => 7,
					'read_at'         => '2026-12-02 10:05:00',
					'archived_at'     => null,
					'created_at'      => '2026-12-02 10:00:00',
				)
			);
		$this->assertTrue( $service->mark_read( 7, 100 ) );

		// mark_unread: invalid ids, forged id, owned read -> updated, already unread -> idempotent true.
		$this->assertFalse( $service->mark_unread( 0, 100 ) );
		$this->user_db->shouldReceive( 'mark_unread' )->once()->with( 7, 999 )->andReturn( 0 );
		$this->user_db->shouldReceive( 'get_by_user_and_notification' )->once()->with( 7, 999 )->andReturn( null );
		$this->assertFalse( $service->mark_unread( 7, 999 ) );
		$this->user_db->shouldReceive( 'mark_unread' )->once()->with( 7, 100 )->andReturn( 1 );
		$this->assertTrue( $service->mark_unread( 7, 100 ) );
		$this->user_db->shouldReceive( 'mark_unread' )->once()->with( 7, 101 )->andReturn( 0 );
		$this->user_db->shouldReceive( 'get_by_user_and_notification' )
			->once()
			->with( 7, 101 )
			->andReturn(
				(object) array(
					'id'              => 11,
					'notification_id' => 101,
					'user_id'         => 7,
					'read_at'         => null,
					'archived_at'     => null,
					'created_at'      => '2026-12-02 10:00:00',
				)
			);
		$this->assertTrue( $service->mark_unread( 7, 101 ) );

		// mark_all_read.
		$this->user_db->shouldReceive( 'mark_all_read' )->once()->with( 7 )->andReturn( 2 );
		$this->assertSame( 2, $service->mark_all_read( 7 ) );

		// Owned archive -> updates 1 row -> true.
		$this->user_db->shouldReceive( 'archive' )->once()->with( 7, 100 )->andReturn( 1 );
		$this->assertTrue( $service->archive( 7, 100 ) );
	}
}
