<?php

declare( strict_types=1 );

namespace LearnPress\Tests\Unit\Services;

use Brain\Monkey\Functions;
use LearnPress\Services\OpenAiService;
use LearnPress\Tests\Helpers\BrainMonkeyTestCase;

class OpenAiServiceTest extends BrainMonkeyTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->define_stubs();
		$this->reset_singleton( OpenAiService::class );
	}

	private function define_stubs(): void {
		if ( ! class_exists( 'LP_Settings', false ) ) {
			eval(
				'class LP_Settings {
					public static array $options = array();
					public static array $updated = array();
					public static function get_option( string $key, $default = "" ) {
						return self::$options[ $key ] ?? $default;
					}
					public static function update_option( $name, $value, $prefix = "learn_press_" ) {
						self::$updated[ $name ] = $value;
						self::$options[ $name ] = $value;
					}
				}'
			);
		}

		if ( ! class_exists( 'LP_Helper', false ) ) {
			eval(
				'class LP_Helper {
					public static function json_decode( string $json, bool $assoc = false ) {
						return json_decode( $json, $assoc );
					}
				}'
			);
		}
	}

	private function reset_singleton( string $class_name ): void {
		$ref = new \ReflectionProperty( $class_name, 'instance' );
		$ref->setValue( null, null );
	}

	private function make_service(): OpenAiService {
		\LP_Settings::$updated = array();
		\LP_Settings::$options = array(
			'open_ai_secret_key'              => 'sk-test',
			'open_ai_text_model_type'         => 'gpt-4.1',
			'open_ai_image_model_type'        => 'gpt-image-1',
			'open_ai_max_token'               => 250,
		);

		$service                     = OpenAiService::instance();
		$service->secret_key         = 'sk-test';
		$service->urlChartCompletion = 'https://example.test/v1/chat/completions';

		return $service;
	}

	/**
	 * @dataProvider retired_text_model_provider
	 */
	public function test_get_settings_maps_retired_text_model_to_replacement( string $saved, string $expected ): void {
		$service = $this->make_service();

		\LP_Settings::$options['open_ai_text_model_type'] = $saved;
		$service->get_settings();

		$this->assertSame( $expected, $service->text_model_type );

		if ( $saved === $expected ) {
			$this->assertArrayNotHasKey( 'open_ai_text_model_type', \LP_Settings::$updated );
		} else {
			$this->assertSame( $expected, \LP_Settings::$updated['open_ai_text_model_type'] );
		}
	}

	public function retired_text_model_provider(): array {
		return array(
			'gpt-5'         => array( 'gpt-5', 'gpt-6.2-sol' ),
			'gpt-5-mini'    => array( 'gpt-5-mini', 'gpt-6.1-terra' ),
			'gpt-5-nano'    => array( 'gpt-5-nano', 'gpt-6-luna' ),
			'still allowed' => array( 'gpt-4.1', 'gpt-4.1' ),
		);
	}

	public function test_get_settings_maps_retired_image_model_to_replacement(): void {
		$service = $this->make_service();

		$service->get_settings();
		$this->assertSame( 'gpt-image-2.5-sunburst', $service->image_model_type );
		$this->assertSame( 'gpt-image-2.5-sunburst', \LP_Settings::$updated['open_ai_image_model_type'] );

		\LP_Settings::$options['open_ai_image_model_type'] = 'gpt-image-2';
		$service->get_settings();
		$this->assertSame( 'gpt-image-2', $service->image_model_type );
	}

	public function test_handle_params_for_send_chat_completion_includes_tools_and_tool_choice(): void {
		$service  = $this->make_service();
		$messages = array(
			array(
				'role'    => 'user',
				'content' => 'hello',
			),
		);
		$tools    = array(
			array(
				'type'     => 'function',
				'function' => array( 'name' => 'get_lesson_content' ),
			),
		);

		$params = $service->handle_params_for_send_chat_completion(
			array(
				'messages'    => $messages,
				'tools'       => $tools,
				'tool_choice' => 'auto',
			)
		);

		$this->assertArrayHasKey( 'messages', $params );
		$this->assertSame( $messages, $params['messages'] );
		$this->assertArrayHasKey( 'tools', $params );
		$this->assertSame( $tools, $params['tools'] );
		$this->assertArrayHasKey( 'tool_choice', $params );
		$this->assertSame( 'auto', $params['tool_choice'] );
		$this->assertArrayNotHasKey( 'response_format', $params );
	}

	public function test_handle_params_for_send_chat_completion_adds_response_format_without_tools(): void {
		$service = $this->make_service();

		$params = $service->handle_params_for_send_chat_completion(
			array(
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'summarize lesson',
					),
				),
			)
		);

		$this->assertArrayHasKey( 'response_format', $params );
		$this->assertSame( array( 'type' => 'json_object' ), $params['response_format'] );
		$this->assertArrayNotHasKey( 'temperature', $params );
		$this->assertArrayNotHasKey( 'frequency_penalty', $params );
		$this->assertArrayNotHasKey( 'presence_penalty', $params );
	}

	public function test_send_chat_request_returns_raw_tool_calls_message(): void {
		$service  = $this->make_service();
		$captured = array();

		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$captured ) {
				$captured['url']  = $url;
				$captured['args'] = $args;
				return array( 'ok' => true );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn(
			json_encode(
				array(
					'usage'   => array(
						'total_tokens' => 42,
					),
					'choices' => array(
						array(
							'message' => array(
								'role'       => 'assistant',
								'content'    => null,
								'tool_calls' => array(
									array(
										'id'       => 'call_1',
										'function' => array(
											'name'      => 'get_lesson_content',
											'arguments' => '{"lesson_id":10}',
										),
									),
								),
							),
						),
					),
				)
			)
		);

		$message = $service->send_chat_request(
			array(
				'messages' => array(
					array(
						'role'    => 'user',
						'content' => 'help me',
					),
				),
				'tools'    => array(
					array(
						'type'     => 'function',
						'function' => array( 'name' => 'get_lesson_content' ),
					),
				),
			)
		);

		$this->assertSame( 'https://example.test/v1/chat/completions', $captured['url'] );
		$this->assertArrayHasKey( 'tool_calls', $message );
		$this->assertSame( 'get_lesson_content', $message['tool_calls'][0]['function']['name'] );
		$this->assertSame( 42, $message['usage']['total_tokens'] );
	}
}
