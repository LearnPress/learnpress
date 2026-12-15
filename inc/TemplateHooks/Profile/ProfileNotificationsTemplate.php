<?php
/**
 * Private notifications tab in the LearnPress profile.
 *
 * The tab is registered in config/profile-tabs.php and filtered out here
 * whenever the viewer is not the profile owner — notifications are private
 * even when the rest of the profile is public.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\TemplateHooks\Profile;

use Exception;
use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\TemplateHooks\Admin\Notifications\AdminNotificationsTemplate;
use LearnPress\TemplateHooks\Notification\NotificationTemplate;
use LearnPress\TemplateHooks\TemplateAJAX;
use LP_Profile;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

class ProfileNotificationsTemplate {
	use Singleton;

	const TABLE_METHOD = 'html_table_notifications';

	public function init(): void {
		add_filter( 'learn-press/get-profile-tabs', array( $this, 'display_profile_tab' ), 10, 3 );
	}

	/**
	 * Notifications are private even when the rest of a user's profile is public.
	 */
	public function display_profile_tab( array $tabs, $user_of_profile, $user_current ): array {
		if ( ! self::can_view_profile_notifications( $user_of_profile, $user_current ) ) {
			unset( $tabs['notifications'] );
		}

		return $tabs;
	}

	/**
	 * Only the profile owner sees their own notifications.
	 *
	 * @param mixed $owner  Profile owner (LP user object).
	 * @param mixed $viewer Current viewer (LP user object).
	 */
	public static function can_view_profile_notifications( $owner, $viewer ): bool {
		return is_object( $owner ) && method_exists( $owner, 'get_id' )
			&& is_object( $viewer ) && method_exists( $viewer, 'get_id' )
			&& (int) $viewer->get_id() > 0
			&& (int) $owner->get_id() === (int) $viewer->get_id();
	}

	/**
	 * Owner-only tab content: title + shell. The filter and table are personal data,
	 * so they are fetched by AJAX and never printed into a cacheable page.
	 *
	 * @return string
	 * @throws Exception
	 */
	public static function tab_content(): string {
		$profile = LP_Profile::instance();
		if ( ! self::can_view_profile_notifications( $profile->get_user(), $profile->get_user_current() ) ) {
			return '';
		}

		NotificationTemplate::enqueue_assets();
		wp_enqueue_script( 'lp-profile-notifications' );

		return AdminNotificationsTemplate::html_shell(
			sprintf( '<h2 class="lp-profile-notifications__title">%s</h2>', esc_html__( 'Notifications', 'learnpress' ) ),
			array(),
			self::class,
			self::TABLE_METHOD
		);
	}

	/**
	 * AJAX callback: filter form, result count, table and pagination of the current user.
	 *
	 * @param array<string, mixed> $args noti_type, noti_search, noti_status, noti_per_page, paged.
	 *
	 * @return stdClass { content, status?, message? }
	 */
	public static function html_table_notifications( array $args ): stdClass {
		$response = new stdClass();

		try {
			if ( ! is_user_logged_in() ) {
				throw new Exception( __( 'Please log in.', 'learnpress' ) );
			}

			$response->content = AdminNotificationsTemplate::html_list(
				AdminNotificationsTemplate::get_query( $args ),
				(string) LP_Profile::instance( get_current_user_id() )->get_tab_link( 'notifications' )
			);
		} catch ( Throwable $e ) {
			// LoadContentViaAjax shows `message` (not `content`) when status is error.
			$response->status  = 'error';
			$response->message = $e->getMessage();
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}
}
