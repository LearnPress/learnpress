<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\CourseBuilder;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use LearnPress\CourseBuilder\CourseBuilder;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for CourseBuilder links.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CourseBuilderTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();

		\Mockery::mock( 'alias:LP_Settings' )->shouldReceive( 'get_option' )->andReturn( 'course-builder' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'http://site.test/' . ltrim( $path, '/' ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	public function test_get_tab_link_build_path_before_filter(): void {
		Filters\expectApplied( 'learn-press/course-builder/link' )
			->once()
			->with( 'http://site.test/course-builder/courses/12/settings/', 'courses/12/settings/' )
			->andReturnUsing( static fn( $link ) => $link . '?lang=vi' );

		// Query args added by filter must stay at the end of link.
		$this->assertSame(
			'http://site.test/course-builder/courses/12/settings/?lang=vi',
			CourseBuilder::get_tab_link( 'courses', 12, 'settings' )
		);
	}

	public function test_get_tab_link_empty_tab(): void {
		$this->assertSame( '', CourseBuilder::get_tab_link( false ) );
	}

	public function test_get_tab_link_pagination_keep_query_args_after_page(): void {
		Filters\expectApplied( 'learn-press/course-builder/link' )
			->andReturnUsing( static fn( $link ) => $link . '?lang=vi' );

		$this->assertSame(
			'http://site.test/course-builder/lessons/page/%#%/?lang=vi',
			CourseBuilder::get_tab_link_pagination( 'lessons' )
		);
	}

	public function test_html_hidden_inputs_query_url(): void {
		$html = CourseBuilder::html_hidden_inputs_query_url( 'http://site.test/course-builder/courses/?lang=vi&x="><script>' );

		$this->assertStringContainsString( '<input type="hidden" name="lang" value="vi">', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}

	public function test_html_hidden_inputs_query_url_no_query(): void {
		$this->assertSame( '', CourseBuilder::html_hidden_inputs_query_url( 'http://site.test/course-builder/courses/' ) );
	}
}
