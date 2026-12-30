<?php

namespace LearnPress\Services\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppMessageDB;
use LearnPress\Filters\MiniApp\MiniAppFilter;
use LearnPress\Helpers\Singleton;
use LearnPress\Models\MiniApp\MiniAppMessageModel;
use LearnPress\Models\MiniApp\MiniAppModel;
use LP_Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Create, change and delete Mini Apps, and check who can open them.
 *
 * Methods that change an app do not check permission: callers must check is_manager().
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppService {
	use Singleton;

	const OPTION_ENABLE = 'mini_app_enable';

	/**
	 * Post meta of images uploaded in the chat of an app: ID of the app.
	 */
	const META_KEY_IMAGE_OF_APP = '_lp_mini_app_id';

	const MAX_PROMPT_LENGTH = 5000;
	const MAX_IMAGES        = 4;
	const MAX_IMAGE_BYTES   = 5242880;

	public function init() {
	}

	/**
	 * @return bool
	 */
	public function is_enabled(): bool {
		return 'yes' === LP_Settings::get_option( self::OPTION_ENABLE, 'yes' );
	}

	/**
	 * Only administrators create, edit and publish apps.
	 *
	 * @param int $user_id
	 *
	 * @return bool
	 */
	public function is_manager( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Send a prompt to AI, then create or change an app with its answer.
	 *
	 * Nothing is saved when AI fails. An answer with problems is not saved either: call fix() to correct it once.
	 *
	 * @param MiniAppModel|null $app       Null to create an app.
	 * @param string            $prompt
	 * @param int[]             $image_ids Images uploaded in the chat.
	 * @param int               $user_id
	 * @param array             $first     Result of the first answer, when this is the correction.
	 *
	 * @return array [ app => MiniAppModel, reply => string ] or [ fix => key for fix() ]
	 * @throws Exception
	 */
	public function chat( ?MiniAppModel $app, string $prompt, array $image_ids, int $user_id, array $first = array() ): array {
		$prompt = trim( sanitize_textarea_field( $prompt ) );
		if ( '' === $prompt ) {
			throw new Exception( __( 'Please describe the Mini App.', 'learnpress' ) );
		}
		if ( mb_strlen( $prompt ) > self::MAX_PROMPT_LENGTH ) {
			throw new Exception( __( 'The description is too long.', 'learnpress' ) );
		}

		$image_ids = array_unique( array_filter( array_map( 'absint', $image_ids ) ) );
		if ( count( $image_ids ) > self::MAX_IMAGES ) {
			throw new Exception( __( 'Too many images.', 'learnpress' ) );
		}
		$app_id = $app ? $app->get_id() : 0;
		$images = array();
		foreach ( $image_ids as $image_id ) {
			$path = get_attached_file( $image_id );
			// Only images uploaded for this app, or not used in an app yet.
			if ( ! $path || ! in_array( get_post_meta( $image_id, self::META_KEY_IMAGE_OF_APP, true ), array( '0', (string) $app_id ), true ) ) {
				throw new Exception( __( 'Invalid image.', 'learnpress' ) );
			}
			$images[] = $path;
		}

		try {
			$answer = MiniAppAiService::instance()->generate(
				$prompt,
				$app ? $app->payload : array(),
				$app ? MiniAppMessageModel::get_by_app( $app_id, MiniAppAiService::TOTAL_MESSAGES ) : array(),
				$images,
				$first['rejected'] ?? array()
			);
		} catch ( Exception $e ) {
			// The first answer still works.
			if ( empty( $first['payload'] ) ) {
				throw $e;
			}
			$answer = $first;
		}

		if ( $answer['rejected'] && ! $first ) {
			$key = wp_generate_password( 20, false );
			set_transient(
				$this->get_fix_transient( $user_id, $key ),
				array(
					'app_id'    => $app_id,
					'prompt'    => $prompt,
					'image_ids' => $image_ids,
					'answer'    => $answer,
				),
				15 * MINUTE_IN_SECONDS
			);

			return array( 'fix' => $key );
		}

		if ( ! $answer['payload'] && ! empty( $first['payload'] ) ) {
			// Code with problems is kept with its warnings, containment does not depend on them.
			$answer = $first;
		} elseif ( ! $answer['payload'] && $answer['rejected'] ) {
			throw new Exception( $answer['rejected']['problems'][0] );
		}

		if ( $app ) {
			// It can be changed or deleted while AI answers.
			$app = MiniAppModel::find( $app_id );
			if ( ! $app ) {
				throw new Exception( __( 'The Mini App does not exist.', 'learnpress' ) );
			}
		}

		if ( $answer['payload'] ) {
			$app = $app ? $this->update_payload( $app, $answer['payload'] ) : $this->create( $answer['payload'], $user_id );
		} elseif ( ! $app ) {
			throw new Exception( $answer['reply'] );
		}

		foreach ( $image_ids as $image_id ) {
			update_post_meta( $image_id, self::META_KEY_IMAGE_OF_APP, $app->get_id() );
		}
		$this->add_message( $app, $user_id, MiniAppMessageModel::ROLE_USER, $prompt, $image_ids );
		$this->add_message( $app, $user_id, MiniAppMessageModel::ROLE_ASSISTANT, $answer['reply'] );

		return array(
			'app'   => $app,
			'reply' => $answer['reply'],
		);
	}

	/**
	 * Correct the answer that chat() rejected.
	 *
	 * @param string $key
	 * @param int    $user_id The same user as in chat().
	 *
	 * @return array [ app => MiniAppModel, reply => string ]
	 * @throws Exception
	 */
	public function fix( string $key, int $user_id ): array {
		$transient = $this->get_fix_transient( $user_id, $key );
		$request   = get_transient( $transient );
		delete_transient( $transient );
		if ( ! is_array( $request ) ) {
			throw new Exception( __( 'This request has expired, please send it again.', 'learnpress' ) );
		}

		$app = $request['app_id'] ? MiniAppModel::find( $request['app_id'] ) : null;
		if ( $request['app_id'] && ! $app ) {
			throw new Exception( __( 'The Mini App does not exist.', 'learnpress' ) );
		}

		return $this->chat( $app, $request['prompt'], $request['image_ids'], $user_id, $request['answer'] );
	}

	/**
	 * @param int    $user_id
	 * @param string $key
	 *
	 * @return string
	 */
	private function get_fix_transient( int $user_id, string $key ): string {
		return 'lp_mini_app_fix_' . md5( $user_id . '|' . $key );
	}

	/**
	 * Give users the working copy.
	 *
	 * @param MiniAppModel $app
	 * @param bool         $confirmed The administrator accepts the problems found in the code.
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	public function publish( MiniAppModel $app, bool $confirmed ): MiniAppModel {
		if ( ! $app->payload ) {
			throw new Exception( __( 'The Mini App has no content to publish.', 'learnpress' ) );
		}
		if ( ! $confirmed && MiniAppReviewService::instance()->scan( $app->payload ) ) {
			throw new Exception( __( 'Please confirm that you accept the problems found in the code.', 'learnpress' ) );
		}

		if ( $app->payload !== $app->published_payload ) {
			$app->previous_payload = $app->published_payload;
		}
		$app->status            = MiniAppModel::STATUS_PUBLISH;
		$app->published_version = $app->get_next_version();
		$app->published_payload = $app->payload;
		$app->published_at      = current_time( 'mysql', true );

		return $app->save();
	}

	/**
	 * @param MiniAppModel $app
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	public function unpublish( MiniAppModel $app ): MiniAppModel {
		$app->status = MiniAppModel::STATUS_DRAFT;

		return $app->save();
	}

	/**
	 * Put the code of an earlier version in the working copy. Users see it after the app is published again.
	 *
	 * @param MiniAppModel $app
	 * @param int          $user_id
	 *
	 * @return array [ app => MiniAppModel, reply => string ]
	 * @throws Exception
	 */
	public function revert( MiniAppModel $app, int $user_id ): array {
		$version = $app->get_revert_version();
		if ( ! $version ) {
			throw new Exception( __( 'There is no earlier version of the Mini App.', 'learnpress' ) );
		}

		$app->payload = $version === $app->published_version ? $app->published_payload : $app->previous_payload;
		$app->save();

		// In the chat, so AI also knows why the code is different.
		/* translators: %d: number of a version */
		$reply = sprintf( __( 'The draft now has the code of v%d.', 'learnpress' ), $version );
		$this->add_message( $app, $user_id, MiniAppMessageModel::ROLE_ASSISTANT, $reply );

		return array(
			'app'   => $app,
			'reply' => $reply,
		);
	}

	/**
	 * Upload an image for the chat.
	 *
	 * @param string $file_key Key of $_FILES.
	 *
	 * @return int ID of the attachment.
	 * @throws Exception
	 */
	public function upload_image( string $file_key ): int {
		// Only the size is read here, WordPress checks the file and its real type.
		if ( empty( $_FILES[ $file_key ]['size'] ) || absint( $_FILES[ $file_key ]['size'] ) > self::MAX_IMAGE_BYTES ) {
			throw new Exception( __( 'Please choose an image up to 5 MB.', 'learnpress' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$image_id = media_handle_upload(
			$file_key,
			0,
			array(),
			array(
				'test_form' => false,
				'mimes'     => array(
					'jpg|jpeg' => 'image/jpeg',
					'png'      => 'image/png',
					'webp'     => 'image/webp',
				),
			)
		);
		if ( is_wp_error( $image_id ) ) {
			throw new Exception( $image_id->get_error_message() );
		}

		// 0: the app does not exist yet.
		update_post_meta( $image_id, self::META_KEY_IMAGE_OF_APP, 0 );

		return $image_id;
	}

	/**
	 * @param MiniAppModel $app
	 * @param int          $user_id
	 * @param string       $role
	 * @param string       $content
	 * @param int[]        $image_ids
	 *
	 * @return void
	 * @throws Exception
	 */
	private function add_message( MiniAppModel $app, int $user_id, string $role, string $content, array $image_ids = array() ): void {
		$message                 = new MiniAppMessageModel();
		$message->app_id         = $app->get_id();
		$message->user_id        = $user_id;
		$message->role           = $role;
		$message->content        = $content;
		$message->attachment_ids = $image_ids;
		$message->save();
	}

	/**
	 * @param mixed $payload
	 * @param int   $author_id
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	public function create( $payload, int $author_id ): MiniAppModel {
		$app            = new MiniAppModel();
		$app->payload   = MiniAppPayload::validate( $payload );
		$app->title     = $app->payload['title'];
		$app->author_id = $author_id;

		return $app->save();
	}

	/**
	 * Change the working copy. Users see it after the app is published again.
	 *
	 * @param MiniAppModel $app
	 * @param mixed        $payload
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	public function update_payload( MiniAppModel $app, $payload ): MiniAppModel {
		$app->payload = MiniAppPayload::validate( $payload );

		return $app->save();
	}

	/**
	 * Title, audience and menus.
	 *
	 * @param MiniAppModel $app
	 * @param array        $data [ title, roles, user_ids, menus ], only given keys are changed.
	 *
	 * @return MiniAppModel
	 * @throws Exception
	 */
	public function update_settings( MiniAppModel $app, array $data ): MiniAppModel {
		return $this->apply_settings( $app, $data )->save();
	}

	/**
	 * Same as update_settings() without saving, to check an audience before it is saved.
	 *
	 * @param MiniAppModel $app
	 * @param array        $data
	 *
	 * @return MiniAppModel
	 */
	public function apply_settings( MiniAppModel $app, array $data ): MiniAppModel {
		if ( isset( $data['title'] ) ) {
			$app->title = (string) $data['title'];
		}

		if ( isset( $data['roles'] ) ) {
			$app->access['roles'] = array_values( array_intersect( array_keys( wp_roles()->roles ), (array) $data['roles'] ) );
		}

		if ( isset( $data['user_ids'] ) ) {
			$app->access['user_ids'] = array_values( array_unique( array_filter( array_map( 'absint', (array) $data['user_ids'] ) ) ) );
		}

		if ( isset( $data['menus'] ) ) {
			$app->access['menus'] = array_values( array_intersect( array( MiniAppModel::MENU_ADMIN, MiniAppModel::MENU_COURSE_BUILDER ), (array) $data['menus'] ) );
		}

		return $app;
	}

	/**
	 * Delete an app, its chat and the images uploaded in the chat.
	 *
	 * @param MiniAppModel $app
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function delete( MiniAppModel $app ): bool {
		$app_id    = $app->get_id();
		$image_ids = array();
		foreach ( MiniAppMessageModel::get_by_app( $app_id ) as $message ) {
			$image_ids = array_merge( $image_ids, $message->attachment_ids );
		}

		if ( ! $app->delete() ) {
			return false;
		}

		MiniAppMessageDB::getInstance()->delete_messages( $app_id );
		foreach ( array_unique( $image_ids ) as $image_id ) {
			// Never delete another image of the media library.
			if ( absint( get_post_meta( $image_id, self::META_KEY_IMAGE_OF_APP, true ) ) === $app_id ) {
				wp_delete_attachment( $image_id, true );
			}
		}

		return true;
	}

	/**
	 * Check a user can open the published copy of an app.
	 *
	 * @param MiniAppModel $app
	 * @param int          $user_id
	 *
	 * @return bool
	 */
	public function can_open( MiniAppModel $app, int $user_id ): bool {
		if ( $user_id <= 0 || ! $app->is_published() || ! $this->is_enabled() ) {
			return false;
		}

		if ( $this->is_manager( $user_id ) ) {
			return true;
		}

		$user = get_userdata( $user_id );

		return $user && (
			in_array( $user_id, $app->access['user_ids'] ?? array(), true )
			|| array_intersect( $user->roles, $app->access['roles'] ?? array() )
		);
	}

	/**
	 * Apps a user can open, without their payload.
	 *
	 * shortcut: access is checked in PHP for every published app, move it to a table for thousands of apps.
	 *
	 * @param int $user_id
	 *
	 * @return MiniAppModel[]
	 * @throws Exception
	 */
	public function get_visible_apps( int $user_id ): array {
		if ( $user_id <= 0 || ! $this->is_enabled() ) {
			return array();
		}

		$filter                  = new MiniAppFilter();
		$filter->fields          = MiniAppFilter::LIST_FIELDS;
		$filter->status          = MiniAppModel::STATUS_PUBLISH;
		$filter->order_by        = MiniAppFilter::COL_PUBLISHED_AT;
		$filter->order           = 'DESC';
		$filter->limit           = -1;
		$filter->run_query_count = false;

		return array_values(
			array_filter(
				MiniAppModel::query( $filter ),
				fn( MiniAppModel $app ) => $this->can_open( $app, $user_id )
			)
		);
	}

	/**
	 * Remove a user from the audience of all apps, when their personal data is erased.
	 *
	 * @param int $user_id
	 *
	 * @return void
	 * @throws Exception
	 */
	public function remove_user( int $user_id ): void {
		$filter                  = new MiniAppFilter();
		$filter->fields          = MiniAppFilter::LIST_FIELDS;
		$filter->limit           = -1;
		$filter->run_query_count = false;

		foreach ( MiniAppModel::query( $filter ) as $app ) {
			$user_ids = $app->access['user_ids'] ?? array();
			if ( in_array( $user_id, $user_ids, true ) ) {
				$this->update_settings( $app, array( 'user_ids' => array_diff( $user_ids, array( $user_id ) ) ) );
			}
		}
	}
}
