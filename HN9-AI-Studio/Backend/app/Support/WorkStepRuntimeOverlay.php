<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AiWorkStepSetting;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Makes a saved box capable at runtime without writing .env.
 * A non-empty value already captured from .env is left alone.
 * Lists (models, image_models) gain the chosen model so image providers register.
 */
final class WorkStepRuntimeOverlay
{
    /**
     * Config paths this overlay may change. RuntimeProviderCredentials resets them
     * before each apply so a deleted box does not leave a model behind.
     *
     * @var list<string>
     */
    public const RESET_PATHS = [
        'ai.providers.openai.models',
        'ai.providers.openai.image_models',
        'ai.providers.gemini.models',
        'ai.providers.gemini.image_models',
        'ai.providers.xai.models',
        'ai.providers.xai.image_models',
        'ai.providers.claude.models',
        'ai.providers.openrouter.models',
        'ai.providers.elevenlabs.models',
        'story_voice.languages.en.model',
        'story_voice.languages.en.voice_id',
        'story_voice.languages.hi.model',
        'story_voice.languages.hi.voice_id',
        'story_voice.languages.gu.model',
        'story_voice.languages.gu.voice_id',
        'ai.providers.xai.tts_voice_en',
        'ai.providers.xai.tts_voice_hi',
    ];

    public function apply(RuntimeProviderCredentials $credentials): void
    {
        try {
            if (! Schema::hasTable('ai_work_step_settings')) {
                return;
            }
            $catalog = app(WorkStepCatalog::class);
            foreach (AiWorkStepSetting::query()->get() as $row) {
                if (! $row instanceof AiWorkStepSetting) {
                    continue;
                }
                $this->applyRow($credentials, $catalog, $row);
            }
        } catch (Throwable) {
            // A missing table or a decrypt failure must not stop boot.
        }
    }

    private function applyRow(RuntimeProviderCredentials $credentials, WorkStepCatalog $catalog, AiWorkStepSetting $row): void
    {
        if (! $catalog->has($row->step) || ! $catalog->allows($row->step, $row->provider_slug)) {
            return;
        }
        $model = is_string($row->model) && trim($row->model) !== ''
            ? trim($row->model)
            : $catalog->defaultModel($row->step, $row->provider_slug);
        $voice = is_string($row->voice_id) && trim($row->voice_id) !== '' ? trim($row->voice_id) : null;
        $slug = $row->provider_slug;
        $kind = $catalog->kind($row->step);

        if ($kind === 'text' && is_string($model)) {
            $this->append($credentials, 'ai.providers.'.$slug.'.models', $model);
            $this->plain($credentials, 'ai.providers.'.$slug.'.default_model', $model);
        }
        if ($kind === 'image' && is_string($model)) {
            $this->append($credentials, 'ai.providers.'.$slug.'.image_models', $model);
            $this->append($credentials, 'ai.providers.'.$slug.'.models', $model);
            $this->plain($credentials, 'ai.providers.'.$slug.'.image_default_model', $model);
        }
        if ($kind === 'video' && is_string($model)) {
            $this->plain($credentials, 'story_video.live_providers.'.$slug.'.model', $model);
        }
        if ($kind === 'voice') {
            $code = str_starts_with($row->step, 'voice_') ? substr($row->step, 6) : '';
            if (is_string($model)) {
                $this->append($credentials, 'ai.providers.'.$slug.'.models', $model);
                if ($slug === 'elevenlabs') {
                    $this->plain($credentials, 'ai.providers.elevenlabs.default_model', $model);
                    if ($code !== '') {
                        $this->plain($credentials, 'story_voice.languages.'.$code.'.model', $model);
                    }
                }
            }
            if ($voice !== null && $code !== '') {
                $this->plain($credentials, 'story_voice.languages.'.$code.'.voice_id', $voice);
                if ($slug === 'elevenlabs') {
                    $this->plain($credentials, 'ai.providers.elevenlabs.default_voice', $voice);
                }
                if ($slug === 'xai' && in_array($code, ['en', 'hi'], true)) {
                    $this->plain($credentials, 'ai.providers.xai.tts_voice_'.$code, $voice);
                }
            }
        }
    }

    private function plain(RuntimeProviderCredentials $credentials, string $path, ?string $value): void
    {
        if ($value === null || trim($value) === '') {
            return;
        }
        $current = $credentials->original($path);
        if (is_string($current) && trim($current) !== '') {
            return;
        }
        config([$path => $value]);
    }

    private function append(RuntimeProviderCredentials $credentials, string $path, string $value): void
    {
        $credentials->original($path);
        $current = config($path);
        $list = is_array($current) ? array_values(array_filter($current, 'is_string')) : [];
        if (! in_array($value, $list, true)) {
            $list[] = $value;
        }
        config([$path => $list]);
    }
}
