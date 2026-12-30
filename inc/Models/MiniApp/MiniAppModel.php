<?php

namespace LearnPress\Models\MiniApp;

use Exception;
use LearnPress\Databases\MiniApp\MiniAppDB;
use LearnPress\Filters\MiniApp\MiniAppFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Mini App: a read-only tool created by AI for an administrator.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppModel {
	const STATUS_DRAFT   = 'draft';
	const STATUS_PUBLISH = 'publish';

	const TITLE_MAX_LENGTH = 200;

	/**
	 * Menus that can have an item for the app.
	 */
	const MENU_ADMIN          = 'admin';
	const MENU_COURSE_BUILDER = 'course_builder';

	/**
	 * Columns stored as JSON.
	 */
	const JSON_FIELDS = array( 'payload', 'published_payload', 'previous_payload', 'access' );

	/**
	 * @var int
	 */
	private $app_id = 0;

	/**
	 * @var string
	 */
	public $title = '';

	/**
	 * @var int
	 */
	public $author_id = 0;

	/**
	 * @var string
	 */
	public $status = self::STATUS_DRAFT;

	/**
	 * Working copy, for preview.
	 *
	 * @var array
	 */
	public $payload = array();

	/**
	 * What users run.
	 *
	 * @var array
	 */
	public $published_payload = array();

	/**
	 * The version before published_payload, to go back to it.
	 *
	 * @var array
	 */
	public $previous_payload = array();

	/**
	 * Number of the published copy, 0 when the app was never published.
	 *
	 * @var int
	 */
	public $published_version = 0;

	/**
	 * [ 'roles' => string[], 'user_ids' => int[], 'menus' => self::MENU_*[] ]
	 *
	 * @var array
	 */
	public $access = array();

	/**
	 * @var string
	 */
	public $created_at = '';

	/**
	 * @var string|null
	 */
	public $updated_at;

	/**
	 * @var string|null
	 */
	public $published_at;

	/**
	 * Values when the app was loaded: save() only writes fields that changed since.
	 * An answer of AI takes a minute, it must not write back access or a status that was changed meanwhile.
	 *
	 * @var array
	 */
	private $saved = array();

	/**
	 * @param array|object|null $row DB row.
	 */
	public function __construct( $row = null ) {
		foreach ( (array) $row as $key => $value ) {
			if ( ! in_array( $key, ( new MiniAppFilter() )->all_fields, true ) ) {
				continue;
			}

			if ( in_array( $key, self::JSON_FIELDS, true ) ) {
				$value = json_decode( (string) $value, true );
				$value = is_array( $value ) ? $value : array();
			} elseif ( in_array( $key, array( 'app_id', 'author_id', 'published_version' ), true ) ) {
				$value = absint( $value );
			}

			$this->{$key} = $value;
		}
		$this->saved = get_object_vars( $this );
	}

	/**
	 * @return int
	 */
	public function get_id(): int {
		return $this->app_id;
	}

	/**
	 * @return bool
	 */
	public function is_published(): bool {
		return self::STATUS_PUBLISH === $this->status;
	}

	/**
	 * Users do not see the working copy yet.
	 *
	 * @return bool
	 */
	public function has_unpublished_changes(): bool {
		return $this->is_published() && $this->payload !== $this->published_payload;
	}

	/**
	 * Number the working copy gets when it is published. The same code keeps its number.
	 *
	 * @return int
	 */
	public function get_next_version(): int {
		return $this->payload === $this->published_payload ? max( 1, $this->published_version ) : $this->published_version + 1;
	}

	/**
	 * Version the working copy can go back to: the published one, or the one before when nothing changed since.
	 *
	 * @return int 0 when there is none.
	 */
	public function get_revert_version(): int {
		if ( $this->published_payload && $this->payload !== $this->published_payload ) {
			return $this->published_version;
		}

		return $this->previous_payload ? $this->published_version - 1 : 0;
	}

	/**
	 * Find an app by ID.
	 *
	 * @param int $app_id
	 *
	 * @return self|false
	 * @throws Exception
	 */
	public static function find( int $app_id ) {
		if ( $app_id <= 0 ) {
			return false;
		}

		$filter                  = new MiniAppFilter();
		$filter->app_id          = $app_id;
		$filter->limit           = 1;
		$filter->run_query_count = false;
		$apps                    = self::query( $filter );

		return reset( $apps );
	}

	/**
	 * Query apps.
	 *
	 * @param MiniAppFilter $filter
	 * @param int           $total_rows Total matching rows.
	 *
	 * @return self[]
	 * @throws Exception
	 */
	public static function query( MiniAppFilter $filter, int &$total_rows = 0 ): array {
		$rows = MiniAppDB::getInstance()->get_apps( $filter, $total_rows );

		return is_array( $rows ) ? array_map( static fn( $row ) => new self( $row ), $rows ) : array();
	}

	/**
	 * Save the app.
	 *
	 * @return self
	 * @throws Exception
	 */
	public function save(): self {
		$this->validate();

		$now = current_time( 'mysql', true );
		if ( $this->app_id > 0 ) {
			$this->updated_at = $now;
		} else {
			$this->created_at = $now;
		}

		$data = array(
			'app_id'            => $this->app_id,
			'title'             => $this->title,
			'author_id'         => $this->author_id,
			'status'            => $this->status,
			'published_version' => $this->published_version,
			'created_at'        => $this->created_at,
			'updated_at'        => $this->updated_at,
			'published_at'      => $this->published_at,
		);
		foreach ( self::JSON_FIELDS as $field ) {
			$data[ $field ] = $this->{$field} ? wp_json_encode( $this->{$field}, JSON_UNESCAPED_UNICODE ) : null;
			if ( false === $data[ $field ] ) {
				throw new Exception( __( 'Could not save the Mini App.', 'learnpress' ) );
			}
		}

		if ( $this->app_id > 0 ) {
			foreach ( array_keys( $data ) as $field ) {
				if ( ! in_array( $field, array( 'app_id', 'updated_at' ), true ) && $this->{$field} === $this->saved[ $field ] ) {
					unset( $data[ $field ] );
				}
			}
			MiniAppDB::getInstance()->update_app( $data );
		} else {
			$this->app_id = MiniAppDB::getInstance()->insert_app( $data );
			if ( $this->app_id <= 0 ) {
				throw new Exception( __( 'Could not save the Mini App.', 'learnpress' ) );
			}
		}
		$this->saved = get_object_vars( $this );

		return $this;
	}

	/**
	 * Delete the row of the app. Use MiniAppService to also delete its chat and images.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function delete(): bool {
		return $this->app_id > 0 && MiniAppDB::getInstance()->delete_app( $this->app_id ) > 0;
	}

	/**
	 * Validate and normalize values.
	 *
	 * @return void
	 * @throws Exception
	 */
	private function validate(): void {
		$this->title = trim( sanitize_text_field( $this->title ) );
		if ( '' === $this->title ) {
			throw new Exception( __( 'The title of the Mini App is required.', 'learnpress' ) );
		}
		$this->title = function_exists( 'mb_substr' )
			? mb_substr( $this->title, 0, self::TITLE_MAX_LENGTH )
			: substr( $this->title, 0, self::TITLE_MAX_LENGTH );

		if ( ! $this->author_id ) {
			throw new Exception( __( 'The author of the Mini App is required.', 'learnpress' ) );
		}

		if ( ! in_array( $this->status, array( self::STATUS_DRAFT, self::STATUS_PUBLISH ), true ) ) {
			throw new Exception( __( 'Invalid status of the Mini App.', 'learnpress' ) );
		}
	}
}
