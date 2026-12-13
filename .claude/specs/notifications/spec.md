# notifications

> In-app notification center for LearnPress: a bell with an unread badge and dropdown, plus a private Profile tab, backed by two new tables and a Service API that core events and add-ons can use.

**Branch:** `noti`
**Created:** 2026-12-02

## Goal
A logged-in user sees an unread badge on a bell icon, opens a dropdown or the Profile "Notifications" tab to read their notifications, marks them read (one or all) and archives them. Developers and add-ons (Announcements, Mobile App) create notifications through one Service API. The `payload` JSON feeds both the mobile app and the web UI (rendered from its keys at display time).

## Data model
Names checked against add-ons: `learnpress-announcements` already uses `learnpress_notifications` and `learnpress_notifications_receivers`, and `learnpress-mobile-app` uses `learnpress_push_notifications_devices`. The new names do not collide.

### `{prefix}learnpress_notification_messages` — content (one row per notification)
```sql
CREATE TABLE IF NOT EXISTS {prefix}learnpress_notification_messages (
  notification_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type            varchar(100) NOT NULL DEFAULT '',       -- order_completed, course_enrolled, user_logged_in...
  payload         longtext     NOT NULL COMMENT 'JSON data for apps: version, title, description, image, action, data.',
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
  UNIQUE KEY user_notification (user_id, notification_id),
  KEY user_inbox_list (user_id, archived_at, id),         -- inbox feed & cursor pagination without filesort
  KEY user_unread_count (user_id, archived_at, read_at),  -- covering index for unread badge count
  KEY notification_id (notification_id),
  KEY archived_at (archived_at)                           -- daily retention cleanup without full scan
) $collate;
```

### `payload` contract (version 1)
```json
{
  "version": 1,
  "title": "plain text",
  "description": "plain text",
  "image": "https://... | null",
  "action": { "label": "plain text", "url": "https://... | null" },
  "data": { "...type specific, e.g. course_id, order_id, actor_id..." }
}
```
- `payload` is the only content column; the web UI renders each row from its keys (title, description, image, action.url), escaped on output.
- `payload.image` and `payload.action.url` must only allow `http`/`https` schemes (`esc_url_raw( $url, [ 'http', 'https' ] )`) before storage, rejecting `javascript:`/`data:` URIs for both web and mobile consumers.
- Strings are stored as a snapshot in the site language at creation time (no per-user locale in phase 1).

## Requirements
### Database
- [ ] Add both tables to `config/table/tables-v5.php`; add `tb_lp_notification_messages` and `tb_lp_notification_users` to `DataBase`
- [ ] Create the tables in `LP_Install::__construct()` the same way as `tb_lp_question_answer_config` (run the `tables-v5` query); confirm fresh activation and upgrade both create them before building on top

### Data layer
- [ ] `NotificationMessageDB` / `NotificationUserDB` + `NotificationMessageFilter` / `NotificationUserFilter` (all SQL via `$wpdb->prepare()`), following the `NoteDB` / `NoteFilter` pattern
- [ ] `NotificationMessageModel` / `NotificationUserModel` with no raw `$wpdb`
- [ ] `NotificationService`:
  - `create( string $type, array $payload, array $user_ids, array $args = [] )` — validate and sanitize the payload (including strict `http`/`https` scheme checks on `image` and `action.url`), dedupe by `event_key` (if `event_key` already exists in `learnpress_notification_messages`, reuse its `notification_id` and `INSERT IGNORE` any new `$user_ids` into `learnpress_notification_users` for idempotent batch retries), insert recipients in batches, fire `learn-press/notification/created`
  - `get_list( int $user_id, array $args = [] )` (cursor pagination via `before_id` — `WHERE id < %d ORDER BY id DESC LIMIT %d`, default `limit = 20`, so new arrivals or archiving items never duplicate or skip rows; optional `paged` fallback if needed), `count_unread( int $user_id )`
  - `mark_read( int $user_id, int $notification_id )`, `mark_all_read( int $user_id )`, `archive( int $user_id, int $notification_id )` — every action is scoped to `$user_id`

### Core events (each can be turned off with a filter)
- [ ] `learnpress/user/course-enrolled` → `course_enrolled` to the course author/instructor ("{student} has enrolled in {course}"); scope `event_key` to `user_item_id` (e.g. `course_enrolled:{user_item_id}`) so retaking and re-enrolling creates a new notification
- [ ] `learn-press/user-course-finished` → `course_finished` to the student; scope `event_key` to `user_item_id` (e.g. `course_finished:{user_item_id}`) and safely resolve `user_item_id` across both core call sites (`UserCourseModel` passes `int $user_item_id`, `LP_Abstract_User` passes `$return`)
- [ ] `learn-press/order/status-completed` → `order_completed` (`event_key`: `order_completed:{order_id}:{user_id}`, one message per recipient so "View order" links to that user's profile) to all valid recipients from `$order->get_users()` (skip guest/invalid `user_id <= 0`), **only for paid orders (`(float) $order->get_total() > 0`)** — enrolling in a free course (`total == 0`) must **not** create any order notification, only `course_enrolled`. Administrators (filter `learn-press/notification/order-completed/admin-ids`) also get one shared `order_completed_admin` message (`event_key` `order_completed_admin:{order_id}`) linking to the order edit screen, including for paid guest orders

### Template — `inc/TemplateHooks/Notification/NotificationTemplate.php`
- [ ] `html_icon_notification()` — bell using LP icon font `lp-icon-bell-o` (exists in `_lp-icon-font.scss`, so no new SVG) + unread badge (`99+` cap); avoid duplicate fixed `id_url` values so multiple bells can coexist on the same page
- [ ] `html_list_notifications( array $args ): stdClass` — `TemplateAJAX` callback; current user's rows from `learnpress_notification_users` (not archived), `limit` 20, cursor `before_id` for load-more on scroll; renders each item from its payload keys with read/unread state, item actions and next-cursor metadata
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
- [ ] Shortcode `[learn_press_notifications]` in `LP_Shortcodes::init()`
- [ ] Classic widget extending `LPWidgetBase`, registered in `LPRegisterWidget`
- [ ] Gutenberg block in `config/gutenberg/block-elements.php` (dynamic, server-rendered)
- [ ] Elementor widget in `lp-elementor-widgets-config.php` (reuses `NotificationTemplate:html_list_notifications` AJAX callback; no separate Elementor `loadAjax` callback)
- [ ] Guests: render nothing (or a login link if the instance setting asks for it)
- [ ] Conditional assets: only enqueue notification JS/CSS when at least one integration or the Profile `notifications` tab is rendered on the page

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
- [ ] Shortcode, widget, block and Elementor widget all render the same bell/dropdown; guests see nothing; pages without a bell/tab do not enqueue notification assets
- [ ] Personal notification markup is never printed into cacheable page HTML (always fetched via AJAX), and `payload` URLs strictly allow `http`/`https`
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
- `inc/class-lp-shortcodes.php` — shortcode
- `inc/Widgets/` + `inc/Widgets/LPRegisterWidget.php` — widget
- `inc/Gutenberg/` + `config/gutenberg/block-elements.php` — block
- `inc/ExternalPlugin/Elementor/` + `lp-elementor-widgets-config.php` — Elementor widget
- `inc/class-lp-assets.php` + `webpack.config.js` — register build entry and conditionally enqueue JS/CSS
- `assets/src/js/frontend/notifications.js`, `assets/src/scss/` — JS and styles
- `tests/Unit/...` — tests for the DB, Model and Service methods

## Out of scope
- Snooze, per-user notification preferences, per-user locale rendering
- Web/mobile push delivery (the Mobile App add-on can listen to `learn-press/notification/created`)
- Admin screen for composing notifications by hand
- REST API endpoints for the mobile app (`payload` is ready for them; phase 2)
- Migrating `learnpress-announcements` tables

## Decisions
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
