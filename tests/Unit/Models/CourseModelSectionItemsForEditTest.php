<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models;

use Brain\Monkey\Functions;
use LearnPress\Databases\CourseSectionDB;
use LearnPress\Models\CourseModel;
use LearnPress\Models\LessonPostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseModel::get_section_items_for_edit() / get_section_items().
 * CourseSectionDB singleton is replaced by a Mockery mock returning fixed sections / rows.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseModelSectionItemsForEditTest extends BrainMonkeyTestCase {

	/**
	 * @var Mockery\MockInterface
	 */
	private $db;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );

		$this->db                   = Mockery::mock( CourseSectionDB::class );
		CourseSectionDB::$_instance = $this->db;
	}

	protected function tearDown(): void {
		CourseSectionDB::$_instance = null;
		parent::tearDown();
	}

	/**
	 * Create a CourseModel test double that isolates get_item_model() from wpdb/WP cache.
	 *
	 * @param array<string, mixed> $data
	 * @param array<int, object>   $item_models Map of item_id => model returned by get_item_model().
	 */
	private function make_course( array $data = [ 'ID' => 5 ], array $item_models = [] ): CourseModel {
		return new class( $data, $item_models ) extends CourseModel {
			/**
			 * @var array<int, object>
			 */
			private array $stub_item_models;

			public function __construct( array $data, array $item_models ) {
				$this->stub_item_models = $item_models;
				parent::__construct( $data );
			}

			public function get_item_model(
				int $item_id,
				string $item_type,
				bool $check_assign = true,
				bool $for_edit = false
			) {
				return $this->stub_item_models[ $item_id ] ?? false;
			}
		};
	}

	/**
	 * Mock DB: sections of course and sections-items rows, $for_edit expected.
	 */
	private function expect_db( array $sections, array $rows, bool $for_edit = true ): void {
		$this->db->shouldReceive( 'get_sections_of_course' )->once()->with( 5 )->andReturn( $sections );
		$this->db->shouldReceive( 'get_sections_items_of_course' )->once()->with( 5, $for_edit )->andReturn( $rows );
	}

	private function section( int $id, int $order, string $name = '' ): object {
		return (object) [
			'section_id'          => $id,
			'section_order'       => $order,
			'section_name'        => $name ? $name : "Section $id",
			'section_description' => '',
		];
	}

	private function row( int $section_id, int $section_order, int $item_id, int $item_order, string $status ): object {
		return (object) [
			'section_id'          => $section_id,
			'section_order'       => $section_order,
			'section_name'        => "Section $section_id",
			'section_description' => '',
			'item_id'             => $item_id,
			'item_order'          => $item_order,
			'item_type'           => 'lp_lesson',
			'post_status'         => $status,
			'post_title'          => "Item $item_id &amp; co",
		];
	}

	public function test_get_section_items_for_edit_keeps_hidden_items_in_order_with_status(): void {
		$this->expect_db(
			[ $this->section( 1, 1 ), $this->section( 2, 2 ) ],
			[
				$this->row( 1, 1, 11, 1, 'publish' ),
				$this->row( 1, 1, 13, 3, 'publish' ),
				$this->row( 1, 1, 12, 2, 'draft' ),
				$this->row( 2, 2, 21, 1, 'trash' ),
			]
		);

		$course   = $this->make_course( [ 'ID' => 5 ] );
		$sections = $course->get_section_items_for_edit();

		$this->assertCount( 2, $sections );
		$this->assertSame( [ 11, 12, 13 ], array_map( static fn( $i ) => $i->item_id, $sections[0]->items ) );
		$this->assertSame( 'draft', $sections[0]->items[1]->post_status );
		$this->assertSame( 'Item 12 & co', $sections[0]->items[1]->title );
		$this->assertSame( 'trash', $sections[1]->items[0]->post_status );
	}

	public function test_get_section_items_for_edit_populates_lesson_preview(): void {
		$this->expect_db(
			[ $this->section( 1, 1 ) ],
			[
				$this->row( 1, 1, 11, 1, 'publish' ),
				$this->row( 1, 1, 12, 2, 'draft' ),
			]
		);

		$preview_lesson = Mockery::mock( LessonPostModel::class );
		$preview_lesson->shouldReceive( 'has_preview' )->once()->andReturn( true );

		$regular_lesson = Mockery::mock( LessonPostModel::class );
		$regular_lesson->shouldReceive( 'has_preview' )->once()->andReturn( false );

		$course   = $this->make_course(
			[ 'ID' => 5 ],
			[
				11 => $preview_lesson,
				12 => $regular_lesson,
			]
		);
		$sections = $course->get_section_items_for_edit();

		$this->assertCount( 1, $sections );
		$this->assertTrue( $sections[0]->items[0]->preview );
		$this->assertFalse( $sections[0]->items[1]->preview );
	}

	public function test_get_section_items_frontend_gets_only_publish_items(): void {
		$this->expect_db( [ $this->section( 1, 1 ) ], [], false );

		$sections = $this->make_course( [ 'ID' => 5 ] )->get_section_items();

		$this->assertCount( 1, $sections );
		$this->assertSame( [], $sections[0]->items );
	}

	public function test_get_section_items_invalidates_stale_sections_items_edit(): void {
		$this->expect_db( [ $this->section( 1, 1 ) ], [], false );

		$course = $this->make_course(
			[
				'ID'                  => 5,
				'sections_items'      => null,
				'sections_items_edit' => [ (object) [ 'section_id' => 99, 'items' => [] ] ],
			]
		);

		$course->get_section_items();

		$this->assertNull( $course->sections_items_edit );
	}

	public function test_get_section_items_for_edit_keeps_empty_sections_and_sets_edit_key(): void {
		$this->expect_db(
			[ $this->section( 1, 1 ), $this->section( 2, 2, 'Empty' ) ],
			[ $this->row( 1, 1, 11, 1, 'pending' ) ]
		);

		$course   = $this->make_course( [ 'ID' => 5 ] );
		$sections = $course->get_section_items_for_edit();

		$this->assertCount( 2, $sections );
		$this->assertSame( 'Empty', $sections[1]->section_name );
		$this->assertSame( [], $sections[1]->items );
		// Stored on key sections_items_edit (saved to json), never on frontend sections_items.
		$this->assertSame( $sections, $course->sections_items_edit );
		$this->assertNull( $course->sections_items );
	}

	public function test_get_section_items_for_edit_reads_edit_key_when_sections_items_set(): void {
		$this->db->shouldNotReceive( 'get_sections_of_course' );
		$this->db->shouldNotReceive( 'get_sections_items_of_course' );

		$cached = [ (object) [ 'section_id' => 1, 'items' => [] ] ];
		$course = $this->make_course(
			[
				'ID'                  => 5,
				'sections_items'      => [],
				'sections_items_edit' => $cached,
			]
		);

		$this->assertSame( $cached, $course->get_section_items_for_edit() );
	}

	public function test_get_section_items_for_edit_queries_db_when_sections_items_reset(): void {
		$this->expect_db( [ $this->section( 1, 1 ) ], [ $this->row( 1, 1, 11, 1, 'draft' ) ] );

		// sections_items null = curriculum changed, edit key is stale.
		$course = $this->make_course(
			[
				'ID'                  => 5,
				'sections_items'      => null,
				'sections_items_edit' => [ (object) [ 'section_id' => 99, 'items' => [] ] ],
			]
		);

		$sections = $course->get_section_items_for_edit();

		$this->assertSame( 1, $sections[0]->section_id );
		$this->assertSame( 'draft', $sections[0]->items[0]->post_status );
	}
}
