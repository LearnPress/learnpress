<?php
namespace LearnPress\Background;

use LearnPress\Ajax\AbstractAjax;
use LP_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Class LPBackgroundAjax
 *
 * Run a method of an AbstractAjax class in background:
 * POST to lp-ajax-handle with 'lp-load-ajax' => method name.
 *
 * Flow:
 * - handle(): build the request now (cookies, nonces of the user of the login cookie) and queue it.
 * - flush() on 'shutdown' (last priority): finish the response to the browser, then send the queue.
 *
 * Cases:
 * - PHP-FPM, LiteSpeed: the browser gets the response before requests are sent.
 * - Other SAPI (mod_php, CLI): requests are sent at the end, the client still waits for them.
 * - handle() during 'shutdown', before flush(): still queued, sent in order.
 * - handle() after flush(): sent immediately.
 * - Non-blocking: the action result is not returned, only transport errors are logged.
 *
 * @since 4.2.9.1
 * @version 1.0.3
 */
class LPBackgroundAjax {
	/**
	 * Requests waiting for flush().
	 *
	 * @var array[] list of [ url, args of wp_remote_post ]
	 */
	protected static $queue = [];

	/**
	 * True once flush() has run: later requests are sent immediately.
	 *
	 * @var bool
	 */
	protected static $flushed = false;

	/**
	 * Build a background request and queue it, or send it now if flush() already ran.
	 * Nonces and cookies are taken now (user of the login cookie), only sending is deferred.
	 *
	 * @param array $data_send POST data, must have 'lp-load-ajax' (method of $ajax_class).
	 * @param array $args args of wp_remote_post, override the defaults.
	 * @param string $ajax_class class of the action (ex: SendEmailAjax::class).
	 * If it declares $action_nonce, a nonce is added to 'data', so only the server can trigger the action.
	 *
	 * @return void
	 */
	public static function handle( array $data_send = [], array $args = [], string $ajax_class = '' ) {
		$url = LP_Settings::url_handle_lp_ajax();

		// The background request only has cookies, so its user is the one of the login cookie: a guest when
		// the current user comes from a token (app) or logged in during this request. Create nonces for that user.
		$user_id        = get_current_user_id();
		$cookie_user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
		if ( $cookie_user_id !== $user_id ) {
			wp_set_current_user( $cookie_user_id );
		}

		if ( '' !== $ajax_class && is_callable( [ $ajax_class, 'create_action_nonce' ] ) ) {
			$action_nonce = call_user_func( [ $ajax_class, 'create_action_nonce' ] );
			if ( '' !== $action_nonce ) {
				$data = json_decode( (string) ( $data_send['data'] ?? '' ), true );
				$data = is_array( $data ) ? $data : [];

				$data[ AbstractAjax::FIELD_ACTION_NONCE ] = $action_nonce;
				$data_send['data']                        = wp_json_encode( $data );
			}
		}

		// 'wp_rest' nonce is always created here - a stale nonce from caller is ignored.
		$data_send = array_merge(
			$data_send,
			[ 'nonce' => wp_create_nonce( 'wp_rest' ) ]
		);

		if ( $cookie_user_id !== $user_id ) {
			wp_set_current_user( $user_id );
		}

		$args = array_merge(
			[
				'timeout'   => 0.01,
				'blocking'  => false,
				'body'      => $data_send,
				'cookies'   => $_COOKIE ?? [],
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'headers'   => [
					'Referer' => $url,
				],
			],
			$args
		);

		// flush() already ran: nothing will send the queue again.
		if ( self::$flushed ) {
			self::send( $url, $args );
			return;
		}

		if ( empty( self::$queue ) ) {
			if ( did_action( 'shutdown' ) ) {
				// Shutdown running: add_action at the current priority could be skipped, PHP runs this after it.
				register_shutdown_function( [ __CLASS__, 'flush' ] );
			} else {
				// After wp_ob_end_flush_all (priority 1), so output is flushed before finishing the request.
				add_action( 'shutdown', [ __CLASS__, 'flush' ], PHP_INT_MAX );
			}
		}
		self::$queue[] = [ $url, $args ];
	}

	/**
	 * Send queued requests. Run on 'shutdown'.
	 * Finish the response to the browser first when the SAPI allows it (PHP-FPM, LiteSpeed).
	 *
	 * @return void
	 * @since 4.5.2
	 */
	public static function flush() {
		self::$flushed = true;

		if ( empty( self::$queue ) ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$queue       = self::$queue;
		self::$queue = [];
		foreach ( $queue as [ $url, $args ] ) {
			self::send( $url, $args );
		}
	}

	/**
	 * Send one request (non-blocking), log transport errors.
	 *
	 * @param string $url
	 * @param array $args
	 *
	 * @return void
	 */
	protected static function send( string $url, array $args ) {
		$response = wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			error_log(
				sprintf(
					'LPBackgroundAjax: wp_remote_post to %s failed: %s',
					$url,
					$response->get_error_message()
				)
			);
		}
	}
}
