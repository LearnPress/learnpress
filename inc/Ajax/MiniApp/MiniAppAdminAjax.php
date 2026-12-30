<?php

namespace LearnPress\Ajax\MiniApp;

use Exception;
use LearnPress\Ajax\AbstractAjax;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\Services\MiniApp\MiniAppReviewService;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\TemplateHooks\Admin\MiniApp\AdminMiniAppMyTemplate;
use LP_Request;
use LearnPress\Helpers\Response;
use LP_Settings;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Create, change and publish Mini Apps. Administrators only, see run().
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppAdminAjax extends AbstractAjax {
	/**
	 * @var string[]
	 */
	protected static $actions = array(
		'mini_app_chat',
		'mini_app_chat_fix',
		'mini_app_save',
		'mini_app_review',
		'mini_app_publish',
		'mini_app_unpublish',
		'mini_app_revert',
		'mini_app_delete',
		'mini_app_upload_image',
		'mini_app_save_settings',
	);

	/**
	 * @var string
	 */
	protected static $action_nonce = 'lp_mini_app_admin';

	/**
	 * Create an app, or change one.
	 *
	 * data: { app_id?, prompt, image_ids? }. The response only has "fix" when mini_app_chat_fix must correct the answer.
	 *
	 * @return void
	 */
	public function mini_app_chat() {
		$this->run(
			function ( array $params ) {
				$app    = empty( $params['app_id'] ) ? null : $this->get_app( $params );
				$prompt = $params['prompt'] ?? '';

				return $this->get_chat_data(
					MiniAppService::instance()->chat(
						$app,
						is_string( $prompt ) ? $prompt : '',
						(array) ( $params['image_ids'] ?? array() ),
						get_current_user_id()
					)
				);
			}
		);
	}

	/**
	 * Correct the answer of mini_app_chat, in its own request because AI is slow.
	 *
	 * data: { fix }
	 *
	 * @return void
	 */
	public function mini_app_chat_fix() {
		$this->run(
			function ( array $params ) {
				$key = $params['fix'] ?? '';

				return $this->get_chat_data( MiniAppService::instance()->fix( is_string( $key ) ? $key : '', get_current_user_id() ) );
			}
		);
	}

	/**
	 * Save title, audience and menus.
	 *
	 * data: { app_id, title?, roles?, user_ids?, menus? }
	 *
	 * @return void
	 */
	public function mini_app_save() {
		$this->run(
			function ( array $params ) {
				if ( isset( $params['title'] ) && ! is_string( $params['title'] ) ) {
					throw new Exception( __( 'Invalid request!', 'learnpress' ) );
				}

				return $this->get_app_data( MiniAppService::instance()->update_settings( $this->get_app( $params ), $params ) );
			},
			__( 'Saved.', 'learnpress' )
		);
	}

	/**
	 * Check the code of the working copy, for the popup that asks before publishing.
	 *
	 * data: { app_id, roles?, user_ids? } The audience of the form, it is not saved yet.
	 *
	 * @return void
	 */
	public function mini_app_review() {
		$this->run(
			function ( array $params ) {
				$app = MiniAppService::instance()->apply_settings(
					$this->get_app( $params ),
					array_intersect_key( $params, array_flip( array( 'roles', 'user_ids' ) ) )
				);

				return array(
					'notice'        => AdminMiniAppMyTemplate::get_sensitive_notice( $app ),
					'rules'         => MiniAppReviewService::instance()->scan( $app->payload ),
					'publish_label' => AdminMiniAppMyTemplate::get_publish_label( $app ),
				);
			}
		);
	}

	/**
	 * data: { app_id, confirmed? }
	 *
	 * @return void
	 */
	public function mini_app_publish() {
		$this->run(
			fn( array $params ) => $this->get_app_data(
				MiniAppService::instance()->publish( $this->get_app( $params ), true === ( $params['confirmed'] ?? false ) )
			),
			__( 'Published.', 'learnpress' )
		);
	}

	/**
	 * data: { app_id }
	 *
	 * @return void
	 */
	public function mini_app_unpublish() {
		$this->run(
			fn( array $params ) => $this->get_app_data( MiniAppService::instance()->unpublish( $this->get_app( $params ) ) ),
			__( 'Unpublished.', 'learnpress' )
		);
	}

	/**
	 * Put the code of an earlier version in the working copy.
	 *
	 * data: { app_id }
	 *
	 * @return void
	 */
	public function mini_app_revert() {
		$this->run(
			fn( array $params ) => $this->get_chat_data( MiniAppService::instance()->revert( $this->get_app( $params ), get_current_user_id() ) )
		);
	}

	/**
	 * data: { app_id }
	 *
	 * @return void
	 */
	public function mini_app_delete() {
		$this->run(
			function ( array $params ) {
				if ( ! MiniAppService::instance()->delete( $this->get_app( $params ) ) ) {
					throw new Exception( __( 'Could not delete the Mini App.', 'learnpress' ) );
				}

				return array();
			},
			__( 'Deleted.', 'learnpress' )
		);
	}

	/**
	 * Upload an image for the chat, file "image".
	 *
	 * @return void
	 */
	public function mini_app_upload_image() {
		$this->run(
			static function () {
				$image_id = MiniAppService::instance()->upload_image( 'image' );

				return array(
					'image_id' => $image_id,
					'url'      => wp_get_attachment_image_url( $image_id ),
				);
			}
		);
	}

	/**
	 * data: { enable, provider }
	 *
	 * @return void
	 */
	public function mini_app_save_settings() {
		$this->run(
			static function ( array $params ) {
				$provider = $params['provider'] ?? '';
				$ai       = MiniAppAiService::instance();
				if ( MiniAppAiService::STATUS_READY !== $ai->get_status() || ! is_string( $provider ) || ! isset( $ai->get_providers()[ $provider ] ) ) {
					$provider = '';
				}

				LP_Settings::update_option( MiniAppService::OPTION_ENABLE, 'yes' === ( $params['enable'] ?? '' ) ? 'yes' : 'no' );
				LP_Settings::update_option( MiniAppAiService::OPTION_PROVIDER, $provider );

				return array();
			},
			__( 'Saved.', 'learnpress' ),
			false
		);
	}

	/**
	 * Check permission, run an action and send the response.
	 *
	 * @param callable $action       Gets the params, returns data of the response.
	 * @param string   $message      When it succeeds.
	 * @param bool     $need_enabled The feature must be on.
	 *
	 * @return void
	 */
	private function run( callable $action, string $message = '', bool $need_enabled = true ): void {
		$response = new Response();

		try {
			if ( ! MiniAppService::instance()->is_manager( get_current_user_id() ) ) {
				throw new Exception( __( 'You do not have permission to manage Mini Apps.', 'learnpress' ) );
			}
			if ( $need_enabled && ! MiniAppService::instance()->is_enabled() ) {
				throw new Exception( __( 'Mini Apps are disabled.', 'learnpress' ) );
			}

			$params            = json_decode( (string) LP_Request::get_param( 'data', '', 'trim', 'post' ), true );
			$response->data    = $action( is_array( $params ) ? $params : array() );
			$response->status  = 'success';
			$response->message = $message;
		} catch ( Throwable $e ) {
			$response->message = $e->getMessage();
		}

		wp_send_json( $response );
	}

	/**
	 * @param array $params
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	private function get_app( array $params ): MiniAppModel {
		$app = MiniAppModel::find( absint( $params['app_id'] ?? 0 ) );
		if ( ! $app ) {
			throw new Exception( __( 'The Mini App does not exist.', 'learnpress' ) );
		}

		return $app;
	}

	/**
	 * @param array $result Of MiniAppService::chat(), fix() or revert().
	 *
	 * @return array
	 */
	private function get_chat_data( array $result ): array {
		if ( isset( $result['fix'] ) ) {
			return $result;
		}

		return array_merge(
			$this->get_app_data( $result['app'] ),
			array(
				'reply' => $result['reply'],
				'ui'    => $result['app']->payload['ui'],
				'rules' => MiniAppReviewService::instance()->scan( $result['app']->payload ),
			)
		);
	}

	/**
	 * @param MiniAppModel $app
	 *
	 * @return array
	 */
	private function get_app_data( MiniAppModel $app ): array {
		return array(
			'app_id'                  => $app->get_id(),
			'title'                   => $app->title,
			'status'                  => $app->status,
			'has_unpublished_changes' => $app->has_unpublished_changes(),
			'state_html'              => AdminMiniAppMyTemplate::html_state( $app ),
			'access_label'            => AdminMiniAppMyTemplate::get_access_label( $app ),
			'publish_label'           => AdminMiniAppMyTemplate::get_publish_label( $app ),
			'revert_label'            => AdminMiniAppMyTemplate::get_revert_label( $app ),
		);
	}
}
