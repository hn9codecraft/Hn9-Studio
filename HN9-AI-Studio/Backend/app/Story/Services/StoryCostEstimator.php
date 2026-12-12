<?php

declare(strict_types=1);

namespace App\Story\Services;

use App\Models\Project;
use App\Story\Enums\StoryVideoCapability;
use App\Story\Exceptions\StoryException;
use App\Story\Models\StoryProductionPlan;
use App\Story\Models\StoryProductionUnit;
use App\Story\Models\StoryScene;
use App\Story\Models\StorySceneVersion;
use App\Story\Models\StoryVideoGenerationJob;
use App\Story\Support\StoryCostEstimate;
use App\Story\Support\StoryRoleProvider;
use App\Story\Support\StoryVoiceProviderSelector;
use App\Story\Video\StoryVideoGenerationRequest;
use App\Story\Video\StoryVideoProviderOrchestrator;

/**
 * Prices a paid Story action from the rate table. It never calls a provider,
 * never writes a row, and never invents a rate when the table has null.
 */
final readonly class StoryCostEstimator
{
    public function __construct(private StoryVideoProviderOrchestrator $orchestrator) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public function estimate(Project $project, string $kind, array $params = []): StoryCostEstimate
    {
        return match ($kind) {
            'unit_video' => $this->video($project, $kind, StoryVideoCapability::TextToVideo, $this->unitSeconds($project, $params), false),
            'scene_regenerate' => $this->video($project, $kind, StoryVideoCapability::TextToVideo, $this->sceneSeconds($project, $params), false),
            'scene_edit' => $this->video($project, $kind, StoryVideoCapability::VideoEdit, $this->versionSeconds($project, $params), true),
            'scene_extend' => $this->video($project, $kind, StoryVideoCapability::VideoExtend, $this->extendSeconds($params), true),
            'video_generate' => $this->video($project, $kind, StoryVideoCapability::TextToVideo, $this->requestedSeconds($params), false),
            'audio' => $this->audio($params),
            'reference_image' => $this->image($params),
            'plan_generate' => $this->plan($params),
            'production_preview' => $this->productionPreviewTotal($project, $params),
            default => throw StoryException::notFound('Cost estimate'),
        };
    }

    public function fromJobRequest(StoryVideoGenerationRequest $request, string $providerKey, ?string $modelKey, bool $connected): StoryCostEstimate
    {
        $edit = in_array($request->capability, [StoryVideoCapability::VideoEdit, StoryVideoCapability::VideoExtend], true);
        if ($request->capability === StoryVideoCapability::Audio) {
            $language = is_string($request->metadata['story_language_code'] ?? null) ? $request->metadata['story_language_code'] : null;
            if (app(StoryVoiceProviderSelector::class)->providerFor($language) === 'xai') {
                return $this->price('audio', 'audio.xai', null, 'characters', mb_strlen((string) $request->prompt), $this->priced('xai', 'tts', 'characters', $this->xaiAudioRate()), $connected || $this->xaiConnected());
            }

            return $this->price('audio', 'audio.elevenlabs', null, 'characters', mb_strlen((string) $request->prompt), $this->priced('elevenlabs', 'eleven_multilingual_v2', 'characters', $this->audioRate()), $connected || $this->audioConnected());
        }

        $provider = $providerKey !== '' ? $providerKey : $this->fallbackProvider();
        $model = $edit ? $this->editModel($provider, $modelKey) : ($modelKey ?: $this->generateModel($provider));

        return $this->price(
            $edit ? ($request->capability === StoryVideoCapability::VideoExtend ? 'scene_extend' : 'scene_edit') : 'video_generate',
            $provider,
            $model,
            'seconds',
            (float) max(0, (int) $request->durationSeconds),
            $this->videoRate($provider, (string) $model),
            $connected,
        );
    }

    private function video(Project $project, string $kind, StoryVideoCapability $capability, float $seconds, bool $edit): StoryCostEstimate
    {
        $request = new StoryVideoGenerationRequest(
            capability: $capability,
            durationSeconds: (int) max(1, $seconds),
            prompt: 'estimate',
        );
        $connected = false;
        $provider = $this->fallbackProvider();
        $model = $edit ? $this->editModel($provider, null) : $this->generateModel($provider);

        try {
            $decision = $this->orchestrator->route($request);
            if ($decision->matched && is_string($decision->providerKey) && $decision->providerKey !== '') {
                $connected = true;
                $provider = $decision->providerKey;
                $model = $edit
                    ? $this->editModel($provider, $decision->modelKey)
                    : ($decision->modelKey ?: $this->generateModel($provider));
            }
        } catch (\Throwable) {
            $connected = false;
        }

        return $this->price($kind, $provider, $model, 'seconds', $seconds, $this->videoRate($provider, (string) $model), $connected);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function audio(array $params): StoryCostEstimate
    {
        $text = (string) ($params['text'] ?? '');
        $language = is_string($params['language'] ?? null) ? $params['language'] : null;
        if (app(StoryVoiceProviderSelector::class)->providerFor($language) === 'xai') {
            return $this->price('audio', 'audio.xai', null, 'characters', (float) mb_strlen($text), $this->priced('xai', 'tts', 'characters', $this->xaiAudioRate()), $this->xaiConnected());
        }

        return $this->price('audio', 'audio.elevenlabs', null, 'characters', (float) mb_strlen($text), $this->priced('elevenlabs', 'eleven_multilingual_v2', 'characters', $this->audioRate()), $this->audioConnected());
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function image(array $params): StoryCostEstimate
    {
        $count = max(1, (int) ($params['count'] ?? 1));
        $step = is_string($params['step'] ?? null) && $params['step'] !== '' ? $params['step'] : 'character_image';
        $provider = $this->imageProvider($params, $step);
        if ($provider === null) {
            $rate = config('story_cost.image.default');
            $rate = is_numeric($rate) ? (float) $rate : null;

            return $this->price('reference_image', 'image.default', null, 'images', (float) $count, $rate, false);
        }
        $model = is_string($params['model'] ?? null) && $params['model'] !== ''
            ? $params['model']
            : (app(\App\Support\WorkStepResolver::class)->modelFor($step)
                ?: (string) config('ai.providers.'.$provider.'.image_default_model', 'grok-imagine-image'));
        $fallback = null;
        if ($provider === 'xai') {
            $table = config('story_cost.image.xai');
            $fallback = is_array($table) && is_numeric($table[$model] ?? null) ? (float) $table[$model] : null;
        }

        return $this->price(
            'reference_image',
            $provider,
            $model !== '' ? $model : null,
            'images',
            (float) $count,
            $this->priced($provider, $model, 'images', $fallback),
            $this->providerConnected($provider),
        );
    }

    /**
     * Rough full-video price. It is informational, is not stored as spend, and never blocks.
     *
     * @return array<string, mixed>
     */
    public function productionPreview(Project $project, int $seconds): array
    {
        $seconds = max(0, $seconds);
        // Price the whole duration at the Video box rate. A 40 second story is not
        // one clip, and xAI rejects a single clip longer than 15 seconds, which
        // would otherwise fall through to another provider's rate.
        [$provider, $model] = $this->previewVideo();
        $video = $this->price(
            'production_preview',
            $provider,
            $model,
            'seconds',
            (float) $seconds,
            $this->videoRate($provider, $model),
            $this->providerConnected($provider),
        );
        $voiceLanguage = (string) config('story_voice.default_language', 'en');
        $voiceXai = app(StoryVoiceProviderSelector::class)->providerFor($voiceLanguage) === 'xai';
        $voice = $this->price(
            'production_preview',
            $voiceXai ? 'audio.xai' : 'audio.elevenlabs',
            null,
            'characters',
            (float) ($seconds * 15),
            $voiceXai
                ? $this->priced('xai', 'tts', 'characters', $this->xaiAudioRate())
                : $this->priced('elevenlabs', 'eleven_multilingual_v2', 'characters', $this->audioRate()),
            $voiceXai ? $this->xaiConnected() : $this->audioConnected(),
        );
        $available = $video->available && $voice->available;
        $total = $available ? round((float) $video->amountUsd + (float) $voice->amountUsd, 4) : null;

        return [
            'label' => 'rough full-video estimate',
            'seconds' => $seconds,
            'video' => $video->toArray(),
            'voice' => $voice->toArray(),
            'total_usd' => $total,
            'available' => $available,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function productionPreviewTotal(Project $project, array $params): StoryCostEstimate
    {
        $preview = $this->productionPreview($project, (int) ($params['seconds'] ?? 0));
        $video = is_array($preview['video'] ?? null) ? $preview['video'] : [];

        return new StoryCostEstimate(
            kind: 'production_preview',
            providerKey: is_string($video['provider_key'] ?? null) ? $video['provider_key'] : null,
            modelKey: is_string($video['model_key'] ?? null) ? $video['model_key'] : null,
            units: 'seconds',
            quantity: (float) ($preview['seconds'] ?? 0),
            rateUsd: is_numeric($video['rate_usd'] ?? null) ? (float) $video['rate_usd'] : null,
            amountUsd: is_numeric($preview['total_usd'] ?? null) ? (float) $preview['total_usd'] : null,
            amountUsdHigh: null,
            amountDisplay: null,
            displayCurrency: (string) config('story_cost.display_currency', 'INR'),
            available: (bool) ($preview['available'] ?? false),
            providerConnected: (bool) ($video['provider_connected'] ?? false),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function plan(array $params): StoryCostEstimate
    {
        $provider = $this->textProvider($params);
        if ($provider === 'xai') {
            return $this->xaiText($params);
        }
        $tokens = max(1, (int) ceil(mb_strlen((string) ($params['text'] ?? '')) / 4));
        if ($provider === null) {
            $rate = config('story_cost.text.per_1k_tokens');
            $rate = is_numeric($rate) ? (float) $rate : null;

            return $this->price('plan_generate', 'text', null, 'tokens', (float) $tokens, $rate, $rate !== null);
        }
        $model = is_string($params['model'] ?? null) && $params['model'] !== ''
            ? $params['model']
            : app(\App\Support\WorkStepResolver::class)->modelFor('text');
        $fallback = config('story_cost.text.per_1k_tokens');
        $fallback = is_numeric($fallback) ? (float) $fallback : null;

        return $this->price(
            'plan_generate',
            $provider,
            $model,
            'tokens',
            (float) $tokens,
            $this->priced($provider, (string) $model, 'tokens', $fallback),
            $this->providerConnected($provider),
        );
    }

    /**
     * Input and output are priced separately. rate_usd stays null so the two
     * documented per-million rates are not collapsed into one blended number.
     *
     * @param  array<string, mixed>  $params
     */
    private function xaiText(array $params): StoryCostEstimate
    {
        $model = is_string($params['model'] ?? null) && $params['model'] !== ''
            ? $params['model']
            : (app(\App\Support\WorkStepResolver::class)->modelFor('text')
                ?: (string) config('ai.providers.xai.default_model', 'grok-4.3'));
        $book = app(StoryPriceBook::class);
        $inputRate = $book->perMillion('xai', $model, 'input');
        $outputRate = $book->perMillion('xai', $model, 'output');
        $inputTokens = max(1, (int) ceil(mb_strlen((string) ($params['text'] ?? '')) / 4));
        $outputTokens = max(0, (int) ($params['max_tokens'] ?? 0));
        $amount = null;
        if (is_numeric($inputRate) && is_numeric($outputRate)) {
            $amount = round(($inputTokens / 1_000_000) * (float) $inputRate + ($outputTokens / 1_000_000) * (float) $outputRate, 4);
        }

        return $this->price(
            'plan_generate',
            'xai',
            $model,
            'tokens',
            (float) ($inputTokens + $outputTokens),
            null,
            $this->xaiConnected(),
            $amount,
        );
    }

    private function price(string $kind, ?string $provider, ?string $model, string $units, float $quantity, ?float $rate, bool $connected, ?float $explicitAmount = null): StoryCostEstimate
    {
        $available = $explicitAmount !== null || $rate !== null;
        $amount = $explicitAmount ?? ($rate !== null ? $this->amount($units, $quantity, (float) $rate) : null);
        $margin = (float) config('story_cost.safety_margin', 0.10);
        $high = $amount === null ? null : round($amount * (1 + $margin), 4);
        $displayCurrency = (string) config('story_cost.display_currency', 'INR');
        $display = $amount === null ? null : $this->display($amount, $displayCurrency);

        return new StoryCostEstimate(
            kind: $kind,
            providerKey: $provider,
            modelKey: $model,
            units: $units,
            quantity: $quantity,
            rateUsd: $rate,
            amountUsd: $amount,
            amountUsdHigh: $high,
            amountDisplay: $display,
            displayCurrency: $displayCurrency,
            available: $available,
            providerConnected: $connected,
        );
    }

    private function amount(string $units, float $quantity, float $rate): float
    {
        $raw = $units === 'characters' ? ($quantity / 1000) * $rate : $quantity * $rate;

        return round($raw, 4);
    }

    private function display(float $usd, string $currency): float
    {
        if (strtoupper($currency) === 'INR') {
            return round($usd * app(StoryPriceBook::class)->usdInr(), 2);
        }

        return round($usd, 2);
    }

    private function videoRate(string $provider, string $model): ?float
    {
        $video = config('story_cost.video');
        $table = is_array($video) ? ($video[$provider] ?? null) : null;
        $fallback = is_array($table) && is_numeric($table[$model] ?? null) ? (float) $table[$model] : null;

        return $this->priced($provider, $model, 'seconds', $fallback);
    }

    private function priced(string $provider, string $model, string $unit, ?float $fallback): ?float
    {
        $book = app(StoryPriceBook::class)->perUnit($provider, $model, $unit);

        return $book ?? $fallback;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function textProvider(array $params): ?string
    {
        if (is_string($params['provider'] ?? null) && trim($params['provider']) !== '') {
            return trim((string) $params['provider']);
        }
        $chosen = StoryRoleProvider::text(null);
        if (is_string($chosen) && $chosen !== '') {
            return $chosen;
        }

        return $this->soleEnabled(['openai', 'claude', 'gemini', 'openrouter', 'xai'], false);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function imageProvider(array $params, string $step): ?string
    {
        if (is_string($params['provider'] ?? null) && trim($params['provider']) !== '') {
            return trim((string) $params['provider']);
        }
        $chosen = StoryRoleProvider::image(null, $step);
        if (is_string($chosen) && $chosen !== '') {
            return $chosen;
        }

        return $this->soleEnabled(['openai', 'gemini', 'xai'], true);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function soleEnabled(array $slugs, bool $image): ?string
    {
        $found = [];
        foreach ($slugs as $slug) {
            $settings = config('ai.providers.'.$slug);
            if (! is_array($settings) || ($settings['enabled'] ?? false) !== true) {
                continue;
            }
            $key = $settings['api_key'] ?? null;
            if (! is_string($key) || trim($key) === '') {
                continue;
            }
            if ($image) {
                $models = $settings['image_models'] ?? [];
                if (! is_array($models) || $models === []) {
                    continue;
                }
            }
            $found[] = $slug;
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private function providerConnected(string $provider): bool
    {
        $slug = str_contains($provider, '.') ? substr($provider, (int) strrpos($provider, '.') + 1) : $provider;
        foreach (['ai.providers.'.$slug.'.api_key', 'story_video.live_providers.'.$slug.'.api_key'] as $path) {
            $key = config($path);
            if (is_string($key) && trim($key) !== '') {
                return true;
            }
        }

        return false;
    }

    private function audioRate(): ?float
    {
        $audio = config('story_cost.audio');
        $rate = is_array($audio) ? ($audio['audio.elevenlabs'] ?? null) : null;

        return is_numeric($rate) ? (float) $rate : null;
    }

    private function audioConnected(): bool
    {
        $key = config('ai.providers.elevenlabs.api_key');

        return is_string($key) && $key !== '';
    }

    private function xaiAudioRate(): ?float
    {
        $audio = config('story_cost.audio');
        $rate = is_array($audio) ? ($audio['audio.xai'] ?? null) : null;

        return is_numeric($rate) ? (float) $rate : null;
    }

    private function xaiConnected(): bool
    {
        $key = config('ai.providers.xai.api_key');

        return is_string($key) && $key !== '';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function previewVideo(): array
    {
        $box = null;
        try {
            $box = app(\App\Support\WorkStepResolver::class)->providerFor('video');
        } catch (\Throwable) {
            $box = null;
        }
        if (is_string($box) && $box !== '') {
            $provider = str_starts_with($box, 'video.') ? $box : 'video.'.$box;
            $model = app(\App\Support\WorkStepResolver::class)->modelFor('video');
            if (! is_string($model) || $model === '') {
                $model = $this->generateModel($provider);
            }

            return [$provider, $model];
        }
        $provider = $this->fallbackProvider();

        return [$provider, $this->generateModel($provider)];
    }

    private function fallbackProvider(): string
    {
        $order = config('story_video.routing.preferred_order', []);
        $first = is_array($order) ? ($order[0] ?? null) : null;

        return is_string($first) && $first !== '' ? $first : 'video.runway';
    }

    /**
     * @return array<string, mixed>
     */
    private function providerRow(string $providerKey): array
    {
        foreach ((array) config('story_video.live_providers', []) as $row) {
            if (is_array($row) && ($row['key'] ?? null) === $providerKey) {
                return $row;
            }
        }

        return [];
    }

    private function generateModel(string $provider): string
    {
        $model = $this->providerRow($provider)['model'] ?? null;

        return is_string($model) && $model !== '' ? $model : 'gen4.5';
    }

    private function editModel(string $provider, ?string $routed): string
    {
        $model = $this->providerRow($provider)['edit_model'] ?? null;
        if (is_string($model) && $model !== '') {
            return $model;
        }

        return is_string($routed) && $routed !== '' ? $routed : $this->generateModel($provider);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function unitSeconds(Project $project, array $params): float
    {
        $planUuid = (string) ($params['plan_uuid'] ?? '');
        $unitUuid = (string) ($params['unit_uuid'] ?? '');
        $plan = StoryProductionPlan::query()
            ->where('uuid', $planUuid)
            ->whereHas('workspace', static fn ($query) => $query->where('project_id', $project->id))
            ->first();
        $unit = $plan === null ? null : StoryProductionUnit::query()
            ->where('uuid', $unitUuid)
            ->whereHas('planScene', static fn ($query) => $query->where('story_production_plan_id', $plan->id))
            ->first();
        if (! $unit instanceof StoryProductionUnit) {
            throw StoryException::notFound('Generation unit');
        }

        return (float) $unit->duration_seconds;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sceneSeconds(Project $project, array $params): float
    {
        $scene = $this->scene($project, $params);

        return (float) $scene->duration_seconds;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function versionSeconds(Project $project, array $params): float
    {
        if (isset($params['seconds']) && is_numeric($params['seconds'])) {
            return (float) $params['seconds'];
        }
        $version = $this->version($project, $params);
        $version->loadMissing('scene');
        $job = StoryVideoGenerationJob::query()
            ->where('story_scene_id', $version->story_scene_id)
            ->latest('id')
            ->get()
            ->first(static fn (StoryVideoGenerationJob $job): bool => ($job->provider_metadata['version_id'] ?? null) === $version->uuid);
        $fromJob = is_array($job?->request_payload) ? ($job->request_payload['duration_seconds'] ?? null) : null;
        if (is_numeric($fromJob)) {
            return (float) $fromJob;
        }
        $fromContinuity = is_array($version->continuity) ? ($version->continuity['duration_seconds'] ?? null) : null;
        if (is_numeric($fromContinuity)) {
            return (float) $fromContinuity;
        }

        return (float) ($version->scene?->duration_seconds ?? 0);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function extendSeconds(array $params): float
    {
        return (float) ($params['seconds'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function requestedSeconds(array $params): float
    {
        return (float) ($params['seconds'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function scene(Project $project, array $params): StoryScene
    {
        $scene = StoryScene::query()
            ->where('uuid', (string) ($params['scene_uuid'] ?? ''))
            ->whereHas('reel', function ($reel) use ($project, $params): void {
                $reel->where('uuid', (string) ($params['reel_uuid'] ?? ''))
                    ->whereHas('workspace', static fn ($workspace) => $workspace->where('project_id', $project->id));
            })
            ->first();
        if (! $scene instanceof StoryScene) {
            throw StoryException::notFound('Scene');
        }

        return $scene;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function version(Project $project, array $params): StorySceneVersion
    {
        $version = StorySceneVersion::query()
            ->where('uuid', (string) ($params['version_uuid'] ?? ''))
            ->whereHas('scene.reel.workspace', static fn ($workspace) => $workspace->where('project_id', $project->id))
            ->first();
        if (! $version instanceof StorySceneVersion) {
            throw StoryException::notFound('Scene version');
        }

        return $version;
    }
}
