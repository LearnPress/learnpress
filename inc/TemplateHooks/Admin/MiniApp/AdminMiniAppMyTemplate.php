<?php

namespace LearnPress\TemplateHooks\Admin\MiniApp;

use Exception;
use LearnPress\Filters\MiniApp\MiniAppFilter;
use LearnPress\Helpers\Template;
use LearnPress\Models\MiniApp\MiniAppMessageModel;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppReviewService;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\TemplateHooks\Admin\AdminTemplate;
use LearnPress\TemplateHooks\Table\TableListTemplate;
use LP_Datetime;
use stdClass;

defined( 'ABSPATH' ) || exit;

/**
 * Tab My Mini Apps: list of apps, and the detail to change one.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class AdminMiniAppMyTemplate {
	const PER_PAGE = 20;

	/**
	 * @param array $args [ app_id: detail of an app, or title, status, paged: list ]
	 *
	 * @return stdClass
	 */
	public static function render_html( array $args ): stdClass {
		return AdminMiniAppTemplate::render(
			static fn() => empty( $args['app_id'] ) ? self::html_list( $args ) : self::html_detail( absint( $args['app_id'] ), (string) ( $args['ai_status'] ?? '' ) )
		);
	}

	/**
	 * List of all apps, for administrators.
	 *
	 * @param array $args [ title, status, paged, place: AdminMiniAppPublishedTemplate::PLACE_* ]
	 *
	 * @return string
	 * @throws Exception
	 */
	public static function html_list( array $args ): string {
		// With both codes: the number of the draft depends on them.
		$filter           = new MiniAppFilter();
		$filter->order_by = MiniAppFilter::COL_APP_ID;
		$filter->order    = 'DESC';
		$filter->fields   = array_merge( MiniAppFilter::LIST_FIELDS, array( MiniAppFilter::COL_PAYLOAD, MiniAppFilter::COL_PUBLISHED_PAYLOAD ) );
		$filter->title    = is_string( $args['title'] ?? '' ) ? trim( sanitize_text_field( $args['title'] ?? '' ) ) : '';
		$filter->status   = in_array( $args['status'] ?? '', array( MiniAppModel::STATUS_DRAFT, MiniAppModel::STATUS_PUBLISH ), true ) ? $args['status'] : '';
		$filter->limit    = self::PER_PAGE;
		$filter->page     = max( 1, absint( $args['paged'] ?? 1 ) );

		$place = (string) ( $args['place'] ?? AdminMiniAppPublishedTemplate::PLACE_ADMIN );
		$total = 0;
		$apps  = MiniAppModel::query( $filter, $total );
		$rows  = '';
		foreach ( $apps as $app ) {
			$rows .= self::html_row( $app, $place );
		}

		return Template::combine_components(
			array(
				'wrapper'     => '<div class="lp-max-width-768">',
				'filter'      => self::html_filter( $filter ),
				'table'       => $apps
					? self::html_table( $rows )
					: Template::print_message( __( 'No Mini Apps found.', 'learnpress' ), 'info', false ),
				'pagination'  => Template::instance()->html_pagination(
					array(
						'total_pages' => (int) ceil( $total / self::PER_PAGE ),
						'paged'       => $filter->page,
					)
				),
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * Table with the columns title and action, also for the list of viewers.
	 *
	 * @param string $rows
	 *
	 * @return string
	 */
	public static function html_table( string $rows ): string {
		return TableListTemplate::instance()->html_table(
			array(
				'class_table' => 'lp-mini-apps__table',
				'header'      => array(
					array( 'title' => esc_html__( 'Title', 'learnpress' ) ),
					array(
						'title' => esc_html__( 'Action', 'learnpress' ),
						'class' => 'lp-mini-apps__actions',
					),
				),
				'body'        => array( 'rows_html' => $rows ),
			)
		);
	}

	/**
	 * @param MiniAppFilter $filter
	 *
	 * @return string
	 */
	private static function html_filter( MiniAppFilter $filter ): string {
		$fields = sprintf(
			'<div class="filter-field"><label for="lp-mini-app-filter-title">%1$s</label><input type="text" id="lp-mini-app-filter-title" name="title" value="%2$s"></div>
			<div class="filter-field"><label for="lp-mini-app-filter-status">%3$s</label>%4$s</div>',
			esc_html__( 'Title', 'learnpress' ),
			esc_attr( $filter->title ),
			esc_html__( 'Status', 'learnpress' ),
			AdminMiniAppTemplate::html_select(
				'status',
				array(
					''                           => __( 'All', 'learnpress' ),
					MiniAppModel::STATUS_DRAFT   => __( 'Draft', 'learnpress' ),
					MiniAppModel::STATUS_PUBLISH => __( 'Published', 'learnpress' ),
				),
				$filter->status,
				'lp-mini-app-filter-status'
			)
		);

		return AdminTemplate::html_form_filter(
			array(
				'form_classes' => 'lp-mini-apps__filter',
				'fields'       => $fields,
				'btn_actions'  => sprintf(
					'<button type="submit" class="lp-button lp-btn-filter">%1$s</button><button type="button" class="lp-button lp-btn-reset">%2$s</button>',
					esc_html__( 'Filter', 'learnpress' ),
					esc_html__( 'Reset', 'learnpress' )
				),
			)
		);
	}

	/**
	 * @param MiniAppModel $app
	 * @param string       $place
	 *
	 * @return string
	 */
	private static function html_row( MiniAppModel $app, string $place ): string {
		return sprintf(
			'<tr data-app-id="%1$d"><td><a href="#my/%1$d"><strong>%2$s</strong></a><div class="lp-mini-apps__status">%3$s</div></td><td class="lp-mini-apps__actions"><a href="#my/%1$d" class="lp-button lp-mini-app-edit">%4$s</a>%5$s<button type="button" class="lp-button lp-mini-app-delete">%6$s</button></td></tr>',
			$app->get_id(),
			esc_html( $app->title ),
			self::html_state( $app ),
			esc_html__( 'Edit', 'learnpress' ),
			$app->is_published()
				? sprintf(
					'<a href="%1$s" class="lp-button lp-mini-app-open">%2$s</a><button type="button" class="lp-button lp-mini-app-unpublish">%3$s</button>',
					esc_url( AdminMiniAppPublishedTemplate::get_open_url( $app->get_id(), $place ) ),
					esc_html__( 'Open', 'learnpress' ),
					esc_html__( 'Unpublish', 'learnpress' )
				)
				: sprintf( '<button type="button" class="lp-button lp-mini-app-publish">%s</button>', esc_html__( 'Publish', 'learnpress' ) ),
			esc_html__( 'Delete', 'learnpress' )
		);
	}

	/**
	 * @param int    $app_id
	 * @param string $ai_status MiniAppAiService::STATUS_*
	 *
	 * @return string
	 * @throws Exception
	 */
	private static function html_detail( int $app_id, string $ai_status ): string {
		$app = MiniAppModel::find( $app_id );
		if ( ! $app ) {
			throw new Exception( __( 'The Mini App does not exist.', 'learnpress' ) );
		}

		$messages = '';
		foreach ( MiniAppMessageModel::get_by_app( $app_id ) as $message ) {
			$images = '';
			foreach ( $message->attachment_ids as $image_id ) {
				$images .= wp_get_attachment_image( $image_id );
			}
			$messages .= sprintf(
				'<div class="lp-mini-app-message lp-mini-app-message--%1$s">%2$s%3$s</div>',
				esc_attr( $message->role ),
				esc_html( $message->content ),
				$images
			);
		}

		$ready = MiniAppAiService::STATUS_READY === $ai_status;

		return Template::combine_components(
			array(
				'wrapper'     => sprintf(
					'<div class="lp-mini-app-detail%1$s%2$s%3$s" data-app-id="%4$d">',
					$app->is_published() ? ' is-published' : '',
					$app->has_unpublished_changes() ? ' has-changes' : '',
					$app->get_revert_version() ? ' can-revert' : '',
					$app_id
				),
				'form'        => self::html_detail_form( $app ),
				'body'        => '<div class="lp-mini-app-detail__body">',
				'chat'        => sprintf(
					'<div class="lp-mini-app-detail__chat"><div class="lp-mini-app-detail__messages" tabindex="0" role="log" aria-label="%1$s">%2$s</div>%3$s<div%4$s>%5$s</div></div>',
					esc_attr__( 'Chat', 'learnpress' ),
					$messages,
					AdminMiniAppCreateTemplate::html_connector_guide( $ai_status ),
					$ready ? '' : ' class="is-disabled" inert',
					AdminMiniAppCreateTemplate::html_chat_box( $app_id )
				),
				'preview'     => sprintf(
					'<div class="lp-mini-app-detail__screen">
						<header><span>%1$s</span><button type="button" class="lp-button lp-btn-full-screen-view" data-target-fullscreen=".lp-mini-app-detail__screen" title="%2$s" aria-label="%2$s"><i class="lp-icon-expand" aria-hidden="true"></i></button></header>
						<div class="lp-mini-app-detail__preview" tabindex="0" role="region" aria-label="%1$s">%3$s</div>
					</div>',
					esc_attr__( 'Preview', 'learnpress' ),
					esc_attr__( 'View full screen', 'learnpress' ),
					AdminMiniAppTemplate::html_app( $app, true )
				),
				'body_end'    => '</div>',
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * Title, buttons and audience.
	 *
	 * @param MiniAppModel $app
	 *
	 * @return string
	 */
	private static function html_detail_form( MiniAppModel $app ): string {
		$roles = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			// Administrators always see published apps.
			if ( 'administrator' !== $role ) {
				$roles[ $role ] = translate_user_role( $name );
			}
		}

		return Template::combine_components(
			array(
				'form'          => '<form class="lp-mini-app-detail__form">',
				'head'          => '<div class="lp-mini-app-detail__head">',
				'title'         => sprintf(
					'<div class="lp-mini-app-detail__title"><label><input type="text" name="title" value="%1$s" maxlength="%2$d" required aria-label="%3$s"><i class="lp-icon-edit" aria-hidden="true"></i></label>',
					esc_attr( $app->title ),
					MiniAppModel::TITLE_MAX_LENGTH,
					esc_attr__( 'Title', 'learnpress' )
				),
				'info'          => sprintf(
					'<div class="lp-mini-app-detail__info"><span class="lp-mini-app-detail__state" role="status">%1$s</span> · <button type="button" class="lp-mini-app-detail__access-label" title="%2$s">%3$s</button></div></div>',
					self::html_state( $app ),
					esc_attr__( 'Who can open this app', 'learnpress' ),
					esc_html( self::get_access_label( $app ) )
				),
				'actions'       => '<div class="lp-mini-app-detail__actions">',
				// Before Access: an open panel must not move when Save is shown.
				'save'          => sprintf( '<button type="submit" class="lp-button lp-mini-app-detail__save">%s</button>', esc_html__( 'Save', 'learnpress' ) ),
				'access'        => sprintf(
					'<details class="lp-mini-app-detail__access"><summary class="lp-button">%1$s</summary><div class="lp-mini-app-detail__access-panel"><strong>%2$s</strong>',
					esc_html__( 'Access', 'learnpress' ),
					esc_html__( 'Who can open this app', 'learnpress' )
				),
				'roles'         => self::html_audience(
					__( 'Roles', 'learnpress' ),
					array(
						'id'            => 'lp-mini-app-roles',
						'name'          => 'roles',
						'options'       => $roles,
						'default_value' => $app->access['roles'] ?? array(),
						'multiple'      => true,
					)
				),
				'users'         => self::html_audience(
					__( 'Users', 'learnpress' ),
					array(
						'id'       => 'lp-mini-app-users',
						'name'     => 'user_ids',
						'multiple' => true,
						'saved'    => $app->access['user_ids'] ?? array(),
						'struct'   => array(
							'urlApi'      => rest_url( 'lp/v1/admin/tools/search-user' ),
							'dataType'    => 'users',
							'keyGetValue' => array(
								'value'      => 'ID',
								'text'       => '{{display_name}} (#{{ID}}) - {{user_email}}',
								'key_render' => array(
									'display_name' => 'display_name',
									'user_email'   => 'user_email',
									'ID'           => 'ID',
								),
							),
						),
					)
				),
				'data_notice'   => sprintf(
					'<p class="description">%s</p>',
					esc_html__( 'They see the same data as you, from the whole site.', 'learnpress' )
				),
				'menus'         => self::html_menus( $app ),
				'hint'          => sprintf(
					'<p class="description">%s</p>',
					esc_html__( 'Applies when you save. Does not change the live version.', 'learnpress' )
				),
				'access_end'    => '</div></details>',
				'publish'       => sprintf( '<button type="button" class="lp-button lp-mini-apps__primary lp-mini-app-publish">%s</button>', esc_html( self::get_publish_label( $app ) ) ),
				'menu'          => sprintf(
					'<details class="lp-mini-app-detail__menu"><summary class="lp-button" title="%1$s" aria-label="%1$s"><i class="lp-icon-ellipsis-h" aria-hidden="true"></i></summary><div class="lp-mini-app-detail__menu-items"><button type="button" class="lp-button lp-mini-app-revert">%2$s</button><button type="button" class="lp-button lp-mini-app-unpublish">%3$s</button><button type="button" class="lp-button lp-mini-app-delete">%4$s</button></div></details>',
					esc_attr__( 'More actions', 'learnpress' ),
					esc_html( self::get_revert_label( $app ) ),
					esc_html__( 'Unpublish', 'learnpress' ),
					esc_html__( 'Delete', 'learnpress' )
				),
				'actions_end'   => '</div>',
				'head_end'      => '</div>',
				'error'         => '<p class="lp-mini-apps__error lp-hidden" role="alert"></p>',
				'form_end'      => '</form>',
			)
		);
	}

	/**
	 * Menus that have an item for the app.
	 *
	 * @param MiniAppModel $app
	 *
	 * @return string
	 */
	private static function html_menus( MiniAppModel $app ): string {
		$menus  = array(
			MiniAppModel::MENU_ADMIN          => __( 'WordPress menu', 'learnpress' ),
			MiniAppModel::MENU_COURSE_BUILDER => __( 'Course Builder menu', 'learnpress' ),
		);
		$inputs = '';
		foreach ( $menus as $menu => $label ) {
			$inputs .= sprintf(
				'<label><input type="checkbox" name="menus" value="%1$s"%2$s> %3$s</label>',
				esc_attr( $menu ),
				in_array( $menu, $app->access['menus'] ?? array(), true ) ? ' checked' : '',
				esc_html( $label )
			);
		}

		return sprintf(
			'<fieldset class="lp-mini-app-detail__menus"><legend>%1$s</legend>%2$s<p class="description">%3$s</p></fieldset>',
			esc_html__( 'Show in', 'learnpress' ),
			$inputs,
			esc_html__( 'The title of the app is a menu item for users who can open it, once it is published. Reload the page to see a change.', 'learnpress' )
		);
	}

	/**
	 * Who can open the app when it is published, besides administrators.
	 *
	 * @param MiniAppModel $app
	 *
	 * @return string Not escaped.
	 */
	public static function get_access_label( MiniAppModel $app ): string {
		$parts = array();
		if ( ! empty( $app->access['roles'] ) ) {
			$names = array_intersect_key( wp_roles()->get_names(), array_flip( $app->access['roles'] ) );
			$parts = array_map( 'translate_user_role', array_values( $names ) );
		}

		$total = count( $app->access['user_ids'] ?? array() );
		if ( $total ) {
			/* translators: %d: number of users */
			$parts[] = sprintf( _n( '%d user', '%d users', $total, 'learnpress' ), $total );
		}

		return $parts ? implode( ', ', $parts ) : __( 'Administrators only', 'learnpress' );
	}

	/**
	 * Tell the administrator that other users will see personal data or revenue. It does not stop publishing.
	 *
	 * @param MiniAppModel $app Its working copy is checked.
	 *
	 * @return string Not escaped. Empty when there is nothing to tell.
	 */
	public static function get_sensitive_notice( MiniAppModel $app ): string {
		$data = MiniAppReviewService::instance()->get_sensitive_data( $app->payload );
		if ( ! $data || ( empty( $app->access['roles'] ) && empty( $app->access['user_ids'] ) ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: list of data, for example "student emails, revenue", 2: roles and number of users. */
			__( 'This app shows %1$s of the whole site to: %2$s.', 'learnpress' ),
			implode( ', ', $data ),
			self::get_access_label( $app )
		);
	}

	/**
	 * Which version users run, which one is being changed, and a date.
	 * The date is of publishing, or of the last change when users cannot open the app.
	 *
	 * @param MiniAppModel $app With its payload and published payload.
	 *
	 * @return string
	 */
	public static function html_state( MiniAppModel $app ): string {
		$date   = $app->updated_at ? $app->updated_at : $app->created_at;
		$states = array();

		if ( $app->is_published() ) {
			$date = $app->published_at;
			/* translators: %d: number of a version */
			$states['live'] = sprintf( __( 'Live v%d', 'learnpress' ), $app->published_version );
		} elseif ( $app->published_version ) {
			/* translators: %d: number of a version */
			$states['unpublished'] = sprintf( __( 'Unpublished v%d', 'learnpress' ), $app->published_version );
		}

		if ( ! $states || $app->has_unpublished_changes() ) {
			/* translators: %d: number of a version */
			$states['draft'] = sprintf( __( 'Draft v%d', 'learnpress' ), $app->get_next_version() );
		}

		$parts = array();
		foreach ( $states as $state => $label ) {
			$parts[] = sprintf( '<span class="lp-mini-app-state lp-mini-app-state--%1$s">%2$s</span>', esc_attr( $state ), esc_html( $label ) );
		}
		if ( $date ) {
			$date = ( new LP_Datetime( $date ) )->format( LP_Datetime::I18N_FORMAT_HAS_TIME );
			/* translators: %s: date and time */
			$parts[] = esc_html( sprintf( $app->is_published() ? __( 'Published %s', 'learnpress' ) : __( 'Last Modified %s', 'learnpress' ), $date ) );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * @param MiniAppModel $app With its payload.
	 *
	 * @return string Not escaped.
	 */
	public static function get_publish_label( MiniAppModel $app ): string {
		/* translators: %d: number of a version */
		return sprintf( __( 'Publish v%d', 'learnpress' ), $app->get_next_version() );
	}

	/**
	 * @param MiniAppModel $app With its payload.
	 *
	 * @return string Not escaped, empty when there is no earlier version.
	 */
	public static function get_revert_label( MiniAppModel $app ): string {
		$version = $app->get_revert_version();

		/* translators: %d: number of a version */
		return $version ? sprintf( __( 'Restore v%d', 'learnpress' ), $version ) : '';
	}

	/**
	 * @param string $label
	 * @param array  $select See AdminTemplate::html_tom_select()
	 *
	 * @return string
	 */
	private static function html_audience( string $label, array $select ): string {
		return sprintf(
			'<div class="lp-mini-app-detail__audience"><label for="%1$s">%2$s</label>%3$s</div>',
			esc_attr( $select['id'] ),
			esc_html( $label ),
			AdminTemplate::html_tom_select( $select )
		);
	}
}
