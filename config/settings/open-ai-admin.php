<?php
return apply_filters(
	'lp/settings/open-ai',
	array_merge(
		apply_filters(
			'learn-press/course-settings-fields/single',
			[
				[
					'title' => esc_html__( 'OpenAI', 'learnpress' ),
					'type'  => 'title',
				],
				[
					'title'   => esc_html__( 'Enable OpenAI', 'learnpress' ),
					'id'      => 'enable_open_ai',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Enable this option and enter your OpenAI secret key below to activate this feature.', 'learnpress' ),
				],
				[
					'title'   => __( 'Secret Key', 'learnpress' ),
					'id'      => 'open_ai_secret_key',
					'default' => '',
					'type'    => 'textarea',
					'desc'    => sprintf(
					/* translators: 1. profile url */
						__(
							'Get your OpenAI secret key <a href="%1$s" target="_blank" rel="noopener noreferrer">here</a>. Read the quickstart guide <a href="%2$s" target="_blank" rel="noopener noreferrer">here</a>.',
							'learnpress'
						),
						'https://platform.openai.com/account/api-keys',
						'https://platform.openai.com/docs/quickstart'
					),
				],
				[
					'title'   => __( 'Text Model', 'learnpress' ),
					'id'      => 'open_ai_text_model_type',
					'default' => 'gpt-6.1-terra',
					'type'    => 'select',
					'options' => array(
						'gpt-6.3-astra'          => esc_html__( 'GPT-6.3 Astra', 'learnpress' ),
						'gpt-6.2-sol'            => esc_html__( 'GPT-6.2 Sol', 'learnpress' ),
						'gpt-6.1-terra'          => esc_html__( 'GPT-6.1 Terra', 'learnpress' ),
						'gpt-6-luna'             => esc_html__( 'GPT-6 Luna', 'learnpress' ),
						'gpt-5.6-sol'            => esc_html__( 'GPT-5.6 Sol', 'learnpress' ),
						'gpt-5.6-terra'          => esc_html__( 'GPT-5.6 Terra', 'learnpress' ),
						'gpt-5.6-luna'           => esc_html__( 'GPT-5.6 Luna', 'learnpress' ),
						'gpt-5.6'                => esc_html__( 'GPT-5.6', 'learnpress' ),
						'gpt-5.5'                => esc_html__( 'GPT-5.5', 'learnpress' ),
						'gpt-5.4'                => esc_html__( 'GPT-5.4', 'learnpress' ),
						'gpt-5.3'                => esc_html__( 'GPT-5.3', 'learnpress' ),
						'gpt-5.2'                => esc_html__( 'GPT-5.2', 'learnpress' ),
						'gpt-5.1'                => esc_html__( 'GPT-5.1', 'learnpress' ),
						'gpt-4.1'                => esc_html__( 'GPT-4.1', 'learnpress' ),
					),
				],
				[
					'title'   => __( 'Image Model', 'learnpress' ),
					'id'      => 'open_ai_image_model_type',
					'default' => 'gpt-image-2.6-sunburst',
					'type'    => 'select',
					'options' => array(
						'gpt-image-2.6-sunburst' => esc_html__( 'GPT Image 2.6 Sunburst', 'learnpress' ),
						'gpt-image-2.6-flare'    => esc_html__( 'GPT Image 2.6 Flare', 'learnpress' ),
						'gpt-image-2.5-sunburst' => esc_html__( 'GPT Image 2.5 Sunburst', 'learnpress' ),
						'gpt-image-2.5-flare'    => esc_html__( 'GPT Image 2.5 Flare', 'learnpress' ),
						'gpt-image-2'            => esc_html__( 'GPT Image 2', 'learnpress' ),
					),
				],
				[
					'title'             => __( 'Max Tokens', 'learnpress' ),
					'id'                => 'open_ai_max_token',
					'default'           => 4000,
					'type'              => 'number',
					'desc'              => esc_html__( 'Set to 0 for no limit.', 'learnpress' ),
					'custom_attributes' => array(
						'min'  => 0,
						'step' => 1,
					),
				],
				[
					'type' => 'sectionend',
				],
				[
					'title' => esc_html__( 'AI Assistant', 'learnpress' ),
					'type'  => 'title',
				],
				[
					'title'   => esc_html__( 'Enable AI Assistant', 'learnpress' ),
					'id'      => 'ai_assistant_enabled',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Enable the AI Assistant for learners on lesson pages. Requires OpenAI to be enabled and a valid secret key.', 'learnpress' ),
				],
				[
					'title'   => esc_html__( 'Enable Free Chat', 'learnpress' ),
					'id'      => 'ai_assistant_free_chat',
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Allow learners to type free-form questions. When disabled, only quick action buttons are shown.', 'learnpress' ),
				],
				[
					'title'   => esc_html__( 'Enable Summarize Lesson', 'learnpress' ),
					'id'      => 'ai_assistant_summarize_enabled',
					'default' => 'yes',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Allow learners to use the Summarize Lesson action.', 'learnpress' ),
				],
				[
					'title'   => esc_html__( 'Enable Explain Concept', 'learnpress' ),
					'id'      => 'ai_assistant_explain_enabled',
					'default' => 'yes',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Allow learners to use the Explain Concept action.', 'learnpress' ),
				],
				[
					'title'   => esc_html__( 'Enable Quick Quiz', 'learnpress' ),
					'id'      => 'ai_assistant_quick_quiz_enabled',
					'default' => 'yes',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Allow learners to start and continue quick quizzes.', 'learnpress' ),
				],
				[
					'title'   => esc_html__( 'Enable Smart Review', 'learnpress' ),
					'id'      => 'ai_assistant_smart_review_enabled',
					'default' => 'yes',
					'type'    => 'checkbox',
					'desc'    => esc_html__( 'Allow learners to use the Smart Review action.', 'learnpress' ),
				],
				[
					'title'             => esc_html__( 'Max Usage Tokens Per Day', 'learnpress' ),
					'id'                => 'ai_assistant_max_usage_tokens_per_day',
					'default'           => 0,
					'type'              => 'number',
					'desc'              => esc_html__( 'Maximum total AI tokens each learner can use per day. Set to 0 for no limit.', 'learnpress' ),
					'custom_attributes' => [
						'min'  => 0,
						'step' => 1,
					],
				],
				[
					'type' => 'sectionend',
				],
			]
		),
	)
);
