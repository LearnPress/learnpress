<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models\MiniApp;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Models\MiniApp\MiniAppMessageModel;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Rules of the Mini Apps models. No DB access: invalid data is refused before a query.
 */
class MiniAppModelTest extends BrainMonkeyTestCase {
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
	}

	/**
	 * @dataProvider provide_invalid_apps
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provide_invalid_apps' )]
	public function test_save_refuses_invalid_app( array $data ): void {
		$app = new MiniAppModel();
		foreach ( $data as $key => $value ) {
			$app->{$key} = $value;
		}

		$this->expectException( Exception::class );
		$app->save();
	}

	public static function provide_invalid_apps(): array {
		return array(
			'no title'       => array( array( 'title' => '  ', 'author_id' => 1 ) ),
			'no author'      => array( array( 'title' => 'Orders' ) ),
			'unknown status' => array( array( 'title' => 'Orders', 'author_id' => 1, 'status' => 'trash' ) ),
		);
	}

	public function test_has_unpublished_changes(): void {
		$app                    = new MiniAppModel();
		$app->payload           = array( 'title' => 'New' );
		$app->published_payload = array( 'title' => 'Old' );
		$this->assertFalse( $app->has_unpublished_changes() );

		$app->status = MiniAppModel::STATUS_PUBLISH;
		$this->assertTrue( $app->has_unpublished_changes() );

		$app->published_payload = $app->payload;
		$this->assertFalse( $app->has_unpublished_changes() );
	}

	public function test_version_only_grows_with_new_code(): void {
		$app          = new MiniAppModel();
		$app->payload = array( 'title' => 'Old' );
		$this->assertSame( 1, $app->get_next_version(), 'first version' );

		$app->published_payload = $app->payload;
		$app->published_version = 1;
		$this->assertSame( 1, $app->get_next_version(), 'same code' );

		$app->payload = array( 'title' => 'New' );
		$this->assertSame( 2, $app->get_next_version(), 'new code' );
	}

	public function test_message_with_unknown_role_is_refused(): void {
		$message          = new MiniAppMessageModel();
		$message->app_id  = 7;
		$message->user_id = 1;
		$message->content = 'Hi';
		$message->role    = 'system';

		$this->expectException( Exception::class );
		$message->save();
	}
}
