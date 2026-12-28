<?php

namespace LearnPress\TemplateHooks\Admin\MiniApp;

use Exception;
use LearnPress\CourseBuilder\CourseBuilder;
use LearnPress\Filters\MiniApp\MiniAppFilter;
use LearnPress\Helpers\Template;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\TemplateHooks\Profile\ProfileMiniAppTemplate;
use LearnPress\TemplateHooks\TemplateAJAX;
use LP_Profile;
use LP_Request;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Published Mini Apps: list, and one app to use it. Tab of administrators, and the whole screen of other users.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class AdminMiniAppPublishedTemplate {
	const PER_PAGE = 20;

	/**
	 * Argument of the URL: ID of the app that a viewer opens.
	 */
	const URL_ARG = 'mini_app';

	/**
	 * Screens where viewers use their apps, only to build the links of the screen.
	 */
	const PLACE_ADMIN          = 'admin';
	const PLACE_COURSE_BUILDER = 'course_builder';
	const PLACE_PROFILE        = 'profile';

	/**
	 * Check the current user can open an app. Menus ask it several times in a request.
	 *
	 * @return bool
	 */
	public static function has_apps(): bool {
		static $results = array();

		$user_id = get_current_user_id();
		if ( ! isset( $results[ $user_id ] ) ) {
			try {
				$results[ $user_id ] = (bool) MiniAppService::instance()->get_visible_apps( $user_id );
			} catch ( Throwable $e ) {
				$results[ $user_id ] = false;
			}
		}

		return $results[ $user_id ];
	}

	/**
	 * Screen of users who cannot manage apps.
	 *
	 * @param string $place self::PLACE_*
	 *
	 * @return string
	 */
	public static function html_viewer( string $place ): string {
		wp_enqueue_style( AdminMiniAppTemplate::HANDLE );
		wp_enqueue_script( 'lp-mini-app-run' );

		return sprintf(
			'<div class="lp-mini-apps">%s</div>',
			TemplateAJAX::load_content_via_ajax(
				array(
					'id_url'                => 'mini-apps-viewer',
					'place'                 => $place,
					'app_id'                => absint( LP_Request::get_param( self::URL_ARG, 0, 'int', 'get' ) ),
					'enableUpdateParamsUrl' => false,
				),
				array(
					'class'  => self::class,
					'method' => 'render_viewer_html',
				)
			)
		);
	}

	/**
	 * @param array $args [ place, app_id: open an app, 0 for the list ]
	 *
	 * @return stdClass
	 */
	public static function render_viewer_html( array $args ): stdClass {
		$response = new stdClass();

		try {
			$url               = self::get_viewer_url( (string) ( $args['place'] ?? '' ) );
			$response->content = empty( $args['app_id'] )
				? self::html_viewer_list( MiniAppService::instance()->get_visible_apps( get_current_user_id() ), $url )
				: self::html_open( absint( $args['app_id'] ), $url );
		} catch ( Throwable $e ) {
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}

	/**
	 * @param MiniAppModel[] $apps
	 * @param string         $url Screen of the viewer.
	 *
	 * @return string
	 */
	private static function html_viewer_list( array $apps, string $url ): string {
		if ( ! $apps ) {
			return self::html_no_apps();
		}

		$rows = '';
		foreach ( $apps as $app ) {
			$rows .= sprintf(
				'<tr><td><a href="%1$s"><strong>%2$s</strong></a></td><td class="lp-mini-apps__actions"><a href="%1$s" class="lp-button">%3$s</a></td></tr>',
				esc_url( add_query_arg( self::URL_ARG, $app->get_id(), $url ) ),
				esc_html( $app->title ),
				esc_html__( 'Open', 'learnpress' )
			);
		}

		return sprintf( '<div class="lp-max-width-768">%s</div>', AdminMiniAppMyTemplate::html_table( $rows ) );
	}

	/**
	 * @param string $place
	 *
	 * @return string
	 */
	private static function get_viewer_url( string $place ): string {
		switch ( $place ) {
			case self::PLACE_ADMIN:
				return admin_url( 'admin.php?page=' . AdminMiniAppTemplate::PAGE_SLUG );
			case self::PLACE_COURSE_BUILDER:
				return CourseBuilder::get_tab_link( AdminMiniAppTemplate::CB_SLUG );
			default:
				return LP_Profile::instance( get_current_user_id() )->get_tab_link( ProfileMiniAppTemplate::TAB );
		}
	}

	/**
	 * @return string
	 */
	private static function html_no_apps(): string {
		return Template::print_message( __( 'No Mini Apps are published yet.', 'learnpress' ), 'info', false );
	}

	/**
	 * @param array $args [ app_id: open an app, or paged: list ]
	 *
	 * @return stdClass
	 */
	public static function render_html( array $args ): stdClass {
		return AdminMiniAppTemplate::render(
			static fn() => empty( $args['app_id'] ) ? self::html_list( absint( $args['paged'] ?? 1 ) ) : self::html_open( absint( $args['app_id'] ), '#published' )
		);
	}

	/**
	 * @param int $paged
	 *
	 * @return string
	 * @throws Exception
	 */
	private static function html_list( int $paged ): string {
		$filter           = new MiniAppFilter();
		$filter->order_by = MiniAppFilter::COL_PUBLISHED_AT;
		$filter->order    = 'DESC';
		$filter->fields   = MiniAppFilter::LIST_FIELDS;
		$filter->status   = MiniAppModel::STATUS_PUBLISH;
		$filter->limit    = self::PER_PAGE;
		$filter->page     = max( 1, $paged );

		$total = 0;
		$apps  = MiniAppModel::query( $filter, $total );
		if ( ! $apps ) {
			return self::html_no_apps();
		}

		$rows = '';
		foreach ( $apps as $app ) {
			$rows .= sprintf(
				'<tr data-app-id="%1$d"><td><a href="#published/%1$d"><strong>%2$s</strong></a></td><td class="lp-mini-apps__actions">
					<a href="#published/%1$d" class="lp-button">%3$s</a><a href="#my/%1$d" class="lp-button">%4$s</a><button type="button" class="lp-button lp-mini-app-unpublish">%5$s</button></td></tr>',
				$app->get_id(),
				esc_html( $app->title ),
				esc_html__( 'Open', 'learnpress' ),
				esc_html__( 'Edit', 'learnpress' ),
				esc_html__( 'Unpublish', 'learnpress' )
			);
		}

		return Template::combine_components(
			array(
				'wrapper'     => '<div class="lp-max-width-768">',
				'table'       => AdminMiniAppMyTemplate::html_table( $rows ),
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
	 * @param int    $app_id
	 * @param string $url_back
	 *
	 * @return string
	 * @throws Exception
	 */
	private static function html_open( int $app_id, string $url_back ): string {
		$app = MiniAppModel::find( $app_id );
		if ( ! $app || ! MiniAppService::instance()->can_open( $app, get_current_user_id() ) ) {
			throw new Exception( __( 'You do not have permission to open this Mini App.', 'learnpress' ) );
		}

		return sprintf(
			'<div class="lp-mini-apps__open"><div class="lp-mini-app-detail__head"><a href="%4$s" class="lp-button" title="%1$s" aria-label="%1$s"><i class="lp-icon-arrow-left" aria-hidden="true"></i></a><h2>%2$s</h2></div>%3$s</div>',
			esc_attr__( 'Back to the list', 'learnpress' ),
			esc_html( $app->title ),
			AdminMiniAppTemplate::html_app( $app ),
			esc_url( $url_back )
		);
	}
}
