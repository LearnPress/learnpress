<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services\MiniApp;

use Brain\Monkey\Functions;
use Exception;
use LearnPress\Models\MiniApp\MiniAppMessageModel;
use LearnPress\Services\MiniApp\MiniAppAiService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Unit tests for MiniAppAiService with a fake AI client.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class MiniAppAiServiceTest extends BrainMonkeyTestCase {

	/**
	 * @var array Answers of AI, in order.
	 */
	private $answers = array();

	/**
	 * @var array Calls of the prompt builder for each request.
	 */
	private $requests = array();

	private $connected = array( 'openai' );

	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'LP_Settings', false ) ) {
			eval( 'class LP_Settings { public static $provider = ""; public static function get_option( $name, $default = false ) { return self::$provider; } }' );
			eval( 'namespace WordPress\AiClient; class AiClient { public static $registry; public static function defaultRegistry() { return self::$registry; } }' );
			eval( 'namespace WordPress\AiClient\Providers\Http\DTO; class RequestOptions { public function setTimeout( $timeout ) {} }' );
			eval( 'namespace WordPress\AiClient\Providers\Models\DTO; class ModelConfig { public $options; public function setCustomOptions( $options ) { $this->options = $options; } }' );
		}
		\WordPress\AiClient\AiClient::$registry = new class( $this->connected ) {
			public $connected;

			public function __construct( &$connected ) {
				$this->connected = &$connected;
			}

			public function hasProvider( $id ) {
				return 'google' !== $id;
			}

			public function getProviderRequestAuthentication( $id ) {
				return in_array( $id, $this->connected, true ) ? (object) array() : null;
			}
		};

		$connector = static fn( $name, $type = 'ai_provider' ) => array(
			'type'           => $type,
			'name'           => $name,
			'authentication' => array( 'method' => 'cloud_service' === $type ? 'none' : 'api_key' ),
		);
		Functions\when( 'wp_get_connectors' )->justReturn(
			array(
				'anthropic' => $connector( 'Anthropic' ),
				'google'    => $connector( 'Google' ),
				'openai'    => $connector( 'OpenAI' ),
				'jetpack'   => $connector( 'Jetpack', 'cloud_service' ),
			)
		);
		Functions\when( 'wp_supports_ai' )->justReturn( true );
		Functions\when( 'learn_press_get_currency' )->justReturn( 'USD' );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, $flags ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => is_object( $v ) );
		Functions\when( 'wp_ai_client_prompt' )->alias(
			function ( $prompt ) {
				$this->requests[] = array( 'prompt' => array( $prompt ) );

				return new class( $this->requests[ count( $this->requests ) - 1 ], $this->answers ) {
					private $request;
					private $answers;

					public function __construct( &$request, &$answers ) {
						$this->request = &$request;
						$this->answers = &$answers;
					}

					public function __call( $name, $args ) {
						$this->request[ $name ][] = $args[0] ?? null;
						if ( 'generate_text' !== $name ) {
							return $this;
						}
						$answer = array_shift( $this->answers );

						return is_array( $answer ) ? json_encode( $answer ) : $answer;
					}
				};
			}
		);
	}

	private function answer( string $js = '', $limit = 10 ): array {
		return array(
			'reply' => 'Done.',
			'app'   => array(
				'version' => 1,
				'title'   => 'Orders',
				'queries' => array(
					array(
						'id'           => 'orders',
						'dataset'      => 'orders',
						'measures'     => array( 'count' ),
						'dimensions'   => array(),
						'filters'      => array(),
						'user_filters' => array(),
						'order_by'     => array(),
						'limit'        => $limit,
					),
				),
				'ui'      => array(
					'html' => '',
					'css'  => '',
					'js'   => $js,
				),
			),
		);
	}

	private function input_of( int $request ): array {
		return json_decode( $this->requests[ $request ]['prompt'][0], true );
	}

	public function test_status_and_providers(): void {
		$service = MiniAppAiService::instance();
		$this->assertSame( array( 'openai' => 'OpenAI' ), $service->get_providers() );
		$this->assertSame( 'ready', $service->get_status() );

		$this->connected = array();
		$this->assertSame( 'not_connected', $service->get_status() );
		try {
			$service->generate( 'Orders' );
			$this->fail( 'No exception.' );
		} catch ( Exception $e ) {
			$this->assertSame( array(), $this->requests );
		}

		Functions\when( 'wp_supports_ai' )->justReturn( false );
		$this->assertSame( 'no_client', $service->get_status() );
	}

	public function test_request_has_only_chat_app_and_catalog(): void {
		$this->answers    = array( $this->answer() );
		$message          = new MiniAppMessageModel();
		$message->content = 'Earlier message';
		$message->user_id = 777;
		$app              = $this->answer()['app'];

		$result = MiniAppAiService::instance()->generate( 'Add a chart', $app, array( $message ), array( '/image.png' ) );

		$this->assertSame( 'Done.', $result['reply'] );
		$this->assertSame( $app, $result['payload'] );
		$this->assertSame(
			array(
				'chat'        => array(
					array(
						'role'    => 'user',
						'content' => 'Earlier message',
					),
				),
				'current_app' => $app,
				'currency'    => 'USD',
				'request'     => 'Add a chart',
			),
			$this->input_of( 0 )
		);
		$request = $this->requests[0];
		$this->assertSame( array( 'openai' ), $request['using_provider'] );
		$this->assertSame( array( '/image.png' ), $request['with_file'] );
		$this->assertSame( array( 'store' => false ), $request['using_model_config'][0]->options );
		$this->assertStringContainsString( '"quiz_attempts"', $request['using_system_instruction'][0] );
		$this->assertStringNotContainsString( 'wp_', $request['using_system_instruction'][0] );
	}

	public function test_chosen_provider_is_used_only_when_connected(): void {
		$this->connected         = array( 'openai', 'anthropic' );
		$this->answers           = array( $this->answer(), $this->answer() );
		\LP_Settings::$provider = 'openai';
		MiniAppAiService::instance()->generate( 'Orders' );
		\LP_Settings::$provider = 'google';
		MiniAppAiService::instance()->generate( 'Orders' );

		$this->assertSame( array( 'openai' ), $this->requests[0]['using_provider'] );
		$this->assertSame( array( 'anthropic' ), $this->requests[1]['using_provider'] );
	}

	public function test_invalid_app_is_rejected_and_can_be_corrected(): void {
		$this->answers = array( $this->answer( '', 900 ), $this->answer() );
		$first         = MiniAppAiService::instance()->generate( 'Orders' );

		$this->assertCount( 1, $this->requests, 'one request to AI for one call' );
		$this->assertNull( $first['payload'] );
		$this->assertStringContainsString( 'limit of orders', $first['rejected']['problems'][0] );

		$second = MiniAppAiService::instance()->generate( 'Orders', array(), array(), array(), $first['rejected'] );
		$this->assertNotNull( $second['payload'] );
		$this->assertSame( array(), $second['rejected'] );
		$this->assertSame( $first['rejected']['problems'], $this->input_of( 1 )['problems_to_fix'] );
		$this->assertSame( 900, $this->input_of( 1 )['rejected_answer']['app']['queries'][0]['limit'] );
	}

	public function test_forbidden_code_is_reported_with_its_app(): void {
		$this->answers = array( $this->answer( 'eval( 1 )' ) );
		$result        = MiniAppAiService::instance()->generate( 'Orders' );

		$this->assertSame( 'eval( 1 )', $result['payload']['ui']['js'] );
		$this->assertSame( array( 'eval in js' ), $result['rejected']['problems'] );
	}

	public function test_refused_request_has_no_app(): void {
		$this->answers = array(
			array(
				'reply' => 'I can only read data.',
				'app'   => null,
			),
		);

		$this->assertSame(
			array(
				'reply'    => 'I can only read data.',
				'payload'  => null,
				'rejected' => array(),
			),
			MiniAppAiService::instance()->generate( 'Delete all orders' )
		);
	}

	public function test_error_of_provider_is_reported_without_retry(): void {
		$this->answers = array(
			new class() {
				public function get_error_message() {
					return 'No credit.';
				}
			},
		);

		try {
			MiniAppAiService::instance()->generate( 'Orders' );
			$this->fail( 'No exception.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'OpenAI could not answer: No credit.', $e->getMessage() );
			$this->assertCount( 1, $this->requests );
		}
	}
}
