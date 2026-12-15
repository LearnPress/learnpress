<?php
/**
 * A user's own notifications list: Profile tab, wp-admin page and Course Builder tab.
 *
 * One shell, filter, table and AJAX callback for all three screens. Only the course filter
 * is specific to administrators.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\TemplateHooks\Notification;

use Exception;
use LearnPress\CourseBuilder\CourseBuilder;
use LearnPress\Helpers\LPDateTime;
use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\Models\Notification\NotificationUserModel;
use LearnPress\Models\UserModel;
use LearnPress\Services\NotificationService;
use LearnPress\TemplateHooks\Admin\AdminTemplate;
use LearnPress\TemplateHooks\Admin\InputSuggest\AdminInputSearchCourseSuggest;
use LearnPress\TemplateHooks\Admin\InputSuggest\AdminInputSearchSuggest;
use LearnPress\TemplateHooks\Table\TableListTemplate;
use LearnPress\TemplateHooks\TemplateAJAX;
use LP_Profile;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

class UserNotificationsTemplate {
	use Singleton;

	const PAGE_SLUG        = 'learn-press-notifications';
	const CB_SLUG          = 'notifications';
	const PROFILE_SCREEN   = 'profile';
	const TABLE_METHOD     = 'render_html_notifications';
	const PER_PAGE         = 20;
	const PER_PAGE_OPTIONS = array( 10, 20, 50 );

	public function init(): void {
		add_filter( 'lp/rest/ajax/allow_callback', array( $this, 'allow_callback' ) );
		add_action(
			'learn-press/course-builder/' . self::CB_SLUG . '/layout',
			array( $this, 'course_builder_layout' )
		);
	}

	public function allow_callback( array $callbacks ): array {
		/** @use self::render_html_notifications */
		$callbacks[] = self::class . ':' . self::TABLE_METHOD;

		return $callbacks;
	}

	/**
	 * wp-admin page callback (config/wp-menus.php).
	 */
	public function admin_page_output() {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo AdminTemplate::html_on_wp_admin_screen(
			array(
				'content' => $this->html_content(),
				'title'   => __( 'Notifications', 'learnpress' ),
				'id'      => 'lp-notifications-admin',
			)
		);
	}

	/**
	 * Course Builder tab. `admin_only` of the menu only hides the link, html_content() checks again.
	 */
	public function course_builder_layout() {
		$content = $this->html_content( self::CB_SLUG );
		if ( '' === $content ) {
			return;
		}

		// Same header as the other Course Builder tabs.
		echo Template::combine_components( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			array(
				'wrapper'     => '<div class="cb-tab-notifications">',
				'header'      => '<div class="cb-tab-header">'
					. sprintf( '<h2 class="lp-cb-tab__title">%s</h2>', esc_html__( 'Notifications', 'learnpress' ) )
					. '</div>',
				'content'     => $content,
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * Content of the screen, without a heading: each screen prints its own. The filter and table are
	 * personal data, so they are fetched by AJAX and never printed into a cacheable page.
	 *
	 * @param string $screen '' for wp-admin, self::CB_SLUG for Course Builder, self::PROFILE_SCREEN for the Profile tab.
	 *
	 * @return string Empty for guests, and on the admin screens for non-administrators.
	 */
	public function html_content( string $screen = '' ): string {
		$is_profile = self::PROFILE_SCREEN === $screen;
		if ( $is_profile ? ! is_user_logged_in() : ! current_user_can( UserModel::ROLE_ADMINISTRATOR ) ) {
			return '';
		}

		// The filter arrives by AJAX, so its scripts are enqueued with the page.
		wp_enqueue_style( 'lp-user-notifications-manager' );
		wp_enqueue_script( 'lp-user-notifications-manager' );
		if ( ! $is_profile ) {
			wp_enqueue_script( AdminInputSearchSuggest::SCRIPT_HANDLE );
		}

		// The filter and pagination are sent by JS in these args, never in the page URL.
		$args = array(
			'noti_screen'           => $screen,
			'paged'                 => 1,
			// Keep `paged` out of the page URL: WordPress reserves it.
			'enableUpdateParamsUrl' => false,
		);

		return Template::combine_components(
			array(
				'wrapper' => sprintf(
					'<div class="lp-notifications lp-profile-notifications" data-notification-instance="%1$s" data-confirm-title="%2$s" data-confirm-yes="%3$s" data-confirm-cancel="%4$s">',
					esc_attr( 'lp-notifications-' . uniqid() ),
					esc_attr__( 'Are you sure?', 'learnpress' ),
					esc_attr__( 'Yes', 'learnpress' ),
					esc_attr__( 'Cancel', 'learnpress' )
				),
				'error'   => Template::print_message(
					__( 'Could not update the notification. Please try again.', 'learnpress' ),
					'error',
					false,
					array( 'classes' => 'lp-notifications__error lp-hidden' )
				),
				'content' => TemplateAJAX::load_content_via_ajax(
					$args,
					array(
						'class'  => self::class,
						'method' => self::TABLE_METHOD,
					)
				),
				'end'     => '</div>',
			)
		);
	}

	/**
	 * AJAX callback: filter form, result count, table and pagination of the current user.
	 * The course filter is for administrators, on the wp-admin and Course Builder screens only.
	 *
	 * @param array<string, mixed> $args noti_status, noti_per_page, noti_course (ID or text),
	 *                                   noti_type, noti_screen, paged.
	 *
	 * @return stdClass { content, status?, message? }
	 */
	public static function render_html_notifications( array $args ): stdClass {
		$response = new stdClass();

		try {
			if ( ! is_user_logged_in() ) {
				throw new Exception( __( 'Please log in.', 'learnpress' ) );
			}

			$query  = self::get_query( $args );
			$screen = (string) ( $args['noti_screen'] ?? '' );

			// Course filter: administrators, on their wp-admin and Course Builder screens.
			if ( self::PROFILE_SCREEN !== $screen && current_user_can( UserModel::ROLE_ADMINISTRATOR ) ) {
				// The course field sends a course ID once a suggestion is picked, otherwise the typed text.
				// Digits only = exact course ID, anything else = course name (LIKE).
				$course                 = trim( sanitize_text_field( (string) ( $args['noti_course'] ?? '' ) ) );
				$is_digits              = ctype_digit( $course );
				$query['course_id']     = $is_digits ? (int) $course : 0;
				$query['course_search'] = $is_digits ? '' : $course;
			}

			if ( self::PROFILE_SCREEN === $screen ) {
				$url = (string) LP_Profile::instance( get_current_user_id() )->get_tab_link( 'notifications' );
			} elseif ( self::CB_SLUG === $screen ) {
				$url = CourseBuilder::get_tab_link( self::CB_SLUG );
			} else {
				$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
			}

			$response->content = self::html_list( $query, $url );
		} catch ( Throwable $e ) {
			// LoadContentViaAjax shows `message` (not `content`) when status is error.
			$response->status  = 'error';
			$response->message = $e->getMessage();
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}

	/**
	 * Sanitized filter of a request.
	 *
	 * @param array<string, mixed> $args noti_type, noti_status, noti_per_page, paged.
	 *
	 * @return array{type:string, status:string, per_page:int, paged:int}
	 */
	public static function get_query( array $args ): array {
		$status = (string) ( $args['noti_status'] ?? '' );
		$per    = (int) ( $args['noti_per_page'] ?? 0 );
		$type   = (string) ( $args['noti_type'] ?? '' );

		return array(
			'type'     => array_key_exists( $type, NotificationService::get_types() ) ? $type : '',
			'status'   => in_array( $status, array( 'unread', 'read' ), true ) ? $status : '',
			'per_page' => in_array( $per, self::PER_PAGE_OPTIONS, true ) ? $per : self::PER_PAGE,
			'paged'    => max( 1, (int) ( $args['paged'] ?? 1 ) ),
		);
	}

	/**
	 * Filter form plus the current user's table, or the empty message.
	 *
	 * @param array  $query From get_query(), plus course_id on the admin screen.
	 * @param string $url   Screen URL.
	 *
	 * @return string
	 * @throws Exception
	 */
	public static function html_list( array $query, string $url ): string {
		$data = NotificationService::instance()->get_page( get_current_user_id(), $query );

		return self::html_filter( $query, $url )
			. ( $data['items']
				? self::html_table( $data['items'], $query, $data['total'], $url )
				: Template::print_message( __( 'No notifications found.', 'learnpress' ), 'info', false ) );
	}

	/**
	 * Course filter, admin screen only.
	 *
	 * @param int    $course_id Course ID typed or picked, 0 for none.
	 * @param string $text      Typed course name, when no ID.
	 *
	 * @return string
	 */
	public static function html_course_field( int $course_id, string $text = '' ): string {
		return sprintf(
			'<div class="filter-field"><label for="noti_course_text">%1$s</label>%2$s</div>',
			esc_html__( 'Course', 'learnpress' ),
			AdminInputSearchCourseSuggest::instance()->layout(
				array(
					'id'   => 'noti_course_text',
					// No name: the JS sends the typed text as `noti_course` (digits = ID, text = name).
					'text' => $course_id ? (string) $course_id : $text,
				)
			)
		);
	}

	/**
	 * Filter form, built with the shared LearnPress filter helper. Submitted by user-notifications-manager.js.
	 *
	 * @param array  $query Sanitized query; with course_id the course filter is shown.
	 * @param string $url   Notifications screen URL.
	 *
	 * @return string
	 */
	public static function html_filter( array $query, string $url ): string {
		$field = static function ( string $name, string $label, string $input ): string {
			return sprintf(
				'<div class="filter-field"><label for="%1$s">%2$s</label>%3$s</div>',
				esc_attr( $name ),
				esc_html( $label ),
				$input
			);
		};

		$select = static function ( string $name, string $label, array $options, string $value ) use ( $field ): string {
			$html = '';
			foreach ( $options as $key => $text ) {
				$html .= sprintf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( (string) $key ),
					(string) $key === $value ? ' selected' : '',
					esc_html( (string) $text )
				);
			}

			return $field( $name, $label, sprintf( '<select id="%1$s" name="%1$s">%2$s</select>', esc_attr( $name ), $html ) );
		};

		$fields = ( isset( $query['course_id'] ) ? self::html_course_field( $query['course_id'], (string) ( $query['course_search'] ?? '' ) ) : '' )
			. $select(
				'noti_type',
				__( 'Type', 'learnpress' ),
				array( '' => __( 'All Types', 'learnpress' ) ) + NotificationService::get_types(),
				$query['type']
			)
			. $select(
				'noti_status',
				__( 'Status', 'learnpress' ),
				array(
					''       => __( 'All Status', 'learnpress' ),
					'unread' => __( 'Unread', 'learnpress' ),
					'read'   => __( 'Read', 'learnpress' ),
				),
				$query['status']
			)
			. $select(
				'noti_per_page',
				__( 'Per Page', 'learnpress' ),
				array_combine( self::PER_PAGE_OPTIONS, self::PER_PAGE_OPTIONS ),
				(string) $query['per_page']
			);

		return AdminTemplate::html_form_filter(
			array(
				'form_classes' => 'lp-profile-notifications__filter',
				'fields'       => $fields,
				'btn_actions'  => sprintf(
					'<button type="submit" class="lp-button lp-profile-notifications__submit">%1$s</button>
						<button class="lp-button lp-btn-reset" href="%2$s">%3$s</button>',
					esc_html__( 'Filter', 'learnpress' ),
					esc_url( $url ),
					esc_html__( 'Reset', 'learnpress' )
				),
			)
		);
	}

	/**
	 * Result count, bulk buttons, table and numbered pagination.
	 *
	 * @param NotificationUserModel[] $items Rows of the page.
	 * @param array                   $query Sanitized query.
	 * @param int                     $total Total matching rows.
	 * @param string                  $url   Notifications tab URL.
	 *
	 * @return string
	 */
	public static function html_table( array $items, array $query, int $total, string $url ): string {
		$from = ( $query['paged'] - 1 ) * $query['per_page'] + 1;
		$to   = $from + count( $items ) - 1;

		$rows = '';
		foreach ( $items as $item ) {
			$rows .= self::html_row( $item );
		}

		return Template::combine_components(
			array(
				'count'      => sprintf(
					'<p class="lp-profile-notifications__count">%s</p>',
					wp_kses_post(
						sprintf(
							// translators: 1: range of rows shown, 2: total rows.
							__( 'Showing %1$s of %2$s notifications', 'learnpress' ),
							'<strong>' . $from . '-' . $to . '</strong>',
							'<strong>' . $total . '</strong>'
						)
					)
				),
				'bulk'       => sprintf(
					'<div class="lp-profile-notifications__bulk" hidden>
						<button type="button" class="lp-profile-notifications__bulk-read">%1$s</button>
						<button type="button" class="lp-profile-notifications__bulk-delete">%2$s</button>
					</div>',
					esc_html__( 'Mark as read', 'learnpress' ),
					esc_html__( 'Delete', 'learnpress' )
				),
				'table'      => TableListTemplate::instance()->html_table(
					array(
						'class_table' => 'lp-profile-notifications__table',
						'header'      => array(
							array(
								'class'      => 'lp-col-check',
								'title'      => sprintf(
									'<input type="checkbox" class="lp-profile-notifications__check-all" aria-label="%s">',
									esc_attr__( 'Select all', 'learnpress' )
								),
							),
							array( 'title' => esc_html__( 'Notifications', 'learnpress' ) ),
							array( 'title' => esc_html__( 'Type', 'learnpress' ) ),
							array( 'title' => esc_html__( 'Status', 'learnpress' ) ),
							array( 'title' => esc_html__( 'Date', 'learnpress' ) ),
							array( 'title' => esc_html__( 'Actions', 'learnpress' ) ),
						),
						'body'        => array( 'rows_html' => $rows ),
					)
				),
				'pagination' => Template::instance()->html_pagination(
					array(
						'total_pages' => (int) ceil( $total / $query['per_page'] ),
						'paged'       => $query['paged'],
						'base'        => add_query_arg( 'paged', '%#%', $url ),
						'format'      => '',
					)
				),
			)
		);
	}

	/**
	 * One row. The `lp-notification-item*` classes are what notifications.js acts on.
	 *
	 * @param NotificationUserModel $item Inbox row.
	 *
	 * @return string
	 */
	public static function html_row( NotificationUserModel $item ): string {
		if ( ! $item->message ) {
			return '';
		}

		$content = NotificationTemplate::get_item_content( $item->message, $item->user_id );

		$title     = $content['title']; // Safe HTML, like description and label.
		$url       = $content['url'];
		$timestamp = $item->get_created_timestamp();

		$view = '' !== $url
			? sprintf(
				'<a class="lp-notification-item__main lp-button" href="%1$s" title="%2$s" aria-label="%2$s"><span class="lp-icon-eye" aria-hidden="true"></span></a>',
				esc_url( $url, array( 'http', 'https' ) ),
				esc_attr__( 'View', 'learnpress' )
			)
			: '';

		return Template::combine_components(
			array(
				'tr'      => sprintf(
					'<tr class="lp-notification-item%1$s" data-recipient-id="%2$d" data-notification-id="%3$d">',
					$item->is_unread() ? ' lp-notification-item--unread' : '',
					$item->get_id(),
					$item->notification_id
				),
				'check'   => sprintf(
					'<td class="lp-col-check">
						<input type="checkbox" class="lp-profile-notifications__check" aria-label="%s">
					</td>',
					esc_attr( $title )
				),
				'info'    => sprintf(
					'<td class="lp-col-info">
						<div class="lp-notification-item__title">%1$s</div>
						<div class="lp-notification-item__desc">%2$s</div>
					</td>',
					$title,
					$content['description']
				),
				'type'    => sprintf(
					'<td><span class="lp-profile-notifications__type">%s</span></td>',
					$content['label']
				),
				'status'  => sprintf(
					'<td><span class="lp-profile-notifications__status is-unread">%1$s</span><span class="lp-profile-notifications__status is-read">%2$s</span></td>',
					esc_html__( 'Unread', 'learnpress' ),
					esc_html__( 'Read', 'learnpress' )
				),
				'date'    => sprintf(
					'<td class="lp-col-date">%1$s<br>%2$s</td>',
					$timestamp
						// translators: %s: human-readable time difference.
						? esc_html( sprintf( __( '%s ago', 'learnpress' ), human_time_diff( $timestamp, time() ) ) )
						: '',
					$timestamp
						? esc_html( ( new LPDateTime( $item->created_at ) )->format( LPDateTime::FORMAT_I18N_DATE_TIME, 'gmt_to_local' ) )
						: ''
				),
				'actions' => '<td><div class="lp-profile-notifications__actions">'
					. $view
					. NotificationTemplate::html_action_button( 'mark-read', 'lp-icon-check', __( 'Mark as read', 'learnpress' ) )
					. NotificationTemplate::html_action_button( 'mark-unread', 'lp-icon-envelope-o', __( 'Mark as unread', 'learnpress' ) )
					. NotificationTemplate::html_action_button( 'delete', 'lp-icon-trash-o', __( 'Delete', 'learnpress' ) )
					. '</div></td>',
				'tr_end'  => '</tr>',
			)
		);
	}
}
