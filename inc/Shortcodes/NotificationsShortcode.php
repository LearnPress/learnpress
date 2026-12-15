<?php
/**
 * Shortcode [learn_press_notifications position="bottom-left"]: notification bell.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\Shortcodes;

use LearnPress\Helpers\Singleton;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;

defined( 'ABSPATH' ) || exit;

class NotificationsShortcode extends AbstractShortcode {
	use Singleton;

	protected $shortcode_name = 'notifications';

	/**
	 * @param string|array $attrs [position: bottom-left|bottom-right|top-left|top-right].
	 *
	 * @return string Empty for guests.
	 */
	public function render( $attrs ): string {
		return NotificationTemplate::instance()->html_icon_notification(
			is_array( $attrs ) ? $attrs : array()
		);
	}
}
