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
- [ ] `learnpress/user/course-enrolled` → `course_enrolled` to the course author/instructor; payload `{ user_id, course_id }`; scope `event_key` to the order: `course_enrolled:{order_id}:{course_id}:{user_id}` (`course_enrolled:{user_item_id}` when the hook has no order ID), so an order set to completed again (LearnPress recreates the user_item) notifies nothing new and a repurchase with a new order notifies again, even with "keep progress" (decided 2026-12-16)
- [ ] Enrolled by an admin (assign tool or manual order: user_item `extra_data.type` = `add_via_manual`) → `course_enrolled` goes only to the student, not the author; `order_completed` of a manual order skips the administrators (decided 2026-12-17); the mark is removed when the user enrolls or pays by themself, then the author is notified
- [ ] `learn-press/user-course-finished` → `course_finished` to the course author/instructor; payload `{ user_id, course_id }`; scope `event_key` to `course_finished:{user_item_id}:{ref_id}` so finishing again after a "keep progress" repurchase (same user_item, new order in `ref_id`) notifies again (decided 2026-12-16) and safely resolve `user_item_id` across both core call sites (`UserCourseModel` passes `int $user_item_id`, `LP_Abstract_User` passes `$return`)
- [ ] `learn-press/order/status-completed` → one `order_completed` message per order (`event_key`: `order_completed:{order_id}:{time()}`; payload `{ user_id: first buyer or 0, order_id }`) for all valid users from `$order->get_users()` (skip guest/invalid `user_id <= 0`) and the administrators (filter `learn-press/notification/order-completed/admin-ids`, also for paid guest orders), **only for paid orders (`(float) $order->get_total() > 0`)** — enrolling in a free course (`total == 0`) must **not** create any order notification, only `course_enrolled`. Each change to completed creates a new message (time suffix in `event_key`), so completed → processing → completed notifies twice (decided 2026-12-17; `notify_again` removed). Wording and link are per recipient at render time

### Template — `inc/TemplateHooks/Notification/NotificationTemplate.php`
- [ ] `html_icon_notification()` — bell using LP icon font `lp-icon-bell-o` (exists in `_lp-icon-font.scss`, so no new SVG) + unread badge (`99+` cap); avoid duplicate fixed `id_url` values so multiple bells can coexist on the same page
- [ ] `html_list_notifications( array $args ): stdClass` — `TemplateAJAX` callback; current user's rows from `learnpress_notification_users` (not archived), `limit` 20, cursor `before_id` for load-more on scroll; renders each item through the display rules above with read/unread state, item actions and next-cursor metadata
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
- [ ] Poll only the unread count every 60s (filterable interval) while `document.visibilityState === 'visible'`; pause when hidden, refresh immediately when visible again, back off on errors, and retry once via LP nonce refresh on `X-LP-Nonce-Invalid: 1`
- [ ] Load more with `IntersectionObserver` on a sentinel at the end of the list using cursor `before_id`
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

## Acceptance Criteria
- [ ] Both tables exist after fresh activation and after upgrading an existing site
- [ ] A user only ever sees, reads or archives their own notifications (verified with a forged `notification_id` and forged args)
- [ ] The badge count matches unread, non-archived rows; it updates within one poll interval, stays synced across multiple bells on the same page, and does not poll while the tab is hidden
- [ ] The notification list is lazy-loaded on dropdown open (not on every page load), loads 20 items at a time via `before_id` cursor without duplicates or skipped rows when archiving/receiving new items, and stops at the end
- [ ] Mark read, mark all read and archive persist after reload and recover cleanly on cached pages with expired nonces (`X-LP-Nonce-Invalid: 1`)
- [ ] The same event never creates duplicate notifications (`event_key`), while retaking a course still emits new `course_enrolled` / `course_finished` notifications; free courses/orders emit `course_enrolled` without `order_completed`
- [ ] Shortcode, widget, block, Elementor widget, nav menu item, Course Builder header and wp-admin bar all render the same bell/dropdown; guests see nothing; pages without a bell/tab do not enqueue notification assets
- [ ] Personal notification markup is never printed into cacheable page HTML (always fetched via AJAX), and rendered image and link URLs strictly allow `http`/`https`
- [ ] An administrator sees only their own notifications in wp-admin and Course Builder, and can filter by course and type
- [ ] Instructors, students and guests see no menu and get an error from the admin AJAX callback and admin actions, even with forged args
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

## Out of scope
- Snooze, per-user notification preferences
- Web/mobile push delivery (the Mobile App add-on can listen to `learn-press/notification/created`)
- Admin screen for composing notifications by hand
- REST API endpoints for the mobile app (`payload` is ready for them; phase 2)
- Migrating `learnpress-announcements` tables

## Decisions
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
