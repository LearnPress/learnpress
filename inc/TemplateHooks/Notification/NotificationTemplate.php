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
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

class NotificationTemplate {
	use Singleton;

	const BADGE_CAP      = 99;
	const POSITIONS      = array( 'bottom-left', 'bottom-right', 'top-left', 'top-right' );
	const POSITION       = 'bottom-left';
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
	 * @param array<string, mixed> $args Optional: 'dropdown' (bool, default true),
	 *                                   'position' of the dropdown: bottom-left (default),
	 *                                   bottom-right, top-left, top-right — below/above the
	 *                                   bell, opening toward the left/right.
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
		$position    = in_array( $args['position'] ?? '', self::POSITIONS, true ) ? $args['position'] : self::POSITION;

		$components = array(
			'wrapper' => sprintf(
				'<div class="lp-notifications" data-notification-instance="%s">',
				esc_attr( $instance_id )
			),
			'bell'    => sprintf(
				'<a href="#" role="button" class="lp-notifications__bell" aria-haspopup="true" aria-expanded="false" aria-controls="%1$s-list" aria-label="%2$s"><span class="lp-icon-bell-o" aria-hidden="true"></span><span class="lp-notifications__badge" hidden></span></a>',
				esc_attr( $instance_id ),
				esc_attr__( 'Notifications', 'learnpress' )
			),
			'dropdown' => $dropdown ? $this->html_dropdown( $instance_id, $position ) : '',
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
	 * @param string $position    bottom-left (default), bottom-right, top-left, top-right.
	 *
	 * @return string
	 */
	public function html_dropdown( string $instance_id, string $position = self::POSITION ): string {
		$position    = in_array( $position, self::POSITIONS, true ) ? $position : self::POSITION;
		$profile_url = $this->get_profile_notifications_url();

		$components = array(
			'wrapper' => sprintf(
				'<div id="%1$s-list" class="lp-notifications__dropdown lp-notifications__dropdown--%3$s" role="region" aria-label="%2$s" hidden>',
				esc_attr( $instance_id ),
				esc_attr__( 'Notifications', 'learnpress' ),
				esc_attr( $position )
			),
			'header'  => sprintf(
				'<div class="lp-notifications__header"><span class="lp-notifications__heading">%1$s</span>%2$s%3$s</div>',
				esc_html__( 'Notifications', 'learnpress' ),
				self::html_header_actions(),
				self::html_tabs()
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

			$only_unread = 'unread' === ( $args['filter'] ?? '' );
			$data        = NotificationService::instance()->get_list(
				get_current_user_id(),
				array(
					'before_id'   => isset( $args['before_id'] ) ? (int) $args['before_id'] : 0,
					'limit'       => isset( $args['limit'] ) ? (int) $args['limit'] : self::CALLBACK_LIMIT,
					'only_unread' => $only_unread,
				)
			);

			$response->content     = ! empty( $data['items'] )
				? self::html_items( $data['items'] )
				: Template::print_message(
					$only_unread ? __( 'You have no unread notifications.', 'learnpress' ) : __( 'You have no notifications yet.', 'learnpress' ),
					'info',
					false
				);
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
	 * Render one page of inbox items from each row's payload keys (title, description,
	 * image, action.url), escaped on output.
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
			// Rendered from the payload (title / description / image apart, time is relative).
			$payload    = $item->message ? $item->message->payload : array();
			$url        = (string) ( $payload['action']['url'] ?? '' );
			$image      = (string) ( $payload['image'] ?? '' );
			$main_open  = '' !== $url
				? sprintf( '<a class="lp-notification-item__main" href="%s">', esc_url( $url, array( 'http', 'https' ) ) )
				: '<div class="lp-notification-item__main">';
			$main_close = '' !== $url ? '</a>' : '</div>';

			$html .= Template::combine_components(
				array(
					'wrapper'  => sprintf(
						'<li class="lp-notification-item%1$s" data-recipient-id="%2$d" data-notification-id="%3$d">',
						$item->is_unread() ? ' lp-notification-item--unread' : '',
						$item->get_id(),
						$item->notification_id
					),
					'main'     => $main_open,
					'thumb'    => sprintf(
						'<div class="lp-notification-item__thumb%1$s"><img src="%2$s" alt="" width="40" height="40" loading="lazy" /></div>',
						'' !== $image ? '' : ' lp-notification-item__thumb--default',
						esc_url( '' !== $image ? $image : LP_PLUGIN_URL . 'assets/images/icon-128x128.png', array( 'http', 'https' ) )
					),
					'info'     => sprintf(
						'<div class="lp-notification-item__info">
							<div class="lp-notification-item__title">%1$s</div>
							<div class="lp-notification-item__desc">%2$s</div>
							<time class="lp-notification-item__time" datetime="%3$s">%4$s</time>
						</div>',
						esc_html( (string) ( $payload['title'] ?? '' ) ),
						esc_html( (string) ( $payload['description'] ?? '' ) ),
						esc_attr( $item->created_at ),
						esc_html( $time_label )
					),
					'main_end' => $main_close,
					// Both read/unread buttons render; CSS shows the one matching the --unread state.
					'actions' => '<div class="lp-notification-item__actions">'
						. self::html_action_button( 'mark-read', 'lp-icon-check', __( 'Mark as read', 'learnpress' ) )
						. self::html_action_button( 'mark-unread', 'lp-icon-envelope-o', __( 'Mark as unread', 'learnpress' ) )
						. self::html_action_button( 'archive', 'lp-icon-file-archive', __( 'Archive', 'learnpress' ) )
						. '</div>',
					'end'     => '</li>',
				)
			);
		}

		return $html . '</ul>';
	}

	/**
	 * "All (n)" / "Unread (n)" filter tabs; JS fills the counts and switches the list filter.
	 *
	 * @return string
	 */
	public static function html_tabs(): string {
		$tab = static function ( string $filter, string $label, bool $active ): string {
			return sprintf(
				'<a href="#" class="lp-notifications__tab%1$s" role="tab" aria-selected="%2$s" data-filter="%3$s">%4$s <span class="lp-notifications__tab-count" data-count="%3$s"></span></a>',
				$active ? ' is-active' : '',
				$active ? 'true' : 'false',
				esc_attr( $filter ),
				esc_html( $label )
			);
		};

		return '<div class="lp-notifications__tabs" role="tablist">'
			. $tab( 'all', __( 'All', 'learnpress' ), true )
			. $tab( 'unread', __( 'Unread', 'learnpress' ), false )
			. '</div>';
	}

	/**
	 * Header icon buttons: mark all as read + refresh the list.
	 * Tooltips below: the dropdown clips overflow, so a top bubble would be cut.
	 *
	 * @return string
	 */
	public static function html_header_actions(): string {
		$button = static function ( string $class_name, string $icon, string $label ): string {
			return sprintf(
				'<a href="#" role="button" class="%1$s lp-button lp-tooltip" data-tip="%2$s" data-pos="bottom" aria-label="%2$s"><span class="%3$s" aria-hidden="true"></span></a>',
				esc_attr( $class_name ),
				esc_attr( $label ),
				esc_attr( $icon )
			);
		};

		return '<div class="lp-notifications__header-actions">'
			. $button( 'lp-notifications__mark-all', 'lp-icon-check', __( 'Mark all as read', 'learnpress' ) )
			. $button( 'lp-notifications__refresh', 'lp-icon-refresh', __( 'Refresh', 'learnpress' ) )
			. '</div>';
	}

	/**
	 * Item action button with an lp-tooltip (default top position).
	 *
	 * @param string $action Class suffix: mark-read, mark-unread, archive.
	 * @param string $icon   lp-icon class.
	 * @param string $label  Tooltip and accessible label.
	 *
	 * @return string
	 */
	protected static function html_action_button( string $action, string $icon, string $label ): string {
		return sprintf(
			'<a href="#" role="button" class="lp-notification-item__%1$s lp-button lp-tooltip" data-tip="%2$s" aria-label="%2$s"><span class="%3$s" aria-hidden="true"></span></a>',
			esc_attr( $action ),
			esc_attr( $label ),
			esc_attr( $icon )
		);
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
	 * URL of the current user's private Profile notifications tab, or '' when unavailable.
	 * Built for the logged-in user (not the profile being viewed) and by tab key:
	 * get_tab_link() resolves the custom endpoint slug itself.
	 *
	 * @return string
	 */
	protected function get_profile_notifications_url(): string {
		try {
			return (string) LP_Profile::instance( get_current_user_id() )->get_tab_link( 'notifications' );
		} catch ( Throwable $e ) {
			return '';
		}
	}
}
