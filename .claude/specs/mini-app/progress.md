# Progress — mini-app

**Status:** 🟡 In progress
**Branch:** `mini-app`
**Started:** 2026-12-25
**Last updated:** 2026-12-30

## Resume here
<!-- Rewritten at the end of every session. Read this first. -->
- **Next action:** Step 18, last criterion: delete Mini Apps 5, 6 and 7 in My Mini Apps on `lp.local`, then check that `learnpress_mini_apps` and `learnpress_mini_app_messages` have no rows of them and their images are gone. Then tick it and set Status to Done
- **Half-done work:** none.
- **Unverified:** the new notices in the Access panel and the Publish popup, and an app opened by a student with the data of the whole site (2026-12-30). the label "Restore vN", the state line and the new header of the detail were not checked in the browser (2026-12-29). Mini Apps is committed on the branch `mini-app` (2026-12-28), not pushed. Real deletion from the list was not run in the browser (request simulated, service unit-tested). The microphone was tested with a fake `SpeechRecognition`
- **To look at:** "Show in" of the Access panel: save, reload, open the app from both menus. Also new style of all tabs, Save in Settings, and Save in the detail without "Show in", logged in, in wp-admin and the Course Builder
- **Test data left on `lp.local`:** Mini Apps 5, 6 and 7 (drafts), to delete in My Mini Apps

## Decisions
- See "Decisions" in `spec.md`

## Blockers / Notes
- Any change to the iframes or the CSP in `mini-app-run.js` needs a new run of `mini-app-sandbox.test.cjs`
- If `vendor/bin/phpunit` is missing, a release build removed the dev packages: run `composer install`
- Tables created before 2026-12-28 still have the unused columns `display_on` and `review` (harmless), and need the new column: `ALTER TABLE wp_learnpress_mini_apps ADD COLUMN published_version int(10) unsigned NOT NULL DEFAULT 0 AFTER published_payload`, then set it to 1 where `published_payload` is not null. Done on `lp.local`. Also needed: `ADD COLUMN previous_payload longtext NULL AFTER published_payload`
- `phpcs` reports 8 older errors in `DataBase.php`, on lines Mini Apps did not add
- `phpcs` also reports older errors in `ErasePersonalData.php:249` and `learnpress.php:1182`
- Orders with several users (`_user_id` is a list) are not shown to students
- One AI answer took 22–53 seconds with OpenAI. Each request makes one AI call: `mini_app_chat`, then `mini_app_chat_fix` only when the answer has problems. A server limit below one answer still cuts it: the prompt is kept
- Images are uploaded when the prompt is sent. If AI fails and the administrator gives up, they stay in the media library (post meta `_lp_mini_app_id` = 0)
- LearnPress answers AJAX at `init` 11, WordPress connects AI at `init` 15–20. `MiniAppAdminAjax` is caught at 21. Tabs loaded by TemplateAJAX get the state of AI from the page (`ai_status`). Settings is printed with the page, only its save uses AJAX
- Course Builder slug is `mini-app`: `lp-ai-app-builder` already uses `mini-apps`, so both menus show when it is active
- Not part of Mini Apps: the version line in `learnpress.php`, `languages/learnpress.pot`, `tests/Unit/Jwt/`. Keep them out of Mini Apps commits

## Log
<!-- Newest first. One entry per session or step: what was done + how it was verified. Keep each entry ≤ 5 lines. -->
- 2026-12-30 — Tab Published Mini Apps removed: tab, its AJAX callback `render_html`, `$tab` of `html_list()`, CSS. Name and logo in the tab bar removed too. Open is next to Edit in My Mini Apps, for published apps. PHPUnit, phpcs and ESLint pass, not checked in the browser.
- 2026-12-30 — Viewer scope removed: everyone who can open an app gets the data of the whole site. `get_scope()` and `SCOPE_*` are gone, the AI is told that "my ..." apps are not possible. PHPUnit of Mini Apps and phpcs pass, queries run on `lp.local`.
  Notices: a line in the Access panel, and `get_sensitive_notice()` in the Publish popup (names, emails, revenue, and who sees them). Unit test and ESLint pass, not checked in the browser.
- 2026-12-30 — "Mini Apps" has its own group `mini_apps` after `system` in the menu of wp-admin (`config/wp-menus.php`), no longer in `operations`. Apps with their own item follow it.
  Menu printed on `lp.local` with WP-CLI, `AdminMiniAppPublishedTemplateTest` and phpcs pass. Not checked in the browser.
- 2026-12-29 — "Show in" in the Access panel: item with the title of the app in the WordPress menu and the Course Builder menu (`access.menus`, `get_menu_items()`). Administrators also open `?mini_app=ID` without the tabs.
  PHPUnit, phpcs and ESLint pass. Menus printed on `lp.local` with WP-CLI and a fake app. Saving the checkboxes was not checked logged in.
- 2026-12-29 — Icons are `lp-icon-*` now, `html_icon()` removed. Only the microphone is still SVG: the font has no such icon. `MiniAppAdminAjax` and `MiniAppRunAjax` use `LearnPress\Helpers\Response`.
  PHPUnit of Mini Apps, phpcs and ESLint run, sample page checked in Chrome, not logged in.
- 2026-12-29 — `fitDetail()` removed: the height of the detail is only CSS now, it does not have to be exact.
  ESLint clean, checked in Chrome with a sample page, not logged in.
- 2026-12-29 — Header of the detail in two lines: title and buttons, then state and who can open the app (`get_access_label()`). Roles and users are in the panel of the Access button. Save is only shown when something changed. Delete is in the "⋯" menu and goes back to the list.
  PHPUnit of Mini Apps pass, phpcs and ESLint clean. The real JS was run in Chrome with the form printed by PHP and simulated AJAX. Not checked logged in.
- 2026-12-29 — Detail: title, state, roles and users are in a white bar as wide as the frame, with a border below. Chat and preview stay on grey. Shorter hint below the settings.
  phpcs clean, layout checked in Chromium with a sample page and the compiled CSS, not logged in.
- 2026-12-29 — Published Mini Apps uses the list of My Mini Apps, `html_list( $args, $tab )`: title filter and state line too. No status filter and no Delete there. The list of viewers is unchanged.
  PHPUnit of Mini Apps pass, phpcs and ESLint clean. Not checked in the browser.
- 2026-12-29 — State line "Live v1 · Draft v2 · Published {date}" (or "Last Modified {date}" when users cannot open the app) below the title in the list and the detail (`html_state()`), one color for each status. The list now also knows changes that are not published.
  PHPUnit of Mini Apps pass and phpcs clean, run in a temporary copy with dev packages. Not checked in the browser.
- 2026-12-29 — Label "Revert to vN" is now "Restore vN". Only the draft changes, as the confirmation says. Code names (`revert`, `mini_app_revert`) are unchanged.
  `languages/learnpress.pot` still has the old text.
- 2026-12-28 — Full screen did nothing in wp-admin when an add-on (SCORM) also called its copy of `fullScreenView()`: two toggles. The click is now handled in the capture phase and stopped. Buttons of the frame have the same size in wp-admin and the Course Builder.
  Reproduced and checked in Chromium with the real script of SCORM, simulated AJAX, not logged in.
- 2026-12-28 — "View full screen" on the preview of the detail, with `lpUtils.fullScreenView()`. The target is a frame around the preview, because an answer of AI replaces the content of the preview. Esc closes it, also when the focus is in the app (message `lp-mini-app-escape`).
  phpcs and ESLint clean, checked in Chromium with simulated AJAX, not logged in.
- 2026-12-28 — Warning while AI works: a popup when another tab is opened from the detail (also with Back), the warning of the browser when the page is left (detail and Create).
  phpcs and ESLint clean, checked in Chromium with simulated AJAX, not logged in.
- 2026-12-28 — Every button has `lp-button`, so loading is the shared `.lp-button.loading`: Send, Filter and Reset too. An action of the "⋯" menu loads on the "⋯" button, because the menu closes.
  phpcs and ESLint clean, checked in Chromium with the CSS of wp-admin and of the Course Builder, simulated AJAX, not logged in.
- 2026-12-28 — Chat of the detail and of Create: the message shows right away with moving dots until AI answers. After an error it goes back to the input. Enter sends, Shift+Enter adds a line.
  ESLint clean, checked in Chromium with simulated AJAX, not logged in.
- 2026-12-28 — "Revert to vN" in the menu: a draft goes back to the published version, without a draft to the one before. The revert is written in the chat. Apps published before today get their first earlier version at the next publish with new code.
  PHPUnit of Mini Apps pass, phpcs and ESLint clean, checked in Chromium with simulated AJAX, not logged in.
- 2026-12-28 — Lists sorted newest first: My Mini Apps by creation (`app_id`), Published Mini Apps and the list of viewers by `published_at`. Checked on the database of `lp.local`.
- 2026-12-28 — AI review and the column `review` removed. Publish scans the code again on the server, the popup asks first and lists problems. New rule "password field", AI is told to ignore instructions in images.
  10 Mini App PHPUnit files and `LPInstallTest` pass, phpcs and ESLint clean. Both popups checked in Chromium with the real JS and simulated AJAX. The new sentences for AI were not tried with a real request.
- 2026-12-28 — Version numbers: column `published_version`, state label, "Publish vN", "Save settings", menu with Unpublish and its confirmation. Back button of the detail removed, the tab My Mini Apps opens the list. `fitDetail()` counts borders.
  10 Mini App PHPUnit files and `LPInstallTest` pass, phpcs and ESLint clean. The real JS was run in Chromium with simulated AJAX: chat, cancel, publish, unpublish. Not checked logged in.
- 2026-12-28 — `display_on` removed from the table, model, filter, service, AJAX, detail form, JS and tests. Access is only `access` (roles, users), `place` is only used for the links of a viewer.
  All 10 Mini App PHPUnit files and `LPInstallTest` pass, phpcs clean (run in a copy with dev packages). JS and CSS built. Not checked in a logged-in browser.
- 2026-12-25 — Tab Create restyled like the Create screen of `lp-ai-app-builder` (icon, "What’s on your mind?", composer, suggestions with icons). `html_chat_box()` is shared, so the chat of the detail has the new look too.
  Frame and tabs of administrators restyled like `#lpab-app` and `.lpab-nav`, with its brand and icons (own `<nav>`: `html_nav_tabs()` removes SVG).
  Settings restyled like `.lpab-content` (title, one card for each setting).
  Greens of the addon replaced with purples based on `--lp-mini-app-accent`.
  The lists of My Mini Apps and Published Mini Apps are centered too (CSS only, not checked in a browser).
  phpcs clean. Template rendered with WP-CLI and checked in a static page at 1280 and 390 px. Not checked: the logged-in screens of wp-admin and the Course Builder.
- 2026-12-25 — Last criterion checked again: the user reported Mini Apps 5, 6 and 7 as deleted, but the database of `lp.local` still has them with their messages (also 8, 9 and 10, made by the user). No cause found in the code.
  The Delete button sends `mini_app_delete` in wp-admin and the Course Builder (request stopped in the browser). `MiniAppService::delete()` removes the app and all its messages and nothing else (real database, rolled back). Image removal is only unit-tested.
- 2026-12-25 — Step 18: `/security-audit` and `/lp-code-review` run. All high findings fixed: resource hints could send data out, a slow AI answer wrote back old access and status, top-level `await` broke an app.
  Also fixed: `display_on` checked when an app opens, one row for each order in lists, limit 100 with progress is refused instead of cut, `{users}` in a search value, prompt length in characters, false warning for `i<n;`.
  All 10 Mini App PHPUnit files pass, runner 9 and containment 4 pass, phpcs and ESLint clean. Save race checked on the real database. Both JS builds checked on `lp.local`.
  12 of 13 acceptance criteria verified. Not fixed (minor): UTC dates use the current `gmt_offset`, so rows near midnight can move one day on sites with daylight saving time.
- 2026-12-25 — Steps 16–17 done: viewer screen in `AdminMiniAppPublishedTemplate`, `ProfileMiniAppTemplate`, menus shown only with an app, new filter `learn-press/course-builder/sidebar/menus`. PHPUnit: `AdminMiniAppPublishedTemplateTest` 5 pass. phpcs clean.
  Browser with 4 accounts: administrator, instructor and student get 3 different scopes in the same app. A student without an app has no tab, and the tab never shows in the profile of another user.
  After unpublishing: menus and tabs are gone, wp-admin page 403, and a page left open gets a permission error on its next query.
- 2026-12-25 — Steps 12–15 done: administrator screens in wp-admin and the Course Builder, chat split into one AI call per request. PHPUnit: AiService 7, Service 5, AdminAjax 8, all pass. phpcs and ESLint clean.
  Browser (AI simulated): Create, detail, publish popup, list and settings pass in wp-admin, and all but the settings switch in the Course Builder. No page scroll in the Course Builder at 1280×720 and 1920×1080. In wp-admin only the long menu scrolls.
  Real OpenAI over HTTP: app created in 22.5 s, reviewed in 2.6 s. Before the fix, AI was "not connected" in every AJAX request.
  Fixed in shared code: `AdminTemplate::html_tom_select()` printed `data-save`, but the script reads `data-saved`.
- 2026-12-25 — Steps 9–11 done: AI service, review service, publish, admin actions. PHPUnit: AiService 7, ReviewService 5, AdminAjax 6, all pass. phpcs clean.
  Real OpenAI run: report created with totals equal to the database, color taken from an image, "delete orders / remove plugin" refused with the app unchanged, hidden redirect found by the AI review but not by the rules. No email or real name of a user in the 6 requests.
  Real HTTP: instructor and student refused on 4 admin actions, missing action nonce refused, fake PNG and SVG refused. The created app runs in the real iframe in Chromium without errors. Test data was removed.
- 2026-12-25 — Steps 4–8 done: payload validation, reports with viewer scope, app service, GDPR erase, `mini_app_query`. PHPUnit: Payload 4, QueryService 6, Service 5, RunAjax 4, all pass. phpcs clean on new files.
  On `lp.local`: 534 queries (each dataset, field, operator, 3 viewers) without error. Totals of all 4 datasets match separate calculations for admin, instructor and student, daily revenue of 2026-12 matches Statistics.
  Real AJAX requests as admin, instructor, student, user without access and guest gave the right rows or an error. Temporary app and sessions were removed.
- 2026-12-25 — Steps 2–3 done: both tables, filters, DB classes, models. PHPUnit: `MiniAppDBTest` 7, `MiniAppModelTest` 5, `LPInstallTest` 2, all pass. phpcs clean on the new files.
  On `lp.local`: tables and indexes created as designed, and a real create/read/update/delete round trip passed and left no rows.
  Saving an app loaded with `MiniAppFilter::LIST_FIELDS` does not clear its JSON columns.
- 2026-12-25 — Step 1 done: `mini-app-run.js`, webpack entry, `mini-app-run.test.cjs` (8 pass), `mini-app-sandbox.test.cjs` (25 attacks, no leak in 3 engines; control leaks). ESLint clean. A production build of the file was run in the 3 engines.
  Found and fixed: `webrtc 'block'` does nothing in browsers, and a `srcdoc` child could use WebRTC. The first containment test did not try that.
- 2026-12-25 — Spec updated and plan created. Containment tried in Chromium 159, Firefox 159 and WebKit 27.2: two nested iframes leaked in none of 19 attempts (corrected in Step 1)
