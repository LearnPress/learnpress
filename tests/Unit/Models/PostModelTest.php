<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Models;

use Brain\Monkey\Functions;
use LearnPress\Models\PostModel;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

/**
 * Unit tests for PostModel metadata snapshot helpers.
 */
class PostModelTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'maybe_serialize' )->alias(
			static function ( $data ) {
				return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		);
	}

	private function make_post( array $meta ): PostModel {
		$post            = new PostModel();
		$post->meta_data = (object) $meta;

		return $post;
	}

	public function test_get_metadata_snapshot_serializes_values(): void {
		$this->skip_if_no_method( PostModel::class, 'get_metadata_snapshot' );
		$post = $this->make_post(
			[
				'_lp_level' => 'beginner',
				'_el_data'  => [ 'a' => 1 ],
			]
		);

		$snapshot = $post->get_metadata_snapshot();

		$this->assertSame( 'beginner', $snapshot['_lp_level'] );
		$this->assertSame( serialize( [ 'a' => 1 ] ), $snapshot['_el_data'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	public function test_keep_only_changed_metadata_removes_unchanged_meta(): void {
		$this->skip_if_no_method( PostModel::class, 'get_metadata_snapshot' );
		$post     = $this->make_post(
			[
				'_lp_level'   => 'beginner',
				'_el_data'    => [ 'a' => 1 ],
				'_lp_retake'  => '1',
			]
		);
		$snapshot = $post->get_metadata_snapshot();

		$post->meta_data->_lp_level = 'expert';
		$post->meta_data->_lp_new   = 'yes';

		$post->keep_only_changed_metadata( $snapshot );

		$this->assertSame(
			[
				'_lp_level' => 'expert',
				'_lp_new'   => 'yes',
			],
			(array) $post->meta_data
		);
	}

	public function test_keep_only_changed_metadata_detects_type_change(): void {
		$this->skip_if_no_method( PostModel::class, 'get_metadata_snapshot' );
		$post     = $this->make_post( [ '_el_data' => [ 'a' => 1 ] ] );
		$snapshot = $post->get_metadata_snapshot();

		$post->meta_data->_el_data = (object) [ 'a' => 1 ];
		$post->keep_only_changed_metadata( $snapshot );

		$this->assertObjectHasProperty( '_el_data', $post->meta_data );
	}

	public function test_keep_only_changed_metadata_with_nothing_changed_returns_empty(): void {
		$this->skip_if_no_method( PostModel::class, 'get_metadata_snapshot' );
		$post     = $this->make_post( [ '_lp_level' => 'beginner' ] );
		$snapshot = $post->get_metadata_snapshot();

		$post->keep_only_changed_metadata( $snapshot );

		$this->assertSame( [], (array) $post->meta_data );
	}

	/**
	 * Regression: quiz viewed inside course, Elementor read global post (course) and printed course content.
	 */
	public function test_get_the_content_runs_the_content_filters_with_own_post_as_global(): void {
		$course          = (object) [ 'ID' => 1 ];
		$quiz            = (object) [ 'ID' => 2 ];
		$GLOBALS['post'] = $course;

		Functions\when( 'get_post' )->justReturn( $quiz );
		Functions\when( 'setup_postdata' )->justReturn( true );
		Functions\when( 'get_the_content' )->justReturn( 'quiz content' );
		$id_in_filter = 0;
		\Brain\Monkey\Filters\expectApplied( 'the_content' )->once()->andReturnUsing(
			static function ( $content ) use ( &$id_in_filter ) {
				$id_in_filter = $GLOBALS['post']->ID;

				return $content;
			}
		);

		$model     = new PostModel();
		$model->ID = 2;

		$this->assertSame( 'quiz content', $model->get_the_content() );
		$this->assertSame( 2, $id_in_filter );
		$this->assertSame( $course, $GLOBALS['post'] );
	}

	/**
	 * Regression: scheduling a draft created in WP admin published it at once, wp_update_post() reset its date.
	 */
	public function test_save_passes_edit_date_to_wp_update_post(): void {
		$updated = [];
		Functions\when( 'get_post' )->justReturn( (object) [ 'ID' => 2 ] );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_update_post' )->alias(
			static function ( $data ) use ( &$updated ) {
				$updated[] = $data['edit_date'];

				return $data['ID'];
			}
		);

		$model = $this->getMockBuilder( PostModel::class )->disableOriginalConstructor()->onlyMethods( [ 'get_metadata', 'clean_caches' ] )->getMock();
		$model->method( 'get_metadata' )->willReturn( new \stdClass() );
		$model->ID = 2;
		$model->save( true );
		$model->edit_date = true;
		$model->save( true );

		$this->assertSame( [ false, true ], $updated );
	}
}
