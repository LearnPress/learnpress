<?php
namespace LearnPress\Background;

use LearnPress\Ajax\AbstractAjax;
use LP_Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class LPBackgroundAjax
 * To handle a function that can be run in background
 * Via call class:method extends AbstractAjax
 * $data_send: must have key 'lp-load-ajax' to call method handle
 *
 * @since 4.2.9.1
 * @version 1.0.2
 */
class LPBackgroundAjax {
	/**
	 * Method async handle
	 *
	 * @param array $data_send data POST to lp-ajax-handle, must have key 'lp-load-ajax'
	 * @param array $args args of wp_remote_post
	 * @param string $ajax_class class of action called via 'lp-load-ajax' (ex: SendEmailAjax::class).
	 * If the class declares $action_nonce, a nonce is created here (server-side)
	 * and sent in 'data', so the action is only callable via background,
	 * not forged by a request from outside.
	 *
	 * @return array|WP_Error Response of wp_remote_post (empty body for non-blocking),
	 * or WP_Error when the request could not be sent at all.
	 */
	public static function handle( array $data_send = [], array $args = [], string $ajax_class = '' ) {
		$url = LP_Settings::url_handle_lp_ajax();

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
		$args      = array_merge(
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

		return $response;
	}
}
