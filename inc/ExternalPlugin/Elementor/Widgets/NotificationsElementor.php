<?php
/**
 * Notifications Elementor widget — delegates rendering to NotificationTemplate
 * (bell + dropdown). List loading uses the allow-listed
 * NotificationTemplate:html_list_notifications callback registered in
 * `lp/rest/ajax/allow_callback`, so no `loadAjax` config entry is needed.
 * Guests render nothing.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\ExternalPlugin\Elementor\Widgets;

use LearnPress\ExternalPlugin\Elementor\LPElementorWidgetBase;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use Throwable;

class NotificationsElementor extends LPElementorWidgetBase {
	public function __construct( $data = [], $args = null ) {
		$this->title    = esc_html__( 'Notifications', 'learnpress' );
		$this->name     = 'notifications';
		$this->keywords = [ 'notification', 'bell' ];
		$this->icon     = 'eicon-alert';
		parent::__construct( $data, $args );
	}

	public function render() {
		try {
			// Output is escaped inside NotificationTemplate; empty for guests.
			echo NotificationTemplate::instance()->html_icon_notification(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} catch ( Throwable $e ) {
			error_log( __METHOD__ . ' ' . $e->getMessage() );
		}
	}
}
