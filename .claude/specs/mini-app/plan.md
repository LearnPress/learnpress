# Plan — mini-app

Order: prove the containment, then data and permissions, then AI, then screens. Each step ends in a state that can be checked alone.

## Steps

### Phase 1 — Containment
- [x] Step 1: `mini-app-run.js`: class `MiniAppRunner` builds the two nested `srcdoc` documents, provides `lpApp.query()` inside, and handles messages in the parent. — verify: `tests/Frontend/mini-app-sandbox.test.cjs` shows no leak in Chromium, Firefox and WebKit, and still leaks with the one-iframe control; `tests/Frontend/mini-app-run.test.cjs` covers unknown `event.source` and unknown message types

### Phase 2 — Storage
- [x] Step 2: Create both tables: names in `DataBase.php`, SQL in `config/table/tables-v5.php`, created once in `class-lp-install.php` with the option `learn_press_tb_mini_apps_created` (same way as the notification tables) — verify: load the local site once, both tables exist, a second load runs no `CREATE`; phpcs
- [x] Step 3: `MiniAppFilter`, `MiniAppMessageFilter`, `MiniAppDB`, `MiniAppMessageDB`, `MiniAppModel`, `MiniAppMessageModel` — verify: `tests/Unit/Databases/MiniApp/*Test.php`, `tests/Unit/Models/MiniApp/*Test.php`, phpcs

### Phase 3 — Data and permissions
- [x] Step 4: `MiniAppPayload`: JSON schema, dataset catalog names and strict validation — verify: `MiniAppPayloadTest` rejects unknown keys, datasets, fields and operators, SQL in a field name, a scope override, and sizes over the limits
- [x] Step 5: `MiniAppReportDB` and `MiniAppQueryService` with the viewer scope, for `enrollments` first (including student name and email) — verify: `MiniAppQueryServiceTest` asserts the SQL for admin, instructor, co-instructor, student and guest; local rows match the Students screen for the same course
- [x] Step 6: Add `orders`, `courses`, `quiz_attempts` — verify: the same scope tests for each; order count and revenue match LearnPress Statistics for the same period and status
- [x] Step 7: `MiniAppService`: create, update, delete (messages and images too), access check, visible apps of a user; remove an erased user from `access` in `ErasePersonalData.php` — verify: `MiniAppServiceTest`, phpcs
- [x] Step 8: `MiniAppRunAjax` action `mini_app_query`: loads the published payload, or the working copy for administrators only — verify: `MiniAppRunAjaxTest` covers no access, removed access, draft requested by a non-admin, unknown query id

### Phase 4 — AI
- [x] Step 9: `MiniAppAiService`: connector status, provider choice, generation with schema, images and chat history, one retry on an invalid payload — verify: `MiniAppAiServiceTest` with a fake client, including a check that no site data is in the request; one real run with a local connector
- [x] Step 10: `MiniAppReviewService`: rule scan with one automatic fix, AI review, `review.hash`; `publish()` in `MiniAppService` enforces it — verify: `MiniAppReviewServiceTest` covers each rule, the SVG namespace, a changed payload, an unclean review without confirm, and a failed AI call
- [x] Step 11: `MiniAppAdminAjax`: generate, chat, save, publish, unpublish, delete, upload image, save settings; `$actions`, `$action_nonce` and `manage_options` on all — verify: `MiniAppAdminAjaxTest` calls every action as instructor and student and gets a permission error

### Phase 5 — Administrator screens
- [x] Step 12: `AdminMiniAppTemplate` with tabs and `html_setting()`, menus in wp-admin and the Course Builder, assets and webpack entries, `mini-app.scss` — verify: the four tabs work in both places in the browser, and only Create is in the first HTML response
- [x] Step 13: Create tab: connector guide with the `inert` chat, image upload, voice, suggestions, generating state — verify: browser check with no connector, no AI client, and a connector; the prompt is kept after an error
- [x] Step 14: My Mini Apps list: filter, table, pagination, actions — verify: browser check of search, status filter, publish, unpublish and delete
- [x] Step 15: My Mini Apps detail: title, audience, chat, preview, "Unpublished changes", Publish popup with both review results — verify: browser check at 1280×720 and 1920×1080 in both places with no page scroll; a published app does not change until published again

### Phase 6 — Viewers
- [x] Step 16: Published tab for administrators and the instructor list, with the menu hidden when there is nothing to show — verify: browser check as admin and instructor
- [x] Step 17: `ProfileMiniAppTemplate` and the Profile tab — verify: browser check as student and instructor; a student with no app has no tab; another user's profile never shows it

### Phase 7 — Finish
- [ ] Step 18: Check every acceptance criterion in `spec.md` with three real accounts, then run `/security-audit` and `/lp-code-review` on the changes — verify: results recorded in `progress.md`, no open high-severity finding

## Files to create
| File | Purpose |
|------|---------|
| `inc/Models/MiniApp/MiniAppModel.php`, `MiniAppMessageModel.php` | App and chat message |
| `inc/Databases/MiniApp/MiniAppDB.php`, `MiniAppMessageDB.php` | Queries of the two tables |
| `inc/Databases/MiniApp/MiniAppReportDB.php` | Read-only report queries |
| `inc/Filters/MiniApp/MiniAppFilter.php`, `MiniAppMessageFilter.php` | Query criteria |
| `inc/Services/MiniApp/MiniAppPayload.php` | Schema and validation |
| `inc/Services/MiniApp/MiniAppQueryService.php` | Dataset catalog and viewer scope |
| `inc/Services/MiniApp/MiniAppService.php` | App rules, access and publishing |
| `inc/Services/MiniApp/MiniAppAiService.php` | Connector and generation |
| `inc/Services/MiniApp/MiniAppReviewService.php` | Rule scan |
| `inc/Ajax/MiniApp/MiniAppAdminAjax.php`, `MiniAppRunAjax.php` | Administrator actions; run a query |
| `inc/TemplateHooks/Admin/MiniApp/AdminMiniAppTemplate.php` | Main layout, tabs, settings |
| `inc/TemplateHooks/Admin/MiniApp/AdminMiniAppCreateTemplate.php`, `AdminMiniAppMyTemplate.php`, `AdminMiniAppPublishedTemplate.php` | One per tab |
| `inc/TemplateHooks/Profile/ProfileMiniAppTemplate.php` | Profile tab |
| `assets/src/js/admin/mini-app.js`, `assets/src/js/frontend/mini-app-run.js` | Admin screens; app runner |
| `assets/src/scss/mini-app.scss` | Styles |
| `tests/Unit/**/MiniApp/*Test.php`, `tests/Frontend/mini-app-run.test.cjs`, `tests/Frontend/mini-app-sandbox.test.cjs` | Tests |

## Files to modify
| File | Change |
|------|--------|
| `learnpress.php` | Template instances, `catch_lp_ajax()` for the two Ajax classes |
| `config/wp-menus.php`, `config/course-builder/menus.php`, `config/profile-tabs.php` | Menu and tab entries |
| `inc/Databases/DataBase.php` | Table names |
| `config/table/tables-v5.php`, `inc/class-lp-install.php` | Table SQL, create once |
| `inc/admin/class-lp-admin-assets.php`, `inc/class-lp-assets.php`, `webpack.config.js` | Assets |
| `inc/WPGDPR/ErasePersonalData.php` | Remove an erased user from `access` |

## Verification
- After adding classes: `composer dump-autoload`
- Each new/changed PHP file: `vendor/bin/phpcs --standard=phpcs.xml <file>` (auto-fix with `vendor/bin/phpcbf`)
- PHPUnit by file: `vendor/bin/phpunit tests/Unit/<Area>/MiniApp/<ClassName>Test.php`
- JS: `node --test tests/Frontend/<name>.test.cjs`
- The sandbox test needs browsers once: `npx playwright install chromium firefox webkit`. It skips an engine that is not installed and says so

## Open questions
- None that block Step 1. The assumptions at the end of "Decisions" in `spec.md` apply unless changed in review
