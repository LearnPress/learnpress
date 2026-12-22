<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Security;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Models\CourseModel;
use LearnPress\Models\CourseSectionModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * Regression: an instructor must not add items (lesson, quiz...) of another instructor
 * to own course (IDOR, lp-load-ajax=add_items_to_section).
 *
 * Static lookups are replaced with Mockery alias mocks, so each test runs in a
 * separate process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CourseSectionAddItemsIdorTest extends BrainMonkeyTestCase {

	const COURSE_ID        = 10;
	const SECTION_ID       = 100;
	const OWN_LESSON_ID    = 1001;
	const VICTIM_LESSON_ID = 2001;

	/**
	 * @var Mockery\MockInterface
	 */
	private $section_item;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->alias(
			static fn( $cap, $id = 0 ) => 'edit_post' === $cap && self::OWN_LESSON_ID === $id
		);

		$wpdb = Mockery::mock();
		$wpdb->shouldReceive( 'prepare' )->andReturn( '' );
		$lp_db                      = Mockery::mock( 'alias:LP_Database' );
		$lp_db->tb_lp_sections      = 'wp_learnpress_sections';
		$lp_db->tb_lp_section_items = 'wp_learnpress_section_items';
		$lp_db->wpdb                = $wpdb;
		$lp_db->shouldReceive( 'getInstance' )->andReturn( $lp_db );

		$items_db = Mockery::mock( 'alias:LP_Section_Items_DB' );
		$items_db->shouldReceive( 'getInstance' )->andReturnSelf();
		$items_db->shouldReceive( 'get_last_number_order' )->andReturn( 0 );

		$this->section_item = Mockery::mock( 'overload:LearnPress\Models\CourseSectionItemModel' );
		$this->section_item->shouldReceive( 'get_item_model_from_db' )->andReturn( false );
	}

	private function make_section(): CourseSectionModel {
		$section = Mockery::mock( CourseSectionModel::class )->makePartial();
		$section->shouldReceive( 'get_course_model' )->andReturn( Mockery::mock( CourseModel::class ) );
		$section->section_id        = self::SECTION_ID;
		$section->section_course_id = self::COURSE_ID;

		return $section;
	}

	public function test_add_items_rejects_item_of_other_instructor(): void {
		$this->section_item->shouldNotReceive( 'save' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'You do not have permission to edit this item.' );

		// Own lesson first: nothing must be saved when one item is not allowed.
		$this->make_section()->add_items(
			[
				'items' => [
					[
						'id'   => self::OWN_LESSON_ID,
						'type' => 'lp_lesson',
					],
					[
						'id'   => self::VICTIM_LESSON_ID,
						'type' => 'lp_lesson',
					],
				],
			]
		);
	}

	public function test_add_items_accepts_own_item(): void {
		$this->section_item->shouldReceive( 'save' )->once();

		$added = $this->make_section()->add_items(
			[
				'items' => [
					[
						'id'   => (string) self::OWN_LESSON_ID,
						'type' => 'lp_lesson',
					],
				],
			]
		);

		$this->assertCount( 1, $added );
		$this->assertSame( self::OWN_LESSON_ID, $added[0]->item_id );
		$this->assertSame( self::SECTION_ID, $added[0]->section_id );
	}
}
