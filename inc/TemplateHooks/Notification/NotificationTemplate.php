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
use LearnPress\CourseBuilder\CourseBuilder;
use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\Models\CourseModel;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Models\UserItemResults\UserItemResultModel;
use LearnPress\Models\UserModel;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\TemplateAJAX;
use LearnPress\Models\Notification\NotificationMessageModel;
use LP_Debug;
use LP_Profile;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

class NotificationTemplate {
	use Singleton;

	const POSITIONS      = array( 'bottom-left', 'bottom-right', 'top-left', 'top-right' );
	const POSITION       = 'bottom-left';
	const LIST_METHOD    = 'html_list_notifications';
	const CALLBACK_LIMIT = 20;
	const MENU_ITEM_URL  = '#lp-notifications';

	public function init() {
		add_filter( 'lp/rest/ajax/allow_callback', array( $this, 'allow_callback' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_bar_assets' ), 100 );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar_bell' ), 9990 );
		add_action( 'load-nav-menus.php', array( $this, 'add_menu_meta_box' ) );
		add_filter( 'wp_nav_menu_objects', array( $this, 'filter_menu_items' ), 10, 2 );
		add_filter( 'walker_nav_menu_start_el', array( $this, 'render_menu_item' ), 10, 4 );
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
	 * Enqueued with the page, not when the admin bar renders, so the bar does not flash unstyled.
	 */
	public function enqueue_admin_bar_assets() {
		if ( ! is_admin_bar_showing() || ! is_user_logged_in() ) {
			return;
		}

		wp_enqueue_style( 'lp-notifications-admin-bar' );
		wp_enqueue_script( 'lp-notifications' );
	}

	/**
	 * Bell in the wp-admin bar. The front-end admin bar has none.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 */
	public function add_admin_bar_bell( $wp_admin_bar ) {
		if ( ! is_admin() || ! is_user_logged_in() ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'     => 'lp-notifications',
				'parent' => 'top-secondary',
				'title'  => '',
				'meta'   => array( 'html' => $this->html_icon_notification() ),
			)
		);
	}

	/**
	 * Box on Appearance > Menus, so admin can drag the bell into any menu.
	 */
	public function add_menu_meta_box() {
		add_meta_box(
			'lp-notifications-menu',
			__( 'LearnPress Notifications', 'learnpress' ),
			array( $this, 'html_menu_meta_box' ),
			'nav-menus',
			'side'
		);
	}

	/**
	 * Markup core's nav-menu.js expects: it adds the ticked item as a custom link.
	 * The button id must be "submit-" + the wrapper id.
	 */
	public function html_menu_meta_box() {
		$label = __( 'Notifications', 'learnpress' );

		printf(
			'<div id="lp-notifications-menu-item" class="posttypediv">
				<div class="tabs-panel tabs-panel-active">
					<ul class="categorychecklist form-no-clear">
						<li>
							<label class="menu-item-title">
								<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1"> %1$s
							</label>
							<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom">
							<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="%2$s">
							<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="%3$s">
						</li>
					</ul>
				</div>
				<p class="button-controls">
					<span class="add-to-menu">
						<input type="submit" class="button submit-add-to-menu right" value="%4$s" name="add-post-type-menu-item" id="submit-lp-notifications-menu-item">
						<span class="spinner"></span>
					</span>
				</p>
			</div>',
			esc_html( $label ),
			esc_attr( $label ),
			esc_attr( self::MENU_ITEM_URL ),
			esc_attr__( 'Add to Menu', 'learnpress' )
		);
	}

	/**
	 * Classic menus. The primary menu has one bell when the setting is on (added as the last item
	 * when nobody placed one) and none when it is off. Other menus keep a hand-placed bell.
	 * Guests have no bell, so drop the item instead of leaving an empty <li>.
	 * Works on the rendered items only, the saved menu does not change.
	 *
	 * @param array    $items Menu item objects.
	 * @param stdClass $args  wp_nav_menu() arguments.
	 *
	 * @return array
	 */
	public function filter_menu_items( $items, $args = null ) {
		$is_bell    = static fn( $item ) => self::MENU_ITEM_URL === $item->url;
		$locations  = (array) apply_filters( 'learn-press/notification/menu-locations', array( 'primary' ) );
		$is_primary = in_array( $args->theme_location ?? '', $locations, true );

		if ( ! is_user_logged_in() || ( $is_primary && ! $this->is_menu_bell_on() ) ) {
			return array_filter( $items, static fn( $item ) => ! $is_bell( $item ) );
		}

		if ( ! $is_primary || array_filter( $items, $is_bell ) ) {
			return $items;
		}

		$items[] = (object) array(
			'ID'                    => 0,
			'db_id'                 => 0,
			'menu_item_parent'      => 0,
			'object_id'             => 0,
			'object'                => 'custom',
			'type'                  => 'custom',
			'type_label'            => '',
			'post_type'             => 'nav_menu_item',
			'post_parent'           => 0,
			'menu_order'            => count( $items ) + 1,
			'title'                 => __( 'Notifications', 'learnpress' ),
			'url'                   => self::MENU_ITEM_URL,
			'target'                => '',
			'attr_title'            => '',
			'description'           => '',
			'classes'               => array( 'menu-item', 'menu-item-type-custom' ),
			'xfn'                   => '',
			'current'               => false,
			'current_item_ancestor' => false,
			'current_item_parent'   => false,
		);

		return $items;
	}

	/**
	 * @return bool Setting "Header Navigation Menu Bell".
	 */
	protected function is_menu_bell_on(): bool {
		return NotificationService::instance()->is_setting_on( 'noti_bell_menu' );
	}

	/**
	 * Bell in the course player header.
	 *
	 * @return string Empty for guests or when the setting is off.
	 */
	public function html_course_learning_bell(): string {
		if ( ! is_user_logged_in()
			|| ! NotificationService::instance()->is_setting_on( 'noti_bell_course_player', 'no' ) ) {
			return '';
		}

		return sprintf(
			'<div class="popup-header__notifications">%s</div>',
			$this->html_icon_notification()
		);
	}

	/**
	 * Print the bell in place of the menu item's link.
	 *
	 * @param string   $item_output Link HTML.
	 * @param object   $item        Menu item.
	 * @param int      $depth       Menu depth.
	 * @param stdClass $args        wp_nav_menu() arguments.
	 *
	 * @return string
	 */
	public function render_menu_item( $item_output, $item, $depth = 0, $args = null ) {
		if ( self::MENU_ITEM_URL !== $item->url ) {
			return $item_output;
		}

		return ( $args->before ?? '' ) . $this->html_icon_notification() . ( $args->after ?? '' );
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
		$position    = in_array( $args['position'] ?? '', self::POSITIONS, true )
			? $args['position']
			: self::POSITION;

		$components = array(
			'wrapper' => sprintf(
				'<div class="lp-notifications" data-notification-instance="%1$s">',
				esc_attr( $instance_id )
			),
			'bell'    => sprintf(
				'<a href="#" role="button"
					class="lp-notifications__bell"
					aria-haspopup="true"
					aria-expanded="false"
					aria-controls="%1$s-list" aria-label="%2$s">
						<span class="lp-icon-bell-o" aria-hidden="true"></span>
						<span class="lp-notifications__badge" hidden></span>
				</a>',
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
	 * and loading/error state containers — all empty until JS fills them.
	 *
	 * @param string $instance_id Unique instance identifier.
	 * @param string $position    bottom-left (default), bottom-right, top-left, top-right.
	 *
	 * @return string
	 */
	public function html_dropdown( string $instance_id, string $position = self::POSITION ): string {
		$position     = in_array( $position, self::POSITIONS, true ) ? $position : self::POSITION;
		$view_all_url = $this->get_view_all_url();

		$components = array(
			'wrapper' => sprintf(
				'<div id="%1$s-list"
					class="lp-notifications__dropdown lp-notifications__dropdown--%3$s"
					role="region" aria-label="%2$s" hidden>',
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
			'list'    => '<div class="lp-notifications__list" aria-live="polite">'
				. TemplateAJAX::load_content_via_ajax(
					array( 'html_no_load_ajax_first' => '' ),
					array(
						'class'  => self::class,
						'method' => self::LIST_METHOD,
					)
				) . '</div>',
			'states'  => sprintf(
				'<div class="lp-notifications__loading lp-hidden">%1$s</div>
					<div class="lp-notifications__error lp-hidden">%2$s</div>',
				esc_html__( 'Loading…', 'learnpress' ),
				esc_html__( 'Could not load notifications. Please try again.', 'learnpress' )
			),
			'footer'  => '' !== $view_all_url
				? sprintf(
					'<div class="lp-notifications__footer">
						<a class="lp-notifications__view-all" href="%s">%s</a>
					</div>',
					esc_url( $view_all_url ),
					esc_html__( 'View All Notifications', 'learnpress' )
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
	 * Only the newest notifications; the "View All" page has the rest.
	 *
	 * @param array<string, mixed> $args Optional: filter. List size is server-only.
	 *
	 * @return stdClass { content, status?, message? }
	 */
	public static function html_list_notifications( array $args ): stdClass {
		$response = new stdClass();

		try {
			if ( ! is_user_logged_in() ) {
				throw new Exception( __( 'Please log in.', 'learnpress' ) );
			}

			$only_unread = 'unread' === ( $args['filter'] ?? '' );
			$items       = NotificationService::instance()->get_list(
				get_current_user_id(),
				array(
					'limit'       => self::CALLBACK_LIMIT,
					'only_unread' => $only_unread,
				)
			);

			$response->content = ! empty( $items )
				? self::html_items( $items )
				: Template::print_message(
					$only_unread
						? __( 'You have no unread notifications.', 'learnpress' )
						: __( 'You have no notifications yet.', 'learnpress' ),
					'info',
					false,
					[ 'classes' => 'hidden-icon' ]
				);
		} catch ( Throwable $e ) {
			// LoadContentViaAjax shows `message` (not `content`) when status is error.
			$response->status  = 'error';
			$response->message = $e->getMessage();
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}

	/**
	 * Render one page of inbox items; each row's content comes from get_item_content().
	 *
	 * @param NotificationUserModel[] $items Inbox items.
	 *
	 * @return string
	 * @throws Exception
	 */
	public static function html_items( array $items ): string {
		$html = '<ul class="lp-notifications__items">';

		foreach ( $items as $item ) {
			$message = $item instanceof NotificationUserModel ? $item->get_message_model() : false;
			if ( ! $message ) {
				continue;
			}

			$content = self::get_item_content( $message, $item->user_id );

			$timestamp  = $item->get_created_timestamp();
			$time_label = $timestamp
				// translators: %s: human-readable time difference.
				? sprintf( __( '%s ago', 'learnpress' ), human_time_diff( $timestamp, time() ) )
				: '';
			$url        = (string) $content['url'];
			$image      = (string) $content['image'];
			$main_open  = '' !== $url
				? sprintf( '<a class="lp-notification-item__main" href="%s">', esc_url( $url, array( 'http', 'https' ) ) )
				: '<div class="lp-notification-item__main">';
			$main_close = '' !== $url ? '</a>' : '</div>';

			$components = array(
				'wrapper'  => sprintf(
					'<li class="lp-notification-item%1$s"
							data-recipient-id="%2$d">',
					$item->is_unread() ? ' lp-notification-item--unread' : '',
					$item->get_id()
				),
				'main'     => $main_open,
				'thumb'    => sprintf(
					'<div class="lp-notification-item__thumb%1$s">
							<img src="%2$s" alt="" width="40" height="40" loading="lazy" />
						</div>',
					'' !== $image ? '' : ' lp-notification-item__thumb--default',
					esc_url( '' !== $image ? $image : LP_PLUGIN_URL . 'assets/images/icon-128x128.png', array( 'http', 'https' ) )
				),
				'info'     => sprintf(
					'<div class="lp-notification-item__info" title="%2$s">
							<div class="lp-notification-item__title">%1$s</div>
							<div class="lp-notification-item__desc">%2$s</div>
							<time class="lp-notification-item__time" datetime="%3$s">%4$s</time>
						</div>',
					$content['title'],
					$content['description'],
					esc_attr( $item->created_at ),
					esc_html( $time_label )
				),
				'main_end' => $main_close,
				'actions' => '<div class="lp-notification-item__actions">'
					. self::html_action_button( 'mark-read', 'lp-icon-envelope-o', __( 'Mark as read', 'learnpress' ), 'left' )
					. self::html_action_button( 'mark-unread', 'lp-icon-envelope-unread', __( 'Mark as unread', 'learnpress' ), 'left' )
					. '</div>',
				'end'     => '</li>',
			);

			$html .= Template::combine_components(
				apply_filters( 'learn-press/notification/html-item', $components, $item )
			);
		}

		return $html . '</ul>';
	}

	/**
	 * What one row shows, decided by the notification type. Shared by the dropdown and
	 * the Profile table. Add-on types use the `learn-press/notification/render` filter.
	 *
	 * @param NotificationMessageModel $message      Message.
	 * @param int                      $recipient_id Recipient, decides the wording and the order link.
	 *
	 * @return array{title:string, description:string, label:string, image:string, url:string}
	 *         title, description and label are safe HTML.
	 */
	public static function get_item_content( NotificationMessageModel $message, int $recipient_id ): array {
		$content = null;

		try {
			switch ( $message->type ) {
				case 'course_enrolled':
				case 'course_finished':
					$content = self::html_item_type_course_action( $message, $recipient_id );
					break;
				case 'quiz_finished':
					$content = self::html_item_type_quiz( $message, $recipient_id );
					break;
				case 'comment_reply':
					$content = self::html_item_type_comment( $message );
					break;
				case 'order_completed':
					$content = self::html_item_type_order( $message, $recipient_id );
					break;
			}
		} catch ( Throwable $e ) {
			LP_Debug::error_log( $e );
		}

		$content = apply_filters( 'learn-press/notification/render', $content, $message, $recipient_id );
		// Rows are already counted: show a plain one so the user can still see and remove it.
		$types     = NotificationService::get_types();
		$type_name = esc_html( ucwords( str_replace( '_', ' ', $message->type ) ) );
		if ( ! is_array( $content ) || empty( $content['title'] ) ) {
			$content = array( 'title' => $type_name );
		}

		return array(
			'title'       => wp_kses_post( (string) $content['title'] ),
			'description' => wp_kses_post( (string) ( $content['description'] ?? '' ) ),
			'label'       => wp_kses_post( (string) ( $content['label'] ?? $types[ $message->type ] ?? $type_name ) ),
			'image'       => (string) ( $content['image'] ?? '' ),
			'url'         => (string) ( $content['url'] ?? '' ),
		);
	}

	/**
	 * Course enrolled / finished. One message for the student and the course author, each with
	 * their own wording. Payload: user_id (student), course_id, is_manual (enrolled by an admin).
	 *
	 * @param NotificationMessageModel $message      Message.
	 * @param int                      $recipient_id Recipient.
	 *
	 * @return array|null Null when the payload has no course_id.
	 */
	public static function html_item_type_course_action( NotificationMessageModel $message, int $recipient_id ): ?array {
		$payload   = $message->get_payload_data();
		$course_id = (int) ( $payload['course_id'] ?? 0 );
		if ( $course_id <= 0 ) {
			return null;
		}

		$user_id = (int) ( $payload['user_id'] ?? 0 );
		$service = NotificationService::instance();
		$course  = CourseModel::find( $course_id, true );
		$student = $user_id > 0 ? get_userdata( $user_id ) : false;

		$is_student = $user_id === $recipient_id;
		if ( 'course_enrolled' === $message->type && $is_student ) {
			$title = __( 'Course Enrolled', 'learnpress' );
			// translators: 2: course title.
			$description = __( 'You have been enrolled in course: %2$s', 'learnpress' );
		} elseif ( 'course_enrolled' === $message->type ) {
			$title = __( 'New Student Enrolled', 'learnpress' );
			// translators: 1: student display name, 2: course title.
			$description = __( '%1$s has enrolled in course: %2$s', 'learnpress' );
		} elseif ( $is_student ) {
			$title = __( 'Congratulations!', 'learnpress' );
			// translators: 2: course title.
			$description = __( 'You have completed course: %2$s', 'learnpress' );
		} else {
			$title = __( 'Student Completed Course', 'learnpress' );
			// translators: 1: student display name, 2: course title.
			$description = __( '%1$s has completed course: %2$s', 'learnpress' );
		}

		return array(
			'title'       => esc_html( $title ),
			'description' => sprintf(
				esc_html( $description ),
				esc_html( $student ? $student->display_name : '#' . $user_id ),
				esc_html( $course ? $course->get_title() : '#' . $course_id )
			),
			'image'       => $user_id > 0 ? $service->get_avatar( $user_id ) : '',
			'url'         => $course ? (string) $course->get_permalink() : '',
		);
	}

	/**
	 * Quiz finished. Payload: user_id (student), course_id, quiz_id, user_item_id.
	 * The student opens the quiz, an instructor or administrator the student's row in the Students list.
	 * The result is read now, so after a retake an older row shows the latest one.
	 *
	 * @param NotificationMessageModel $message      Message.
	 * @param int                      $recipient_id Recipient.
	 *
	 * @return array|null Null when the payload has no quiz_id.
	 * @throws Exception
	 */
	public static function html_item_type_quiz( NotificationMessageModel $message, int $recipient_id ): ?array {
		$payload = $message->get_payload_data();
		$quiz_id = (int) ( $payload['quiz_id'] ?? 0 );
		if ( $quiz_id <= 0 ) {
			return null;
		}

		$user_id   = (int) ( $payload['user_id'] ?? 0 );
		$course    = CourseModel::find( (int) ( $payload['course_id'] ?? 0 ), true );
		$quiz_name = (string) get_post_field( 'post_title', $quiz_id );
		$url       = $course && '' !== $quiz_name ? $course->get_item_link( $quiz_id, LP_QUIZ_CPT ) : '';
		$quiz_name = '' !== $quiz_name ? $quiz_name : __( 'Deleted quiz', 'learnpress' );

		if ( $user_id !== $recipient_id ) {
			$student     = get_userdata( $user_id );
			$url         = $student && $course ? self::get_student_progress_url( $user_id, $course->get_id(), $recipient_id ) : '';
			$title       = __( 'Student Submitted Quiz', 'learnpress' );
			$description = sprintf(
				// translators: 1: student display name, 2: quiz title.
				__( '%1$s has submitted quiz: %2$s', 'learnpress' ),
				$student ? $student->display_name : __( 'Deleted user', 'learnpress' ),
				$quiz_name
			);
		} else {
			$title       = __( 'Quiz Completed', 'learnpress' );
			$resultModel = UserItemResultModel::find_by_user_item_id( (int) ( $payload['user_item_id'] ?? 0 ), true );
			$result      = $resultModel ? $resultModel->get_result() : array();
			if ( isset( $result['result'] ) ) {
				$description = sprintf(
					// translators: 1: quiz title, 2: result in percent, 3: Passed or Failed.
					__( 'You completed %1$s: %2$s%%, %3$s', 'learnpress' ),
					$quiz_name,
					round( (float) $result['result'], 2 ),
					empty( $result['pass'] ) ? __( 'Failed', 'learnpress' ) : __( 'Passed', 'learnpress' )
				);
			} else {
				// translators: %s: quiz title.
				$description = sprintf( __( 'You completed %s', 'learnpress' ), $quiz_name );
			}
		}

		return array(
			'title'       => esc_html( $title ),
			'description' => esc_html( $description ),
			'image'       => $user_id > 0 ? NotificationService::instance()->get_avatar( $user_id ) : '',
			'url'         => $url,
		);
	}

	/**
	 * Students list filtered by the student and the course: the wp-admin page for an
	 * administrator, the Profile tab for an instructor.
	 *
	 * @param int $student_id   Student ID.
	 * @param int $course_id    Course ID.
	 * @param int $recipient_id Recipient.
	 *
	 * @return string
	 */
	protected static function get_student_progress_url( int $student_id, int $course_id, int $recipient_id ): string {
		$url = user_can( $recipient_id, UserModel::ROLE_ADMINISTRATOR )
			? admin_url( 'admin.php?page=learn-press-students-enrolled' )
			: (string) LP_Profile::instance( $recipient_id )->get_tab_link( 'enrolled-students' );

		return '' === $url ? '' : add_query_arg(
			array(
				'course_id'  => $course_id,
				'student_id' => $student_id,
			),
			$url
		);
	}

	/**
	 * Reply to a lesson comment. Payload: user_id (who replied, 0 for a guest), course_id, comment_id.
	 *
	 * @param NotificationMessageModel $message Message.
	 *
	 * @return array|null Null when the payload has no comment_id or the comment is gone or not public.
	 */
	public static function html_item_type_comment( NotificationMessageModel $message ): ?array {
		$payload    = $message->get_payload_data();
		$comment_id = (int) ( $payload['comment_id'] ?? 0 );
		$comment    = $comment_id > 0 ? get_comment( $comment_id ) : null;
		if ( ! $comment || '1' !== (string) $comment->comment_approved ) {
			return null;
		}

		$user_id   = (int) ( $payload['user_id'] ?? 0 );
		$user      = $user_id > 0 ? get_userdata( $user_id ) : false;
		$lesson_id = (int) $comment->comment_post_ID;
		$course    = CourseModel::find( (int) ( $payload['course_id'] ?? 0 ), true );

		return array(
			'title'       => esc_html__( 'New Reply', 'learnpress' ),
			'description' => sprintf(
				// translators: 1: display name of who replied, 2: lesson title.
				esc_html__( '%1$s replied to your comment in: %2$s', 'learnpress' ),
				esc_html( $user ? $user->display_name : $comment->comment_author ),
				esc_html( (string) get_post_field( 'post_title', $lesson_id ) )
			),
			'image'       => $user_id > 0 ? NotificationService::instance()->get_avatar( $user_id ) : '',
			'url'         => $course ? $course->get_item_link( $lesson_id, LP_LESSON_CPT ) . '#comment-' . $comment_id : '',
		);
	}

	/**
	 * Order completed. One message for buyers and administrators: a recipient who is a user of
	 * the order sees "Your order" and their profile order, anyone else the order edit screen.
	 * Payload: user_id (first buyer, 0 for a guest order), order_id.
	 *
	 * @param NotificationMessageModel $message      Message.
	 * @param int                      $recipient_id Recipient, for the profile order link.
	 *
	 * @return array|null Null when the payload has no order_id.
	 */
	public static function html_item_type_order( NotificationMessageModel $message, int $recipient_id ): ?array {
		$payload  = $message->get_payload_data();
		$order_id = (int) ( $payload['order_id'] ?? 0 );
		if ( $order_id <= 0 ) {
			return null;
		}

		$user_id  = (int) ( $payload['user_id'] ?? 0 );
		$order    = learn_press_get_order( $order_id );
		$number   = $order ? $order->get_order_number() : '#' . $order_id;
		$buyers   = $order ? array_map( 'intval', $order->get_users() ) : array( $user_id );
		$is_admin = ! in_array( $recipient_id, $buyers, true );
		$url      = '';
		if ( $order ) {
			$url = $is_admin
				? admin_url( 'post.php?post=' . $order_id . '&action=edit' )
				: (string) $order->get_view_order_url( $recipient_id );
		}

		$buyer_name = '';
		if ( $is_admin ) {
			$buyer = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( $buyer ) {
				$buyer_name = '' !== $buyer->display_name ? $buyer->display_name : $buyer->user_email;
			} elseif ( $order ) {
				$buyer_name = $order->get_checkout_email();
			}
		}

		if ( $is_admin && '' !== $buyer_name ) {
			$description = sprintf(
				// translators: 1: order number, 2: buyer display name or email.
				esc_html__( '%1$s of %2$s has been completed', 'learnpress' ),
				esc_html( $number ),
				esc_html( $buyer_name )
			);
		} else {
			$description = sprintf(
				// translators: %s: order number.
				esc_html__( '%s has been completed', 'learnpress' ),
				esc_html( $number )
			);
		}

		return array(
			'title'       => esc_html__( 'Order Complete', 'learnpress' ),
			'description' => $description,
			'image'       => $user_id > 0 ? NotificationService::instance()->get_avatar( $user_id ) : '',
			'url'         => $url,
		);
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
				'<a href="#" role="button"
					class="%1$s lp-button lp-tooltip"
					data-tip="%2$s"
					data-pos="bottom"
					aria-label="%2$s">
						<span class="%3$s" aria-hidden="true"></span>
				</a>',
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
	 * @param string $action Class suffix: mark-read, mark-unread, delete.
	 * @param string $icon   lp-icon class.
	 * @param string $label  Tooltip and accessible label.
	 * @param string $pos    Tooltip side: top (default), bottom, left, right.
	 *
	 * @return string
	 */
	public static function html_action_button( string $action, string $icon, string $label, string $pos = 'top' ): string {
		return sprintf(
			'<a href="#" role="button"
				class="lp-notification-item__%1$s lp-button lp-tooltip"
				data-tip="%2$s" data-pos="%4$s" aria-label="%2$s">
				<span class="%3$s" aria-hidden="true"></span>
			</a>',
			esc_attr( $action ),
			esc_attr( $label ),
			esc_attr( $icon ),
			esc_attr( $pos )
		);
	}

	/**
	 * "View All Notifications" URL: the wp-admin page inside wp-admin (administrator), the
	 * Notifications tab inside Course Builder (administrator or instructor). Otherwise the current
	 * user's private Profile notifications tab ('' when unavailable).
	 * The Profile link is built for the logged-in user (not the profile being viewed) and by
	 * tab key: get_tab_link() resolves the custom endpoint slug itself.
	 *
	 * @return string
	 */
	protected function get_view_all_url(): string {
		if ( is_admin() && current_user_can( UserModel::ROLE_ADMINISTRATOR ) ) {
			return admin_url( 'admin.php?page=' . UserNotificationsTemplate::PAGE_SLUG );
		}

		if ( UserNotificationsTemplate::can_suggest_courses()
			&& get_query_var( CourseBuilder::QUERY_VAR_IS_COURSE_BUILDER ) ) {
			return CourseBuilder::get_tab_link( UserNotificationsTemplate::CB_SLUG );
		}

		try {
			return (string) LP_Profile::instance( get_current_user_id() )->get_tab_link( 'notifications' );
		} catch ( Throwable $e ) {
			return '';
		}
	}
}
