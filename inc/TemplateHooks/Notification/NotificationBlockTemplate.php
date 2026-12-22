<?php
/**
 * Bell in the header navigation of block themes: hooks on the core Template Part and Navigation blocks.
 * Classic menus are handled by NotificationTemplate::filter_menu_items().
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\TemplateHooks\Notification;

use LearnPress\Helpers\Singleton;
use LearnPress\Services\NotificationService;
use WP_Block_List;

defined( 'ABSPATH' ) || exit;

class NotificationBlockTemplate {
	use Singleton;

	const BLOCK_NAME = 'learnpress/notifications';

	/**
	 * @var string Slug of the header template part being rendered, '' outside of it.
	 */
	protected $header_slug = '';

	/**
	 * @var bool The first Navigation block of the header is handled.
	 */
	protected $is_header_nav_done = false;

	/**
	 * @var bool Bell blocks render nothing.
	 */
	protected $hide_block_bell = false;

	public function init() {
		add_action( 'render_block_core_template_part_post', array( $this, 'enter_template_part' ), 10, 2 );
		add_action( 'render_block_core_template_part_file', array( $this, 'enter_template_part' ), 10, 2 );
		add_filter( 'render_block_core/template-part', array( $this, 'leave_template_part' ), 10, 2 );
		add_filter( 'block_core_navigation_render_inner_blocks', array( $this, 'filter_navigation_blocks' ) );
		add_filter( 'block_core_navigation_listable_blocks', array( $this, 'add_listable_block' ) );
		add_filter( 'render_block_' . self::BLOCK_NAME, array( $this, 'hide_bell_block' ) );
		add_filter( 'render_block_core/navigation', array( $this, 'after_navigation_block' ) );
	}

	/**
	 * A template part starts rendering. Remember it when it is the header.
	 *
	 * @param string $template_part_id Template part ID.
	 * @param array  $attributes       Block attributes.
	 */
	public function enter_template_part( $template_part_id, $attributes ) {
		if ( '' !== $this->header_slug || $this->is_header_nav_done || ! is_user_logged_in() ) {
			return;
		}

		$template = get_block_template( $template_part_id, 'wp_template_part' );
		if ( $template && 'header' === $template->area ) {
			$this->header_slug = (string) ( $attributes['slug'] ?? '' );
		}
	}

	/**
	 * The header template part is rendered.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Parsed block.
	 *
	 * @return string
	 */
	public function leave_template_part( $content, $block ) {
		if ( ( $block['attrs']['slug'] ?? '' ) === $this->header_slug ) {
			$this->header_slug = '';
		}

		return $content;
	}

	/**
	 * Same rule as NotificationTemplate::filter_menu_items() for the first Navigation block of the header.
	 *
	 * @param WP_Block_List $inner_blocks Navigation items.
	 *
	 * @return WP_Block_List
	 */
	public function filter_navigation_blocks( $inner_blocks ) {
		if ( '' === $this->header_slug || $this->is_header_nav_done ) {
			return $inner_blocks;
		}

		$this->is_header_nav_done = true;
		if ( ! NotificationService::instance()->is_setting_on( 'noti_bell_menu' ) ) {
			$this->hide_block_bell = true;

			return $inner_blocks;
		}

		foreach ( $inner_blocks as $inner_block ) {
			if ( $this->has_bell_block( $inner_block->parsed_block ) ) {
				return $inner_blocks;
			}
		}

		$inner_blocks[] = array(
			'blockName'    => self::BLOCK_NAME,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		return $inner_blocks;
	}

	/**
	 * @param array $block Parsed block.
	 *
	 * @return bool The block is a bell or contains one.
	 */
	protected function has_bell_block( array $block ): bool {
		if ( self::BLOCK_NAME === ( $block['blockName'] ?? '' ) ) {
			return true;
		}

		foreach ( $block['innerBlocks'] ?? array() as $inner_block ) {
			if ( $this->has_bell_block( $inner_block ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop a hand-placed bell while the header navigation renders with the setting off.
	 *
	 * @param string $content Block HTML.
	 *
	 * @return string
	 */
	public function hide_bell_block( $content ) {
		return $this->hide_block_bell ? '' : $content;
	}

	/**
	 * The header navigation is rendered: later bells show again.
	 *
	 * @param string $content Block HTML.
	 *
	 * @return string
	 */
	public function after_navigation_block( $content ) {
		$this->hide_block_bell = false;

		return $content;
	}

	/**
	 * Wrap the bell in <li> like the other navigation items (WordPress 6.5+).
	 *
	 * @param string[] $blocks Block names.
	 *
	 * @return string[]
	 */
	public function add_listable_block( $blocks ) {
		$blocks[] = self::BLOCK_NAME;

		return $blocks;
	}
}
