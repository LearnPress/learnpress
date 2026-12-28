<?php

namespace LearnPress\TemplateHooks\Profile;

use LearnPress\Helpers\Singleton;
use LearnPress\TemplateHooks\Admin\MiniApp\AdminMiniAppPublishedTemplate;
use LP_Profile;

defined( 'ABSPATH' ) || exit;

/**
 * Mini Apps tab of the profile: apps published to the user, only in their own profile.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class ProfileMiniAppTemplate {
	use Singleton;

	const TAB = 'mini-apps';

	public function init(): void {
		add_filter( 'learn-press/get-profile-tabs', array( $this, 'display_profile_tab' ), 10, 2 );
	}

	/**
	 * Hide the tab in the profile of another user, and when the user has no app.
	 *
	 * @param array $tabs
	 * @param mixed $user_of_profile LP_User
	 *
	 * @return array
	 */
	public function display_profile_tab( array $tabs, $user_of_profile ): array {
		if ( ! self::is_owner( $user_of_profile ) || ! AdminMiniAppPublishedTemplate::has_apps() ) {
			unset( $tabs[ self::TAB ] );
		}

		return $tabs;
	}

	/**
	 * @return string
	 */
	public static function tab_content(): string {
		return self::is_owner( LP_Profile::instance()->get_user() )
			? AdminMiniAppPublishedTemplate::html_viewer( AdminMiniAppPublishedTemplate::PLACE_PROFILE )
			: '';
	}

	/**
	 * @param mixed $user LP_User
	 *
	 * @return bool
	 */
	private static function is_owner( $user ): bool {
		return is_object( $user ) && $user->get_id() > 0 && (int) $user->get_id() === get_current_user_id();
	}
}
