<?php

namespace LearnPress\TemplateHooks\Admin\MiniApp;

use Exception;
use LearnPress\Ajax\MiniApp\MiniAppAdminAjax;
use LearnPress\Helpers\Singleton;
use LearnPress\Helpers\Template;
use LearnPress\Models\MiniApp\MiniAppModel;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\Services\MiniApp\MiniAppService;
use LearnPress\TemplateHooks\Admin\AdminTemplate;
use LearnPress\TemplateHooks\TemplateAJAX;
use LP_Request;
use LP_Settings;
use stdClass;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Mini Apps screen: wp-admin page and Course Builder tab share it.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class AdminMiniAppTemplate {
	use Singleton;

	const PAGE_SLUG = 'learn-press-mini-apps';
	const CB_SLUG   = 'mini-app';
	const HANDLE    = 'lp-mini-app';

	const TAB_CREATE   = 'create';
	const TAB_MY       = 'my';
	const TAB_SETTINGS = 'settings';

	public function init(): void {
		add_filter( 'lp/rest/ajax/allow_callback', array( $this, 'allow_callback' ) );
		add_action( 'learn-press/course-builder/' . self::CB_SLUG . '/layout', array( $this, 'course_builder_layout' ) );
		add_filter( 'learn-press/course-builder/sidebar/menus', array( $this, 'course_builder_menu' ) );
		add_filter( 'learn-press/wp-menus', array( $this, 'admin_menu' ) );
		add_filter( 'learn-press/wp-admin/menu-group', array( $this, 'admin_menu_group' ) );
		add_filter( 'submenu_file', array( $this, 'admin_menu_current' ) );
	}

	/**
	 * Capability of the menu in wp-admin (config/wp-menus.php). Instructors only see it when they have an app.
	 *
	 * @return string
	 */
	public static function get_menu_capability(): string {
		$capability = 'edit_' . LP_COURSE_CPT . 's';

		return ! current_user_can( 'manage_options' ) && current_user_can( $capability )
			&& AdminMiniAppPublishedTemplate::has_apps() ? $capability : 'manage_options';
	}

	/**
	 * Add the apps that have their own item in the menu of wp-admin.
	 *
	 * @param array $menus
	 *
	 * @return array
	 */
	public function admin_menu( array $menus ): array {
		foreach ( AdminMiniAppPublishedTemplate::get_menu_items( AdminMiniAppPublishedTemplate::PLACE_ADMIN ) as $app_id => $item ) {
			// WordPress prints the title as HTML.
			$title                       = esc_html( $item['title'] );
			$menus[ "mini_app_$app_id" ] = array(
				'id'         => self::get_admin_menu_slug( $app_id ),
				'menu_title' => $title,
				'page_title' => $title,
				'capability' => self::get_menu_capability(),
				'priority'   => 20,
				'callback'   => false,
			);
		}

		return $menus;
	}

	/**
	 * Put the apps right after "Mini Apps".
	 *
	 * @param array $groups
	 *
	 * @return array
	 */
	public function admin_menu_group( array $groups ): array {
		$slugs = array_map(
			array( self::class, 'get_admin_menu_slug' ),
			array_keys( AdminMiniAppPublishedTemplate::get_menu_items( AdminMiniAppPublishedTemplate::PLACE_ADMIN ) )
		);
		foreach ( $groups as $group => $menus ) {
			$position = array_search( self::PAGE_SLUG, array_values( $menus ), true );
			if ( false !== $position ) {
				array_splice( $groups[ $group ], $position + 1, 0, $slugs );
			}
		}

		return $groups;
	}

	/**
	 * Highlight the item of the open app instead of "Mini Apps".
	 *
	 * @param string|null $submenu_file
	 *
	 * @return string|null
	 */
	public function admin_menu_current( $submenu_file ) {
		if ( self::PAGE_SLUG !== LP_Request::get_param( 'page', '', 'key', 'get' ) ) {
			return $submenu_file;
		}

		$app_id = AdminMiniAppPublishedTemplate::get_open_id();
		$items  = AdminMiniAppPublishedTemplate::get_menu_items( AdminMiniAppPublishedTemplate::PLACE_ADMIN );

		return isset( $items[ $app_id ] ) ? self::get_admin_menu_slug( $app_id ) : $submenu_file;
	}

	/**
	 * @param int $app_id
	 *
	 * @return string A link, because the menu has no page of its own.
	 */
	private static function get_admin_menu_slug( int $app_id ): string {
		return sprintf( 'admin.php?page=%1$s&%2$s=%3$d', self::PAGE_SLUG, AdminMiniAppPublishedTemplate::URL_ARG, $app_id );
	}

	/**
	 * Hide the menu of the Course Builder when the user has no app, and add the apps that have their own item.
	 *
	 * @param array $menus
	 *
	 * @return array
	 */
	public function course_builder_menu( array $menus ): array {
		if ( ! MiniAppService::instance()->is_manager( get_current_user_id() )
			&& ! AdminMiniAppPublishedTemplate::has_apps() ) {
			$menus = array_filter( $menus, static fn( array $menu ) => self::CB_SLUG !== $menu['slug'] );
		}

		$items = AdminMiniAppPublishedTemplate::get_menu_items( AdminMiniAppPublishedTemplate::PLACE_COURSE_BUILDER );
		foreach ( $menus as $key => $menu ) {
			if ( self::CB_SLUG !== $menu['slug'] ) {
				continue;
			}

			foreach ( $items as $app_id => $item ) {
				$menus[] = array(
					'title'     => $item['title'],
					'slug'      => self::CB_SLUG . '-' . $app_id,
					'icon'      => $menu['icon'] ?? '',
					'priority'  => ( $menu['priority'] ?? 0 ) + 1,
					'link'      => $item['url'],
					'is_active' => $item['is_open'],
				);
				if ( $item['is_open'] ) {
					$menus[ $key ]['is_active'] = false;
				}
			}
		}

		return $menus;
	}

	/**
	 * @param array $callbacks
	 *
	 * @return array
	 */
	public function allow_callback( array $callbacks ): array {
		/**
		 * @uses AdminMiniAppMyTemplate::render_html
		 * @uses AdminMiniAppPublishedTemplate::render_viewer_html
		 */
		$callbacks[] = AdminMiniAppMyTemplate::class . ':render_html';
		$callbacks[] = AdminMiniAppPublishedTemplate::class . ':render_viewer_html';

		return $callbacks;
	}

	/**
	 * Page of wp-admin (config/wp-menus.php).
	 *
	 * @return void
	 */
	public function admin_page_output() {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo AdminTemplate::html_on_wp_admin_screen(
			array(
				'content' => $this->html_content( AdminMiniAppPublishedTemplate::PLACE_ADMIN ),
				'title'   => __( 'Mini Apps', 'learnpress' ),
				'id'      => 'lp-mini-apps-admin',
			)
		);
	}

	/**
	 * Tab of the Course Builder (config/course-builder/menus.php).
	 *
	 * @return void
	 */
	public function course_builder_layout() {
		echo Template::combine_components( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			array(
				'wrapper'     => '<div class="cb-tab-mini-apps">',
				'header'      => sprintf(
					'<div class="cb-tab-header"><h2 class="lp-cb-tab__title">%s</h2></div>',
					esc_html__( 'Mini Apps', 'learnpress' )
				),
				'content'     => $this->html_content( AdminMiniAppPublishedTemplate::PLACE_COURSE_BUILDER ),
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * Tabs and their panels. Create and Settings are printed with the page, My Mini Apps is loaded when it is opened.
	 * Users who cannot manage apps only get the list of apps published to them.
	 * An app opened from a menu is shown without the tabs.
	 *
	 * @param string $place AdminMiniAppPublishedTemplate::PLACE_*.
	 *
	 * @return string
	 */
	public function html_content( string $place ): string {
		$service = MiniAppService::instance();
		if ( ! $service->is_manager( get_current_user_id() ) || AdminMiniAppPublishedTemplate::get_open_id() ) {
			return AdminMiniAppPublishedTemplate::html_viewer( $place );
		}

		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
		wp_enqueue_script( 'lp-mini-app-run' );

		$tabs = array(
			self::TAB_CREATE   => __( 'Create', 'learnpress' ),
			self::TAB_MY       => __( 'My Mini Apps', 'learnpress' ),
			self::TAB_SETTINGS => __( 'Settings', 'learnpress' ),
		);
		if ( ! $service->is_enabled() ) {
			$tabs = array( self::TAB_SETTINGS => $tabs[ self::TAB_SETTINGS ] );
		}

		$icons  = array(
			self::TAB_CREATE   => 'plus',
			self::TAB_MY       => 'folder',
			self::TAB_SETTINGS => 'cog',
		);
		$items  = '';
		$panels = '';
		foreach ( $tabs as $tab => $label ) {
			if ( self::TAB_MY === $tab ) {
				$content = self::html_panel( AdminMiniAppMyTemplate::class, $place );
			} else {
				$content = self::TAB_SETTINGS === $tab ? self::html_setting() : AdminMiniAppCreateTemplate::instance()->html_content();
			}

			$items  .= sprintf(
				'<a href="#%1$s" class="lp-mini-apps__tab" data-tab="%1$s"><i class="lp-icon-%2$s" aria-hidden="true"></i>%3$s</a>',
				esc_attr( $tab ),
				esc_attr( $icons[ $tab ] ),
				esc_html( $label )
			);
			$panels .= sprintf(
				'<div class="lp-mini-apps__panel lp-hidden" data-tab="%1$s">%2$s</div>',
				esc_attr( $tab ),
				$content
			);
		}

		return Template::combine_components(
			array(
				'wrapper'     => sprintf(
					'<div class="lp-mini-apps" data-nonce="%1$s" data-i18n="%2$s">',
					esc_attr( MiniAppAdminAjax::create_action_nonce() ),
					esc_attr( wp_json_encode( self::get_texts() ) )
				),
				'tabs'        => sprintf(
					'<nav class="lp-mini-apps__nav" aria-label="%1$s">%2$s</nav>',
					esc_attr__( 'Mini Apps', 'learnpress' ),
					$items
				),
				'panels'      => $panels,
				'wrapper_end' => '</div>',
			)
		);
	}

	/**
	 * Run a callback of a tab, for administrators only.
	 *
	 * @param callable $callback Returns HTML.
	 *
	 * @return stdClass
	 */
	public static function render( callable $callback ): stdClass {
		$response = new stdClass();

		try {
			if ( ! MiniAppService::instance()->is_manager( get_current_user_id() ) ) {
				throw new Exception( __( 'You do not have permission to manage Mini Apps.', 'learnpress' ) );
			}

			$response->content = $callback();
		} catch ( Throwable $e ) {
			$response->content = Template::print_message( $e->getMessage(), 'error', false );
		}

		return $response;
	}

	/**
	 * Enable switch and AI provider.
	 *
	 * @return string
	 */
	private static function html_setting(): string {
		$ai       = MiniAppAiService::instance();
		$status   = $ai->get_status();
		$provider = '';
		if ( MiniAppAiService::STATUS_READY === $status ) {
			$provider = sprintf(
				'<div class="lp-mini-apps__field"><label for="lp-mini-app-provider">%1$s</label>%2$s<p class="description"><a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'AI provider', 'learnpress' ),
				self::html_select(
					'provider',
					array( '' => __( 'First connected provider', 'learnpress' ) ) + $ai->get_providers(),
					(string) LP_Settings::get_option( MiniAppAiService::OPTION_PROVIDER, '' ),
					'lp-mini-app-provider'
				),
				esc_url( admin_url( 'options-connectors.php' ) ),
				esc_html__( 'Manage connectors', 'learnpress' )
			);
		}

		return Template::combine_components(
			array(
				'form'     => '<form class="lp-mini-apps__settings">',
				'title'    => sprintf( '<h2>%s</h2>', esc_html__( 'Settings', 'learnpress' ) ),
				'enable'   => sprintf(
					'<div class="lp-mini-apps__field"><span>%1$s</span>%2$s</div>',
					esc_html__( 'Enable Mini Apps', 'learnpress' ),
					AdminTemplate::html_toggle_enable(
						array(
							'name'       => 'enable',
							'value'      => MiniAppService::instance()->is_enabled(),
							'aria_label' => __( 'Enable Mini Apps', 'learnpress' ),
						)
					)
				),
				'guide'    => AdminMiniAppCreateTemplate::html_connector_guide( $status ),
				'provider' => $provider,
				'button'   => sprintf( '<button type="submit" class="lp-button lp-mini-apps__primary">%s</button>', esc_html__( 'Save', 'learnpress' ) ),
				'form_end' => '</form>',
			)
		);
	}

	/**
	 * @param string $name
	 * @param array  $options value => label
	 * @param string $value
	 * @param string $id
	 *
	 * @return string
	 */
	public static function html_select( string $name, array $options, string $value, string $id ): string {
		$html = '';
		foreach ( $options as $key => $label ) {
			$html .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $key ),
				selected( (string) $key, $value, false ),
				esc_html( $label )
			);
		}

		return sprintf( '<select id="%1$s" name="%2$s">%3$s</select>', esc_attr( $id ), esc_attr( $name ), $html );
	}

	/**
	 * Element that mini-app-run.js turns into the isolated iframe. The code of the app is only printed here, as data.
	 *
	 * @param MiniAppModel $app
	 * @param bool         $draft The working copy.
	 *
	 * @return string
	 */
	public static function html_app( MiniAppModel $app, bool $draft = false ): string {
		$payload = $draft ? $app->payload : $app->published_payload;

		return sprintf(
			'<div class="lp-mini-app" data-app="%s"></div>',
			_wp_specialchars(
				(string) wp_json_encode(
					array(
						'app_id' => $app->get_id(),
						'draft'  => $draft ? 1 : 0,
						'title'  => $app->title,
						'ui'     => $payload['ui'] ?? new stdClass(),
					)
				),
				ENT_QUOTES,
				false,
				true
			)
		);
	}

	/**
	 * Panel loaded by mini-app.js when its tab is opened.
	 *
	 * The state of AI is sent with the args: LearnPress answers AJAX before WordPress connects its AI client.
	 * It only changes what this administrator sees.
	 *
	 * @param string $class_name
	 * @param string $place AdminMiniAppPublishedTemplate::PLACE_*, for the links that open an app.
	 *
	 * @return string
	 */
	private static function html_panel( string $class_name, string $place ): string {
		return TemplateAJAX::load_content_via_ajax(
			array(
				'id_url'                  => 'mini-apps',
				'place'                   => $place,
				'ai_status'               => MiniAppAiService::instance()->get_status(),
				'paged'                   => 1,
				'enableUpdateParamsUrl'   => false,
				'enableScrollToView'      => false,
				'html_no_load_ajax_first' => '',
			),
			array(
				'class'  => $class_name,
				'method' => 'render_html',
			)
		);
	}

	/**
	 * @return string[]
	 */
	private static function get_texts(): array {
		return array(
			'error'          => __( 'Something went wrong, please try again.', 'learnpress' ),
			'generating'     => __( 'AI is building your Mini App. This can take one or two minutes.', 'learnpress' ),
			'fixing'         => __( 'AI is correcting the Mini App.', 'learnpress' ),
			'leaveTitle'     => __( 'AI is still working', 'learnpress' ),
			'leaveText'      => __( 'If you leave now, you do not see the answer here. Open this Mini App again later to see the result.', 'learnpress' ),
			'leave'          => __( 'Leave', 'learnpress' ),
			'stay'           => __( 'Stay', 'learnpress' ),
			'imageError'     => __( 'Please choose jpg, png or webp images, up to 5 MB each and 4 images.', 'learnpress' ),
			'voiceError'     => __( 'The microphone is not available.', 'learnpress' ),
			'removeImage'    => __( 'Remove image', 'learnpress' ),
			'rules'          => __( 'Code that does not work in Mini Apps:', 'learnpress' ),
			'reviewProblem'  => __( 'Problems were found in the code', 'learnpress' ),
			'publishTitle'   => __( 'Publish this version?', 'learnpress' ),
			'publishText'    => __( 'Users who can open this Mini App get it right away.', 'learnpress' ),
			'confirmReview'  => __( 'I have read the problems and want to publish anyway', 'learnpress' ),
			'cancel'         => __( 'Cancel', 'learnpress' ),
			'unpublish'      => __( 'Unpublish', 'learnpress' ),
			'unpublishTitle' => __( 'Unpublish this Mini App?', 'learnpress' ),
			'unpublishText'  => __( 'Users can no longer open it. You can publish it again at any time.', 'learnpress' ),
			'revertText'     => __( 'The draft is replaced, and changes you have not published are lost. Users keep their version until you publish.', 'learnpress' ),
			'delete'         => __( 'Delete', 'learnpress' ),
			'deleteTitle'    => __( 'Delete this Mini App?', 'learnpress' ),
			'deleteText'     => __( 'Its chat and uploaded images are deleted too. This cannot be undone.', 'learnpress' ),
		);
	}
}
