<?php

namespace LearnPress\Gutenberg\Blocks\Notifications;

use LearnPress\Gutenberg\Blocks\AbstractBlockType;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use LP_Debug;
use Throwable;

/**
 * Dynamic Notifications block — renders the shared bell/dropdown shell
 * via NotificationTemplate on the frontend. Guests render nothing.
 *
 * @since 4.5.2
 */
class NotificationsBlockType extends AbstractBlockType {
	public $block_name      = 'notifications';
	public $path_block_json = LP_PLUGIN_PATH . 'assets/src/apps/js/blocks/notifications';

	public function get_attributes(): array {
		return [
			'position' => [
				'type'    => 'string',
				'default' => NotificationTemplate::POSITION,
			],
		];
	}

	public function get_supports(): array {
		return [
			'align'   => [ 'wide', 'full' ],
			'html'    => false,
			'spacing' => [
				'padding' => true,
				'margin'  => true,
			],
		];
	}

	/**
	 * Render content of block tag.
	 *
	 * @param array $attributes
	 * @param string $content
	 * @param \WP_Block $block
	 *
	 * @return string
	 */
	public function render_content_block_template( array $attributes, $content, $block ): string {
		$html = '';

		try {
			$html = $this->get_output(
				NotificationTemplate::instance()->html_icon_notification(
					array( 'position' => $attributes['position'] ?? '' )
				)
			);
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		return $html;
	}
}
