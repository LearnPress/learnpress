<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\CourseBuilder;

use Brain\Monkey\Functions;
use DateTimeZone;
use LearnPress\Models\CourseModel;
use LearnPress\TemplateHooks\CourseBuilder\Course\BuilderEditCourseTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use Mockery;

/**
 * The publish date shown in Course Builder must match the one shown in WP admin.
 */
class BuilderEditCourseTemplateTest extends BrainMonkeyTestCase {

	/**
	 * Render the publish panel on a UTC+7 site where it is 16:30 now.
	 */
	private function render( string $status, string $post_date ): string {
		$timezone = new DateTimeZone( 'Asia/Ho_Chi_Minh' );

		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'wp_timezone' )->justReturn( $timezone );
		Functions\when( 'current_time' )->justReturn( strtotime( '2026-12-23 16:30:00' ) );
		Functions\when( 'mysql2date' )->alias( static fn( $format, $date ) => gmdate( $format, strtotime( $date ) ) );
		Functions\when( 'wp_date' )->alias(
			static fn( $format, $timestamp = null ) => ( new \DateTime( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone )->format( $format )
		);
		Functions\when( 'get_post' )->justReturn(
			(object) [
				'post_status'   => $status,
				'post_password' => '',
				'post_date'     => $post_date,
			]
		);

		$course = Mockery::mock( CourseModel::class );
		$course->shouldReceive( 'get_id' )->andReturn( 1 );

		return BuilderEditCourseTemplate::instance()->edit_publish( $course );
	}

	public function test_edit_publish_shows_published_date_in_site_time(): void {
		$html = $this->render( 'publish', '2026-12-23 16:20:02' );

		$this->assertStringContainsString( 'value="2026-12-23T16:20"', $html );
		$this->assertStringContainsString( '>Published on</label>', $html );
		$this->assertStringContainsString( 'data-utc-offset="25200"', $html );
	}

	public function test_edit_publish_shows_scheduled_for_future_date(): void {
		$html = $this->render( 'future', '2026-12-23 17:00:00' );

		$this->assertStringContainsString( 'value="2026-12-23T17:00"', $html );
		$this->assertStringContainsString( '>Scheduled for</label>', $html );
	}
}
