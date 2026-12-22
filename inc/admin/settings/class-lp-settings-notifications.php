<?php

use LearnPress\Helpers\Config;
use LearnPress\Helpers\Template;
use LearnPress\TemplateHooks\Admin\AdminTemplate;

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab "Notifications": own layout, saved by the parent class.
 *
 * @author  ThimPress
 * @package LearnPress/Admin/Settings
 * @since 4.5.2
 * @version 1.0.0
 */
class LP_Settings_Notifications extends LP_Abstract_Settings_Page {
	/**
	 * Construct
	 */
	public function __construct() {
		$this->id   = 'notifications';
		$this->text = esc_html__( 'Notifications', 'learnpress' );

		parent::__construct();
	}

	/**
	 * Fields of the tab. Without the add-on its fields are not saved, so their stored values survive.
	 *
	 * @param string $section
	 * @param string $tab
	 *
	 * @return array
	 */
	public function get_settings( $section = '', $tab = '' ) {
		$fields = Config::instance()->get( 'notifications', 'settings' );

		if ( ! defined( 'LP_ADDON_ANNOUNCEMENTS_FILE' ) ) {
			foreach ( $fields as $key => $field ) {
				if ( isset( $field['addon'] ) ) {
					$fields[ $key ]['is_option'] = false;
				}
			}
		}

		return $fields;
	}

	/**
	 * Print the groups and rows.
	 *
	 * @param string $section
	 * @param string $tab
	 */
	public function admin_page_settings( $section = null, $tab = '' ) {
		$fields = $this->sanitize_settings( $this->get_settings( $section, $tab ) );
		$html   = '';
		$rows   = '';
		$group  = array();

		foreach ( $fields as $field ) {
			if ( 'title' === $field['type'] ) {
				$html .= $this->html_group( $group, $rows );
				$group = $field;
				$rows  = '';
				continue;
			}

			$rows .= $this->html_field( $field );
		}

		$html .= $this->html_group( $group, $rows . $this->html_cleanup() );

		// Every part is escaped where it is built.
		echo sprintf( '<div class="lp-settings-notifications lp-max-width-768">%s</div>', $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * @param array  $group Title field, empty before the first group.
	 * @param string $rows  Rows HTML.
	 *
	 * @return string
	 */
	protected function html_group( array $group, string $rows ): string {
		if ( empty( $group ) ) {
			return $rows;
		}

		$is_pro = isset( $group['badge'] );

		return Template::combine_components(
			array(
				'wrapper'     => sprintf( '<section class="lp-settings-noti-group%s">', $is_pro ? ' lp-settings-noti-group--pro' : '' ),
				'header'      => '<header class="lp-settings-noti-group__header">',
				'title'       => sprintf( '<h2>%s</h2>', esc_html( $group['title'] ) ),
				'hint'        => $is_pro
					? sprintf( '<span class="lp-settings-noti-group__badge">%s</span>', esc_html( $group['badge'] ) )
					: sprintf( '<span class="lp-settings-noti-group__hint">%s</span>', esc_html( $group['desc'] ?? '' ) ),
				'header_end'  => '</header>',
				'rows'        => $rows,
				'wrapper_end' => '</section>',
			)
		);
	}

	/**
	 * @param array $field Field with its option name (`id`) and stored value (`std`).
	 *
	 * @return string
	 */
	protected function html_field( array $field ): string {
		$disabled = false === ( $field['is_option'] ?? true );

		if ( 'select' === $field['type'] ) {
			$options = '';
			foreach ( $field['options'] as $value => $label ) {
				$options .= sprintf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( $value ),
					(string) $value === (string) $field['std'] ? ' selected' : '',
					esc_html( $label )
				);
			}

			$control = sprintf(
				'<select name="%1$s" aria-label="%2$s">%3$s</select>',
				esc_attr( $field['id'] ),
				esc_attr( $field['title'] ),
				$options
			);
		} else {
			$control = AdminTemplate::html_toggle_enable(
				array(
					'name'       => $field['id'],
					'value'      => ! $disabled && 'yes' === $field['std'],
					'disabled'   => $disabled,
					'aria_label' => $field['title'],
				)
			);
		}

		$addon = isset( $field['addon'] )
			? sprintf(
				' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $field['addon']['url'] ),
				esc_html( $field['addon']['label'] )
			)
			: '';

		return $this->html_row( esc_html( $field['title'] ) . $addon, $field['desc'] ?? '', $control, $disabled );
	}

	/**
	 * Row with the two manual cleanup buttons (settings-notifications.js, AJAX `notification_cleanup`).
	 *
	 * @return string
	 */
	protected function html_cleanup(): string {
		$button = static function ( string $mode, string $class_name, string $label, string $confirm ): string {
			return sprintf(
				'<button type="button" class="lp-settings-noti-cleanup %1$s" data-mode="%2$s" data-confirm="%3$s">%4$s</button>',
				esc_attr( $class_name ),
				esc_attr( $mode ),
				esc_attr( $confirm ),
				esc_html( $label )
			);
		};

		$control = sprintf(
			'<div class="lp-settings-noti-row__buttons" data-warning="%1$s" data-yes="%2$s" data-cancel="%3$s" data-error="%4$s">%5$s%6$s</div>',
			esc_attr__( 'This affects all users and cannot be undone.', 'learnpress' ),
			esc_attr__( 'Delete', 'learnpress' ),
			esc_attr__( 'Cancel', 'learnpress' ),
			esc_attr__( 'Could not delete the notifications.', 'learnpress' ),
			$button( 'read', 'button', __( 'Delete Read Notifications', 'learnpress' ), __( 'Delete the read notifications of all users?', 'learnpress' ) ),
			$button( 'all', 'button-link button-link-delete', __( 'Delete All Notifications', 'learnpress' ), __( 'Delete all notifications of all users, unread ones included?', 'learnpress' ) )
		);

		return $this->html_row(
			esc_html__( 'Manual Database Cleanup', 'learnpress' ),
			__( 'Immediately delete stored notifications to free up database table space.', 'learnpress' ),
			$control
		);
	}

	/**
	 * @param string $title    Safe HTML.
	 * @param string $desc     Text.
	 * @param string $control  Safe HTML.
	 * @param bool   $disabled Dim the row.
	 *
	 * @return string
	 */
	protected function html_row( string $title, string $desc, string $control, bool $disabled = false ): string {
		return Template::combine_components(
			array(
				'wrapper'     => sprintf( '<div class="lp-settings-noti-row%s">', $disabled ? ' is-disabled' : '' ),
				'info'        => sprintf(
					'<div class="lp-settings-noti-row__info"><h3>%1$s</h3><p>%2$s</p></div>',
					$title,
					wp_kses_post( $desc )
				),
				'control'     => sprintf( '<div class="lp-settings-noti-row__control">%s</div>', $control ),
				'wrapper_end' => '</div>',
			)
		);
	}
}

return new LP_Settings_Notifications();
