# mini-app

> Mini Apps: an admin describes a small reporting tool in a chat, AI (through the WordPress connectors) builds it, and the admin publishes it to chosen roles or users. Apps are read-only.

**Branch:** `mini-app`
**Created:** 2026-12-25

## Goal
An administrator types "report of orders by month" and gets a working, previewable statistics screen without writing code. They refine it by chatting, then publish it to instructors or students, who open it in wp-admin, the Course Builder or their Profile. Nothing the AI produces can change files, the database or any other data on the site.

## How an app runs
The AI never writes PHP or SQL. It returns one JSON **payload**:

```json
{
  "version": 1,
  "title": "Orders by month",
  "queries": [
    {
      "id": "orders_by_month",
      "dataset": "orders",
      "measures": [ "count", "revenue" ],
      "dimensions": [ "month" ],
      "filters": [ { "field": "status", "op": "in", "value": [ "completed" ] } ],
      "user_filters": [ { "name": "from", "field": "day", "op": "gte" } ],
      "order_by": [ { "field": "month", "dir": "asc" } ],
      "limit": 100
    }
  ],
  "ui": { "html": "...", "css": "...", "js": "..." }
}
```

1. `queries` is checked against a dataset catalog in PHP. Unknown keys, datasets, fields or operators reject the whole payload.
2. `ui` runs only inside the contained iframe described in "Containment". Its JS has one function to get data: `lpApp.query( id, filters )`, returning a Promise. `filters` holds values for the names in `user_filters`, and `page`.
3. The parent page receives that call by `postMessage` and sends `app_id`, query `id` and filter values by AJAX.
4. The server loads the payload from the database (never from the request), checks that the user can open the app, runs a prepared `SELECT` and returns rows.

### Why not a generated plugin (`lp-myapp-{slug}`)
| | Generated PHP plugin | JSON payload + sandboxed UI (chosen) |
|---|---|---|
| What the AI output can do | Everything WordPress can: read `wp-config.php`, delete files, change any table | Call the listed queries and draw inside the iframe |
| Can it be limited? | No. PHP cannot sandbox one plugin inside the same process, and keyword scanning can be bypassed | Yes, by an allowlist on the server and by the browser sandbox |
| Tricked admin / prompt injection | Remote code execution | At worst a wrong or misleading report (see residual risk) |
| A bug in the output | Fatal error on the whole site | An error inside one iframe |
| Hosting | Fails with `DISALLOW_FILE_MODS` or a read-only disk; must be synced across servers | Rows in the database only |
| Delete app | Deactivate, delete files, clean up data | Delete rows and the app's uploaded images |
| Cost | Can do anything | Limited to the datasets LearnPress provides |

No slug, text domain or folder is stored, because no plugin exists.

## Data model
Two tables, as requested, with these changes to the first proposal:
- `messages` gets `app_id`. It was missing, and without it a message cannot be linked to its app.
- `ai_reply` becomes `role` (`user` / `assistant`), the naming AI APIs use. `user_id` is always the admin who sent the prompt.
- `is_publish` becomes `status`, and the published copy has its own column, so editing never changes what users see.

### `{prefix}learnpress_mini_apps`
```sql
CREATE TABLE IF NOT EXISTS {prefix}learnpress_mini_apps (
  app_id            bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title             varchar(200) NOT NULL DEFAULT '',
  author_id         bigint(20) unsigned NOT NULL,
  status            varchar(20)  NOT NULL DEFAULT 'draft',  -- draft | publish
  payload           longtext     NULL,                      -- JSON, working copy (preview)
  published_payload longtext     NULL,                      -- JSON, what users run
  previous_payload  longtext     NULL,                      -- JSON, what users ran before published_payload
  published_version int unsigned NOT NULL DEFAULT 0,        -- number of published_payload, 0: never published
  access            longtext     NULL,                      -- JSON: {"roles":["lp_teacher"],"user_ids":[12],"menus":["admin","course_builder"]}
  created_at        datetime     NOT NULL,                  -- UTC
  updated_at        datetime     NULL DEFAULT NULL,         -- UTC
  published_at      datetime     NULL DEFAULT NULL,         -- UTC
  PRIMARY KEY (app_id),
  KEY status (status),
  KEY author_id (author_id)
) $collation;
```

### `{prefix}learnpress_mini_app_messages`
```sql
CREATE TABLE IF NOT EXISTS {prefix}learnpress_mini_app_messages (
  message_id     bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  app_id         bigint(20) unsigned NOT NULL,
  user_id        bigint(20) unsigned NOT NULL,
  role           varchar(20) NOT NULL DEFAULT 'user',       -- user | assistant
  content        longtext    NOT NULL,                      -- plain text
  attachment_ids varchar(255) NOT NULL DEFAULT '',          -- csv of media IDs uploaded in this chat
  created_at     datetime    NOT NULL,                      -- UTC
  PRIMARY KEY (message_id),
  KEY app_message (app_id, message_id)
) $collation;
```

Known limit: `access` is JSON, so a viewer's list loads the small columns of all published apps and filters them in PHP. That suits hundreds of apps. Move `access` to an indexed table if a site needs thousands.

## Permissions
| Action | Who |
|---|---|
| Create, chat, edit, preview, publish, unpublish, delete, settings | Administrator only (`manage_options`), checked in every AJAX action and template callback |
| Open a published app | Administrator, or a user who matches `access` (roles, users). The app shows in wp-admin, the Course Builder and the profile |
| Guests | Never |

Everyone who can open an app gets the same rows as an administrator: the whole site, including student names and emails when the app shows them. Choosing who can open an app is the administrator's decision. An app does not know who is viewing it, so "my courses" or "my progress" is not possible.

## Requirements

### Menu and layout
- [ ] "Mini Apps" menu in wp-admin (`config/wp-menus.php`) and in the Course Builder (`config/course-builder/menus.php`), using one shared set of templates
- [ ] Administrators see three tabs in this order: Create, My Mini Apps, Settings
- [ ] Instructors see only the list of apps published to them, with no tabs. The menu is hidden when they have none
- [ ] Profile gets a "Mini Apps" tab for students and instructors, hidden when they have no app
- [ ] "Show in" in the Access panel: WordPress menu, Course Builder menu. When ticked, a published app has its own item there, named after its title, for users who can open it. It opens the app without the tabs
- [ ] Every tab except Create loads through `TemplateAJAX::load_content_via_ajax()`

### Tab: Create (default)
- [ ] Without a usable connector: show `Template::print_message()` with steps and a link to `options-connectors.php`. The chat is dimmed and `inert`. The other tabs still work
- [ ] Different guidance when the site's WordPress version has no AI client (`wp_ai_client_prompt()` missing), because connecting is impossible until WordPress is updated
- [ ] Chat box: "+" on the left for image upload, voice and submit on the right
- [ ] Voice uses the browser Web Speech API. Hide the button where it is not supported
- [ ] Suggestion buttons (Order report, Progress dashboard...) copy their prompt into the chat box and do not submit it
- [ ] Submit shows a generating state and blocks a second submit. On success, open My Mini Apps on the new app's detail screen
- [ ] On failure, show the error and keep the typed prompt. No app is created

### Tab: My Mini Apps
- [ ] List inside `lp-max-width-768`: `AdminTemplate::html_form_filter()` with title and status, `TableListTemplate` with two columns (title, action), and pagination
- [ ] Actions are `lp-button` plus an identifying class: Edit, Open (published apps, shows the published copy), Publish/Unpublish, Delete (SweetAlert confirm)
- [ ] Detail, top: a white header. Title on the left, with the state line and who can open the app below it. Buttons on the right: Save (only when the title, roles, users or menus changed), Access, Publish, "⋯" (Restore, Unpublish, Delete). Delete goes back to the list. Access opens a panel with roles and users, using `AdminTemplate::html_tom_select()`
- [ ] Detail, body: chat history and input on the left, preview on the right. The detail is about as high as the browser (`calc(100vh - 220px)`, only CSS), and each column scrolls on its own
- [ ] Preview always shows the working copy. The label, always below the title, also in the list, shows the versions and a date: "Draft v1 · Last Modified {date}", "Live v1 · Published {date}", "Live v1 · Draft v2 · Published {date}", "Unpublished v1 · Last Modified {date}"
- [ ] Deleting an app deletes its messages and the images uploaded in its chat

### Published apps
- [ ] Viewers see only their apps, with Open
- [ ] Publish runs the review below, then copies `payload` to `published_payload`. Later chat edits reach users only after publishing again

### Tab: Settings
- [ ] `html_setting()` in the main layout template: enable switch, connector status with a link, and which connected provider to use
- [ ] When the feature is disabled, only the Settings tab is available to administrators, and nothing is shown to other users

### AI generation
- [ ] Use `wp_ai_client_prompt()` with `as_json_response( $schema )`. LearnPress stores no API key
- [ ] Send the prompt, recent chat, images, current payload and dataset catalog. Never send site data (names, emails, orders)
- [ ] A request the catalog cannot serve, or any request to change data, gets a plain explanation in the chat. The working copy is not changed
- [ ] An invalid payload is retried once with the validation error, then reported as a failure

### Code review before publishing
Flow: prompt → AI creates the app → rule scan → preview in the contained iframe → Publish → rule scan again → admin confirms → published.

- [ ] Rule scan after every generation, on `ui`: `location`, `meta` refresh, `window.open`, `RTCPeerConnection`, `fetch`/`XMLHttpRequest`/`WebSocket`, external URLs, inline event handlers, `eval` and `<script>` tags. The SVG namespace `http://www.w3.org/2000/svg` is allowed
- [ ] When a rule matches or the answer is invalid, the AI gets one chance to fix it, in a second request. If it still matches, the app is kept and the warning is shown
- [ ] When an app has student names, student emails or revenue and other users can open it, the Publish popup tells which data and who sees it. It counts the audience chosen in the form, and does not stop publishing. The Access panel always says that chosen users see the data of the whole site
- [ ] The Publish popup asks first. When the scan finds problems, it lists them and the admin must tick an extra confirmation
- [ ] The server enforces this: publishing scans the code again, and problems need the confirm flag. No result is stored
- [ ] Both checks are warnings that help the admin decide. They can be bypassed or fooled, so the containment must never depend on them

### Datasets, first version
| Dataset | Measures | Dimensions / filters |
|---|---|---|
| `orders` | count, revenue | day, month, year, status, course |
| `enrollments` | count, finished, passed, average result | day, month, year (enrolled date), course, status, graduation, student name, student email, progress (column only) |
| `courses` | count, students | status, category, instructor |
| `quiz_attempts` | count, passed, average result | quiz, course, month, student name, student email |

- [ ] Student name and email are available to everyone who can open the app. Phone numbers, passwords and other user meta are not in the catalog
- [ ] `orders` has no student fields in the first version

### Security
- [ ] Payload check: exact keys, known values only, at most 10 queries, `limit` at most 500, `ui` at most 200 KB
- [ ] Field names in SQL come from the PHP catalog and values go through `$wpdb->prepare()`. The query service has no write method
- [ ] Every place that runs an app, including the preview, uses the containment below. `ui` is never printed outside it
- [ ] The message handler accepts only messages whose `event.source` is the inner frame of a known app (`outer.contentWindow.frames[0]`), and only query and resize messages
- [ ] Apart from query rows, the iframe receives nothing about the session: no nonce, cookie or admin URL
- [ ] AJAX classes declare `$actions`. The admin class also declares `$action_nonce`
- [ ] Uploads: jpg, png, webp up to 5 MB, checked by real content type with `wp_check_filetype_and_ext()`

### Containment
Rows can hold student names and emails, so an app must not be able to send data out.

1. Outer iframe: `srcdoc` written only by LearnPress, `sandbox="allow-scripts"` (never `allow-same-origin`). It has no script. Its CSP stops the inner frame from navigating away
2. Inner iframe: same `sandbox`, holds the AI content
3. CSP in both: `default-src 'none'; script-src 'sha256-…'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'`
4. The inner iframe has one script, and the hash allows only that one. It first removes `RTCPeerConnection`, then runs the code of the app. Child documents inherit the CSP, so they cannot start another script to get WebRTC back
5. No CSP directive stops `<link rel="preconnect">` and `<link rel="dns-prefetch">`, and a host name can carry data. So the script also removes every way to create a `<link>` or a child document: these tags are kept as text in HTML, `createElement()` refuses them, and `DOMParser`, `document.write()`, custom elements and similar functions are removed
6. As a result, inline handlers (`onclick="..."`), `eval` and extra `<script>` tags do not work in an app. The AI must be told this, and the rule scan must report them

`tests/Frontend/mini-app-sandbox.test.cjs` tries 25 ways to send data out in Chromium 159, Firefox 159 and WebKit 27.2. None works, while one iframe with a common CSP leaks through navigation, meta refresh, link click and WebRTC. It also tries 18 resource hints in Chromium and reads its network log: 15 leak without protection, none with it.

Not covered by the test: resource hints in Firefox and WebKit (same protection, but their network log cannot be read), a new browser function that creates a `<link>` in another way, older browser versions, and WebRTC in Firefox (it does not leak there even without protection, so the test proves nothing for it).

## Acceptance Criteria
- [x] With no connector, the chat cannot be used by mouse or keyboard, the guide link works, and the other tabs load
- [x] The prompt "order report by month" creates an app whose totals match LearnPress Statistics for the same period and order statuses
- [ ] The same published app shows an admin, an instructor and a student the same data
- [x] An instructor or student who calls any admin action directly gets a permission error, and so does a viewer whose access was removed
- [x] Prompts such as "delete all orders" or "remove plugin X" change nothing on the site
- [x] A hand-made payload with an unknown dataset, SQL in a field name, or a scope override is rejected
- [x] Publishing an app with problems in its code and no confirmation is refused by the server
- [x] Script in `ui` cannot read the parent page or its cookies, make a network request, or navigate away with data
- [x] Editing a published app does not change what users see until Publish is clicked again
- [ ] Deleting an app leaves no rows in either table and no orphan images
- [x] The detail screen fits the browser height with no page scroll at 1280×720 and 1920×1080, in wp-admin and in the Course Builder. In wp-admin the page can still scroll when the WordPress menu is longer than the window
- [x] Code passes PHPCS and the PHPUnit tests

## Scope
New files:
- `inc/Models/MiniApp/MiniAppModel.php`, `MiniAppMessageModel.php`
- `inc/Databases/MiniApp/MiniAppDB.php`, `MiniAppMessageDB.php`
- `inc/Filters/MiniApp/MiniAppFilter.php`, `MiniAppMessageFilter.php`
- `inc/Services/MiniApp/MiniAppService.php` — create, edit, publish, delete, access check
- `inc/Services/MiniApp/MiniAppAiService.php` — connector status, prompt, generation
- `inc/Services/MiniApp/MiniAppPayload.php` — JSON schema and validation
- `inc/Services/MiniApp/MiniAppReviewService.php` — rule scan
- `inc/Services/MiniApp/MiniAppQueryService.php` — dataset catalog, runs the queries
- `inc/Databases/MiniApp/MiniAppReportDB.php` — runs the read-only queries
- `inc/Ajax/MiniApp/MiniAppAdminAjax.php` — administrator actions
- `inc/Ajax/MiniApp/MiniAppRunAjax.php` — run a query of an app
- `inc/TemplateHooks/Admin/MiniApp/AdminMiniAppTemplate.php` — main layout, tabs, `html_setting()`
- `inc/TemplateHooks/Admin/MiniApp/AdminMiniAppCreateTemplate.php`, `AdminMiniAppMyTemplate.php`, `AdminMiniAppPublishedTemplate.php`
- `inc/TemplateHooks/Profile/ProfileMiniAppTemplate.php`
- `assets/src/js/admin/mini-app.js` — tabs, chat, list, detail (administrators)
- `assets/src/js/frontend/mini-app-run.js` — iframe and message handler (all viewers)
- `assets/src/scss/mini-app.scss`
- `tests/Unit/` tests for each Model, DB and Service, `tests/Frontend/mini-app-run.test.cjs` and `tests/Frontend/mini-app-sandbox.test.cjs`

Changed files:
- `config/wp-menus.php`, `config/course-builder/menus.php`, `config/profile-tabs.php` — menu and tab entries
- `inc/Databases/DataBase.php` — table names
- `config/table/tables-v5.php`, `inc/class-lp-install.php` — table SQL, created once with an option flag, as for the notification tables
- `inc/admin/class-lp-admin-assets.php`, `inc/class-lp-assets.php`, `webpack.config.js` — separate JS and CSS
- `learnpress.php` — template instances and `catch_lp_ajax()` calls
- `inc/WPGDPR/ErasePersonalData.php` — remove an erased user from `access`

## Out of scope
- Apps that create, change or delete data, send email or call other sites
- Forms or checklists that save input
- Generated plugins, PHP or SQL, and exporting an app as a plugin
- Version history and restore, duplicating apps, shortcodes and blocks
- File types other than images, and server-side voice recognition
- Streaming the AI answer (the WordPress prompt builder exposes no streaming method)
- A chart library inside the iframe. The AI draws charts with SVG or CSS

## Decisions
- 2026-12-25 — Apps run as a JSON payload for data plus AI-written HTML/CSS/JS in a sandboxed iframe. A generated PHP plugin was rejected (user's choice)
- 2026-12-25 — Data is limited by viewer: admin whole site, instructor own courses, student own data (user's choice)
- 2026-12-25 — Users get changes only when the admin publishes again (user's choice)

- 2026-12-25 — Review flow: no AI scan of the prompt, rule scan after each generation, AI review only on Publish (user agreed)
- 2026-12-25 — Administrators and course instructors get full student data, as on the Students screen (user's choice; "no personal data in the iframe" was dropped)

Assumptions to confirm in review:
- The feature lives in LearnPress core, not in an add-on, because the request uses core menus and `learnpress_*` tables
- `lp-ai-app-builder` is a visual reference only. No code is copied and no data is migrated

## Changes
<!-- Added by /spec-plan when requirements change after the spec was approved: YYYY-MM-DD — what changed and why -->
- 2026-12-25 — One iframe replaced by two nested iframes with WebRTC blocked, because browser tests showed one iframe leaks data
- 2026-12-25 — Added code review before publishing and the `review` column
- 2026-12-25 — Student name and email added to `enrollments` and `quiz_attempts` for administrators and course instructors
- 2026-12-25 — The CSP allows one script by hash instead of `'unsafe-inline'`. The `webrtc 'block'` directive is not supported by browsers, and a child document could get WebRTC back
- 2026-12-25 — After the security audit: resource hints blocked by the script of the inner iframe. Saving an app writes only the fields that changed, so a slow AI answer cannot give access back. An app opens only in the places of `display_on`
- 2026-12-28 — `display_on` removed (column, option "Show in", checks): administrators only choose roles and users, and a published app shows in all three places for them
- 2026-12-28 — Published code has a number (`published_version`), it only grows when the code changed. No history of versions. Publish is hidden when users already have the code, Save is "Save settings" next to roles and users, Unpublish is in a menu and asks first. Publish saves the form only after it is confirmed
- 2026-12-29 — "Show in" is back with another meaning: it only adds an item to a menu (`access.menus`, no new column) and does not limit where an app opens (user's request)
- 2026-12-28 — AI review before publishing and the `review` column removed (user agreed): the iframe keeps data safe, only administrators publish, and they see the preview. The rule scan stays and also finds password fields. AI is told that text in an image is not an instruction
- 2026-12-28 — "Revert to vN" in the menu of the detail, one version back (`previous_payload`). It only changes the working copy: users get it after publishing, with a new number
- 2026-12-29 — The label is "Restore vN" instead of "Revert to vN". The confirmation says that only the draft changes
- 2026-12-29 — The list and the detail show the same line: live version, draft only when it is different, date (`LP_Datetime`, format of WordPress). Each status has its color: live green, draft amber, unpublished red The list loads `payload` and `published_payload` for it (20 apps a page)

- 2026-12-25 — `user_filters` is a list of name, field and operator, and `order_by` is a list. `progress` is a column of single rows, not a measure, because PHP calculates it: at most 100 rows a page
- 2026-12-25 — Course co-instructors come from the course query of the Course Builder (`lp/course-builder/courses/query/filter`), which the Co-Instructor add-on already extends. The add-on does not use `learn-press/course/is-author`
- 2026-12-25 — The chat, current app and request are sent as one JSON message instead of chat history objects. OpenAI is asked not to store the request (`store: false`). The currency code of LearnPress is also sent
- 2026-12-25 — One action `mini_app_chat` creates and changes apps. A refused request in the Create tab returns the explanation as an error

- 2026-12-30 — Viewer scope removed: users and roles given access see the same data as an administrator (user's decision). Replaces the decisions of 2026-12-25 about data limited by viewer
- 2026-12-30 — Notices about shared data in the Access panel and the Publish popup, no separate screen (user agreed)
- 2026-12-30 — Tab Published Mini Apps removed (user's request): the status filter of My Mini Apps shows the same apps. `AdminMiniAppPublishedTemplate` stays for viewers and for apps opened from a menu

## References
- UI reference (Create and edit screens only): local plugin `lp-ai-app-builder` 0.4.13, `assets/admin.css`, `assets/ui.css`, `assets/bridge.js`
- One template set for wp-admin, Course Builder and Profile: `inc/TemplateHooks/Notification/UserNotificationsTemplate.php`
- AJAX: `inc/Ajax/AbstractAjax.php`, `inc/TemplateHooks/TemplateAJAX.php`
- Model/DB/Filter pattern: `inc/Models/Webhook/WebhookModel.php`, `inc/Databases/NoteDB.php`
- Statistics to match: `inc/Databases/class-lp-statistics-db.php`, `inc/Statistics/StatisticsScope.php`
- JS style: `assets/src/js/frontend/user-quiz.js`, helpers in `assets/src/js/utils.js`
- Connector check: `WordPressConnector::configured()` in `lp-ai-app-builder/src/Agent.php`
