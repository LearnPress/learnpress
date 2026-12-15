<?php
/**
 * Notifications Widget — renders the in-app notification bell + dropdown
 * via NotificationTemplate. Guests render nothing.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\Widgets;

use LearnPress\MetaBox\LPMetaBoxField;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;

defined( 'ABSPATH' ) || exit();

class NotificationsWidget extends LPWidgetBase {
	public $lp_widget_id    = 'notifications';
	public $lp_widget_class = 'lp-widget-notifications';

	public function __construct() {
		$this->lp_widget_name        = __( 'LearnPress - Notifications', 'learnpress' );
		$this->lp_widget_description = __( 'Show the in-app notification bell for logged-in users.', 'learnpress' );
		$this->lp_widget_setting     = array(
			'title'    => array(
				'label' => __( 'Title', 'learnpress' ),
				'type'  => LPMetaBoxField::TEXT,
				'std'   => '',
			),
			'position' => array(
				'label'   => __( 'List position', 'learnpress' ),
				'type'    => LPMetaBoxField::SELECT,
				'std'     => NotificationTemplate::POSITION,
				'options' => array(
					'bottom-left'  => __( 'Bottom left', 'learnpress' ),
					'bottom-right' => __( 'Bottom right', 'learnpress' ),
					'top-left'     => __( 'Top left', 'learnpress' ),
					'top-right'    => __( 'Top right', 'learnpress' ),
				),
			),
		);

		parent::__construct();
	}

	/**
	 * @param array $args
	 * @param array $instance
	 */
	public function widget( $args, $instance ) {
		$html = NotificationTemplate::instance()->html_icon_notification(
			array( 'position' => $instance['position'] ?? '' )
		);
		if ( '' === $html ) {
			return; // Guests get nothing.
		}

		echo $args['before_widget'] ?? '';

		$title = $instance['title'] ?? '';
		if ( '' !== $title ) {
			echo wp_kses_post( $args['before_title'] ?? '' );
			echo esc_html( $title );
			echo wp_kses_post( $args['after_title'] ?? '' );
		}

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template output is escaped inside.
		echo $args['after_widget'] ?? '';
	}
}
