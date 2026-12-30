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
				'<button type="button" class="lp-button lp-mini-app-suggestion" data-prompt="%1$s"><i class="lp-icon-%2$s" aria-hidden="true"></i><span>%3$s</span></button>',
				esc_attr( $suggestion['prompt'] ),
				esc_attr( $suggestion['icon'] ),
				esc_html( $label )
			);
		}

		return Template::combine_components(
			array(
				'wrapper'     => '<div class="lp-mini-app-create">',
				'guide'       => self::html_connector_guide( $status ),
				'body'        => sprintf( '<div class="lp-mini-app-create__body%1$s"%2$s>', $ready ? '' : ' is-disabled', $ready ? '' : ' inert' ),
				'welcome'     => sprintf(
					'<header class="lp-mini-app-create__welcome"><span class="lp-mini-app-create__avatar"><i class="lp-icon-ai-assistant" aria-hidden="true"></i></span><h2>%1$s</h2><p>%2$s</p></header>',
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
					'<button type="submit" class="lp-button lp-mini-app-chat__button lp-mini-app-chat__submit" title="%1$s" aria-label="%1$s"><i class="lp-icon-send" aria-hidden="true"></i></button>',
					esc_attr__( 'Send', 'learnpress' )
				),
				'bar_end'  => '</div>',
				'error'    => '<p class="lp-mini-app-chat__error lp-hidden" role="alert"></p>',
				'form_end' => '</form>',
			)
		);
	}

	/**
	 * @return array[] label => [ icon, prompt ]
	 */
	private static function get_suggestions(): array {
		return array(
			__( 'Order report', 'learnpress' ) => array(
				'icon'   => 'file-o',
				'prompt' => __( 'Show completed orders and revenue by month for a chosen year, with a chart and a table.', 'learnpress' ),
			),
			__( 'Progress dashboard', 'learnpress' ) => array(
				'icon'   => 'bar-chart',
				'prompt' => __( 'List students with their course, status and progress. Let me filter by student name and course.', 'learnpress' ),
			),
			__( 'Popular courses', 'learnpress' ) => array(
				'icon'   => 'line-chart',
				'prompt' => __( 'Rank courses by number of students and show the top 10 in a bar chart.', 'learnpress' ),
			),
			__( 'Quiz results', 'learnpress' ) => array(
				'icon'   => 'check-circle',
				'prompt' => __( 'Show attempts, pass rate and average result of each quiz, with the lowest pass rate first.', 'learnpress' ),
			),
		);
	}
}
