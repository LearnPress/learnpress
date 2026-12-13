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

## Files to modify
| File | Change |
|------|--------|
| `config/table/tables-v5.php` | Add the two schemas |
| `inc/Databases/DataBase.php` | Add table name properties |
| `inc/class-lp-install.php` | Idempotent creation on existing and fresh installs |
| `learnpress.php` | Initialize Service/templates and register AJAX dispatcher; clear cron on deactivation at the existing lifecycle point |
| `config/profile-tabs.php` | Owner-only Notifications tab |
| `config/settings/permalink.php` | Notifications endpoint setting |
| `inc/class-lp-shortcodes.php` | Register shared-renderer shortcode |
| `inc/Widgets/LPRegisterWidget.php` | Register classic widget |
| `config/gutenberg/block-elements.php` | Register dynamic block |
| `inc/ExternalPlugin/Elementor/lp-elementor-widgets-config.php` | Register Elementor widget in `'widgets'` (no separate `loadAjax` callback needed) |
| `inc/class-lp-assets.php` | Register conditional frontend handles/dependencies (`lp-notifications` CSS depends on `learnpress-widgets` for `lp-icon-bell-o`) |
| `webpack.config.js` | Frontend and block editor entries |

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
