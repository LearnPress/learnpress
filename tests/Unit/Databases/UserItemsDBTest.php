<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Databases;

use Brain\Monkey\Filters;
use LearnPress\Databases\UserItemsDB;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for UserItemsDB::sql_status_condition.
 */
class UserItemsDBTest extends BrainMonkeyTestCase {
	private const HOOK = 'learn-press/user-items/completed-statuses';

	private $wpdb_backup;

	protected function setUp(): void {
		parent::setUp();

		defined( 'LP_ITEM_COMPLETED' ) || define( 'LP_ITEM_COMPLETED', 'completed' );

		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = new class() {
			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb_backup;
		parent::tearDown();
	}

	public function test_only_completed_when_no_hook(): void {
		$this->assertSame( "ui.status = 'completed'", UserItemsDB::sql_status_condition( 'completed' ) );
		$this->assertSame(
			"(ui.status = 'completed') AND ui.item_type = 'lp_quiz'",
			UserItemsDB::sql_status_condition( 'completed', 'lp_quiz' )
		);
	}

	public function test_status_declared_applies_only_to_its_item_type(): void {
		Filters\expectApplied( self::HOOK )->andReturn( [ 'lp_assignment' => [ 'evaluated' ] ] );

		$assignment = "ui.status = 'completed' OR (ui.item_type = 'lp_assignment' AND ui.status = 'evaluated')";
		$this->assertSame( $assignment, UserItemsDB::sql_status_condition( 'completed' ) );
		$this->assertSame(
			"($assignment) AND ui.item_type = 'lp_assignment'",
			UserItemsDB::sql_status_condition( 'completed', 'lp_assignment' )
		);
		$this->assertStringNotContainsString( 'evaluated', UserItemsDB::sql_status_condition( 'completed', 'lp_quiz' ) );
	}

	public function test_hook_not_used_for_other_status(): void {
		Filters\expectApplied( self::HOOK )->never();

		$this->assertSame( "ui.status = 'started'", UserItemsDB::sql_status_condition( 'started' ) );
	}
}
