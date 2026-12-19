<?php

declare(strict_types=1);

/**
 * Per-work boxes. Model ids are defaults only; an empty model means the owner types one.
 *
 * Sources (checked 2026-12-12):
 * - OpenAI text gpt-6.3-astra: https://developers.openai.com/api/docs/models/gpt-6.3-astra
 * - OpenAI image gpt-image-2.5-flare: https://developers.openai.com/api/reference/resources/images/methods/generate/
 * - Gemini text gemini-3.8-flash: https://aistudio.google.com/api-reference
 * - xAI grok-4.3, grok-imagine-image, grok-imagine-video-1.5-lite: https://docs.x.ai/developers/pricing
 *   (already the defaults in config/ai.php and config/story_video.php)
 * - Runway gen4.5, Luma ray-3.2, Seedance dreamina-seedance-2-0-260128: config/story_video.php
 * - ElevenLabs eleven_multilingual_v2 and eleven_v3: config/story_voice.php
 * - xAI voice grok-tts: the id StoryServiceProvider passes to the xAI sound adapter and
 *   XaiResponseNormalizer records. The TTS request sends voice_id and language, not a model field.
 * Claude and OpenRouter have no single stable default in this codebase, so the model stays empty.
 * Gemini image model ids move with the Gemini image guide; the box asks for the id.
 */
return [
    'steps' => [
        'text' => [
            'label' => 'Story text',
            'description' => 'Writes the story plan.',
            'kind' => 'text',
            'voice' => false,
            'providers' => [
                'openai' => ['label' => 'OpenAI', 'experimental' => false, 'model' => 'gpt-6.3-astra'],
                'gemini' => ['label' => 'Gemini', 'experimental' => false, 'model' => 'gemini-3.8-flash'],
                'claude' => ['label' => 'Claude', 'experimental' => false, 'model' => null],
                'openrouter' => ['label' => 'OpenRouter', 'experimental' => false, 'model' => null],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-4.3'],
            ],
        ],
        'character_image' => [
            'label' => 'Character images',
            'description' => 'Draws a picture of each character.',
            'kind' => 'image',
            'voice' => false,
            'providers' => [
                'openai' => ['label' => 'OpenAI', 'experimental' => false, 'model' => 'gpt-image-2.5-flare'],
                'gemini' => ['label' => 'Gemini', 'experimental' => false, 'model' => null],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-imagine-image'],
            ],
        ],
        'style_image' => [
            'label' => 'Style images',
            'description' => 'Draws the look of the film.',
            'kind' => 'image',
            'voice' => false,
            'providers' => [
                'openai' => ['label' => 'OpenAI', 'experimental' => false, 'model' => 'gpt-image-2.5-flare'],
                'gemini' => ['label' => 'Gemini', 'experimental' => false, 'model' => null],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-imagine-image'],
            ],
        ],
        'video' => [
            'label' => 'Video clips',
            'description' => 'Makes the video clips. If this platform fails before sending, the next one is tried.',
            'kind' => 'video',
            'voice' => false,
            'providers' => [
                'runway' => ['label' => 'Runway', 'experimental' => false, 'model' => 'gen4.5'],
                'luma' => ['label' => 'Luma', 'experimental' => false, 'model' => 'ray-3.2'],
                'seedance' => ['label' => 'Seedance', 'experimental' => false, 'model' => 'dreamina-seedance-2-0-260128'],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-imagine-video-1.5-lite'],
            ],
        ],
        'voice_en' => [
            'label' => 'Voice English',
            'description' => 'Speaks English narration and dialogue.',
            'kind' => 'voice',
            'voice' => true,
            'providers' => [
                'elevenlabs' => ['label' => 'ElevenLabs', 'experimental' => false, 'model' => 'eleven_multilingual_v2'],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-tts'],
            ],
        ],
        'voice_hi' => [
            'label' => 'Voice Hindi',
            'description' => 'Speaks Hindi narration and dialogue.',
            'kind' => 'voice',
            'voice' => true,
            'providers' => [
                'elevenlabs' => ['label' => 'ElevenLabs', 'experimental' => false, 'model' => 'eleven_multilingual_v2'],
                'xai' => ['label' => 'xAI', 'experimental' => false, 'model' => 'grok-tts'],
            ],
        ],
        'voice_gu' => [
            'label' => 'Voice Gujarati',
            'description' => 'Speaks Gujarati. xAI is experimental and is used only when you pick it here.',
            'kind' => 'voice',
            'voice' => true,
            'providers' => [
                'elevenlabs' => ['label' => 'ElevenLabs', 'experimental' => false, 'model' => 'eleven_v3'],
                'xai' => ['label' => 'xAI (Experimental)', 'experimental' => true, 'model' => 'grok-tts'],
            ],
        ],
    ],
];
