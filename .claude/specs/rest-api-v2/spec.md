# rest-api-v2

> New PSR-4 REST API `lp/v2` in `inc/REST/` (course list and course detail) that works with cookie + X-WP-Nonce, JWT Bearer tokens and WP Application Passwords.

**Branch:** `rest`
**Created:** 2026-12-03

## Goal
Web (same-site JS) and external apps (mobile/SPA/integrations) can call one clean, **read-only** REST API (WP-standard routing/auth, LP `Response` envelope) to list published courses and get course details, including the current user's enrollment and progress when they are logged in. The new API lives in a PSR-4 tree (`inc/REST/`). A shared abstract controller holds the common plumbing (namespace, route args, permissions, pagination, errors), so each child controller only builds its data. This is the base for moving the other LP endpoints to v2 later.

## Requirements
- [ ] New folder `inc/REST/` with namespace `LearnPress\REST\` (PSR-4, no `require`/`include`; run `composer dump-autoload`)
- [ ] Bootstrap `LearnPress\REST\RestApi` (singleton): on `rest_api_init`, registers the controllers from the filter `learn-press/rest-v2/controllers`, and registers the JWT authenticator hooks
- [ ] Abstract base `LearnPress\REST\AbstractRestController extends WP_REST_Controller`:
  - `$namespace = 'lp/v2'`; child sets `$rest_base` and implements `register_routes()` the WP way (`register_rest_route` + `get_collection_params()` / `get_item_schema()`)
  - Shared permission callbacks: `permission_public()`, `permission_logged_in()` (read-only API, so there is no edit-permission helper)
  - Shared collection params: `page`, `per_page` (default 10, max 100), `search`, `order`, `orderby`, each with `sanitize_callback` / `validate_callback`
  - Response envelope `LearnPress\Helpers\Response` (`status` = `success|error`, `message`, `data`) for **every** `lp/v2` response, returned as `new WP_REST_Response( $response, $http_status )`, so the HTTP code stays correct (200/400/401/404/500). v1 always returns 200, v2 does not
  - Shared helpers: `response_success( $data, string $message = '', int $http = 200 )`, `response_error( string $code, string $message, int $http )` (`data.code` = error code), `response_list( array $items, string $key, int $total, int $page, int $per_page )` → `data.{$key}`, `data.total`, `data.page`, `data.per_page`, `data.total_pages` (same keys as v1 `data.courses/total/page/total_pages`)
  - Each callback is wrapped in try/catch, so a `Throwable` becomes `response_error( 'lp_rest_internal_error', <generic message>, 500 )` + `LP_Debug::error_log`. **Never** put `$e->getMessage()` in the message (v1 does)
  - Errors created by WP core before or around the callback (`rest_authentication_errors`, `permission_callback` false, `rest_invalid_param`, `rest_no_route`) are `WP_Error`. A `rest_post_dispatch` filter in `RestApi`, limited to `lp/v2` routes, converts them to the same envelope (`status: error`, `message`, `data.code`, `data.params` if present) and keeps the HTTP code
  - The child controller only maps request → filter → model → array
- [ ] `GET /lp/v2/courses` (`LearnPress\REST\Controllers\CoursesController::get_items`)
  - Params: `page`, `per_page`, `search`, `category` (term id, array allowed), `tag` (term id, array allowed), `instructor` (user id), `orderby` (`date|title|price|popular`), `order` (`asc|desc`), `lang` (language code, optional, `sanitize_key`-style)
  - **Multilingual:** after the explicit mapping, fire `do_action( 'learn-press/services/courses/handle_params_for_query_list_courses', $filter, $params )`, so Polylang (`LP_Polylang::filter_query_json_courses`, core) and WPML (`LP_Addon_WPML_Hooks::lp_wpml_filter_query_json_courses`, addon) add their language conditions. `$params` is a **whitelist** made of the sanitized v2 params + `lang` + the alias `pll-current-lang` = `lang`. Never pass raw `$request->get_params()`, so hooks cannot pick up `c_fields` and similar. Then force `post_status = ['publish']` again after the action
  - **Read-only, `publish` only**: `post_status` is always forced to `['publish']`. There is no `status` param and no editor branch
  - Query through `LearnPress\Services\CourseService::get_list_courses( CourseJsonFilter, &$total_rows )`. Request params are mapped explicitly to the filter (`term_ids`, `tag_ids`, `post_author`, `post_title`, `page`, `limit`). **Never** pass `c_fields` / `c_only_fields` / raw params through `CourseService::handle_params_for_query_list_courses()`
  - `orderby`/`order` → `$filter->order_by`/`$filter->order` mapping (`get_list_courses()` overrides `order` for price/title, so the controller must map to its keywords): `date` → `post_date_gmt` + `order`; `title` → `post_title` (asc) / `post_title_desc` (desc); `price` → `price_low` (asc) / `price` (desc); `popular` → `popular` (`order` ignored). Default: `date` `desc`
  - Each item comes from `CourseMapper::summary( CourseModel )`: id, title, slug, permalink, image, excerpt, price / regular_price / sale_price / is_free, duration, level, count_students, count_items, instructor {id, display_name, avatar}, categories, tags
- [ ] Fix `CourseJsonDB::get_courses()` (`inc/Databases/Course/CourseJsonDB.php`). It is a prerequisite for the `category`/`tag` filters
  - Category: filter on `tx_p.term_id IN (...)` instead of `r_term_p.term_taxonomy_id IN (...)` (they differ on sites where `term_id != term_taxonomy_id`), keeping `tx_p.taxonomy = $filter->taxonomy`
  - Tag: handle `$filter->tag_ids` (declared in `CourseJsonFilter` but currently ignored). Use a separate join with its own aliases (`r_tag_p`, `tx_tag_p`), `tx_tag_p.term_id IN (...)` and `tx_tag_p.taxonomy = LP_COURSE_TAXONOMY_TAG`, so category + tag can be combined (AND between them, OR inside each list)
  - Ids go through `absint`; add `GROUP BY`/`DISTINCT` only if the joins can produce duplicate rows (check the existing `get_courses()` behaviour)
  - Regression tests for the existing callers of `term_ids` (courses archive / blocks)
- [ ] `GET /lp/v2/courses/(?P<id>\d+)` (`CoursesController::get_item`)
  - 404 `rest_course_not_found` if the course is missing, is not `lp_course`, or is not `publish` (read-only, so nothing leaks about non-public courses)
  - Response: `CourseMapper::detail()` = summary + description + requirements, target_audiences, key_features, faqs + `curriculum` (sections → items: id, type, title, preview, duration) from `get_section_items()` only. Lesson/quiz content is **not** returned, and `get_section_items_for_edit()` is not used
  - `user_course`:
    - Guest → `null`
    - Logged in, no user_course record (`UserCourseModel::find( user_id, course_id, true )` returns `false`) → `{ status: '', graduation: '', enrolled: false, finished: false, can_enroll, can_purchase, progress: null }`
    - Logged in with a record → `{ status, graduation: get_graduation(), enrolled: has_enrolled(), finished: has_finished(), can_enroll, can_purchase, progress: calculate_course_results() (percent, completed items/total) }`
    - `can_enroll` / `can_purchase`: `CourseModel::can_enroll()` / `can_purchase()` return `true|WP_Error`, so use **strict** `true === $course->can_enroll( $user_model )` (never cast with `(bool)`, because a `WP_Error` would become `true`). Optionally add `enroll_error` / `purchase_error` codes from the `WP_Error`
- [ ] Auth mode 1: cookie + `X-WP-Nonce` (`wp_rest`). Handled by WP core `rest_cookie_check_errors`, so v2 must not override it
- [ ] Auth mode 2: JWT
  - `POST /lp/v2/auth/token` (username, password): returns `data: { token, expires_in, user: { id, login, email, display_name } }` (inside the envelope). Fails with a uniform 401 `lp_jwt_invalid_credentials` that does not say whether the user exists
    - `username`: `sanitize_user`. `password`: **no** `sanitize_text_field` (v1 does this at `class-jwt-public.php:53` and it breaks passwords containing `<`, `%ab` or spaces). Pass the raw `(string)` value to `wp_authenticate()`
  - `POST /lp/v2/auth/token/validate`: validates the Bearer token
  - `LearnPress\REST\Auth\JwtManager`: `encode( int $user_id ): string`, `decode( string $token ): object|WP_Error`. HS256, secret `LP_SECURE_AUTH_KEY` ?: `SECURE_AUTH_KEY`. Claims are compatible with v1 (`iss`, `iat`, `nbf`, `exp`, `data.user.id`) and expiry is filterable (`learn-press/rest-v2/jwt/expire`)
  - `LearnPress\REST\Auth\JwtAuthenticator`: `determine_current_user` at **priority 25**, so it runs after Application Passwords (core, priority 20) and before the v1 middleware (priority 30). It only acts on `Authorization: Bearer ...`. If the token is invalid on a `lp/v2` route, `rest_authentication_errors` returns a 401
    - **Skip `/lp/v2/auth/token`** (and only that route; `/auth/token/validate` must still be validated). Otherwise an app interceptor that attaches an expired Bearer token to every request would get a 401 when it tries to log in again (same as v1, `class-jwt-public.php:237`)
    - **The user must still exist**: after decoding, `get_user_by( 'id', $user_id )` must return a user; otherwise 401 `lp_jwt_user_not_found`
    - **Route detection supports plain permalinks**: the request is `lp/v2` if `$_GET['rest_route']` (via `LP_Helper::sanitize_params_submitted`) **or** `REQUEST_URI` (`rest_get_url_prefix()`) starts with `/lp/v2/`
    - **Header fallback**: `HTTP_AUTHORIZATION` → `REDIRECT_HTTP_AUTHORIZATION` → `REDIRECT_REDIRECT_HTTP_AUTHORIZATION` → `getallheaders()['Authorization']` (case-insensitive), same as `ApiKeyAuthenticator`
    - Do not use `LP_Helper::isRestApiLP()` here (it only matches `/wp-json/lp/`)
  - Library: `firebase/php-jwt ^6` via Composer, prefixed with **Strauss** to `LearnPress\Vendor\Firebase\JWT` (output in `vendor/prefixed/`, loaded from `learnpress.php`). Configure it so the release (`composer update --no-dev` → `gulp release`) still produces the prefixed copy
- [ ] Auth mode 3: WP Application Passwords (`Authorization: Basic base64(user:app_password)`, HTTPS). Handled by WP core, so v2 must not block it: the JWT authenticator ignores `Basic` headers
- [ ] Bootstrap from `learnpress.php` next to the existing API includes (`LearnPress\REST\RestApi::instance()`). **Do not** gate it on `LP_Helper::isRestApiLP()` (unlike `LP_Abstract_API::rest_api_init()`), because that helper does not match `?rest_route=`. Registering on `rest_api_init` is enough

## Acceptance Criteria
- [ ] `GET /wp-json/lp/v2/courses` (for any user, including admins) returns only published courses in the envelope `{ status: 'success', message, data: { courses, total, page, per_page, total_pages } }`, and respects `page` / `per_page` / `search` / `category` / `tag` / `instructor` / `orderby` + `order`
- [ ] With Polylang or WPML active, `GET /courses?lang=<code>` returns only courses in that language (WPML: falls back to the current/default language when `lang` is empty, per its setting; Polylang: no filter when `lang` is empty)
- [ ] `category` filters on `term_id`, so it is correct on a site where `term_id != term_taxonomy_id`. `category` + `tag` together return only courses that match both
- [ ] `GET /wp-json/lp/v2/courses/{id}` returns details + curriculum. `user_course` is `null` for a guest. For a logged-in user who has not enrolled it is an object with `enrolled: false`, `progress: null` and a correct `can_enroll` / `can_purchase`. For an enrolled user it includes status / progress
- [ ] `can_enroll` / `can_purchase` are `false` when the model returns `WP_Error`
- [ ] A draft/private course or a non-course id returns 404 for everyone
- [ ] Every `lp/v2` error (401 auth, 403 permission, 400 invalid param, 404, 500) has the envelope body `{ status: 'error', message, data: { code } }` with the matching HTTP code; a 500 does not leak the exception message
- [ ] The same requests work with each of: (1) cookie + `X-WP-Nonce`, (2) `Authorization: Bearer <jwt from /lp/v2/auth/token>`, (3) `Authorization: Basic <application password>`
- [ ] An invalid or expired JWT, or a JWT for a deleted user, on `lp/v2` → 401; a cookie without a nonce → treated as a guest (WP core behaviour)
- [ ] `POST /lp/v2/auth/token` with an expired Bearer header + valid credentials → 200 with a new token
- [ ] A password containing `<`, `%ab` or leading/trailing spaces can log in through `/lp/v2/auth/token`
- [ ] Everything above also works with plain permalinks (`/?rest_route=/lp/v2/...`)
- [ ] The v1 endpoints (`lp/v1/*`, `learnpress/v1/*` including `learnpress/v1/token`) behave exactly as before
- [ ] Unit tests (Brain Monkey) for `JwtManager` (encode/decode/expired/bad signature/bad iss), `JwtAuthenticator` (Bearer/Basic/no header/invalid/deleted user/skip token route/plain permalink/header fallbacks), `CourseMapper` (guest / no record / enrolled / `WP_Error` from can_enroll), `CoursesController` (param → filter mapping including orderby, publish-only, 404), in `tests/Unit/REST/`. Plus a `CourseJsonDB` test for the generated term/tag SQL in `tests/Unit/Databases/`
- [ ] Code passes PHPCS and the PHPUnit tests

## Scope
- `inc/REST/RestApi.php`: new bootstrap (singleton), registers controllers and auth hooks
- `inc/REST/AbstractRestController.php`: new base class extending `WP_REST_Controller`
- `inc/REST/Controllers/CoursesController.php`: new, `/courses`, `/courses/{id}` (read-only, publish only)
- `inc/Databases/Course/CourseJsonDB.php`: **modified**, `get_courses()` term filter uses `tx_p.term_id`, plus new `tag_ids` handling with separate aliases
- `inc/REST/Controllers/AuthController.php`: new, `/auth/token`, `/auth/token/validate`
- `inc/REST/Auth/JwtManager.php`: new, encode/decode via prefixed firebase/php-jwt
- `inc/REST/Auth/JwtAuthenticator.php`: new, `determine_current_user` + `rest_authentication_errors`
- `inc/REST/Mappers/CourseMapper.php`: new, `summary()` / `detail()` / `user_course()`
- `learnpress.php`: bootstrap `RestApi::instance()` (near line 583, the "API" block); load `vendor/prefixed/autoload.php` if it is not merged into `vendor/autoload.php`
- `composer.json` / `composer.lock`: require `firebase/php-jwt ^6` (PHP 7.4 compatible), Strauss config (`extra.strauss`, namespace prefix `LearnPress\Vendor\`, classmap prefix `LP_Vendor_`), and a `post-install-cmd` / `post-update-cmd` script that runs Strauss (pinned phar version, so it works with `--no-dev`), with `delete_vendor_packages: true`. The output `vendor/prefixed/` is a build artifact (gitignored like `vendor/`), not committed
- `phpcs.xml`: exclude `vendor/prefixed` if needed
- `tests/Unit/REST/*Test.php`: new tests
- Reused, not modified: `LearnPress\Services\CourseService::get_list_courses()` (orderby keywords: `price`, `price_low`, `popular`, `post_title`, `post_title_desc`, default), `LearnPress\Filters\Course\CourseJsonFilter` (`term_ids`, `tag_ids`, `taxonomy` already declared), `LearnPress\Models\CourseModel` (`find`, `get_section_items`, `get_price`, `count_students`, `can_enroll`/`can_purchase` → `true|WP_Error`, …), `LearnPress\Models\UserItems\UserCourseModel` (`find` → `false|static`, `has_enrolled`, `has_finished`, `get_graduation`, `calculate_course_results`), `LearnPress\Models\UserModel`

## Out of scope
- Migrating or removing the v1 endpoints (`inc/rest-api/v1/*`, `inc/jwt/*`) or upgrading the bundled `LP\Firebase\JWT` v5 that v1 uses
- Write endpoints (enroll, purchase, retake, complete lesson, quiz), other resources (lessons, quizzes, users, categories)
- Editor/admin views: non-publish statuses, `get_section_items_for_edit()`, any edit permission (course management stays in v1/admin)
- OAuth2 and API keys (MCP `ApiKeysRepository`): can be added later as extra authenticators
- Refresh tokens / token revocation, rate limiting on `/auth/token`, CORS configuration for cross-origin SPAs
- Settings UI to enable or disable v2 / JWT

## Decisions
- **Namespace:** `lp/v2` (same as `lp/v1`; already matched by `LP_Helper::isRestApiLP()`)
- **Abstract class:** Yes. `AbstractRestController extends WP_REST_Controller` holds namespace, permissions, collection params, the response envelope helpers and error handling. The child controller only declares routes and returns data. Routes are still declared with the WP-standard `register_routes()` (no custom DSL), so it stays familiar and works with WP's schema/OPTIONS discovery
- **Response format (option B, confirmed 2026-12-03):** envelope `LearnPress\Helpers\Response` `{ status, message, data }`, same as v1, so existing LP JS/app parsers can be reused. Differences from v1: the HTTP status code is correct (not always 200), WP core errors are converted to the same envelope, and exception messages are not exposed. Lists: `data.{resource}` + `total/page/per_page/total_pages`; detail: `data.course`. No `X-WP-Total` headers
- **JWT library:** Composer `firebase/php-jwt ^6` + Strauss prefix `LearnPress\Vendor\Firebase\JWT`. This avoids conflicts with other plugins that ship Firebase\JWT, and security updates come through Composer. Strauss runs from a composer script on every install/update (option 1, confirmed 2026-12-03); `vendor/prefixed/` is not committed; the original `vendor/firebase/php-jwt` is deleted after prefixing so the release does not ship `Firebase\JWT`
- **Token endpoint:** a new `lp/v2/auth/token` + `/validate`. `learnpress/v1/token` stays as it is. Same secret and compatible claims, so v1 and v2 tokens work on both sides
- **Extra auth:** WP Application Passwords (core 5.6+), no custom code. OAuth2 and API keys are not done in this spec
- **Data scope:** read-only. List and detail return **only** published courses, for everyone including admins. There is no `status` param and no editor branch. Detail includes curriculum + `user_course` (enrollment/progress) for logged-in users, with an empty object when they have no record and `null` only for guests
- **Course query:** reuse `CourseService::get_list_courses()` (the newer service; `Courses::get_list_courses()` in the Model is not used), but fix `CourseJsonDB::get_courses()` term filtering (`term_id`) and add `tag_ids` support. Category and tag use separate joins so both can be combined
- **Multilingual:** reuse the existing hook `learn-press/services/courses/handle_params_for_query_list_courses` (Polylang + WPML already listen on it) with the `lang` param, instead of writing language logic in v2. Detail `/courses/{id}` does not resolve translations (the app calls it with the id of the right language from the list)
- **Mapper:** a new `inc/REST/Mappers/CourseMapper.php` instead of reusing `LearnPress\MCP\Mappers\ResponseMapper::course_summary()`, so REST does not depend on the MCP namespace and the app output can grow on its own (image, user status). Use ResponseMapper as the reference

## Changes
<!-- Added by /spec-plan when requirements change after the spec was approved: YYYY-MM-DD — what changed and why -->
- 2026-12-29 — Password-protected courses: content is hidden in list and detail; `GET /course/{id}` accepts `password` (same as v1), wrong password is 403
- 2026-12-04 — Review follow-up: removed `status` from `CourseMapper::summary()` (always `publish` in this read-only API, so it carried no information)
- 2026-12-03 — Review fixes:
  - **Read-only scope:** the API only returns published courses. Removed the `status` param, the edit-permission helper and `get_section_items_for_edit`
  - **CourseJsonDB:** fix the category filter (`term_id`) and add `tag_ids` support, because the current code ignores `tag_ids` and matches on `term_taxonomy_id`
  - **orderby:** added the mapping to the `get_list_courses()` keywords
  - **user_course:** strict `true ===` for `can_enroll`/`can_purchase`, and an empty object for a logged-in user with no record
  - **JWT edge cases:** skip the token route, raw password, check the user still exists, plain permalink `rest_route`, header fallbacks
- 2026-12-03 — Response format: switched to option B, the `LearnPress\Helpers\Response` envelope (instead of WP-standard data + headers), with the correct HTTP code + a `rest_post_dispatch` conversion for WP core errors
- 2026-12-03 — Multilingual: added the `lang` param to `GET /courses`; the controller fires `learn-press/services/courses/handle_params_for_query_list_courses` with whitelisted params (`lang` + `pll-current-lang`) so Polylang/WPML can filter
- 2026-12-03 — Course query: use `CourseService::get_list_courses()` instead of `Courses::get_list_courses()`
- 2026-12-03 — Strauss: runs through a composer script (pinned phar), output not committed, `delete_vendor_packages: true`

## References
- `inc/abstracts/abstract-rest-controller.php`, `inc/rest-api/class-lp-core-api.php`: v1 registration pattern (being replaced)
- `inc/rest-api/v1/frontend/class-lp-rest-courses-controller.php`: v1 course endpoints
- `inc/jwt/includes/class-jwt-public.php`: v1 JWT token/validate/`determine_current_user` (priority 30) logic and claims to stay compatible with
- `inc/MCP/Domain/CourseTools.php` (`get_courses`, `get_course_details`): reference for filter mapping + curriculum building
- `inc/MCP/Mappers/ResponseMapper.php` (`course_summary`, `course_object`): reference for course output
- `inc/MCP/Auth/ApiKeyAuthenticator.php`: reference for an authenticator wired to `determine_current_user`, header fallbacks (~line 275–285) and `rest_route` detection (~line 315)
- `inc/Databases/Course/CourseJsonDB.php:79-87`: current term filter (bug: `r_term_p.term_taxonomy_id IN`, `tag_ids` ignored)
- `inc/Services/CourseService.php:376` `get_list_courses()`: orderby keywords + `lp/services/courses/filter/sort_by/*` hooks
- WP docs: REST API authentication (cookie/nonce, Application Passwords), `WP_REST_Controller`
- Strauss: https://github.com/BrianHenryIE/strauss
