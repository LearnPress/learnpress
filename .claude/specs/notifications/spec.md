# notifications

> In-app notification center for LearnPress: a bell with an unread badge and dropdown, plus a private Profile tab, backed by two new tables and a Service API that core events and add-ons can use.

**Branch:** `noti`
**Created:** 2026-12-02

## Goal
A logged-in user sees an unread badge on a bell icon, opens a dropdown or the Profile "Notifications" tab to read their notifications, marks them read (one or all) and archives them. Developers and add-ons (Announcements, Mobile App) create notifications through one Service API. The `payload` JSON stores only the IDs each `type` needs; title, description, image and link are built from them at display time, for both the web UI and apps.

## Data model
Names checked against add-ons: `learnpress-announcements` already uses `learnpress_notifications` and `learnpress_notifications_receivers`, and `learnpress-mobile-app` uses `learnpress_push_notifications_devices`. The new names do not collide.

### `{prefix}learnpress_notification_messages` — content (one row per notification)
```sql
CREATE TABLE IF NOT EXISTS {prefix}learnpress_notification_messages (
  notification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type            varchar(100) NOT NULL DEFAULT '',       -- order_completed, course_enrolled, user_logged_in...
  payload         longtext     NOT NULL COMMENT 'JSON: only the IDs the type needs, see payload contract.',
  event_key       varchar(191) NULL DEFAULT NULL,         -- dedupe key, unique when set
  created_at      datetime     NOT NULL,                  -- UTC
  PRIMARY KEY (notification_id),
  UNIQUE KEY event_key (event_key),
  KEY type (type),
  KEY created_at (created_at)
) $collate;
```

### `{prefix}learnpress_notification_users` — recipients (one row per user per notification)
```sql
CREATE TABLE IF NOT EXISTS {prefix}learnpress_notification_users (
  id              bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  notification_id bigint(20) unsigned NOT NULL,
  user_id         bigint(20) unsigned NOT NULL,
  read_at         datetime NULL DEFAULT NULL,             -- NULL = unread
  archived_at     datetime NULL DEFAULT NULL,             -- NULL = in inbox
  created_at      datetime NOT NULL,                      -- UTC
  PRIMARY KEY (id),
  UNIQUE KEY user_notification (user_id, notification_id), -- one row per user per message; repeated events get a new message via a time suffix in event_key (2026-12-17)
  KEY user_inbox_list (user_id, archived_at, id),         -- inbox feed & cursor pagination without filesort
  KEY user_unread_count (user_id, archived_at, read_at),  -- covering index for unread badge count
  KEY notification_id (notification_id),
  KEY archived_at (archived_at)                           -- daily retention cleanup without full scan
) $collate;
```

### `payload` contract (changed 2026-12-14)
`payload` stores only the data needed to rebuild the notification. No `version`, `title`, `description`, `image`, `action` or `data` keys.

| `type` | `payload` |
|---|---|
| `course_enrolled` | `{ "user_id": 12, "course_id": 345 }`, plus `"is_manual": true` when an admin added the course |
| `course_finished` | `{ "user_id": 12, "course_id": 345 }` |
| `order_completed` | `{ "user_id": 12, "order_id": 678 }` |

`user_id` is the actor (student or buyer; `0` for a guest order), not the recipient. Recipients stay in `learnpress_notification_users`.

### Display rules (built at render time)
| `type` | Image | Title | Description | Link |
|---|---|---|---|---|
| `course_enrolled` | avatar of `user_id` | New Student Enrolled | {student} has enrolled in your course: {course} | course permalink |
| `course_enrolled` (`is_manual`, recipient is the student) | avatar of `user_id` | Course Enrolled | You have been enrolled in course: {course} | course permalink |
| `course_finished` | avatar of `user_id` | Student Completed Course | {student} has completed your course: {course} | course permalink |
| `order_completed` (recipient is a user of the order) | avatar of `user_id` | Your order {number} has been completed. | (empty) | `get_view_order_url( recipient )` |
| `order_completed` (anyone else, e.g. admin) | avatar of `user_id` | Order {number} has been completed. | (empty) | order edit screen |

- Titles and descriptions are fixed, translatable strings, so they follow the locale of the request that renders them.
- `NotificationTemplate::get_item_content()` turns `type` + `payload` into `title`, `description`, `label`, `image`, `url`, one method per type group: `html_item_type_course_action()` (enrolled, finished), `html_item_type_order()` (orders). The dropdown and the Profile table share it; output is escaped, URLs allow only `http`/`https`.
- A missing user, course or order never breaks the list: default image, fallback name (`#ID`), no link when the target is gone.
- One page of rows loads its users and posts in one batch (no query per row).
- Types created by add-ons through the Service API provide their own display through the filter `learn-press/notification/render`; an unrendered row shows its type name with no link, so it can still be removed.

### Profile search and filters (changed 2026-12-15)
Titles are not stored, so search works on the **course name**, resolved from the stored IDs inside the query (before pagination):
- `course_enrolled` / `course_finished`: `payload.course_id` → course `post_title`.
- `order_completed`: `payload.order_id` → course names of the order (`learnpress_order_items`).
- Search: rows with a course name containing the term. Add-on types without these IDs are listed normally but never match.
- Order is always newest first (no sort control).
- Type filter: options from `NotificationService::get_types()` (`key => label`, filter `learn-press/notification/types`), also used as item labels.

## Requirements
### Database
- [ ] Add both tables to `config/table/tables-v5.php`; add `tb_lp_notification_messages` and `tb_lp_notification_users` to `DataBase`
- [ ] Create the tables in `LP_Install::__construct()` the same way as `tb_lp_question_answer_config` (run the `tables-v5` query); confirm fresh activation and upgrade both create them before building on top

### Data layer
- [ ] `NotificationMessageDB` / `NotificationUserDB` + `NotificationMessageFilter` / `NotificationUserFilter` (all SQL via `$wpdb->prepare()`), following the `NoteDB` / `NoteFilter` pattern
- [ ] `NotificationMessageModel` / `NotificationUserModel` with no raw `$wpdb`
- [ ] `NotificationService`:
  - `create( string $type, array $payload, array $user_ids, array $args = [] )` — sanitize the payload data tree (IDs for core types), dedupe by `event_key` (if `event_key` already exists in `learnpress_notification_messages`, reuse its `notification_id` and `INSERT IGNORE` any new `$user_ids` into `learnpress_notification_users` for idempotent batch retries), insert recipients in batches, fire `learn-press/notification/created`
  - `get_list( int $user_id, array $args = [] )` (cursor pagination via `before_id` — `WHERE id < %d ORDER BY id DESC LIMIT %d`, default `limit = 20`, so new arrivals or archiving items never duplicate or skip rows; optional `paged` fallback if needed), `count_unread( int $user_id )`
  - `mark_read( int $user_id, int $id )`, `mark_unread( int $user_id, int $id )`, `mark_all_read( int $user_id )`, `delete( int $user_id, int $id )` — `$id` is the recipient row ID (a user may hold several rows of one message); every action is scoped to `$user_id`

### Core events (each can be turned off with a filter)
> Recipients changed 2026-12-22: see "Settings tab" > Events.

- [ ] `learnpress/user/course-enrolled` → `course_enrolled` to the course author/instructor; payload `{ user_id, course_id }`; scope `event_key` to the order: `course_enrolled:{order_id}:{course_id}:{user_id}` (`course_enrolled:{user_item_id}` when the hook has no order ID), so an order set to completed again (LearnPress recreates the user_item) notifies nothing new and a repurchase with a new order notifies again, even with "keep progress" (decided 2026-12-16)
- [ ] Enrolled by an admin (assign tool or manual order: user_item `extra_data.type` = `add_via_manual`) → `course_enrolled` goes only to the student, not the author; `order_completed` of a manual order skips the administrators (decided 2026-12-17); the mark is removed when the user enrolls or pays by themself, then the author is notified
- [ ] `learn-press/user-course-finished` → `course_finished` to the course author/instructor; payload `{ user_id, course_id }`; scope `event_key` to `course_finished:{user_item_id}:{ref_id}` so finishing again after a "keep progress" repurchase (same user_item, new order in `ref_id`) notifies again (decided 2026-12-16) and safely resolve `user_item_id` across both core call sites (`UserCourseModel` passes `int $user_item_id`, `LP_Abstract_User` passes `$return`)
- [ ] `learn-press/order/status-completed` → one `order_completed` message per order (`event_key`: `order_completed:{order_id}:{time()}`; payload `{ user_id: first buyer or 0, order_id }`) for all valid users from `$order->get_users()` (skip guest/invalid `user_id <= 0`) and the administrators (filter `learn-press/notification/admin-ids`, 2nd argument: type, also for paid guest orders), **only for paid orders (`(float) $order->get_total() > 0`)** — enrolling in a free course (`total == 0`) must **not** create any order notification, only `course_enrolled`. Each change to completed creates a new message (time suffix in `event_key`), so completed → processing → completed notifies twice (decided 2026-12-17; `notify_again` removed). Wording and link are per recipient at render time

### Template — `inc/TemplateHooks/Notification/NotificationTemplate.php`
- [ ] `html_icon_notification()` — bell using LP icon font `lp-icon-bell-o` (exists in `_lp-icon-font.scss`, so no new SVG) + unread badge (`99+` cap); avoid duplicate fixed `id_url` values so multiple bells can coexist on the same page
- [ ] `html_list_notifications( array $args ): stdClass` — `TemplateAJAX` callback; current user's rows from `learnpress_notification_users` (not archived), newest 20 only (no load-more, the View All page has the rest); renders each item through the display rules above with read/unread state, item actions
- [ ] Dropdown layout (header: title + "Mark all as read"; list; footer link to the Profile tab) and empty, loading and error states
- [ ] Register callbacks via `lp/rest/ajax/allow_callback`
- [ ] Profile tab `notifications` in `config/profile-tabs.php` + endpoint slug setting `profile_endpoints[notifications]` in `config/settings/permalink.php`, visible only to the profile owner (never public)

### AJAX actions
- [ ] `NotificationAjax` (extends `AbstractAjax`, nonce + logged-in check): `notification_count`, `notification_mark_read`, `notification_mark_all_read`, `notification_archive`
- [ ] Ensure requests work seamlessly with cached HTML pages by using LP's `X-LP-Nonce-Invalid: 1` nonce-refresh retry flow (`window.lpAJAXG` / `loadAJAX.js`) when a logged-in user's cached `wp_rest` nonce has expired

### JS — `assets/src/js/frontend/notifications.js` (vanilla, `window.lpAJAXG`)
- [ ] Singleton store/poller shared across all bell instances on the same page (e.g. desktop header, mobile drawer, shortcode/widget/block), keeping badge counts and read/archive state synchronized
- [ ] On page load (when a bell is present): fetch **only** the unread badge count (with optional short `sessionStorage` cache invalidated on tab focus or user actions) — do **not** preload the notification list on every page view
- [ ] Lazy-load the first page of `html_list_notifications` when the user first opens a dropdown (or immediately on the Profile `notifications` tab); reload the list when unread count changes while open (or mark stale for next open)
- [ ] Poll only the unread count every 60s (filterable interval) while `document.visibilityState === 'visible'`; pause when hidden unless OS notification permission is granted (2026-12-21), refresh immediately when visible again, back off on errors, and retry once via LP nonce refresh on `X-LP-Nonce-Invalid: 1`
- [ ] ~~Load more with `IntersectionObserver` on a sentinel at the end of the list using cursor `before_id`~~ Removed 2026-12-21: newest 20 only, View All has the rest
- [ ] Optimistic UI for mark read / mark all / archive, with rollback on error and state synced across all bell instances

### Display integrations (all render through `NotificationTemplate`)
- [ ] Shortcode `[learn_press_notifications position="bottom-left|bottom-right|top-left|top-right"]`: `LearnPress\Shortcodes\NotificationsShortcode` extends `AbstractShortcode`
- [ ] Classic widget `NotificationsWidget` extends `LPWidgetBase`, registered in `LPRegisterWidget`; "List position" setting, same four values
- [ ] Gutenberg block in `config/gutenberg/block-elements.php` (dynamic, server-rendered); "List position" setting: bottom-left (default), bottom-right, top-left, top-right
- [ ] Elementor widget in `lp-elementor-widgets-config.php` (reuses `NotificationTemplate:html_list_notifications` AJAX callback; no separate Elementor `loadAjax` callback)
- [ ] Nav menu: "LearnPress Notifications" box on Appearance > Menus adds a custom item (`#lp-notifications`) that renders the bell; removed for guests. Classic menus only
- [ ] Course Builder header: bell left of the user avatar
- [ ] wp-admin bar: bell left of "my account" (`top-secondary`), same look as the front end
- [ ] Theme and admin bar CSS must not change the bell, badge or dropdown (link padding, size, underline, focus ring on mouse click; keyboard focus ring stays; active tab keeps its underline; open dropdown `z-index: 9999`)
- [ ] Guests: render nothing
- [ ] Conditional assets: only enqueue notification JS/CSS when a bell or the Profile tab is rendered (the admin bar bell loads them on every wp-admin page)

### Admin screen — own notifications (changed 2026-12-15)
The administrator sees **their own** notifications in wp-admin and in Course Builder, like the Profile tab.

- [ ] Menu "Notifications" in `config/wp-menus.php` after `student-notes` / `student_notes`, capability `manage_options`
- [ ] `UserNotificationsTemplate`, cloned from `ProfileNotificationsTemplate`, loaded via `TemplateAJAX`; same query (session user), JS and AJAX actions as the Profile tab
- [ ] Search, status, type and course filters (`AdminInputSearchCourseSuggest`; payload course or order item); newest first
- [ ] Row actions view, mark read, mark unread, delete (archive); bulk mark as read and delete
- [ ] `render_html_notifications()` and the page output require `ROLE_ADMINISTRATOR`
- [ ] Course Builder: admin-only `notifications` menu calling the same output

### Maintenance
- [ ] On `deleted_user`: delete that user's rows in `learnpress_notification_users` and delete only the affected `notification_id` rows that have no remaining recipients (never run a full-table `LEFT JOIN ... IS NULL` scan inside `deleted_user`)
- [ ] Scheduled WP-Cron cleanup (in bounded batches, e.g. `LIMIT 500`) of archived rows older than a filterable retention period and any orphaned messages

### Settings tab — LearnPress > Settings > Notifications (added 2026-12-22, from the design mockup)
Site-wide options for administrators. Implemented 2026-12-22 (plan Phase 6).

**Page**
- [x] New tab `notifications` between Emails and Permalinks: `LP_Settings_Notifications` in `AdminSettingsPage::get_tabs()`, fields in `config/settings/notifications.php`
- [x] Layout as in the mockup: groups with a title and a hint on the right; each row has a title and description on the left and its control on the right; one "Save Settings" button (existing form, `lp-settings` nonce, administrator only)
- [x] The class overrides only `admin_page_settings()` for this layout. Saving stays in `LP_Abstract_Settings_Page::save_settings()`: switches are declared as `checkbox` (stored `yes` / `no`), the retention field as `select` (value checked against its options)
- [x] Every switch is rendered by `AdminTemplate::html_toggle_enable()`, with `value` passed as a bool (`'yes' === $option`)
- [x] Call `lpUtils.toggleEnable()` on this page. Without it, a switch that was off posts `0` after being turned on and is saved as `no`
- [x] `html_toggle_enable()` gets two optional keys, output unchanged when absent: `disabled` (class `is-disabled` on the label, `disabled` on the input) and `aria_label` (the row title)

**Options** (IDs are saved with the `learn_press_` prefix; read with `LP_Settings::get_option( $id, $default )`)

| Group | Row | Option ID | Default | Effect |
|---|---|---|---|---|
| Frontend Display & Navigation | Header Navigation Menu Bell | `noti_bell_menu` | `yes` | On: the primary menu has one bell. Off: it has none |
| | Course Player Top-bar Bell | `noti_bell_course_player` | `no` | Bell in the course player header |
| | Notification Sound | `noti_sound` | `yes` | Bell sound when the unread count rises (2026-12-24). Off: no sound, and the OS notification is silent |
| Student Notifications (Learners) | Course Enrollment Confirmation | `noti_student_course_enrolled` | `yes` | `course_enrolled` to the student |
| | Course Completion Congratulation | `noti_student_course_finished` | `yes` | `course_finished` to the student |
| | Quiz Submission & Feedback | `noti_student_quiz_finished` | `yes` | `quiz_finished` to the student |
| | Discussion & Q&A Replies | `noti_student_comment_reply` | `yes` | `comment_reply` to the author of the parent comment |
| Instructor & Administrator Notifications | New Student Enrolled (Instructor & Administrator) | `noti_instructor_course_enrolled` | `yes` | `course_enrolled` to the course author and all administrators |
| | Student Completed Course (Instructor & Administrator) | `noti_instructor_course_finished` | `yes` | `course_finished` to the course author and all administrators |
| | Student Submitted Quiz (Instructor & Administrator) | `noti_instructor_quiz_finished` | `yes` | `quiz_finished` to the course author and all administrators |
| | New Completed Orders (Administrator) | `noti_admin_order_completed` | `yes` | `order_completed` to administrators |
| Advanced & Broadcast Notifications (PRO ADD-ON) | Course Announcements Broadcast | `noti_pro_announcement` | `no` | Provided by the add-on |
| | Browser & Desktop Web Push Notifications | `noti_pro_web_push` | `no` | Provided by the add-on |
| | Drip Content Schedule Alerts | `noti_pro_content_drip` | `no` | Provided by the add-on |
| | Inactivity Study Reminders | `noti_pro_inactivity` | `no` | Provided by the add-on |
| Data Retention & Cleanup | Auto-delete Expired Notifications | `noti_retention_days` | `90` | Daily cleanup, see below |
| | Manual Database Cleanup | (no option) | | Two buttons, see below |

**Bells**
- [x] `noti_bell_menu` controls the primary menu, in both directions. On: a menu without a bell gets one as its last item; a menu that has one is left alone. Off: any bell in that menu is removed, including one added by hand
- [x] This happens while the menu is rendered. The saved menu is never changed, so switching back on restores a hand-placed bell at its own position, and the option keeps working after a theme change
- [x] Classic themes: the menu at theme location `primary` (filter `learn-press/notification/menu-locations`); a bell is the `#lp-notifications` item
- [x] Block themes: the first Navigation block inside a template part of area `header`; a bell is the `learnpress/notifications` block. Navigation blocks in the footer, sidebar or page content are not touched
- [x] Not covered: a theme without a `primary` menu or a header Navigation block, and menus printed by page builders. Use the shortcode, widget or block there
- [x] Bells elsewhere do not change: other menus, shortcode, widget, block outside the header navigation, Elementor widget, wp-admin bar, Course Builder
- [x] `noti_bell_course_player`: render `html_icon_notification()` in `templates/single-course/content-item/popup-header.php` and, for block themes, in `ItemCloseBlockType` (`item-close` block), before the close button; bump the template version. A theme that overrides this template shows the bell only after updating its copy

**Events**
- [x] A switch decides the recipients of new notifications. Turning it off keeps existing notifications. No recipient left: no message is created
- [x] The existing filter `learn-press/notification/event/{type}` still disables a whole event for every recipient
- [x] `course_enrolled`: one message, recipients are the student and the course author, each by their own switch. Student wording ("Course Enrolled") when the recipient is `payload.user_id`, instructor wording otherwise. Enrolled by an admin (`is_manual`): still never the author (decision 2026-12-17)
- [x] `course_finished`: one message, same recipient rule, with a new student wording (congratulation)
- [x] `quiz_finished` (new type) on `learn-press/user/quiz-finished`: student and course author. Payload `{ user_id, course_id, quiz_id, user_item_id }`. The hook has two call sites: the 4th argument is a `UserQuizModel` in one and missing in the other, so load the user quiz when it is missing. `event_key`: `quiz_finished:{user_item_id}:{time()}` because a retake reuses the same user_item
- [x] `comment_reply` (new type): WordPress comments on `lp_lesson`, when comments are enabled for the lesson. An approved reply notifies the parent comment's author, whoever replied. Payload `{ user_id, course_id, comment_id }`, `event_key` `comment_reply:{comment_id}`. Hooks: `comment_post` when approved at once, `transition_comment_status` when approved later. Skip self-replies, guest parents (`user_id = 0`), and pending or spam comments
- [x] `comment_reply` course: a comment stores only the lesson ID, and a lesson can be in several courses. The form posts `comment-post-item-course` (`learn_press_comment_post_item_course()`, fixed 2026-12-22: the field was missing on lesson pages): check that the lesson belongs to that course and save the ID as comment meta `_lp_course_id`, so a later approval still has it. A reply without the field (e.g. from wp-admin) uses the course of the parent comment. No valid course ID: no notification
- [x] `order_completed`: the switch covers administrators only; buyers always keep theirs. Manual orders still skip administrators
- [x] When the recipient is both the student and the author (or the buyer and an administrator), create one row, shown with the student (buyer) wording
- [x] Add `quiz_finished` and `comment_reply` to `NotificationService::get_types()` so the type filter and labels include them

Additional display rules:

| `type` | Recipient | Title | Description | Link |
|---|---|---|---|---|
| `course_enrolled` | student | Course Enrolled | You have been enrolled in course: {course} | course permalink |
| `course_finished` | student | Congratulations! | You have completed course: {course} | course permalink |
| `quiz_finished` | student | Quiz Completed | You completed {quiz}: {result}%, {passed or failed} | quiz link in the course |
| `quiz_finished` | instructor | Student Submitted Quiz | {student} has submitted quiz: {quiz} | Students list filtered by the course and the student: wp-admin page for an administrator, Profile tab for an instructor |
| `comment_reply` | parent comment author | New Reply | {user} replied to your comment in: {lesson} | lesson link in the course + `#comment-{id}` |

The quiz result is read at render time, so after a retake older rows show the latest result. A missing result shows no grade. A deleted student or quiz shows "Deleted user" / "Deleted quiz", not an ID; a deleted student or course has no link for the instructor.

**Pro add-on group**
> 2026-12-22 (user): temporarily commented out in `config/settings/notifications.php`; the tab shows four groups until it is restored.

- [x] All four options are declared, shown and saved by LearnPress core. The features are coded in the Announcement add-on, which runs one only when its option is `yes`
- [x] The rows can be changed only while the Announcement add-on is active (`LP_ADDON_ANNOUNCEMENTS_FILE` defined). Otherwise they are dimmed and their switches are off
- [x] A disabled row is not saved (`is_option => false`), so deactivating the add-on never overwrites its stored value
- [x] "Announcement Add-on" links to the add-on's page (URL in `config/settings/notifications.php`), opened in a new tab

**Data retention & cleanup**
- [x] `noti_retention_days`: 30, 60, 90 ("Older than 90 days (Recommended)"), 180, 365 days, or `never`
- [x] The daily cron `learn-press/notification/cron-cleanup` deletes notifications whose message `created_at` (UTC) is older than the limit, **read or unread**, for all users: recipient rows first, then orphaned messages, inside the existing batch limits. The remainder waits for the next run. `never` skips this and keeps the orphan cleanup
- [x] "Delete Read Notifications": deletes all users' rows with `read_at` set, then orphaned messages. Unread rows stay, also when another recipient has read the same message
- [x] "Delete All Notifications": empties both tables (`TRUNCATE`). Settings are kept
- [x] Both are `type="button"` (they never submit the settings form) and ask for confirmation, stating that notifications of **all users** are deleted and cannot be restored
- [x] AJAX action `notification_cleanup` in `NotificationAjax`, `mode` = `read` or `all`: nonce + `UserModel::ROLE_ADMINISTRATOR`. `read` deletes a bounded number of batches per request and returns whether rows remain; the script repeats until none do. `all` empties both tables in one request. The script shows progress and reports errors

## Acceptance Criteria
- [ ] Both tables exist after fresh activation and after upgrading an existing site
- [ ] A user only ever sees, reads or archives their own notifications (verified with a forged `notification_id` and forged args)
- [ ] The badge count matches unread, non-archived rows; it updates within one poll interval, stays synced across multiple bells on the same page, and does not poll while the tab is hidden, unless OS notification permission is granted
- [ ] The notification list is lazy-loaded on dropdown open (not on every page load), shows the newest 20 items; older ones are on the View All page
- [ ] Mark read, mark all read and archive persist after reload and recover cleanly on cached pages with expired nonces (`X-LP-Nonce-Invalid: 1`)
- [ ] The same event never creates duplicate notifications (`event_key`), while retaking a course still emits new `course_enrolled` / `course_finished` notifications; free courses/orders emit `course_enrolled` without `order_completed`
- [ ] Shortcode, widget, block, Elementor widget, nav menu item, Course Builder header and wp-admin bar all render the same bell/dropdown; guests see nothing; pages without a bell/tab do not enqueue notification assets
- [ ] Personal notification markup is never printed into cacheable page HTML (always fetched via AJAX), and rendered image and link URLs strictly allow `http`/`https`
- [ ] An administrator sees only their own notifications in wp-admin and Course Builder, and can filter by course and type
- [ ] Instructors, students and guests see no menu and get an error from the admin AJAX callback and admin actions, even with forged args
- [x] Settings > Notifications shows the five groups of the mockup; every switch keeps its value after saving and reloading, in both directions (off to on, on to off)
- [x] On a site that never saved the tab, the defaults of the options table apply
- [x] Each event switch affects only its own recipient group: student off and instructor on still notifies the instructor, and the reverse
- [x] Header Navigation Menu Bell, on a classic and on a block theme: on shows exactly one bell in the primary menu, with or without a hand-placed one; off shows none; on again restores the hand-placed one. Guests see none; footer navigation never gets one
- [x] Without the add-on, the Pro switches cannot be changed, and saving the tab keeps their stored values
- [x] With 90 days selected, the cron deletes a 91-day-old notification, read or unread, and keeps an 89-day-old one; with "never" it keeps both
- [x] "Delete Read" keeps every unread row; "Delete All" empties both tables; instructors, students and guests get an error from `notification_cleanup`, even with a valid nonce
- [ ] All output is escaped/sanitized, and the code passes PHPCS and the PHPUnit tests

## Scope
- `config/table/tables-v5.php` — add both tables
- `inc/Databases/DataBase.php` — table name properties
- `inc/class-lp-install.php` — create the tables in `__construct()`
- `inc/Databases/Notification/NotificationMessageDB.php`, `inc/Databases/Notification/NotificationUserDB.php` — new
- `inc/Filters/Notification/NotificationMessageFilter.php` — new
- `inc/Filters/Notification/NotificationUserFilter.php` — new
- `inc/Models/Notification/NotificationMessageModel.php`, `inc/Models/Notification/NotificationUserModel.php` — new
- `inc/Services/NotificationService.php` — new
- `inc/Ajax/NotificationAjax.php` — new
- `inc/TemplateHooks/Notification/NotificationTemplate.php` — new
- `inc/TemplateHooks/Profile/ProfileNotificationsTemplate.php` + `config/profile-tabs.php` + `config/settings/permalink.php` — Profile tab & endpoint slug setting
- `config/wp-menus.php` — wp-admin menu and `operations` group
- `inc/TemplateHooks/Notification/UserNotificationsTemplate.php` — new (own notifications, admin only)
- `config/course-builder/menus.php` — admin-only Course Builder menu
- `inc/admin/class-lp-admin-assets.php` — admin page assets
- `inc/Shortcodes/NotificationsShortcode.php` — shortcode
- `inc/TemplateHooks/CourseBuilder/CourseBuilderTemplate.php` — bell in the Course Builder header
- `inc/Widgets/` + `inc/Widgets/LPRegisterWidget.php` — widget
- `inc/Gutenberg/` + `config/gutenberg/block-elements.php` — block
- `inc/ExternalPlugin/Elementor/` + `lp-elementor-widgets-config.php` — Elementor widget
- `inc/class-lp-assets.php` + `webpack.config.js` — register build entry and conditionally enqueue JS/CSS
- `assets/src/js/frontend/notifications.js`, `assets/src/js/frontend/user-notifications-manager.js` — JS
- `assets/src/scss/frontend/notifications.scss`, `assets/src/scss/admin/notifications-admin-bar.scss` — styles
- `tests/Unit/...` — tests for the DB, Model and Service methods

Settings tab (2026-12-22):
- `config/settings/notifications.php`, `inc/admin/settings/class-lp-settings-notifications.php` — new: fields and page
- `inc/TemplateHooks/Admin/AdminSettingsPage.php` — register the tab
- `inc/TemplateHooks/Admin/AdminTemplate.php` — `disabled` and `aria_label` in `html_toggle_enable()`
- `inc/Services/NotificationService.php` — switches, new events, retention, manual cleanup
- `inc/Databases/Notification/NotificationUserDB.php`, `NotificationMessageDB.php` — bounded delete queries
- `inc/Ajax/NotificationAjax.php` — `notification_cleanup`
- `inc/TemplateHooks/Notification/NotificationTemplate.php` — menu bell (classic menus), new display rules
- `inc/TemplateHooks/Notification/NotificationBlockTemplate.php` — menu bell in block themes
- `templates/single-course/content-item/popup-header.php`, `inc/Gutenberg/Blocks/SingleCourseItemElements/ItemCloseBlockType.php` — course player bell
- `inc/course/lp-course-functions.php` — course ID field of the lesson comment form
- `assets/src/js/admin/`, `assets/src/scss/admin/`, `webpack.config.js`, `inc/admin/class-lp-admin-assets.php` — script and styles of the tab

## Out of scope
- Snooze, per-user notification preferences
- Sending for the four Pro rows (announcements, web push, drip alerts, inactivity reminders): add-on work
- Web/mobile push delivery (the Mobile App add-on can listen to `learn-press/notification/created`)
- Admin screen for composing notifications by hand
- REST API endpoints for the mobile app (`payload` is ready for them; phase 2)
- Migrating `learnpress-announcements` tables

## Decisions
- 2026-12-22 — Site-wide options in a Settings > Notifications tab, from the user's mockup; switches use `AdminTemplate::html_toggle_enable()` (user request).
- 2026-12-22 — Students now get `course_enrolled` and `course_finished` too, also for a normal purchase. Supersedes "author only" in "Core events"; "enrolled by an admin: never the author" stays.
- 2026-12-22 — Age-based cleanup returns as `noti_retention_days` and covers read and unread rows. Supersedes the 2026-12-15 removal of retention, which was tied to archiving.
- 2026-12-22 — Confirmed by the user: retention choices 30 / 60 / 90 / 180 / 365 days and never; buyers always receive `order_completed`; the header menu is `primary`, block themes included; "Discussion & Q&A" is WordPress comments on `lp_lesson`; all four Pro rows, drip alerts included, belong to the Announcement add-on: options in LearnPress, features in the add-on. No filter for declaring supported rows.
- 2026-12-22 — Assumed: the menu bell is added and removed at render time, not by editing the saved menu; the four Pro rows unlock together when the Announcement add-on is active.
- 2026-12-15 — Shortcode and widget extend the PSR-4 base classes; the legacy `LP_Shortcodes::notifications` was removed (duplicate tag).
- 2026-12-15 — Admin screen allows mark read (row and bulk) and unread again. Supersedes "no mark-as-read".
- 2026-12-15 — Admin bar bell keeps a light icon (dark bar) and sits 2px low so the badge is not cut; its base size/colour (20px/1.7, `#28303d`) is copied from the Twenty Twenty-One theme of lp.local.
- 2026-12-15 — Admin screen lists only the current administrator's notifications, nearly identical to the Profile tab (user request). Supersedes the two "all users" decisions below.
- 2026-12-15 — Admin screen has no mark-as-read (row or bulk); delete is its only action (user request).
- 2026-12-15 — Admin screen lists the notifications of all users, administrator only, in wp-admin and Course Builder; UI cloned from the Profile tab (user request). Composing notifications by hand stays out of scope.
- 2026-12-15 — Assumed, to confirm: the user filter matches the recipient, not the actor (`payload.user_id`); delete affects what that user sees; one row per recipient.
- 2026-12-14 — Profile search and name sort use the course name (user's choice: search by course name); no stored text column.
- 2026-12-14 — `payload` keeps only IDs; title, description, image and link are built at render time. Replaces the 2026-12-02 "payload is the source of truth for apps" decision and the 2026-12-04 `content_html` wording about rendering from payload keys.
- 2026-12-14 — No migration for rows in the old format: the feature is unreleased (branch `noti`).
- 2026-12-02 — Table names: `learnpress_notification_messages` (content) + `learnpress_notification_users` (recipients); no collision with the Announcements / Mobile App add-ons
- 2026-12-02 — No `object_type` / `object_id` / `course_id` columns: notifications are generic (e.g. "user logged in"); object references live in `payload.data`
- 2026-12-02 — `payload` (JSON in LONGTEXT) is the source of truth for apps (with `http`/`https`-only URL validation); `content_html` is the sanitized web rendering produced from it
- 2026-12-02 — Indexes & pagination: split recipient indexes into `user_inbox_list (user_id, archived_at, id)` and `user_unread_count (user_id, archived_at, read_at)`; use cursor `before_id` (`id < ?`) for infinite scroll so archiving or new items never shift offsets
- 2026-12-02 — Refresh & multi-bell: fetch unread count only on page load (lazy-load list on dropdown open), poll unread count every 60s (visible tab only, backoff, `X-LP-Nonce-Invalid` retry) via a singleton JS store syncing all bells on the page
- 2026-12-02 — Phase 1 UI: bell + dropdown, private Profile tab, mark read / mark all read, archive
- 2026-12-02 — Sources: Service API + core events (`course_enrolled` and `course_finished` keyed by `user_item_id` for retake support; `order_completed` sent to `$order->get_users()` only for paid orders `total > 0`, skipping free courses/orders)
- 2026-12-02 — Icon: reuse `lp-icon-bell-o`; no new SVG needed
- 2026-12-02 — Hook, expiry & retention defaults: `learn-press/notification/created` fires after recipient attachment with `( int $notification_id, int[] $inserted_user_ids, array $payload, string $type )` (only newly inserted user IDs); daily WP-Cron cleans archived rows older than 30 days and orphans in bounded batches of 500 rows (filterable)

## Changes
- 2026-12-29 — `quiz_finished`: "Deleted user" / "Deleted quiz" instead of IDs; instructors and administrators are linked to the Students list, not to the quiz page (user asked for a link per role).
- 2026-12-22 — Filter `learn-press/notification/order-completed/admin-ids` renamed to `learn-press/notification/admin-ids` with the type as 2nd argument: it also decides the admins of course events (user).
- 2026-12-22 — Lesson comments in the course player get their own style in `_comments.scss`; comment links on a lesson page no longer use the referer (user).
- 2026-12-22 — Labels of the three instructor switches say "(Instructor & Administrator)" (user).
- 2026-12-22 — `course_enrolled`, `course_finished` and `quiz_finished` also go to all administrators, under the instructor switches; an administrator who is the author gets one row. Enrolled by an admin: still only the student (user).
- 2026-12-22 — `noti_bell_course_player` defaults to `no` (user).
- 2026-12-22 — Pro add-on group temporarily commented out (user).
- 2026-12-22 — Settings tab implemented (Phase 6). Differences: bell also in the `item-close` block; add-on link kept in the settings config; lesson comment form fixed so it posts the course ID; `TRUNCATE` for Delete All.
- 2026-12-22 — Settings tab: menu bell added / removed per the option on classic and block themes; Pro options owned by LearnPress core. Planned as Phase 6.
- 2026-12-22 — Added the Settings > Notifications tab: bell placement, student / instructor / administrator switches, Pro add-on group, retention and manual cleanup; new types `quiz_finished` and `comment_reply`. Not implemented.
- 2026-12-15 — Admin and Profile screens share one markup (owned by `UserNotificationsTemplate`), so Profile rows also have "mark unread". The wp-admin bell shows on phones.
- 2026-12-15 — Notifications widget: "List position" setting (shortcode already had `position`).
- 2026-12-15 — Notifications block: "List position" setting.
- 2026-12-15 — Bell styling fixes in wp-admin bar and nav menus; shortcode moved fully to `NotificationsShortcode`.
- 2026-12-15 — Shortcode `[learn_press_notifications position=""]` and a "LearnPress Notifications" box on Appearance > Menus. Widget already existed (`NotificationsWidget`).
- 2026-12-15 — Bell in the Course Builder header (left of the avatar) and in the wp-admin bar (left of "my account"), same behaviour as on the front end.
- 2026-12-15 — "Sort by name" removed from the Profile tab and admin screen (always newest first); Profile tab gets the type filter. Supersedes the name sort in "Profile search and sort".
- 2026-12-15 — Admin screen: type filter. Types come from `NotificationService::get_types()`, hook `learn-press/notification/types` (`key => label`), also used for item labels.
- 2026-12-15 — Admin screen: row actions mark read / mark unread added.
- 2026-12-15 — Admin screen: bulk "Mark as read" restored.
- 2026-12-15 — Admin screen shows only the administrator's own notifications (replaces "all users", recipient filter and admin actions).
- 2026-12-15 — Admin screen: removed mark-as-read actions.
- 2026-12-15 — Added the admin "Notifications" screen (all users, course and user filters) and its Course Builder menu. Not implemented.
- 2026-12-14 — New `payload` contract and display rules (implemented, not checked on real WordPress).
- 2026-12-02 — Refined plan & spec: depend on `learnpress-widgets` for `lp-icon-bell-o` font on non-LP pages, include full `apiVersion: 3` Gutenberg block file set (`block.json`, `index.js`, `edit.js`, `save.js`) under `assets/src/apps/js/blocks/notifications`, and drop redundant Elementor `loadAjax` callback in favor of shared `NotificationTemplate:html_list_notifications`.

- 2026-12-04 — `order_completed` creates one message per recipient (`event_key` `order_completed:{order_id}:{user_id}`); `LP_Order::get_view_order_url( int $user_id = 0 )` builds the link for the recipient instead of the user who completed the order.
- 2026-12-04 — Removed `expires_at` (no caller set it; it forced the unread count to join the messages table). Unread count is now index-only on `user_unread_count`. Added `KEY archived_at` and dropped `ORDER BY` from the archived cleanup `DELETE` (MySQL 8.4: 500 rows read instead of a full scan). An add-on needing expiry archives or deletes its own messages.
- 2026-12-04 — `course_enrolled` goes to the instructor (code decision kept, spec aligned). Paid completed orders also notify administrators via one shared `order_completed_admin` message. An invalid course image URL (e.g. protocol-relative CDN) drops the image instead of the whole notification.
- 2026-12-04 — Each item is one link to `payload.action.url`; users can mark a read notification as unread again (`notification_mark_unread`). Item actions show on hover with `lp-tooltip`.

- 2026-12-04 — Dropped `content_html`: the web renders from `payload` keys (time is relative and sits next to the description, so a stored HTML snapshot cannot be used). Filter `learn-press/notification/content-html` removed with it.

- 2026-12-04 — Dropdown and Profile list have tabs "All (n)" / "Unread (n)": counts from one `count_inbox` query (returned by every count/mutation response as `count` + `total`), the Unread tab lists `read_at IS NULL` rows only.

## References
- Pattern references: `NoteDB`, `NoteFilter`, `NoteModel`, `NoteService`, `NoteAjax`, `ProfileNotesTemplate` (student-notes spec)
- `TemplateAJAX::load_content_via_ajax()`, `LoadContentViaAjax` (callback allow-list `lp/rest/ajax/allow_callback`)
- `ListCoursesTemplate::html_pagination()` (load-more / infinite markup)
- `LP_Install::__construct()` — `tb_lp_question_answer_config` creation pattern
- Existing add-on tables: `learnpress-announcements/inc/push-notifications/class-install.php`, `learnpress-mobile-app/inc/push-notifications/class-install.php`
