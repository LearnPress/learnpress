# Progress — rest-api-v2

**Status:** 🟢 Done — all 10 steps complete
**Branch:** `rest`
**Started:** 2026-12-03
**Last updated:** 2026-12-23

## Resume here
<!-- Rewritten at the end of every session. Read this first. -->
- **Next action:** review and commit the 2026-12-29 JWT secret fix (see Log); open items from the 2026-12-04 review: JWT scope (all REST routes vs only `lp/v2`, decide + note in spec), Polylang/WPML check (g), possible N+1 queries in list/curriculum
- **Half-done work:** none
- **Uncommitted / unverified:** 2026-12-29 fix in `inc/RestApi/Auth/JwtManager.php`, `inc/jwt/includes/class-jwt-public.php`, `tests/Unit/Jwt/LPJwtPublicTest.php` (unit-tested, not checked on a live site)

## Decisions
- Read-only API: always `publish`, no `status` param, no editor branch (see spec Changes 2026-12-03)
- Category/tag fix was already in commit `4c45d09bc` (`EXISTS` subqueries on `tx.term_id` + taxonomy). Step 1 only adds tests
- Course queries go through `CourseService::get_list_courses()` (confirmed 2026-12-03), not `Courses::get_list_courses()`
- JWT: v1-compatible claims, default expiry `WEEK_IN_SECONDS` (same as v1 `lp_jwt_auth_expire`)
- Response format: option B, the `LearnPress\Helpers\Response` envelope `{ status, message, data }`, with the correct HTTP code; WP core errors on `lp/v2` converted via `rest_post_dispatch`; no `X-WP-Total` headers
- Multilingual: `GET /courses` takes a `lang` param and fires `learn-press/services/courses/handle_params_for_query_list_courses` with whitelisted params (`lang` + `pll-current-lang`); Polylang/WPML do the filtering
- Strauss: composer script on post-install/update, pinned phar in `vendor/bin/`, output `vendor/prefixed/` not committed, `delete_vendor_packages: true`; `firebase/php-jwt` stays in `require` (not dev)

## Blockers / Notes
- `ListCoursesTemplate::render_courses()` was moved back to `LP_Course_Filter` + `Courses::get_courses()` (commit `64b3bf2ef`). It does not affect v2, but the archive regression check in Step 10 has to cover both paths
- `CourseJsonFilter::$is_sale` / `$is_feature` are typed properties with no default. Do not read them directly in v2 (use `! empty()`)

## Log
<!-- Newest first. One entry per session or step: what was done + how it was verified. Keep each entry ≤ 5 lines. -->
- 2026-12-29 — Security (PARASYTE-2026-LEARNPRESS-1): v1 accepted tokens signed with the wp-config-sample.php phrase. v1 now takes its key from `JwtManager::get_secret_key()` (public), read per request; the method also refuses `SECURE_AUTH_KEY` equal to `AUTH_KEY` (sample phrase in any language). 142 tests in `tests/Unit/Jwt` + `tests/Unit/RestApi` pass, phpcs clean. Not verified live
- 2026-12-23 — Token revocation fixes: `_lp_password_reset_at` was read but never written, now saved on `wp_set_password` and `profile_update` (only when the hash changes); v1 token reloads the user so a password rehash at login does not revoke it; `lp_jwt_user_not_found` restored for deleted users (check moved into `JwtManager::decode()`). 98/98 tests in `tests/Unit/RestApi` pass, phpcs clean. Not verified live
- 2026-12-04 — Review fixes: `JwtAuthenticator` reads `rest_route` via `LP_Request::get_param()` (no raw `$_GET`); `@since 4.5.2` on all `inc/REST/` files; new `JwtManager::issue()` returns token + `expires_at` so `AuthController::create_token` no longer re-decodes; `CoursesController::get_items` drops the duplicate `per_page` check (schema min/max does it) and clamps for direct calls; `status` removed from course summary. 81/81 REST tests pass, phpcs clean. Not re-verified live
- 2026-12-03 — Step 10 done: end-to-end on lp.local (Local by Flywheel, symlinked plugin). One real bug found+fixed: `get_items`/`get_item` type-hinted params narrowed the `WP_REST_Controller` signature → PHP warning polluted JSON; hints removed (docblocks keep types). Verified live: guest list/detail 200 envelope; 404 draft/missing; `per_page` 400 + unknown params ignored + `status=draft` never leaks drafts; plain+pretty permalinks; token issue with `<`/`%`/space password 200, uniform 401 wrong pass; Bearer on detail fills `user_course`; validate ok; expired → 401 `lp_jwt_expired`; expired Bearer + `/auth/token` → 200; v1-issued token works on v2; Application Password `curl -u` fills `user_course`; cookie+X-WP-Nonce fills `user_course` (cookie alone downgraded to guest = WP core behavior, correct); v1 regression `/lp/v1/courses` 200 + v1 token endpoint unchanged (v1 sanitizes passwords — pre-existing); archive page + category page 200. Polylang/WPML (g) not installed on lp.local — untested. 77/77 REST unit tests pass, phpcs clean. Gotcha: wp-cli against Local needs `-d memory_limit=1G -d mysqli.default_socket=~/Library/Application\ Support/Local/run/<id>/mysql/mysqld.sock`; pre-existing memory fatal in `CourseBuilderAjax.php:1670` under wp-cli (unrelated)
- 2026-12-03 — Steps 8+9 done: `CoursesController` list + detail. List: params mapped explicitly to CourseJsonFilter, publish forced before AND after the multilingual hook, per_page>100 → 400 envelope, unknown params never forwarded. Detail: non-publish → 404 for everyone. 19/19 tests pass, phpcs clean. Mocking notes: by-ref `$total_rows` out-param impossible via Mockery overload (func_get_args strips refs) → eval'd fake CourseService class instead; overload + instance mock of same class cannot coexist → single overload mock with id tracked by reference. Full-suite failures (285 errors in AI/Ajax/Gateways) are pre-existing — verified identical with changes stashed
- 2026-12-03 — Step 7 done: `CourseMapper` (summary/detail/user_course, strict `true ===` for can_enroll/can_purchase, progress from `calculate_course_results`). 6/6 tests pass (Mockery overload for static `UserCourseModel::find`), phpcs clean
- 2026-12-03 — Step 6 done: `AuthController` (POST auth/token + validate, uniform 401, raw password). 9/9 tests pass; registered in RestApi default controllers. 52/52 REST tests pass
- 2026-12-03 — Step 5 done: `JwtAuthenticator` (Bearer-only, skips `/lp/v2/auth/token`, errors surface only on lp/v2 routes, plain+pretty permalink detection, HTTP_AUTHORIZATION/REDIRECT_* fallbacks). 17/17 tests pass, phpcs clean; registered from `RestApi` constructor
- 2026-12-03 — Step 4 done: `AbstractRestController` (envelope helpers, safe_callback) + `RestApi` (controller registry, rest_post_dispatch envelope conversion) + wired into learnpress.php API block. 26/26 REST tests pass, phpcs clean. Live curl checks deferred to Step 10 (need a running site)
- 2026-12-03 — Step 3 done: `inc/REST/Auth/JwtManager.php` (encode/decode, v1-compatible claims, secret `LP_SECURE_AUTH_KEY`?:`SECURE_AUTH_KEY`, filter `learn-press/rest-v2/jwt/expire`). 8/8 tests pass, phpcs clean. Gotchas: PHPUnit 9.6 needs docblock `@runTestsInSeparateProcesses` (attributes are PHPUnit 10+); bootstrap now suppresses E_DEPRECATED because php-jwt v6 implicit-nullable deprecations on PHP 8.5 break PHPUnit child-process output
- 2026-12-03 — Step 2 done: `firebase/php-jwt ^6.10` in `require` (v6.10.0 = last PHP 7.4-compatible; v6.11+ needs PHP 8), Strauss 0.32.0 pinned phar in `vendor/bin/`, scripts `prefix-namespaces`/`post-install-cmd`/`post-update-cmd`. Verified `composer install` + `composer update --no-dev` produce `vendor/prefixed/firebase/php-jwt`, `vendor/firebase` deleted, `class_exists('LearnPress\Vendor\Firebase\JWT\JWT')` true, `Firebase\JWT\JWT` false (Strauss alias files deleted post-run — they defeated the isolation). Advisory PKSA-y2cr-5h3j-g3ys ignored in composer config (disputed CVE: key length is the app's job; LP uses WP salt keys). `learnpress.php` loads `vendor/prefixed/autoload.php` if present. Pre-existing phpcs error at `learnpress.php:1161` (`LP()` function name) left untouched
- 2026-12-03 — Step 1 done: 9 new tests in `CourseJsonDBTest.php` (term/tag EXISTS SQL, sanitize/dedupe, recursion multi-level + cycle, setting yes/no). 15/15 pass, phpcs clean. Note: `LP_Settings` is stubbed in the test file because the real class instantiates itself at load time
- 2026-12-03 — Confirmed Strauss via composer script (plan Step 2 updated); no open questions left
- 2026-12-03 — Confirmed Service: `CourseService::get_list_courses()` (spec updated)
- 2026-12-03 — Confirmed multilingual: `lang` param + fire the services action (spec + plan Step 8/10)
- 2026-12-03 — Confirmed response format B (`Helpers\Response`); updated spec + plan Steps 4/6/8/9/10
- 2026-12-03 — Plan created
