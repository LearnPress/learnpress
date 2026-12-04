<?php
/**
 * Shared bell / dropdown / inbox rendering for in-app notifications.
 *
 * Only a cache-safe shell is printed: no personal counts, rows or payload HTML.
 * The list is fetched via the allow-listed `html_list_notifications` callback —
 * on first dropdown open (JS), or immediately on the private Profile tab.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\TemplateHooks\Notification;

use Exception;
use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Services\NotificationService;
use LP_Profile;
use LP_Settings;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

class NotificationTemplate {
	use Singleton;

	const BADGE_CAP      = 99;
	const LIST_METHOD    = 'html_list_notifications';
	const CALLBACK_LIMIT = 20;

	public function init() {
		add_filter( 'lp/rest/ajax/allow_callback', array( $this, 'allow_callback' ) );
	}

	public function allow_callback( array $callbacks ): array {
		$callbacks[] = self::class . ':' . self::LIST_METHOD;

		return $callbacks;
	}

	/**
	 * Conditional assets: enqueued only when a bell/tab actually renders on the page.
	 * The script is footer-loaded and 'lp-load-ajax' (window.lpAJAXG) is a dependency.
	 * Late-enqueued styles are printed in the footer by WP core.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'lp-notifications' );
		wp_enqueue_script( 'lp-notifications' );
	}

	/**
	 * Callback string registered on `lp/rest/ajax/allow_callback` and used by JS.
	 *
	 * @return string
	 */
	public static function list_callback_name(): string {
		return self::class . ':' . self::LIST_METHOD;
	}

	/**
	 * Bell + dropdown shell for header / shortcode / widget / block / Elementor.
	 *
	 * Guests render nothing by default. Every instance gets a unique
	 * `data-notification-instance` identifier so multiple bells coexist.
	 *
	 * @param array<string, mixed> $args Optional: 'dropdown' (bool, default true).
	 *
	 * @return string Empty for guests.
	 */
	public function html_icon_notification( array $args = array() ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		self::enqueue_assets();

		$instance_id = 'lp-notifications-' . uniqid();
		$dropdown    = $args['dropdown'] ?? true;

		$components = array(
			'wrapper' => sprintf(
				'<div class="lp-notifications" data-notification-instance="%s">',
				esc_attr( $instance_id )
			),
			'bell'    => sprintf(
				'<button type="button" class="lp-notifications__bell" aria-haspopup="true" aria-expanded="false" aria-controls="%1$s-list" aria-label="%2$s"><span class="lp-icon-bell-o" aria-hidden="true"></span><span class="lp-notifications__badge" hidden></span></button>',
				esc_attr( $instance_id ),
				esc_attr__( 'Notifications', 'learnpress' )
			),
			'dropdown' => $dropdown ? $this->html_dropdown( $instance_id ) : '',
			'end'     => '</div>',
		);

		return Template::combine_components(
			apply_filters( 'learn-press/notification/html-icon', $components, $args )
		);
	}

	/**
	 * Dropdown shell: header (title + mark-all-read), list, footer profile link,
	 * and empty/loading/error state containers — all empty until JS fills them.
	 *
	 * @param string $instance_id Unique instance identifier.
	 *
	 * @return string
	 */
	public function html_dropdown( string $instance_id ): string {
		$profile_url = $this->get_profile_notifications_url();

		$components = array(
			'wrapper' => sprintf(
				'<div id="%1$s-list" class="lp-notifications__dropdown" role="region" aria-label="%2$s" hidden>',
				esc_attr( $instance_id ),
				esc_attr__( 'Notifications', 'learnpress' )
			),
			'header'  => sprintf(
				'<div class="lp-notifications__header"><span class="lp-notifications__heading">%1$s</span><button type="button" class="lp-notifications__mark-all">%2$s</button></div>',
				esc_html__( 'Notifications', 'learnpress' ),
				esc_html__( 'Mark all as read', 'learnpress' )
			),
			'list'    => sprintf(
				'<div class="lp-notifications__list" data-callback="%s" aria-live="polite"></div>',
				esc_attr( self::list_callback_name() )
			),
			'states'  => sprintf(
				'<div class="lp-notifications__loading" hidden>%1$s</div><p class="lp-notifications__empty" hidden>%2$s</p><div class="lp-notifications__error" hidden>%3$s</div>',
				esc_html__( 'Loading…', 'learnpress' ),
				esc_html__( 'You have no notifications yet.', 'learnpress' ),
				esc_html__( 'Could not load notifications. Please try again.', 'learnpress' )
			),
			'footer'  => '' !== $profile_url
				? sprintf(
					'<div class="lp-notifications__footer"><a class="lp-notifications__view-all" href="%s">%s</a></div>',
					esc_url( $profile_url ),
					esc_html__( 'View all', 'learnpress' )
				)
				: '',
			'end'     => '</div>',
		);

		return Template::combine_components(
			apply_filters( 'learn-press/notification/html-dropdown', $components, $instance_id )
		);
	}

	/**
	 * Inbox list callback for `load_content_via_ajax` (registered on allow-list).
	 *
	 * Personal data: user identity comes from the session, never from $args.
	 * Cursor pagination uses the recipient row `before_id`.
	 *
	 * @param array<string, mixed> $args Optional: before_id, limit.
	 *
	 * @return stdClass { content, has_more, next_cursor, status?, message? }
	 */
	public static function html_list_notifications( array $args ): stdClass {
		$response = new stdClass();

		try {
			if ( ! is_user_logged_in() ) {
				throw new Exception( __( 'Please log in.', 'learnpress' ) );
			}

			$data = NotificationService::instance()->get_list(
				get_current_user_id(),
				array(
					'before_id' => isset( $args['before_id'] ) ? (int) $args['before_id'] : 0,
					'limit'     => isset( $args['limit'] ) ? (int) $args['limit'] : self::CALLBACK_LIMIT,
				)
			);

			$response->content     = ! empty( $data['items'] )
				? self::html_items( $data['items'] )
				: Template::print_message( __( 'You have no notifications yet.', 'learnpress' ), 'info', false );
			$response->has_more    = (bool) $data['has_more'];
			$response->next_cursor = $data['next_cursor'];
		} catch ( Throwable $e ) {
			// LoadContentViaAjax shows `message` (not `content`) when status is error.
			$response->status  = 'error';
			$response->message = $e->getMessage();
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}

	/**
	 * Render one page of inbox items. `content_html` is already a sanitized
	 * snapshot (wp_kses allow-list at creation time) and is output as stored.
	 *
	 * @param NotificationUserModel[] $items Inbox items.
	 *
	 * @return string
	 */
	public static function html_items( array $items ): string {
		$html = '<ul class="lp-notifications__items">';

		foreach ( $items as $item ) {
			if ( ! $item instanceof NotificationUserModel ) {
				continue;
			}

			$timestamp  = $item->get_created_timestamp();
			$time_label = $timestamp
				// translators: %s: human-readable time difference.
				? sprintf( __( '%s ago', 'learnpress' ), human_time_diff( $timestamp, time() ) )
				: '';
			$content   = $item->message ? $item->message->content_html : '';
			$is_unread = $item->is_unread();

			$html .= Template::combine_components(
				array(
					'wrapper' => sprintf(
						'<li class="lp-notification-item%1$s" data-recipient-id="%2$d" data-notification-id="%3$d">',
						$is_unread ? ' lp-notification-item--unread' : '',
						$item->get_id(),
						$item->notification_id
					),
					'content' => '<div class="lp-notification-item__content">' . $content . '</div>',
					'meta'    => sprintf(
						'<div class="lp-notification-item__meta"><time class="lp-notification-item__time" datetime="%s">%s</time></div>',
						esc_attr( $item->created_at ),
						esc_html( $time_label )
					),
					'actions' => sprintf(
						'<div class="lp-notification-item__actions">%1$s<button type="button" class="lp-notification-item__archive" aria-label="%2$s" title="%2$s"><span class="lp-icon-file-archive" aria-hidden="true"></span></button></div>',
						$is_unread
							? sprintf(
								'<button type="button" class="lp-notification-item__mark-read" aria-label="%1$s" title="%1$s"><span class="lp-icon-check" aria-hidden="true"></span></button>',
								esc_attr__( 'Mark as read', 'learnpress' )
							)
							: '',
						esc_attr__( 'Archive', 'learnpress' )
					),
					'end'     => '</li>',
				)
			);
		}

		return $html . '</ul>';
	}

	/**
	 * Badge label capped at BADGE_CAP ("99+").
	 *
	 * @param int $count Unread count.
	 *
	 * @return string
	 */
	public static function badge_label( int $count ): string {
		return $count > self::BADGE_CAP ? self::BADGE_CAP . '+' : (string) max( 0, $count );
	}

	/**
	 * URL of the private Profile notifications tab, or '' when unavailable.
	 *
	 * @return string
	 */
	protected function get_profile_notifications_url(): string {
		try {
			$slug = LP_Settings::instance()->get( 'profile_endpoints.notifications', 'notifications' );

			return (string) LP_Profile::instance()->get_tab_link( $slug );
		} catch ( Throwable $e ) {
			return '';
		}
	}
}
