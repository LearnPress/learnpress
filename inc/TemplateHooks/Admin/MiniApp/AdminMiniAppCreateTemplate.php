<?php

namespace LearnPress\TemplateHooks\Admin\MiniApp;

use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\Services\MiniApp\MiniAppService;

defined( 'ABSPATH' ) || exit;

/**
 * Tab Create, and the chat box also used in the detail of an app.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class AdminMiniAppCreateTemplate {
	use Singleton;

	public function init(): void {}

	/**
	 * @return string
	 */
	public function html_content(): string {
		$status = MiniAppAiService::instance()->get_status();
		$ready  = MiniAppAiService::STATUS_READY === $status;

		$suggestions = '';
		foreach ( self::get_suggestions() as $label => $suggestion ) {
			$suggestions .= sprintf(
				'<button type="button" class="lp-button lp-mini-app-suggestion" data-prompt="%1$s">%2$s<span>%3$s</span></button>',
				esc_attr( $suggestion['prompt'] ),
				self::html_icon( $suggestion['icon'] ),
				esc_html( $label )
			);
		}

		return Template::combine_components(
			array(
				'wrapper'     => '<div class="lp-mini-app-create">',
				'guide'       => self::html_connector_guide( $status ),
				'body'        => sprintf( '<div class="lp-mini-app-create__body%1$s"%2$s>', $ready ? '' : ' is-disabled', $ready ? '' : ' inert' ),
				'welcome'     => sprintf(
					'<header class="lp-mini-app-create__welcome"><span class="lp-mini-app-create__avatar">%1$s</span><h2>%2$s</h2><p>%3$s</p></header>',
					self::html_icon( 'sparkle' ),
					esc_html__( 'What’s on your mind?', 'learnpress' ),
					esc_html__( 'Ask a question, explore an idea, or build a Mini App together.', 'learnpress' )
				),
				'description' => sprintf(
					'<p class="lp-mini-app-create__description"><strong>%1$s</strong> %2$s</p>',
					esc_html__( 'What do you want to see?', 'learnpress' ),
					esc_html__( 'Describe a report and AI builds it. Mini Apps only show data of LearnPress, they cannot change it.', 'learnpress' )
				),
				'messages'    => sprintf( '<div class="lp-mini-app-create__messages" role="log" aria-label="%s"></div>', esc_attr__( 'Chat', 'learnpress' ) ),
				'chat'        => self::html_chat_box( 0 ),
				'suggestions' => sprintf( '<div class="lp-mini-app-create__suggestions">%s</div>', $suggestions ),
				'body_end'    => '</div>',
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * What to do when AI is not available.
	 *
	 * @param string $status MiniAppAiService::STATUS_*
	 *
	 * @return string Empty when AI is ready.
	 */
	public static function html_connector_guide( string $status ): string {
		if ( MiniAppAiService::STATUS_READY === $status ) {
			return '';
		}

		if ( MiniAppAiService::STATUS_NO_CLIENT === $status ) {
			return Template::print_message(
				__( 'AI is not available on this site. Update WordPress to version 7.0 or later. If it is up to date, ask your developer to turn on the AI support of WordPress.', 'learnpress' ),
				'warning',
				false
			);
		}

		return Template::print_message(
			sprintf(
				'<strong>%1$s</strong>
					<ol><li>%2$s</li><li>%3$s</li><li>%4$s</li></ol>
					<a href="%5$s">%6$s</a>',
				esc_html__( 'Connect an AI provider to create Mini Apps', 'learnpress' ),
				esc_html__( 'Open Settings > Connectors.', 'learnpress' ),
				esc_html__( 'Choose a provider, install it when asked, and enter its API key.', 'learnpress' ),
				esc_html__( 'Return here and reload the page.', 'learnpress' ),
				esc_url( admin_url( 'options-connectors.php' ) ),
				esc_html__( 'Open Connectors', 'learnpress' )
			),
			'warning',
			false,
			[ 'classes' => 'hidden-icon' ]
		);
	}

	/**
	 * @param int $app_id 0 to create an app.
	 *
	 * @return string
	 */
	public static function html_chat_box( int $app_id ): string {
		$placeholder = $app_id
			? __( 'Describe what to change', 'learnpress' )
			: __( 'Example: orders and revenue by month, with a chart', 'learnpress' );

		return Template::combine_components(
			array(
				'form'     => sprintf( '<form class="lp-mini-app-chat" data-app-id="%d">', $app_id ),
				'images'   => '<div class="lp-mini-app-chat__images"></div>',
				'input'    => sprintf(
					'<textarea name="prompt" rows="2" maxlength="%2$d" required placeholder="%1$s" aria-label="%1$s"></textarea>',
					esc_attr( $placeholder ),
					MiniAppService::MAX_PROMPT_LENGTH
				),
				'bar'      => '<div class="lp-mini-app-chat__bar">',
				'upload'   => sprintf(
					'<button type="button" class="lp-button lp-mini-app-chat__button lp-mini-app-chat__upload" title="%1$s" aria-label="%1$s"><i class="lp-icon-plus" aria-hidden="true"></i></button>
					<input type="file" class="lp-hidden" accept="image/jpeg,image/png,image/webp" multiple>',
					esc_attr__( 'Add images', 'learnpress' )
				),
				'status'   => '<span class="lp-mini-app-chat__status" role="status"></span>',
				// Shown by JS when the browser supports it.
				'voice'    => sprintf(
					'<button type="button" class="lp-button lp-mini-app-chat__button lp-mini-app-chat__voice" title="%1$s" aria-label="%1$s" aria-pressed="false">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v4"/></svg>
					</button>',
					esc_attr__( 'Speak', 'learnpress' )
				),
				'submit'   => sprintf(
					'<button type="submit" class="lp-button lp-mini-app-chat__button lp-mini-app-chat__submit" title="%1$s" aria-label="%1$s">%2$s</button>',
					esc_attr__( 'Send', 'learnpress' ),
					self::html_icon( 'arrow-up' )
				),
				'bar_end'  => '</div>',
				'error'    => '<p class="lp-mini-app-chat__error lp-hidden" role="alert"></p>',
				'form_end' => '</form>',
			)
		);
	}

	/**
	 * @param string $name
	 *
	 * @return string
	 */
	public static function html_icon( string $name ): string {
		$paths = array(
			'plus' => 'M12 5a1 1 0 0 1 1 1v5h5a1 1 0 1 1 0 2h-5v5a1 1 0 1 1-2 0v-5H6a1 1 0 1 1 0-2h5V6a1 1 0 0 1 1-1Z',
			'grid' => 'M6.75 4.5a2.25 2.25 0 1 0 0 4.5 2.25 2.25 0 0 0 0-4.5ZM2.5 6.75a4.25 4.25 0 1 1 8.5 0 4.25 4.25 0 0 1-8.5 0ZM17.25 4.5a2.25 2.25 0 1 0 0 4.5 2.25 2.25 0 0 0 0-4.5ZM13 6.75a4.25 4.25 0 1 1 8.5 0 4.25 4.25 0 0 1-8.5 0ZM6.75 15a2.25 2.25 0 1 0 0 4.5 2.25 2.25 0 0 0 0-4.5ZM2.5 17.25a4.25 4.25 0 1 1 8.5 0 4.25 4.25 0 0 1-8.5 0ZM17.25 15a2.25 2.25 0 1 0 0 4.5 2.25 2.25 0 0 0 0-4.5ZM13 17.25a4.25 4.25 0 1 1 8.5 0 4.25 4.25 0 0 1-8.5 0Z',
			'folder' => 'M1.66669 5C1.66669 3.61929 2.78598 2.5 4.16669 2.5H7.643C8.30604 2.5 8.94192 2.76339 9.41077 3.23223L10.1011 3.92259C10.2574 4.07887 10.4694 4.16667 10.6904 4.16667H15.8334C17.2141 4.16667 18.3334 5.28595 18.3334 6.66667V15C18.3334 16.3807 17.2141 17.5 15.8334 17.5H4.16669C2.78598 17.5 1.66669 16.3807 1.66669 15V5ZM4.16669 4.16667C3.70645 4.16667 3.33335 4.53976 3.33335 5V8.33333H16.6667V6.66667C16.6667 6.20643 16.2936 5.83333 15.8334 5.83333H10.6904C10.0273 5.83333 9.39145 5.56994 8.92261 5.1011L8.23225 4.41074C8.07597 4.25446 7.86401 4.16667 7.643 4.16667H4.16669ZM16.6667 10H3.33335V15C3.33335 15.4602 3.70645 15.8333 4.16669 15.8333H15.8334C16.2936 15.8333 16.6667 15.4602 16.6667 15V10Z',
			'settings' => 'M11.568 3.5a1 1 0 0 0-.863.494l-.811 1.381A3.001 3.001 0 0 1 7.33 6.856l-1.596.013a1 1 0 0 0-.858.501l-.439.761a1 1 0 0 0-.004.992l.792 1.4a3 3 0 0 1 0 2.954l-.792 1.4a1 1 0 0 0 .004.992l.439.76a1 1 0 0 0 .858.502l1.596.013a3 3 0 0 1 2.564 1.48l.811 1.382a1 1 0 0 0 .863.494h.87a1 1 0 0 0 .862-.494l.812-1.381a3.001 3.001 0 0 1 2.563-1.481l1.596-.013a1 1 0 0 0 .86-.501l.438-.761a1 1 0 0 0 .004-.992l-.793-1.4a3 3 0 0 1 0-2.954l.793-1.4a1 1 0 0 0-.004-.992l-.439-.76a1 1 0 0 0-.858-.502l-1.597-.013a3 3 0 0 1-2.563-1.48L13.3 3.993a1 1 0 0 0-.862-.494h-.87ZM8.98 2.981A3.001 3.001 0 0 1 11.568 1.5h.87c1.064 0 2.049.564 2.588 1.481l.811 1.382a1 1 0 0 0 .855.494l1.596.013a3 3 0 0 1 2.575 1.502l.44.76a3 3 0 0 1 .011 2.975l-.792 1.4a1 1 0 0 0 0 .985l.792 1.401a3 3 0 0 1-.012 2.974l-.439.761a3.001 3.001 0 0 1-2.575 1.503l-1.597.012a1 1 0 0 0-.854.494l-.811 1.382a3.001 3.001 0 0 1-2.588 1.481h-.87a3.001 3.001 0 0 1-2.588-1.481l-.811-1.382a1 1 0 0 0-.855-.494l-1.596-.012a3.001 3.001 0 0 1-2.576-1.503l-.438-.76a3 3 0 0 1-.013-2.975l.793-1.4a1 1 0 0 0 0-.985l-.793-1.4a3 3 0 0 1 .013-2.975l.438-.761A3.001 3.001 0 0 1 5.718 4.87l1.596-.013a1 1 0 0 0 .855-.494l.81-1.382ZM12.003 10.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3ZM8.502 12a3.5 3.5 0 1 1 7 .001 3.5 3.5 0 0 1-7-.001Z',
			'sparkle'  => 'M9.932 4.377A1.45 1.45 0 0 1 11.375 3c.8 0 1.403.638 1.443 1.377.205 3.787 3.003 6.59 6.784 6.794A1.474 1.474 0 0 1 21 12.636c0 .816-.655 1.428-1.406 1.465-3.775.187-6.571 2.985-6.776 6.772a1.45 1.45 0 0 1-1.443 1.377 1.45 1.45 0 0 1-1.443-1.377c-.205-3.787-3.002-6.585-6.777-6.772a1.472 1.472 0 0 1-1.405-1.464c0-.815.654-1.426 1.404-1.464 3.772-.187 6.573-3.004 6.778-6.796Zm1.443 2.87a8.875 8.875 0 0 1-5.395 5.389 8.847 8.847 0 0 1 5.395 5.369 8.847 8.847 0 0 1 5.41-5.374 8.884 8.884 0 0 1-5.41-5.384ZM19.25 3.75a1 1 0 1 0 0 2 1 1 0 0 0 0-2Zm-3 1a3 3 0 1 1 6 0 3 3 0 0 1-6 0Z',
			'arrow-up' => 'M11.293 5.293a1 1 0 0 1 1.414 0l5 5a1 1 0 0 1-1.414 1.414L13 8.414V18a1 1 0 1 1-2 0V8.414l-3.293 3.293a1 1 0 0 1-1.414-1.414l5-5Z',
			'file'     => 'M7 2a3 3 0 0 0-3 3v14a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3V8.828a3 3 0 0 0-.879-2.12l-3.828-3.83A3 3 0 0 0 13.172 2H7Zm5 2H7a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1v-9h-3a3 3 0 0 1-3-3V4Zm5.586 4H15a1 1 0 0 1-1-1V4.414L17.586 8Z',
			'chart'    => 'M11.33 5H12.66C13.2123 5 13.66 5.44771 13.66 6V19H10.33V6C10.33 5.44772 10.7777 5 11.33 5ZM15.66 19V9H18C18.5523 9 19 9.44772 19 10V18C19 18.5523 18.5523 19 18 19H15.66ZM15.66 7V6C15.66 4.34315 14.3169 3 12.66 3H11.33C9.67315 3 8.33 4.34315 8.33 6V11H6C4.34314 11 3 12.3431 3 14V18C3 19.6569 4.34315 21 6 21H18C19.6569 21 21 19.6569 21 18V10C21 8.34315 19.6569 7 18 7H15.66ZM8.33 13V19H6C5.44772 19 5 18.5523 5 18V14C5 13.4477 5.44771 13 6 13H8.33Z',
			'trend'    => 'M16.243 6.757a1 1 0 0 1 1 1v7.072a1 1 0 0 1-2 0v-4.657L8.464 16.95a1 1 0 0 1-1.414-1.414l6.778-6.779H9.172a1 1 0 0 1 0-2h7.07Z',
			'check'    => 'M12 4C7.58172 4 4 7.58172 4 12C4 16.4183 7.58172 20 12 20C16.4183 20 20 16.4183 20 12C20 7.58172 16.4183 4 12 4ZM2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12C22 17.5228 17.5228 22 12 22C6.47715 22 2 17.5228 2 12ZM16.0755 7.93219C16.5272 8.25003 16.6356 8.87383 16.3178 9.32549L11.5678 16.0755C11.3931 16.3237 11.1152 16.4792 10.8123 16.4981C10.5093 16.517 10.2142 16.3973 10.0101 16.1727L7.51006 13.4227C7.13855 13.014 7.16867 12.3816 7.57733 12.0101C7.98598 11.6386 8.61843 11.6687 8.98994 12.0773L10.6504 13.9039L14.6822 8.17451C15 7.72284 15.6238 7.61436 16.0755 7.93219Z',
		);

		return sprintf(
			'<svg width="18" height="18" viewBox="0 0 %1$d %1$d" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" clip-rule="evenodd" d="%2$s"/></svg>',
			'folder' === $name ? 20 : 24, // The only one drawn on a grid of 20.
			$paths[ $name ]
		);
	}

	/**
	 * @return array[] label => [ icon, prompt ]
	 */
	private static function get_suggestions(): array {
		return array(
			__( 'Order report', 'learnpress' ) => array(
				'icon'   => 'file',
				'prompt' => __( 'Show completed orders and revenue by month for a chosen year, with a chart and a table.', 'learnpress' ),
			),
			__( 'Progress dashboard', 'learnpress' ) => array(
				'icon'   => 'chart',
				'prompt' => __( 'List students with their course, status and progress. Let me filter by student name and course.', 'learnpress' ),
			),
			__( 'Popular courses', 'learnpress' ) => array(
				'icon'   => 'trend',
				'prompt' => __( 'Rank courses by number of students and show the top 10 in a bar chart.', 'learnpress' ),
			),
			__( 'Quiz results', 'learnpress' ) => array(
				'icon'   => 'check',
				'prompt' => __( 'Show attempts, pass rate and average result of each quiz, with the lowest pass rate first.', 'learnpress' ),
			),
		);
	}
}
