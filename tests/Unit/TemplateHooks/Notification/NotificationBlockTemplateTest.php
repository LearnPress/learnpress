<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\TemplateHooks\Notification;

use Brain\Monkey\Functions;
use LearnPress\TemplateHooks\Notification\NotificationBlockTemplate;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionClass;

if ( ! class_exists( 'LP_Settings', false ) ) {
	eval( 'class LP_Settings { public static $options = array(); public static function get_option( $name = "", $default = false ) { return self::$options[ $name ] ?? $default; } }' );
}

/**
 * Bell in the header navigation of block themes.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class NotificationBlockTemplateTest extends BrainMonkeyTestCase {

	private function template(): NotificationBlockTemplate {
		return ( new ReflectionClass( NotificationBlockTemplate::class ) )->newInstanceWithoutConstructor();
	}

	private function nav( array ...$blocks ): \ArrayObject {
		return new \ArrayObject( array_map( static fn( $block ) => (object) array( 'parsed_block' => $block ), $blocks ) );
	}

	private function in_template_part( NotificationBlockTemplate $template, string $area, \ArrayObject $nav ): \ArrayObject {
		Functions\when( 'get_block_template' )->justReturn( (object) array( 'area' => $area ) );
		$template->enter_template_part( "theme//{$area}", array( 'slug' => $area ) );
		$nav = $template->filter_navigation_blocks( $nav );

		return $nav;
	}

	public function test_block_theme_header_navigation_gets_one_bell(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$link = array( 'blockName' => 'core/navigation-link', 'innerBlocks' => array() );
		$bell = array( 'blockName' => 'learnpress/notifications', 'innerBlocks' => array() );

		$template = $this->template();
		$this->assertCount( 1, $template->filter_navigation_blocks( $this->nav( $link ) ), 'outside a template part' );
		$this->assertCount( 1, $this->in_template_part( $template, 'footer', $this->nav( $link ) ), 'footer' );

		$nav = $this->in_template_part( $template, 'header', $this->nav( $link ) );
		$this->assertCount( 2, $nav );
		$this->assertSame( 'learnpress/notifications', $nav[1]['blockName'] );
		$this->assertCount( 1, $template->filter_navigation_blocks( $this->nav( $link ) ), 'only the first navigation' );
		$this->assertSame( 'x', $template->hide_bell_block( 'x' ) );

		// Already there, also inside a submenu.
		$submenu = array( 'blockName' => 'core/navigation-submenu', 'innerBlocks' => array( $bell ) );
		foreach ( array( $bell, $submenu ) as $block ) {
			$this->assertCount( 1, $this->in_template_part( $this->template(), 'header', $this->nav( $block ) ) );
		}
	}

	public function test_block_theme_header_navigation_hides_the_bell_when_off(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		\LP_Settings::$options = array( 'noti_bell_menu' => 'no' );
		$template              = $this->template();

		$this->assertCount( 1, $this->in_template_part( $template, 'header', $this->nav( array( 'blockName' => 'learnpress/notifications' ) ) ) );
		$this->assertSame( '', $template->hide_bell_block( 'bell' ) );

		$template->after_navigation_block( '<nav></nav>' );
		$this->assertSame( 'bell', $template->hide_bell_block( 'bell' ), 'bells after the navigation stay' );
	}

	public function test_navigation_after_the_header_is_not_touched(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_block_template' )->justReturn( (object) array( 'area' => 'header' ) );
		$template = $this->template();

		// Header without a navigation, then one in the content.
		$template->enter_template_part( 'theme//header', array( 'slug' => 'header' ) );
		$template->leave_template_part( '', array( 'attrs' => array( 'slug' => 'header' ) ) );

		$this->assertCount( 1, $template->filter_navigation_blocks( $this->nav( array( 'blockName' => 'core/navigation-link' ) ) ) );
	}

	public function test_bell_is_listable(): void {
		$this->assertSame( array( 'core/x', 'learnpress/notifications' ), $this->template()->add_listable_block( array( 'core/x' ) ) );
	}
}
