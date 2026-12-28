<?php
namespace LearnPress\TemplateHooks\Admin;

use LearnPress\Helpers\Template;
use LP_Request;

/**
 * Template Show list items to select in popup.
 *
 * @since 4.2.9
 * @version 1.0.1
 */
class AdminTemplate {
	/**
	 * HTML TinyMCE editor
	 *
	 * @param string $value
	 * @param string $id_name
	 * @param array $setting
	 *
	 * @return string
	 * @since 4.2.9
	 * @version 1.0.0
	 */
	public static function editor_tinymce( string $value, string $id_name, array $setting = [] ): string {
		$args = array_merge(
			[
				'default_editor' => 'tinymce',
				'media_buttons'  => true,
				'editor_class'   => 'lp-editor-tinymce',
				'editor_height'  => 210,
			],
			$setting
		);

		ob_start();
		wp_editor(
			$value,
			$id_name,
			$args
		);

		return ob_get_clean();
	}

	/**
	 * HTML for popup items to select.
	 *
	 * @param array $tabs [ [ key => label ] ].
	 * @param string $html_items
	 * @param string $html_filter_fields @since LP v4.4.6
	 * @param array $extra_data @since LP v4.4.6 { 'classes' => '' }
	 * @return string
	 * @since 4.2.8.7.1
	 * @version 1.0.1
	 */
	public static function html_popup_items_to_select_clone(
		array $tabs,
		string $html_items,
		string $html_filter_fields = '',
		array $extra_data = []
	): string {
		$html_tabs = '';
		$i         = 0;
		foreach ( $tabs as $key => $label ) {
			$tab_active = '';
			if ( $i === 0 ) {
				$tab_active = 'active';
				++$i;
			}

			$html_tabs .= sprintf(
				'<li data-type="%s" class="tab %s"><a href="#">%s</a></li>',
				$key,
				$tab_active,
				$label
			);
		}

		$section_header = [
			'wrap'     => '<div class="header">',
			'count'    => '<div class="header-count-items-selected lp-hidden"></div>',
			'tabs'     => sprintf(
				'<ul class="tabs">%s</ul>',
				$html_tabs
			),
			'wrap_end' => '</div>',
		];

		$section_main = [
			'wrap'                => '<div class="main">',
			'wrap_items'          => '<div class="list-items-wrap">',
			'search'              => ! empty( $html_filter_fields ) ? $html_filter_fields : sprintf(
				'<input class="%1$s" name="%1$s" type="text" placeholder="%2$s">',
				'lp-search-title-item',
				__( 'Type here to search for an item', 'learnpress' )
			),
			'list-items'          => $html_items,
			'wrap_items_end'      => '</div>',
			'list-items-selected' => '
				<ul class="list-items-selected lp-hidden">
					<li class="li-item-selected clone lp-hidden" data-id="" data-type="">
						<i class="dashicons dashicons-remove"></i>
						<div class="title-display"></div>
					</li>
				</ul>',
			'wrap_end'            => '</div>',
		];

		$section_footer = [
			'wrap'                 => '<div class="footer">',
			'btn-add'              => sprintf(
				'<button type="button" disabled="disabled"
					class="button lp-btn-add-items-selected lp-btn-edit-primary %s" %s>%s</button>',
				esc_attr( $extra_data['btn-add-classes'] ?? '' ),
				$extra_data['btn-add-attrs'] ?? '', // No esc_attr here
				$extra_data['btn-add-label'] ?? __( 'Add', 'learnpress' )
			),
			'count-items-selected' => sprintf(
				'<button type="button" disabled="disabled" class="button lp-btn-count-items-selected">%s %s</button>',
				sprintf( __( 'Selected items', 'learnpress' ), 0 ),
				'<span class="count"></span>'
			),
			'btn-back'             => sprintf(
				'<button type="button" class="button lp-btn-back-to-select-items lp-hidden">%s</button>',
				__( 'Back', 'learnpress' )
			),
			'btn-custom'           => $extra_data['btn-custom'] ?? '',
			'wrap_end'             => '</div>',
		];

		$section = [
			'wrap'     => sprintf(
				'<div class="lp-popup-items-to-select %s">',
				esc_attr( $extra_data['classes'] ?? '' )
			),
			'header'   => Template::combine_components( $section_header ),
			'main'     => Template::combine_components( $section_main ),
			'footer'   => Template::combine_components( $section_footer ),
			'wrap_end' => '</div>',
		];

		return Template::combine_components( $section );
	}

	/**
	 * HTML for tom select.
	 *
	 * @param array $args {
	 *     Arguments.
	 *
	 *     @type array  $options    Options for select.
	 *     @type string $id         Optional id attribute for select.
	 *     @type string $name       Name attribute for select.
	 *     @type string $class_name Class name for select.
	 * }
	 *
	 * @return string
	 * @since 4.3.0
	 * @version 1.0.1
	 */
	public static function html_tom_select( array $args = [] ): string {
		$html_options = '';

		$options       = $args['options'] ?? [];
		$id            = $args['id'] ?? '';
		$name          = $args['name'] ?? '';
		$class_name    = $args['class_name'] ?? '';
		$default_value = $args['default_value'] ?? '';
		$multiple      = $args['multiple'] ?? false;
		$multiple      = $multiple ? 'multiple' : '';
		$struct        = $args['struct'] ?? [];
		$saved         = $args['saved'] ?? '';
		foreach ( $options as $key => $value ) {
			if ( is_array( $default_value ) ) {
				$selected = in_array( $key, $default_value, true ) ? 'selected' : '';
			} else {
				$selected = selected( $default_value, $key, false );
			}

			$html_options .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( $key ), $selected, esc_html( $value ) );
		}

		$section = [
			'select'     => sprintf(
				'<select %sname="%s" class="%s lp-tom-select" %s data-struct="%s" data-saved="%s">',
				$id ? sprintf( 'id="%s" ', esc_attr( $id ) ) : '',
				esc_attr( $name ),
				esc_attr( $class_name ),
				esc_attr( $multiple ),
				esc_attr( htmlentities2( json_encode( $struct ) ) ),
				esc_attr( htmlentities2( json_encode( $saved ) ) ),
			),
			'options'    => $html_options,
			'select-end' => '</select>',
		];

		return Template::combine_components( $section );
	}

	/**
	 * Render a toggle switch (checkbox + track) for enabling or disabling a setting.
	 *
	 * @param array $data Toggle configuration. Accepts:
	 *                    - classes: CSS classes for the input.
	 *                    - name:    Input name attribute (default: 'lp_toggle_enable').
	 *                    - value:   Current state (truthy/falsy). The input always sends 1, only when it is checked.
	 *                    - disabled:   Optional. True: the switch cannot be changed.
	 *                    - aria_label: Optional. Accessible name of the input.
	 *
	 * @return string HTML markup for the toggle switch.
	 * @since 4.4.5
	 * @version 1.0.2
	 */
	public static function html_toggle_enable( array $data = [] ): string {
		$classes = $data['classes'] ?? '';
		$name    = $data['name'] ?? 'lp_toggle_enable';
		$value   = $data['value'] ?? 0;
		$checked = $value ? 'checked' : '';

		$classes_wrapper = $value ? 'is-enabled' : '';
		$attributes      = '';
		if ( ! empty( $data['aria_label'] ) ) {
			$attributes .= sprintf( ' aria-label="%s"', esc_attr( $data['aria_label'] ) );
		}
		if ( ! empty( $data['disabled'] ) ) {
			$classes_wrapper .= ' is-disabled';
			$attributes      .= ' disabled';
		}

		$section = [
			'wrapper'     => sprintf(
				'<label class="lp-toggle-enable %s">',
				esc_attr( $classes_wrapper )
			),
			'input'        => sprintf(
				'<input type="checkbox" class="lp-toggle-enable__input %s"
				name="%s"
				value="1"
				data-info="%s"
				%s%s/>',
				esc_attr( $classes ),
				esc_attr( $name ),
				esc_attr( Template::convert_data_to_json( $data ) ),
				esc_attr( $checked ),
				$attributes
			),
			'track'        => '<span class="lp-toggle-enable__track"></span>',
			'wrapper-end' => '</label>',
		];

		return Template::combine_components( $section );
	}

	/**
	 * Render backend navigation tabs.
	 *
	 * @param array $data Nav tab configuration. Accepts:
	 *                    - classes: CSS classes for the wrapper.
	 *                    - items:   Array of HTML anchors for each tab item.
	 *
	 * @return string HTML markup for the nav tabs.
	 * @since 4.5.1
	 * @version 1.0.0
	 */
	public static function html_nav_tabs( array $data = [] ): string {
		$classes = $data['classes'] ?? '';
		$items   = $data['items'] ?? [];

		if ( empty( $items ) ) {
			return '';
		}

		$html_tab_item = '';
		foreach ( $items as $item ) {
			$html_tab_item .= sprintf(
				'<li class="lp-be-nav-tab__item">%s</li>',
				wp_kses_post( $item )
			);
		}

		$section = [
			'wrapper'     => sprintf(
				'<ul class="lp-be-nav-tab %s">',
				esc_attr( $classes )
			),
			'items'       => $html_tab_item,
			'wrapper-end' => '</ul>',
		];

		return Template::combine_components( $section );
	}

	/**
	 * HTML form filter
	 *
	 * @param array $data
	 * @return string
	 * @since 4.4.5
	 * @version 1.0.0
	 */
	public static function html_form_filter( array $data = [] ): string {
		$form_classes     = $data['form_classes'] ?? '';
		$id               = $data['id'] ?? '';
		$html_fields      = $data['fields'] ?? '';
		$html_btn_actions = $data['btn_actions'] ?? '';

		$sections = array(
			'wrap'   => sprintf(
				'<form class="lp-form-filter %s"%s>',
				esc_attr( $form_classes ),
				$id ? sprintf( ' id="%s"', esc_attr( $id ) ) : ''
			),
			'fields' => sprintf(
				'<div class="lp-form-filter__fields">%s</div>',
				$html_fields
			),
			'btn-actions'      => sprintf(
				'<div class="lp-form-filter__actions">%s</div>',
				$html_btn_actions
			),
			'wrap_end'     => '</form>',
		);

		return Template::combine_components( $sections );
	}

	/**
	 * Render content using the WordPress admin screen layout.
	 *
	 * @param array $data {
	 *     Optional screen configuration.
	 *
	 *     @type array  $be_tabs         Backend navigation configuration passed to html_nav_tabs().
	 *                                 Accepts 'items' (HTML anchors) and optional wrapper 'classes'.
	 *                                 Takes precedence over 'tabs' when non-empty. Default [].
	 *     @type array  $tabs            Legacy tabs mapped as tab key => label. Default [].
	 *                                 The active tab is resolved from the 'tab' request parameter,
	 *                                 falling back to the first tab.
	 *     @type string $content         HTML content displayed below the tabs. Default ''.
	 *     @type string $title           Screen heading, sanitized with wp_kses_post(). Default ''.
	 *     @type string $id              Wrapper CSS class and page slug for legacy tab URLs. Default ''.
	 *     @type bool   $hide_notices_wp  Whether to hide WordPress notices inserted after the header.
	 *                                 Default false.
	 * }
	 * @return string
	 * @since 4.4.5
	 * @version 1.0.0
	 */
	public static function html_on_wp_admin_screen( array $data = [] ): string {
		$tabs_be    = $data['be_tabs'] ?? [];
		$tabs       = $data['tabs'] ?? [];
		$active_tab = LP_Request::get_param( 'tab' );
		if ( empty( $active_tab ) || ! isset( $tabs[ $active_tab ] ) ) {
			$tab_keys   = array_keys( $tabs );
			$active_tab = reset( $tab_keys );
		}
		$content         = $data['content'] ?? '';
		$title           = $data['title'] ?? '';
		$id              = $data['id'] ?? '';
		$hide_notices_wp = $data['hide_notices_wp'] ?? false;

		$classes = array( 'wrap' );
		if ( $id ) {
			$classes[] = $id;
		}

		$html_tabs = '';
		if ( $tabs_be ) {
			$html_tabs = self::html_nav_tabs( $tabs_be );
		} elseif ( $tabs ) {
			foreach ( $tabs as $tab => $tab_title ) {
				$active_class = ( $tab == $active_tab ) ? ' nav-tab-active' : '';

				if ( $active_class ) {
					$html_tabs .= sprintf(
						'<span class="nav-tab%s">%s</span>',
						esc_attr( $active_class ),
						esc_html( $tab_title )
					);
				} else {
					$html_tabs .= sprintf(
						'<a class="nav-tab" href="?page=%s&tab=%s">%s</a>',
						esc_attr( $id ),
						esc_attr( $tab ),
						esc_html( $tab_title )
					);
				}
			}
		}

		$sections = array(
			'wrap'         => sprintf(
				'<div class="%s">',
				esc_attr( implode( ' ', $classes ) )
			),
			'heading'      => $title ? sprintf(
				'<h1 class="wp-heading-inline">%s</h1>',
				wp_kses_post( $title )
			) : '',
			'wrap-wp-header-end' => sprintf(
				'<div class="%s">',
				$hide_notices_wp ? 'lp-hidden' : ''
			), // Hide notices of WP insert after wp-header-end
			'wp-header-end'   => '<hr class="wp-header-end">',
			'wrap-wp-header-end-close' => '</div>',
			'tabs'         => $tabs_be ? $html_tabs : ( $tabs ? sprintf(
				'<h2 class="nav-tab-wrapper">%s</h2>',
				$html_tabs
			) : '' ),
			'wrap-content' => '<div class="lp-admin-tabs">',
			'content'      => $content,
			'wrap-content-end' => '</div>',
			'wrap-end'     => '</div>',
		);

		return Template::combine_components( $sections );
	}
}
