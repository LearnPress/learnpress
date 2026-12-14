<?php
/**
 * PHPUnit bootstrap for LearnPress unit tests.
 *
 * Uses Brain Monkey to stub WordPress functions — no WP core needed.
 */

declare( strict_types=1 );

// ── Composer autoloader (PSR-4: LearnPress\ → inc/) ─────────────────────────
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Strauss-prefixed deps (firebase/php-jwt as LearnPress\Vendor\Firebase\JWT)
$lp_prefixed = dirname( __DIR__ ) . '/vendor/prefixed/autoload.php';
if ( file_exists( $lp_prefixed ) ) {
	require_once $lp_prefixed;
}

// ── Normalise timezone so LP_Datetime calculations are deterministic ──────────
date_default_timezone_set( 'UTC' );

// Suppress PHP 8.4/8.5 deprecation notices from vendor libs (e.g. firebase/php-jwt
// implicit nullable params). They pollute child-process output and break PHPUnit
// process isolation; they are not LP code.
error_reporting( E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED );
ini_set( 'display_errors', 'stderr' );

// ── WordPress constants expected by LP classes ───────────────────────────────
defined( 'ABSPATH' )          || define( 'ABSPATH', '/fake/wp/' );
defined( 'WPINC' )            || define( 'WPINC', 'wp-includes' );
defined( 'WP_DEBUG' )         || define( 'WP_DEBUG', false );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'LP_PLUGIN_URL' ) || define( 'LP_PLUGIN_URL', 'https://example.com/wp-content/plugins/learnpress/' );
defined( 'HOUR_IN_SECONDS' )  || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' )   || define( 'DAY_IN_SECONDS', 86400 );

// ── LearnPress constants (minimal set) ───────────────────────────────────────
defined( 'LP_PLUGIN_FILE' )   || define( 'LP_PLUGIN_FILE', dirname( __DIR__ ) . '/learnpress.php' );
defined( 'LP_ABSPATH' )       || define( 'LP_ABSPATH', dirname( __DIR__ ) . '/' );
defined( 'LP_INC_PATH' )      || define( 'LP_INC_PATH', dirname( __DIR__ ) . '/inc/' );
defined( 'LP_VERSION' )       || define( 'LP_VERSION', '4.0.0-test' );
defined( 'LP_QUIZ_CPT' )      || define( 'LP_QUIZ_CPT', 'lp_quiz' );
defined( 'LP_LESSON_CPT' )    || define( 'LP_LESSON_CPT', 'lp_lesson' );
defined( 'LP_QUESTION_CPT' )  || define( 'LP_QUESTION_CPT', 'lp_question' );
defined( 'LP_COURSE_CPT' )    || define( 'LP_COURSE_CPT', 'lp_course' );
defined( 'LP_ORDER_CPT' )     || define( 'LP_ORDER_CPT', 'lp_order' );
defined( 'LP_TEACHER_ROLE' )  || define( 'LP_TEACHER_ROLE', 'lp_teacher' );

// ── WordPress stub classes ────────────────────────────────────────────────────
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}

// ── Legacy (non-PSR-4) LP classes required by CourseModel ────────────────────
// These are loaded manually because they use class-lp-* naming, not PSR-4.
require_once dirname( __DIR__ ) . '/inc/class-lp-datetime.php';
require_once dirname( __DIR__ ) . '/inc/Cache/class-lp-cache.php';
