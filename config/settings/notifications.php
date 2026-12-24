<?php
/**
 * Fields of LearnPress > Settings > Notifications.
 *
 * `title` starts a group (`desc` is the hint on its right). Switches are `checkbox` (yes/no).
 * Fields with `addon` are declared here, their features live in the Announcement add-on.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

defined( 'ABSPATH' ) || exit;

// Temporarily disabled: $addon and the "Pro add-on" group below.
/*$addon = array(
	'label' => esc_html__( 'Announcement Add-on', 'learnpress' ),
	'url'   => 'https://thimpress.com/product/announcement-add-on-for-learnpress/',
);*/

$noti_bell_menu_guide = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme()
	? sprintf(
		__( 'Or add it manually in <a href="%s" target="_blank" rel="noopener noreferrer">Appearance &rarr; Editor</a> by inserting the <strong>LearnPress Notifications</strong> block into your Navigation block.', 'learnpress' ),
		esc_url( admin_url( 'site-editor.php' ) )
	)
	: sprintf(
		__( 'Or add it manually in <a href="%s" target="_blank" rel="noopener noreferrer">Appearance &rarr; Menus</a> from the <strong>LearnPress Notifications</strong> box.', 'learnpress' ),
		esc_url( admin_url( 'nav-menus.php' ) )
	);

return apply_filters(
	'learn-press/notification/settings-fields',
	array(
		array(
			'title' => esc_html__( 'Frontend Display & Navigation', 'learnpress' ),
			'type'  => 'title',
			'desc'  => esc_html__( 'Configure notification bell placement and sound', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Header Navigation Menu Bell', 'learnpress' ),
			'id'      => 'noti_bell_menu',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => sprintf(
				'%s<br/>%s',
				esc_html__( 'Automatically append notification bell and unread badge to your primary frontend navigation menu for logged-in students.', 'learnpress' ),
				$noti_bell_menu_guide
			),
		),
		array(
			'title'   => esc_html__( 'Course Player Top-bar Bell', 'learnpress' ),
			'id'      => 'noti_bell_course_player',
			'default' => 'no',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Show a compact notification bell inside the course learning interface (focus mode) header.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Notification Sound', 'learnpress' ),
			'id'      => 'noti_sound',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Play a bell sound when a new notification arrives. Browsers allow sound only after the user has clicked or pressed a key on the page.', 'learnpress' ),
		),
		array(
			'title' => esc_html__( 'Student Notifications (Learners)', 'learnpress' ),
			'type'  => 'title',
			'desc'  => esc_html__( 'In-app alerts received by learners for course activities', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Course Enrollment Confirmation', 'learnpress' ),
			'id'      => 'noti_student_course_enrolled',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Notify students immediately when their enrollment in a course is approved or completed.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Course Completion Congratulation', 'learnpress' ),
			'id'      => 'noti_student_course_finished',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Celebrate student milestone with an in-app alert upon finishing all course items.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Quiz Submission & Feedback', 'learnpress' ),
			'id'      => 'noti_student_quiz_finished',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Send instant feedback notification after student finishes a quiz with grade summary.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Discussion & Q&A Replies', 'learnpress' ),
			'id'      => 'noti_student_comment_reply',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Alert learners whenever an instructor or peer replies to their lesson questions.', 'learnpress' ),
		),
		array(
			'title' => esc_html__( 'Instructor & Administrator Notifications', 'learnpress' ),
			'type'  => 'title',
			'desc'  => esc_html__( 'Keep instructors and admins updated on student progress and orders', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'New Student Enrolled (Instructor & Administrator)', 'learnpress' ),
			'id'      => 'noti_instructor_course_enrolled',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Notify instructors and administrators whenever a new student enrolls in a course.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Student Completed Course (Instructor & Administrator)', 'learnpress' ),
			'id'      => 'noti_instructor_course_finished',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Notify instructors and administrators when a learner finishes all lessons and quizzes in a course.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Student Submitted Quiz (Instructor & Administrator)', 'learnpress' ),
			'id'      => 'noti_instructor_quiz_finished',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Notify instructors and administrators when a student submits an evaluation quiz for grading.', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'New Completed Orders (Administrator)', 'learnpress' ),
			'id'      => 'noti_admin_order_completed',
			'default' => 'yes',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Notify administrators in real-time when an order is completed or paid.', 'learnpress' ),
		),
		/*array(
			'title' => esc_html__( 'Advanced & Broadcast Notifications', 'learnpress' ),
			'type'  => 'title',
			'badge' => esc_html__( 'Pro add-on', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Course Announcements Broadcast', 'learnpress' ),
			'id'      => 'noti_pro_announcement',
			'default' => 'no',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Enable instructors to broadcast urgent announcements and course updates to all enrolled students at once.', 'learnpress' ),
			'addon'   => $addon,
		),
		array(
			'title'   => esc_html__( 'Browser & Desktop Web Push Notifications', 'learnpress' ),
			'id'      => 'noti_pro_web_push',
			'default' => 'no',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Deliver real-time push toast alerts directly to learners\' operating system desktops, even when browser tab is closed.', 'learnpress' ),
			'addon'   => $addon,
		),
		array(
			'title'   => esc_html__( 'Drip Content Schedule Alerts', 'learnpress' ),
			'id'      => 'noti_pro_content_drip',
			'default' => 'no',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Automatically ping students when scheduled lessons and assignments become unlocked.', 'learnpress' ),
			'addon'   => $addon,
		),
		array(
			'title'   => esc_html__( 'Inactivity Study Reminders', 'learnpress' ),
			'id'      => 'noti_pro_inactivity',
			'default' => 'no',
			'type'    => 'checkbox',
			'desc'    => esc_html__( 'Smart motivational reminders sent to learners who have not logged in or studied for 7+ days.', 'learnpress' ),
			'addon'   => $addon,
		),*/
		array(
			'title' => esc_html__( 'Data Retention & Cleanup', 'learnpress' ),
			'type'  => 'title',
			'desc'  => esc_html__( 'Manage notification storage and automated cleanup', 'learnpress' ),
		),
		array(
			'title'   => esc_html__( 'Auto-delete Expired Notifications (requires WP-Cron)', 'learnpress' ),
			'id'      => 'noti_retention_days',
			'default' => '90',
			'type'    => 'select',
			'options' => array(
				'30'    => esc_html__( 'Older than 30 days', 'learnpress' ),
				'60'    => esc_html__( 'Older than 60 days', 'learnpress' ),
				'90'    => esc_html__( 'Older than 90 days (Recommended)', 'learnpress' ),
				'180'   => esc_html__( 'Older than 180 days', 'learnpress' ),
				'365'   => esc_html__( 'Older than 365 days', 'learnpress' ),
				'never' => esc_html__( 'Never', 'learnpress' ),
			),
			'desc'    => esc_html__( 'Automatically delete notifications older than the selected timeframe via daily background schedule.', 'learnpress' ),
		),
	)
);
