<?php

namespace LearnPress\TemplateHooks\Admin\MiniApp;

use Exception;
use LearnPress\CourseBuilder\CourseBuilder;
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
 * Published Mini Apps for the users who can open them: list, and one app to use it. Administrators only open an app here.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class AdminMiniAppPublishedTemplate {
	/**
	 * Argument of the URL: ID of the app that a viewer opens.
	 */
	const URL_ARG = 'mini_app';

	/**
	 * Screens where viewers use their apps, only to build the links of the screen.
	 */
	const PLACE_ADMIN          = MiniAppModel::MENU_ADMIN;
	const PLACE_COURSE_BUILDER = MiniAppModel::MENU_COURSE_BUILDER;
	const PLACE_PROFILE        = 'profile';

	/**
	 * Apps the current user can open. Menus ask it several times in a request.
	 *
	 * @return MiniAppModel[]
	 */
	private static function get_apps(): array {
		static $results = array();

		$user_id = get_current_user_id();
		if ( ! isset( $results[ $user_id ] ) ) {
			try {
				$results[ $user_id ] = MiniAppService::instance()->get_visible_apps( $user_id );
			} catch ( Throwable $e ) {
				$results[ $user_id ] = array();
			}
		}

		return $results[ $user_id ];
	}

	/**
	 * @return bool
	 */
	public static function has_apps(): bool {
		return (bool) self::get_apps();
	}

	/**
	 * Apps with their own item in a menu, for the current user.
	 *
	 * @param string $place self::PLACE_ADMIN or self::PLACE_COURSE_BUILDER
	 *
	 * @return array[] ID of the app => [ title => not escaped, url, is_open ]
	 */
	public static function get_menu_items( string $place ): array {
		$items = array();
		foreach ( self::get_apps() as $app ) {
			if ( in_array( $place, $app->access['menus'] ?? array(), true ) ) {
				$items[ $app->get_id() ] = array(
					'title'   => $app->title,
					'url'     => self::get_open_url( $app->get_id(), $place ),
					'is_open' => self::get_open_id() === $app->get_id(),
				);
			}
		}
		// Publishing an app again must not move its item.
		ksort( $items );

		return $items;
	}

	/**
	 * @return int ID of the app in the URL, 0 for none.
	 */
	public static function get_open_id(): int {
		return absint( LP_Request::get_param( self::URL_ARG, 0, 'int', 'get' ) );
	}

	/**
	 * Screen of users who cannot manage apps, and of an app opened from a menu.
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
					'app_id'                => self::get_open_id(),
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
				// Administrators come from the tab My Mini Apps.
				: self::html_open( absint( $args['app_id'] ), $url . ( MiniAppService::instance()->is_manager( get_current_user_id() ) ? '#my' : '' ) );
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
			return Template::print_message( __( 'No Mini Apps are published yet.', 'learnpress' ), 'info', false );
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
	 * @param int    $app_id
	 * @param string $place self::PLACE_*
	 *
	 * @return string URL that opens the published copy of an app.
	 */
	public static function get_open_url( int $app_id, string $place ): string {
		return add_query_arg( self::URL_ARG, $app_id, self::get_viewer_url( $place ) );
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
