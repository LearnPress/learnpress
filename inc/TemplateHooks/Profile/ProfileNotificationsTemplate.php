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
use LearnPress\TemplateHooks\Notification\UserNotificationsTemplate;
use LP_Profile;

defined( 'ABSPATH' ) || exit;

class ProfileNotificationsTemplate {
	use Singleton;

	public function init(): void {
		add_filter(
			'learn-press/get-profile-tabs',
			array( $this, 'display_profile_tab' ),
			10,
			3
		);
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
	 * Owner-only tab content: the shared notifications list, without a heading.
	 *
	 * @return string
	 * @throws Exception
	 */
	public static function tab_content(): string {
		$profile = LP_Profile::instance();
		if ( ! self::can_view_profile_notifications( $profile->get_user(), $profile->get_user_current() ) ) {
			return '';
		}

		return UserNotificationsTemplate::instance()->html_content( UserNotificationsTemplate::PROFILE_SCREEN );
	}
}
