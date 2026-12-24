<?php

namespace LearnPress\Ajax;

use Exception;
use LearnPress\Helpers\Response;
use LearnPress\Models\UserModel;
use LearnPress\Services\NotificationService;
use LP_Helper;
use LP_Request;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX handlers for in-app notifications (bell badge, list actions).
 *
 * Request: `lp-load-ajax` = action, `nonce` = wp_rest nonce (checked by AbstractAjax;
 * an expired cached nonce is retried by JS via the `X-LP-Nonce-Invalid: 1` header),
 * `data` = JSON object. No separate action nonce: these actions run on every cached
 * page where a bell is printed, so an expiring per-page nonce would break them.
 *
 * The user ID always comes from the session (get_current_user_id()), never request args.
 * Only notification_cleanup touches other users' rows: administrators only.
 * Responses are personal and must never be cached.
 *
 * Response: { status: success|error, message: string, data: {} }
 *
 * @since 4.5.2
 * @version 1.0.0
 */
class NotificationAjax extends AbstractAjax {
	/**
	 * Methods allowed to call via 'lp-load-ajax'.
	 *
	 * @var string[]
	 */
	protected static $actions = array(
		'notification_count',
		'notification_mark_read',
		'notification_mark_unread',
		'notification_mark_all_read',
		'notification_delete',
		'notification_cleanup',
	);

	/**
	 * Unread badge count of the current user.
	 */
	public function notification_count() {
		$response = new Response();

		try {
			$this->check_logged_in();

			$counts           = NotificationService::instance()->count_inbox( get_current_user_id() );
			$response->status = 'success';
			$response->data   = array(
				'count'   => $counts['unread'],
				'total'   => $counts['total'],
				'message' => sprintf(
					/* translators: %d: number of unread notifications. */
					_n(
						'You have %d unread notification',
						'You have %d unread notifications',
						(int) $counts['unread'],
						'learnpress'
					),
					(int) $counts['unread']
				),
				'sound'   => NotificationService::instance()->is_setting_on( 'noti_sound' ),
			);
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		$this->send_json( $response );
	}

	/**
	 * Mark one notification as read.
	 *
	 * data: { id } (recipient row ID)
	 */
	public function notification_mark_read() {
		$this->send_read_state( true );
	}

	/**
	 * Mark one notification as unread.
	 *
	 * data: { id } (recipient row ID)
	 */
	public function notification_mark_unread() {
		$this->send_read_state( false );
	}

	/**
	 * Set the read state of one notification and send the new unread count.
	 *
	 * @param bool $read True: mark read, false: mark unread.
	 */
	protected function send_read_state( bool $read ) {
		$response = new Response();

		try {
			$id      = $this->id_from( $this->get_params() );
			$service = NotificationService::instance();
			$done    = $read
				? $service->mark_read( get_current_user_id(), $id )
				: $service->mark_unread( get_current_user_id(), $id );

			if ( ! $done ) {
				throw new Exception(
					$read
						? __( 'Could not mark the notification as read.', 'learnpress' )
						: __( 'Could not mark the notification as unread.', 'learnpress' )
				);
			}

			$counts           = NotificationService::instance()->count_inbox( get_current_user_id() );
			$response->status = 'success';
			$response->data   = array(
				'id'    => $id,
				'count' => $counts['unread'],
				'total' => $counts['total'],
			);
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		$this->send_json( $response );
	}

	/**
	 * Mark all notifications of the current user as read.
	 */
	public function notification_mark_all_read() {
		$response = new Response();

		try {
			$this->check_logged_in();

			$marked           = NotificationService::instance()->mark_all_read( get_current_user_id() );
			$response->status = 'success';
			$response->data   = array(
				'marked' => $marked,
				'count'  => 0,
			);
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		$this->send_json( $response );
	}

	/**
	 * Delete one notification of the current user.
	 *
	 * data: { id } (recipient row ID)
	 */
	public function notification_delete() {
		$response = new Response();

		try {
			$id = $this->id_from( $this->get_params() );

			if ( ! NotificationService::instance()->delete( get_current_user_id(), $id ) ) {
				throw new Exception( __( 'Could not delete the notification.', 'learnpress' ) );
			}

			$counts           = NotificationService::instance()->count_inbox( get_current_user_id() );
			$response->status = 'success';
			$response->data   = array(
				'id'    => $id,
				'count' => $counts['unread'],
				'total' => $counts['total'],
			);
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		$this->send_json( $response );
	}

	/**
	 * Settings > Notifications: delete the read or all notifications of all users.
	 *
	 * data: { mode: read|all }
	 * Response data: { has_more } True: send the request again.
	 */
	public function notification_cleanup() {
		$response = new Response();

		try {
			$params = $this->get_params();
			if ( ! current_user_can( UserModel::ROLE_ADMINISTRATOR ) ) {
				throw new Exception( __( 'You do not have permission to do this.', 'learnpress' ) );
			}

			$has_more = false;
			switch ( $params['mode'] ?? '' ) {
				case 'read':
					$has_more = NotificationService::instance()->delete_read();
					break;
				case 'all':
					NotificationService::instance()->delete_all();
					break;
				default:
					throw new Exception( __( 'Invalid request data.', 'learnpress' ) );
			}

			$response->status  = 'success';
			$response->message = __( 'Notifications deleted.', 'learnpress' );
			$response->data    = array( 'has_more' => $has_more );
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		$this->send_json( $response );
	}

	/**
	 * Decode the JSON `data` param for a logged-in user.
	 *
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	protected function get_params(): array {
		$this->check_logged_in();

		$params = LP_Helper::json_decode( LP_Request::get_param( 'data', '', 'wp_check_invalid_utf8', 'post' ), true );
		if ( ! is_array( $params ) ) {
			throw new Exception( __( 'Invalid request data.', 'learnpress' ) );
		}

		return $params;
	}

	/**
	 * Validate the `id` field: the recipient row ID (a user may hold several rows of one message).
	 *
	 * @param array<string, mixed> $params Decoded data params.
	 *
	 * @return int
	 * @throws Exception
	 */
	protected function id_from( array $params ): int {
		$id = isset( $params['id'] ) && is_numeric( $params['id'] ) ? (int) $params['id'] : 0;
		if ( $id <= 0 ) {
			throw new Exception( __( 'Invalid notification.', 'learnpress' ) );
		}

		return $id;
	}

	/**
	 * @throws Exception
	 */
	protected function check_logged_in() {
		if ( ! is_user_logged_in() ) {
			throw new Exception( __( 'Please log in.', 'learnpress' ) );
		}
	}

	/**
	 * Send a JSON response that caches must never store (personal data).
	 *
	 * @param Response $response Response object.
	 */
	protected function send_json( Response $response ) {
		nocache_headers();
		wp_send_json( $response );
	}
}
