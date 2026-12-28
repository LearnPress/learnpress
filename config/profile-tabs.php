<?php
/**
 * Profile tabs
 *
 * @since 4.2.6.4
 * @version 1.0.1
 */

use LearnPress\TemplateHooks\Profile\ProfileOrdersTemplate;
use LearnPress\TemplateHooks\Profile\ProfileOrderTemplate;
use LearnPress\TemplateHooks\Profile\ProfileQuizzesTemplate;
use LearnPress\TemplateHooks\Profile\ProfileStudentEnrolledTemplate;
use LearnPress\TemplateHooks\Profile\ProfileMiniAppTemplate;
use LearnPress\TemplateHooks\Profile\ProfileNotesTemplate;
use LearnPress\TemplateHooks\Profile\ProfileNotificationsTemplate;

$settings         = LP_Settings::instance();
$default_settings = array(
	'courses'           => array(
		'title'    => esc_html__( 'Courses', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.courses', 'courses' ),
		'callback' => array( LP_Template_Profile::class, 'tab_courses' ),
		'priority' => 1,
		'icon'     => '<i class="lp-icon-book-open"></i>',
	),
	'my-courses'        => array(
		'title'    => esc_html__( 'My Courses', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.my-courses', 'my-courses' ),
		'callback' => array( LP_Template_Profile::class, 'tab_my_courses' ),
		'priority' => 1,
		'icon'     => '<i class="lp-icon-my-courses"></i>',
	),
	'quizzes'           => array(
		'title'    => esc_html__( 'Quizzes', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.quizzes', 'quizzes' ),
		'callback' => [ ProfileQuizzesTemplate::class, 'tab_content' ],
		'priority' => 20,
		'icon'     => '<i class="lp-icon-puzzle-piece"></i>',
	),
	'orders'            => array(
		'title'    => esc_html__( 'Orders', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.orders', 'orders' ),
		'callback' => [ ProfileOrdersTemplate::class, 'tab_content' ],
		'priority' => 25,
		'icon'     => '<i class="lp-icon-shopping-cart"></i>',
	),
	'notes'             => array(
		'title'    => esc_html__( 'Notes', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.notes', 'notes' ),
		'callback' => [ ProfileNotesTemplate::class, 'tab_content' ],
		'priority' => 26,
		'icon'     => '<i class="lp-icon-edit-square"></i>',
	),
	'notifications'     => array(
		'title'    => esc_html__( 'Notifications', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.notifications', 'notifications' ),
		'callback' => [ ProfileNotificationsTemplate::class, 'tab_content' ],
		'priority' => 27,
		'icon'     => '<i class="lp-icon-bell-o"></i>',
	),
	ProfileMiniAppTemplate::TAB => array(
		'title'    => esc_html__( 'Mini Apps', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.mini-apps', 'mini-apps' ),
		'callback' => [ ProfileMiniAppTemplate::class, 'tab_content' ],
		'priority' => 28,
		'icon'     => '<i class="lp-icon-th-large"></i>',
	),
	'order-details'     => array(
		'title'    => esc_html__( 'Order details', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.order-details', 'order-details' ),
		'hidden'   => true,
		'callback' => [ ProfileOrderTemplate::class, 'content' ],
		'priority' => 30,
	),
	'enrolled-students' => array(
		'title'    => __( 'Students', 'learnpress' ),
		'slug'     => 'enrolled-students',
		'callback' => [ ProfileStudentEnrolledTemplate::class, 'tab_content' ],
		'priority' => 35,
		'icon'     => '<i class="lp-icon-user-secret"></i>',
	),
	'settings'          => array(
		'title'    => esc_html__( 'Settings', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.settings', 'settings' ),
		'callback' => false,
		'sections' => array(
			'basic-information' => array(
				'title'    => esc_html__( 'General', 'learnpress' ),
				'slug'     => $settings->get( 'profile_endpoints.settings-basic-information', 'basic-information' ),
				'callback' => false,
				'priority' => 10,
				'icon'     => '<i class="lp-icon-home"></i>',
			),
			'avatar'            => array(
				'title'    => esc_html__( 'Avatar', 'learnpress' ),
				'callback' => [ LP_Template_Profile::class, 'tab_avatar' ],
				'slug'     => $settings->get( 'profile_endpoints.settings-avatar', 'avatar' ),
				'priority' => 20,
				'icon'     => '<i class="lp-icon-user-circle"></i>',
			),
			'cover-image'       => array(
				'title'    => esc_html__( 'Cover Image', 'learnpress' ),
				'callback' => array( LP_Template_Profile::class, 'tab_cover_image' ),
				'slug'     => $settings->get( 'profile_endpoints.settings-cover-image', 'cover-image' ),
				'priority' => 21,
				'icon'     => '<i class="lp-icon-file-picture"></i>',
			),
			'change-password'   => array(
				'title'    => esc_html__( 'Password', 'learnpress' ),
				'slug'     => $settings->get( 'profile_endpoints.settings-change-password', 'change-password' ),
				'callback' => false,
				'priority' => 30,
				'icon'     => '<i class="lp-icon-key"></i>',
			),
		),
		'priority' => 90,
		'icon'     => '<i class="lp-icon-cog"></i>',
	),
	'logout'            => array(
		'title'    => esc_html__( 'Logout', 'learnpress' ),
		'slug'     => learn_press_profile_logout_slug(),
		'icon'     => '<i class="lp-icon-sign-out"></i>',
		'priority' => 100,
	),
);

if ( 'yes' === LP_Profile::get_option_publish_profile() ) {
	$default_settings['settings']['sections']['privacy'] = array(
		'title'    => esc_html__( 'Privacy', 'learnpress' ),
		'slug'     => $settings->get( 'profile_endpoints.settings-privacy', 'privacy' ),
		'priority' => 40,
		'callback' => false,
		'icon'     => '<i class="lp-icon-user-secret"></i>',
	);
}

return apply_filters( 'learn-press/profile-tabs', $default_settings );
