# Plan — notifications

## Implementation approach
- Follow the approved spec; reuse NoteDB / NoteFilter / NoteModel / NoteService, AbstractAjax, ProfileNotesTemplate and Template helpers. SQL execution stays in DB classes; frontend ownership comes from the session, never request args.
- Register Service, TemplateHooks and AJAX dispatcher in `learnpress.php`; PSR-4 alone does not initialize hooks. Run `composer dump-autoload` after adding classes.
- Reuse `window.lpAJAXG.fetchAJAX()` and its existing `X-LP-Nonce-Invalid` refresh/retry; do not import loadAJAX or add another refresh mechanism.
- Render only a cache-safe shell initially, without personal counts, rows or payload. Do not give closed dropdown lists the automatic `.lp-load-ajax-element` behavior: call the allow-listed template callback on first open. The private Profile tab loads immediately.
- Use recipient row `id` for cursor pagination, distinct from `notification_id` used by mutations. No offset fallback unless a real consumer requires it.
- Keep phase 1 domain logic in NotificationService; no separate event bus, delivery infrastructure or maintenance service is needed.

## Steps
- [x] Step 1: Add both schemas, DataBase table properties and constructor initialization; preserve the exact unique/index definitions and UTC/nullability contract. Confirm fresh activation and an existing installation create both tables before proceeding — verify: PHPCS on the three changed PHP files; fresh-install and upgrade checks on a disposable WordPress database, including `SHOW INDEX` and repeated initialization without errors. Record evidence; mocked SQL tests alone do not verify MySQL DDL.
- [x] Step 2: Add NotificationMessageFilter, NotificationUserFilter, NotificationMessageDB and NotificationUserDB. Implement prepared queries for message lookup/insert, race-safe event-key reuse, batched `INSERT IGNORE` recipients, inbox joins, unread count and user-scoped read/archive updates. Keep column names whitelisted, limits bounded and archived messages excluded consistently from list/count — verify: `tests/Unit/Databases/NotificationMessageDBTest.php` and `NotificationUserDBTest.php` with fake wpdb (SQL, placeholders, NULLs, isolation, cursors, duplicate-key race and DB errors); PHPCS.
- [x] Step 3: Add both Models with typed normalization, JSON round trips and DB delegation only; distinguish recipient ID and message ID and preserve nullable UTC fields — verify: `tests/Unit/Models/Notification/NotificationMessageModelTest.php` and `NotificationUserModelTest.php`, including invalid data and persistence failure; PHPCS; `composer dump-autoload`.
- [x] Step 4: Implement NotificationService create/read/mutation API. Validate version-1 payload and explicit absolute http/https URLs (do not rely on URL sanitization to reject missing/invalid schemes), render sanitized snapshot HTML, normalize recipients, dedupe safely and support partial-batch retries without resetting read/archive state. Return explicit pagination metadata using one extra row. Define and test created-hook arguments/retry semantics before wiring consumers — verify: `tests/Unit/Services/NotificationServiceTest.php` covering every public method, forged users/args, malformed payload, unsafe URLs, empty recipients, event-key retries/races, partial failures and cursor stability after insert/archive; PHPCS.
- [x] Step 5: Initialize NotificationService and wire the three filterable core events. Resolve enrollment user_item_id from the actual user-course record (the enrollment hook arguments are order/course/user IDs); normalize both finish-hook variants; resolve paid completed orders and all valid users from `get_users()`. Catch/log event-handler failures without breaking enrollment, completion or checkout — verify: `tests/Unit/Services/NotificationEventsTest.php` for both finish variants, retakes, duplicate events, free/guest/invalid orders and per-event disable filters; PHPCS; smoke-test real enrollment, retake, finish and paid/free order flows.
- [x] Step 6: Add NotificationAjax with an explicit four-action allow-list and register its dispatcher. Require login and the general wp_rest nonce; take user ID only from the session and validate notification IDs. Reuse the existing nonce-invalid header flow and prevent caching of personal responses — verify: `tests/Unit/Ajax/NotificationAjaxTest.php` for guests, bad nonce, forged IDs/user args, each mutation/count response and errors; PHPCS. Do not add a separate expiring action nonce without also resolving cached-page refresh compatibility.
- [x] Step 7: Add NotificationTemplate and ProfileNotificationsTemplate; register instances, callback allow-list, private tab and permalink setting. Compose bell/dropdown/inbox shells and sanitized item HTML through Template helpers, unique instance identifiers, cursor metadata, badge cap and empty/loading/error states. Enforce owner-only access both on profile output and the AJAX callback — verify: `tests/Unit/TemplateHooks/Notification/NotificationTemplateTest.php` and `tests/Unit/TemplateHooks/Profile/ProfileNotificationsTemplateTest.php` for forged args, non-owner access, escaping, multiple instances and no personal initial HTML; PHPCS.
- [x] Step 8: Add conditional asset registration, frontend Webpack entry and standalone notification SCSS. Declare `learnpress-widgets` (`assets/css/widgets.css`, which provides `@font-face` for `lp-icon-bell-o`) as a style dependency of `lp-notifications` in `LP_Assets` so the bell icon renders on non-LearnPress pages (home/blog/header), and never `@import "../lp-icon-font"` directly inside `assets/src/scss/frontend/notifications.scss` (relative `../fonts/` URLs from `assets/css/frontend/` would 404). Add the shortcode as the first usable integration through NotificationTemplate. Ensure late-rendered shortcode/widget assets include CSS and load lpAJAXG before notification JS; no global SCSS import that leaks notification styles onto unrelated pages — verify: `tests/Unit/TemplateHooks/Notification/NotificationAssetsTest.php`, PHPCS, `npm run build`, `gulp styles && gulp mincss`; browser Network & computed-font check on a non-LP page (shortcode in header/post), private tab, guests and unrelated pages. Build output is generated by tools, never hand-edited.
- [x] Step 9: Implement vanilla JS singleton store and lazy dropdown: one initial count fetch/poller, synchronized badges, first-open/immediate-profile list fetch, list invalidation on count changes, visible-only polling, focus refresh and bounded error backoff. Use IntersectionObserver and recipient before_id, prevent overlapping requests/stale responses, stop at end; skip optional sessionStorage caching initially — verify: `node --test tests/Frontend/notifications.test.cjs` with fake timers/network for multiple bells, hidden/visible tabs, dynamic instances, no closed-dropdown list request, errors and pagination; browser Network checks including exactly one retry on an expired cached nonce.
- [x] Step 10: Add optimistic mark-read, mark-all-read and archive across all instances with safe rollback/reconciliation, including in-flight poll/list races. Complete responsive dropdown/Profile styling and keyboard behavior (button semantics, expanded state, Escape/outside-close and focus handling) — verify: extend `tests/Frontend/notifications.test.cjs` for success/failure/concurrent requests and multi-bell synchronization; browser persistence/reload, scroll, mobile, keyboard and cached-nonce checks; JS/CSS builds.
- [x] Step 11: Add classic widget, dynamic Gutenberg block (`apiVersion: 3` with `$path_block_json` under `assets/src/apps/js/blocks/notifications` — keep `apps/` plural so `gulpfile.js` release packaging retains `block.json`, plus `index.js`, `edit.js` and `save.js`) and Elementor widget delegating directly to NotificationTemplate (register in `'widgets'` only — no separate Elementor `loadAjax` callback, since list loading already uses `NotificationTemplate:html_list_notifications` registered in Step 7). Register each integration and reuse the same conditional assets; guests render nothing by default — verify: `tests/Unit/TemplateHooks/Notification/NotificationIntegrationsTest.php`, PHPCS and builds; verify `block.json` survives release copy rules; browser insertion/rendering in each editor, multiple integrations together, Elementor rendering and guest behavior. Elementor checks require the plugin to be available.
- [x] Step 12: Add deleted_user handling and scheduled bounded cleanup through NotificationService/DB methods. Collect only the deleted user's affected message IDs in batches, remove their recipient rows, then check only those messages for orphans. Cron removes old archived rows and orphans with bounded work per run; prevent duplicate schedules and clear the notification schedule on deactivation using the existing lifecycle — verify: `tests/Unit/Services/NotificationMaintenanceTest.php` plus DB tests for batch limits, shared recipients, affected-ID-only orphan checks, retention filters, repeat scheduling and errors; PHPCS; disposable WP-Cron and deleted-user smoke tests.
- [x] Step 13: Run the acceptance matrix across real WordPress installs: activation/upgrade, isolation with forged IDs, paid/free events and retakes, multiple bells, private tab, lazy cursor feed under concurrent arrivals/archive, hidden polling, rollback, cached nonces, integrations, conditional assets and maintenance. Review all added Model/DB/Service methods for test coverage and all output/queries for security — verify: run each notification PHPUnit file separately, frontend test file, PHPCS on every changed/new PHP file, builds and browser matrix; record exact commands/results/blockers in progress.md. Do not claim unsupported manual checks or unrelated full-suite failures as passes.

## Phase 2 — ID-only payload (2026-12-14)
- [x] Step 14: Core events store only `{ user_id, course_id|order_id }`; `create()` sanitizes the data tree; `NotificationService::get_display()` builds title/description/image/link and primes users/posts per page — verify: NotificationEventsTest, NotificationServiceTest, PHPCS.
- [x] Step 15: Dropdown and Profile table render through `get_display()` — verify: NotificationTemplateTest, ProfileNotificationsTableTest.
- [x] Step 16: Profile search and name sort use the course name (`NotificationUserDB`) — verify: NotificationUserDBTest.
- [ ] Step 17: Real WordPress check: delete old-format rows, run enroll/finish/order, search and sort on MySQL.

## Phase 3 — Admin screen for all users' notifications (2026-12-15)
> Why: spec.md "Admin screen — all notifications". Built on the two assumptions in spec Decisions (user filter = recipient; admin actions change the recipient's row). Actions use recipient row `id`: `notification_id` is shared by many users, so the session-scoped store of `notifications.js` must not drive this screen.

- [x] Step 18: Data layer. `NotificationUserFilter::$course_id` (matches `payload.course_id`, or `oi.item_id` of `payload.order_id`); `NotificationUserDB::get_admin_page( $args, &$total )` (all users or one `user_id`, non-archived, same search/status/sort/paging as `get_inbox_page`, share the query builder), `archive_by_ids()`; `NotificationService::get_admin_page()`, `admin_archive()`, and prime recipient users too. `get_inbox_page()` still returns nothing without a `user_id` — verify: `tests/Unit/Databases/NotificationUserDBTest.php`, `tests/Unit/Services/NotificationServiceTest.php`, phpcs.
- [x] Step 19: `UserNotificationsTemplate`, cloned from `ProfileNotificationsTemplate`: same CSS classes plus `.lp-admin-notifications`, no `data-notification-instance`, "Recipient" column, course and user suggest fields, `render_html_notifications()` checking `ROLE_ADMINISTRATOR` before any query, `allow_callback`, `admin_page_output()`. Register `instance()` in `learnpress.php` outside `is_admin()` (AJAX and Course Builder need it) — verify: `tests/Unit/TemplateHooks/Notification/UserNotificationsTemplateTest.php` (non-admin and guest get an error and no query, filters passed, escaping), phpcs, `composer dump-autoload`.
- [x] Step 20: `NotificationAjax`: `notification_admin_archive` only (no mark-as-read), data `{ recipient_ids: [] }` (positive ints, max 50), administrator only — verify: `tests/Unit/Ajax/NotificationAjaxTest.php` (guest, instructor, bad IDs, success), phpcs.
- [x] Step 21: JS `assets/src/js/admin/notifications.js` extending `ProfileNotifications`: reuse filter, check-all and delete confirm; row and bulk delete (no mark-as-read buttons) send `recipient_ids` in one request, then reload the table. Filter submit and reset also carry `course_id` / `user_id` and clear the suggest inputs. Stop the auto-run at the bottom of `profile/notifications.js` from binding this screen twice — verify: `node --test tests/Frontend/notifications.test.cjs`, `npm run build`.
- [ ] Step 22: wp-admin menu and assets. `config/wp-menus.php` (`learn-press-notifications`, `manage_options`, after `student-notes` and after `student_notes`); register script and style for screen `learnpress_page_learn-press-notifications` in `LP_Admin_Assets` (with `lp-load-ajax`, input-suggest script and styles, icon font) — verify: phpcs, build, `gulp styles && gulp mincss`; browser: menu position, filters, pagination, bulk actions, icons; instructor sees no menu.
- [ ] Step 23: Course Builder. `notifications` in `config/course-builder/menus.php` (`admin_only`); `UserNotificationsTemplate` hooks `learn-press/course-builder/notifications/layout` (returns nothing for non-admins, `admin_only` only hides the sidebar link) and enqueues the same script/style, registered in `LP_Assets` — verify: phpcs, template test; browser: `/course-builder/notifications/` as admin (check the new rewrite rule is flushed on an existing site) and as instructor.

## Phase 4 — Admin screen: own notifications only (2026-12-15)
> Why: user request + fatal (class missing from the authoritative classmap). Supersedes Steps 18-21 behaviour.
- [x] Step 24: Remove all-users queries, recipient filter/column, `notification_admin_archive` and admin JS; reuse the Profile query, scripts and actions; `composer dump-autoload` — verify: PHPUnit, `node --test`, wp-cli render.
- [ ] Step 25: Playwright check of wp-admin and `/course-builder/notifications/` (needs an admin login).

## Phase 5 — Admin filters, bell placements, shortcode and menu item (2026-12-15)
> Why: user requests after Phase 4. "Static page" = Playwright on a page built from real markup and CSS, not a logged-in site.
- [x] Step 26: Admin bulk mark read, row read/unread, type filter + `get_types()` / `learn-press/notification/types`; remove name sort (admin, Profile, DB); Profile type filter — verified: PHPUnit, `node --test`, build, PHPCS, wp-cli render.
- [x] Step 27: Bell in the Course Builder header and wp-admin bar — verified: PHPUnit, PHPCS, gulp, static page.
- [x] Step 28: CSS parity (hover, focus ring, underline, sizes, badge, `z-index`) — verified: gulp, static page; `z-index` compiled CSS only.
- [x] Step 29: `NotificationsShortcode` (legacy `LP_Shortcodes::notifications` removed) and nav menu box/item — verified: PHPUnit, PHPCS, wp-cli render, static page.
- [x] Step 30: Logged-in browser check: admin bar and Course Builder bells (open, badge, mark read), Appearance > Menus add/save, menu bell on the front end, guest view, overlap of the open dropdown.

- [x] Step 31: Notifications block `position` attribute — verified: PHPUnit, PHPCS, build. Not tried in the editor.

- [x] Step 32: Widget `position` setting — verified: PHPUnit, PHPCS. Not tried on the Widgets screen.


- [x] Step 34: Review fixes: phone bell, shared markup, refetch after delete, menu comment — verified: PHPUnit, `node --test`, PHPCS, phone width on a static page.

## Phase 6 — Settings tab (2026-12-22)
> Why: change request, spec.md "Settings tab". Each step also runs PHPCS on its changed PHP files. New PSR-4 classes: none planned.

- [x] Step 35: Fields and tab. `config/settings/notifications.php` with the options of the spec table (`checkbox`, `select`); `LP_Settings_Notifications` (id `notifications`), registered after `emails` in `AdminSettingsPage::get_tabs()`. Pro fields get `is_option => false` while `LP_ADDON_ANNOUNCEMENTS_FILE` is not defined, so saving skips them — verify: `tests/Unit/Settings/NotificationsSettingsTest.php` (IDs, defaults, retention choices, Pro fields skipped without the add-on and saved with it).
- [x] Step 36: Page layout. `html_toggle_enable()` gets `disabled` and `aria_label`; `admin_page_settings()` renders groups, rows, Pro box and cleanup buttons; `_settings-notifications.scss` imported in `admin.scss`; `assets/src/js/admin/settings-notifications.js` calls `toggleEnable()`, with its webpack entry and `LP_Admin_Assets` registration for `learnpress_page_learn-press-settings` — verify: `NotificationsSettingsTest` (toggle output unchanged without the new keys, escaping), `npm run build`, `gulp styles && gulp mincss`; browser: compare with the mockup, save each switch off then on and reload, keyboard use.
- [x] Step 37: Recipients of existing events. `NotificationService` reads the switches for `course_enrolled` (student and author; `is_manual` never the author), `course_finished` (student and author) and `order_completed` (administrators only); no recipient, no message. `html_item_type_course_action()` takes the recipient ID and picks the student or instructor wording — verify: `NotificationEventsTest` (each switch alone, both off, student is the author, manual enrolment, filter still wins), `NotificationTemplateTest`.
- [x] Step 38: `quiz_finished`. Handler on `learn-press/user/quiz-finished` for both call sites (4th argument may be missing), display rule, `get_types()` — verify: `NotificationEventsTest` (both call sites, retake creates a new message, switches), `NotificationTemplateTest` (missing quiz or result).
- [x] Step 39: `comment_reply`. On `comment_post`, save the validated `comment-post-item-course` as comment meta, then notify if approved; on `transition_comment_status` to approved, notify using that meta. Display rule, `get_types()` — verify: `NotificationEventsTest` (approved at once, approved later, spam, self-reply, guest parent, forged course ID, other post types); browser: reply to a lesson comment with moderation on and off.
- [x] Step 40: Menu bell, classic themes. Extend the `wp_nav_menu_objects` handler with its `$args`: on = append a `#lp-notifications` item when none exists, off = remove it, for the `primary` location only; `render_menu_item()` prints it — verify: `NotificationIntegrationsTest` (on/off, with and without a hand-placed item, other locations, guest); browser: Twenty Twenty-One and Eduma, desktop and mobile menu.
- [x] Step 41: Menu bell, block themes. Know the header: `render_block_core_template_part_post` / `_file` (look up the part's area) sets a flag, `render_block_core/template-part` clears it. In `block_core_navigation_render_inner_blocks`, for the first Navigation block in the header: on = append a `learnpress/notifications` block when none exists (search nested blocks too), off = remove it. Add the block to `block_core_navigation_listable_blocks` so it gets an `<li>` (WordPress 6.5+) — verify: `NotificationIntegrationsTest`; browser: Twenty Twenty-Three, Twenty Twenty-Four and Twenty Twenty-Five (header comes from a pattern), customized header, mobile overlay, footer unchanged.
- [x] Step 42: Course player bell in `popup-header.php` (template version bumped) and its styles — verify: build styles; browser: lesson and quiz pages, open dropdown not hidden behind the content, phone width, option off, guest.
- [x] Step 43: Retention. `NotificationUserDB::get_expired_rows_batch( $before_utc, $limit )` (joins messages, uses `KEY created_at`); `run_cleanup()` deletes these rows before the orphans, inside the same batch limits; `never` skips it — verify: `NotificationUserDBTest`, `NotificationMaintenanceTest` (91 and 89 days, unread rows, never, invalid value, batch limit).
- [x] Step 44: Manual cleanup. DB: read-rows batch and emptying both tables; Service `delete_read_batch()` and `delete_all()`; `NotificationAjax::notification_cleanup()` (administrator, `mode` allow-list); buttons with SweetAlert confirmation, loop for `read`, progress and errors in `settings-notifications.js` — verify: `NotificationUserDBTest`, `NotificationMaintenanceTest`, `NotificationAjaxTest` (guest, student, instructor, bad mode, remaining flag), `npm run build`; browser on a disposable database: both buttons, cancel, form not submitted.
- [x] Step 45: Acceptance pass for the settings tab: every "Settings tab" criterion in spec.md on lp.local, `.pot` regenerated, all notification PHPUnit files and `node --test tests/Frontend/notifications.test.cjs` — verify: results recorded in progress.md.
- [x] Step 46 (2026-12-24): Notification sound. Option `noti_sound`, `sound` in the `notification_count` response, `ring()` in `notifications.js` (Web Audio, no file; one ring across tabs through localStorage) — verify: `NotificationsSettingsTest`, `NotificationAjaxTest`, `node --test tests/Frontend/notifications.test.cjs`.

Add-on work, not in this plan: the four Pro features in `learnpress-announcements`, each reading its option with `LP_Settings::get_option( 'noti_pro_...', 'no' )`.

## Files to create
| File | Purpose |
|------|---------|
| `inc/Filters/Notification/NotificationMessageFilter.php` | Whitelisted message/recipient criteria |
| `inc/Filters/Notification/NotificationUserFilter.php` | Whitelisted message/recipient criteria |
| `inc/Databases/Notification/NotificationMessageDB.php` | Message persistence, dedupe and cleanup queries |
| `inc/Databases/Notification/NotificationUserDB.php` | Batched recipients, inbox, count, mutations and cleanup |
| `inc/Models/Notification/NotificationMessageModel.php` | Message snapshot model |
| `inc/Models/Notification/NotificationUserModel.php` | Recipient state model |
| `inc/Services/NotificationService.php` | API, event adapters and maintenance hooks |
| `inc/Ajax/NotificationAjax.php` | Authenticated count and mutation handlers |
| `inc/TemplateHooks/Notification/NotificationTemplate.php` | Shared bell/dropdown/list and asset entry point |
| `inc/TemplateHooks/Profile/ProfileNotificationsTemplate.php` | Private Profile integration |
| `inc/Widgets/NotificationsWidget.php` | LPWidgetBase adapter |
| `inc/Gutenberg/Blocks/Notifications/NotificationsBlockType.php` | Dynamic block adapter (`$path_block_json` pointing to `assets/src/apps/js/blocks/notifications`) |
| `assets/src/apps/js/blocks/notifications/block.json` | Required `apiVersion: 3` block metadata (must stay under `assets/src/apps/` for `gulpfile.js` release packaging) |
| `assets/src/apps/js/blocks/notifications/index.js` | Block editor registration entry |
| `assets/src/apps/js/blocks/notifications/edit.js` | Block editor preview/inspector controls |
| `assets/src/apps/js/blocks/notifications/save.js` | Dynamic block `null` save handler |
| `inc/ExternalPlugin/Elementor/Widgets/NotificationsElementor.php` | Elementor widget adapter delegating to `NotificationTemplate` |
| `assets/src/js/frontend/notifications.js` | Singleton client, polling, list and actions |
| `assets/src/scss/frontend/notifications.scss` | Standalone bell/dropdown/Profile styles (relies on `learnpress-widgets` handle for `lp-icon-font`) |
| `tests/Unit/Databases/NotificationMessageDBTest.php` | Message SQL tests |
| `tests/Unit/Databases/NotificationUserDBTest.php` | Recipient SQL tests |
| `tests/Unit/Models/Notification/NotificationMessageModelTest.php` | Message model tests |
| `tests/Unit/Models/Notification/NotificationUserModelTest.php` | Recipient model tests |
| `tests/Unit/Services/NotificationServiceTest.php` | Service contract and security tests |
| `tests/Unit/Services/NotificationEventsTest.php` | Event adapter tests |
| `tests/Unit/Services/NotificationMaintenanceTest.php` | Cleanup/lifecycle tests |
| `tests/Unit/Ajax/NotificationAjaxTest.php` | AJAX permissions and responses |
| `tests/Unit/TemplateHooks/Notification/NotificationTemplateTest.php` | Rendering/callback tests |
| `tests/Unit/TemplateHooks/Profile/ProfileNotificationsTemplateTest.php` | Owner-only tab tests |
| `tests/Unit/TemplateHooks/Notification/NotificationAssetsTest.php` | Conditional enqueue tests |
| `tests/Unit/TemplateHooks/Notification/NotificationIntegrationsTest.php` | Shared-renderer integration tests |
| `tests/Frontend/notifications.test.cjs` | Client behavior and race regression tests |
| `inc/TemplateHooks/Notification/UserNotificationsTemplate.php` | Own-notifications screen for wp-admin and Course Builder |
| `inc/Shortcodes/NotificationsShortcode.php` | `[learn_press_notifications]` |
| `assets/src/scss/admin/notifications-admin-bar.scss` | Bell styles scoped to the wp-admin bar node |
| `tests/Unit/TemplateHooks/Notification/ProfileNotificationsTableTest.php` | Profile table tests |
| `tests/Unit/TemplateHooks/Notification/UserNotificationsTemplateTest.php` | Admin-only rendering tests |
| `config/settings/notifications.php` | Phase 6: option fields |
| `inc/admin/settings/class-lp-settings-notifications.php` | Phase 6: settings tab |
| `assets/src/js/admin/settings-notifications.js` | Phase 6: switches and cleanup buttons |
| `assets/src/scss/admin/_settings-notifications.scss` | Phase 6: tab styles |
| `tests/Unit/Settings/NotificationsSettingsTest.php` | Phase 6: fields and rendering tests |
| `inc/TemplateHooks/Notification/NotificationBlockTemplate.php` | Phase 6: hooks for the header navigation of block themes |
| `tests/Unit/TemplateHooks/Notification/NotificationBlockTemplateTest.php` | Phase 6: its tests |

## Files to modify
| File | Change |
|------|--------|
| `config/table/tables-v5.php` | Add the two schemas |
| `inc/Databases/DataBase.php` | Add table name properties |
| `inc/class-lp-install.php` | Idempotent creation on existing and fresh installs |
| `learnpress.php` | Initialize Service/templates and register AJAX dispatcher; clear cron on deactivation at the existing lifecycle point |
| `config/profile-tabs.php` | Owner-only Notifications tab |
| `config/settings/permalink.php` | Notifications endpoint setting |
| `inc/TemplateHooks/CourseBuilder/CourseBuilderTemplate.php` | Bell in the header |
| `inc/Widgets/LPRegisterWidget.php` | Register classic widget |
| `config/gutenberg/block-elements.php` | Register dynamic block |
| `inc/ExternalPlugin/Elementor/lp-elementor-widgets-config.php` | Register Elementor widget in `'widgets'` (no separate `loadAjax` callback needed) |
| `inc/class-lp-assets.php` | Register conditional frontend handles/dependencies (`lp-notifications` CSS depends on `learnpress-widgets` for `lp-icon-bell-o`) |
| `webpack.config.js` | Frontend and block editor entries |
| `config/wp-menus.php` | Notifications menu and `operations` group |
| `config/course-builder/menus.php` | Admin-only Notifications menu |
| `inc/admin/class-lp-admin-assets.php` | Admin screen script and style |
| `assets/src/js/frontend/user-notifications-manager.js` | Make `ProfileNotifications` safe to extend |
| `inc/TemplateHooks/Admin/AdminSettingsPage.php` | Phase 6: register the tab |
| `inc/TemplateHooks/Admin/AdminTemplate.php` | Phase 6: `disabled`, `aria_label` in `html_toggle_enable()` |
| `inc/Services/NotificationService.php` | Phase 6: switches, new events, retention, cleanup |
| `inc/Databases/Notification/NotificationUserDB.php`, `NotificationMessageDB.php` | Phase 6: expired / read batches, empty tables |
| `inc/Ajax/NotificationAjax.php` | Phase 6: `notification_cleanup` |
| `inc/TemplateHooks/Notification/NotificationTemplate.php` | Phase 6: menu bell, new display rules |
| `templates/single-course/content-item/popup-header.php` | Phase 6: course player bell |
| `inc/Gutenberg/Blocks/SingleCourseItemElements/ItemCloseBlockType.php` | Phase 6: course player bell, block themes |
| `inc/course/lp-course-functions.php` | Phase 6: lesson comment form posts its course ID |
| `assets/src/scss/admin/admin.scss`, `webpack.config.js`, `inc/admin/class-lp-admin-assets.php` | Phase 6: assets of the tab |

## Verification
- Every step includes its own verification gate; do not build above Step 1 until actual activation/upgrade checks pass.
- PHP: `vendor/bin/phpcs --standard=phpcs.xml <file>` for every new/changed PHP file, including tests. Use `vendor/bin/phpcbf --standard=phpcs.xml <file>` only for scoped fixes; inspect the resulting diff.
- Unit tests: `vendor/bin/phpunit tests/Unit/<Area>/<ClassName>Test.php` for each listed file. Brain Monkey/Mockery and fake wpdb follow existing tests; they do not replace real MySQL or browser verification. The existing full suite has known unrelated failures per testing rules.
- Frontend: `node --test tests/Frontend/notifications.test.cjs`; `npm run build`; `gulp styles && gulp mincss`. No new JS framework/dependencies planned.
- Autoload: `composer dump-autoload` after new PSR-4 classes; inspect generated changes, do not edit generated maps manually.
- Use disposable WP data for activation/upgrade/cleanup. Record test environment and missing plugins/tooling rather than silently skipping checks.

## Open questions
- Resolved (2026-12-02): Implement on branch `noti`.
- Resolved (2026-12-02): `learn-press/notification/created` fires after recipient attachment with `( int $notification_id, int[] $inserted_user_ids, array $payload, string $type )`, passing only newly inserted user IDs so retries never duplicate downstream delivery.
- Resolved (2026-12-02): Daily WP-Cron cleanup, 30-day archived retention, maximum 500 rows per batch with bounded batches per run (filterable).  (2026-12-04: `expires_at` removed.)
- Superseded (2026-12-04): `expires_at` removed; nothing is filtered by expiry.
