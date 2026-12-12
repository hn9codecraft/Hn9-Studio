<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\WorkStepException;
use App\Models\AiWorkStepSetting;
use App\Models\User;
use App\Story\Support\StoryRoleProvider;
use App\Story\Support\StoryVoiceProviderSelector;
use App\Support\ProviderKeyDetector;
use App\Support\WorkStepCatalog;
use App\Support\WorkStepResolver;
use Illuminate\Support\Carbon;

/**
 * One encrypted key per platform, plus a row that says which platform a kind of work uses.
 */
final class AiWorkStepService
{
    public function __construct(
        private WorkStepCatalog $catalog,
        private ProviderKeyDetector $detector,
        private ProviderCredentialService $credentials,
        private ProviderConnectionTester $tester,
        private WorkStepResolver $resolver,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $boxes = [];
        foreach ($this->catalog->steps() as $step) {
            $boxes[] = $this->present($step);
        }

        return $boxes;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(string $step, array $input, ?User $user): array
    {
        if (! $this->catalog->has($step)) {
            throw new WorkStepException('That work step does not exist.', 'work_step_unknown', 422);
        }

        $chosen = $this->nullableString($input['provider'] ?? null);
        if ($chosen !== null) {
            $chosen = strtolower($chosen);
        }
        $apiKey = $this->nullableString($input['api_key'] ?? null);
        $slug = $this->resolveSlug($step, $chosen, $apiKey);

        if ($apiKey !== null) {
            $format = $this->detector->formatMessage($slug, $apiKey);
            if ($format !== null) {
                throw new WorkStepException($format, 'work_step_key_format', 422, array_filter([
                    'hint' => $this->detector->keyHint($slug, $apiKey),
                ]));
            }
            try {
                $this->credentials->assertKey($apiKey);
            } catch (\InvalidArgumentException $exception) {
                throw new WorkStepException($exception->getMessage(), 'work_step_key', 422);
            }
            $this->credentials->setKey($slug, $apiKey, [], $user);
        }

        $model = array_key_exists('model', $input) ? $this->nullableString($input['model']) : null;
        $keepModel = array_key_exists('model', $input);
        $voice = array_key_exists('voice_id', $input) ? $this->nullableString($input['voice_id']) : null;
        $keepVoice = array_key_exists('voice_id', $input);
        $experimental = array_key_exists('experimental', $input)
            ? filter_var($input['experimental'], FILTER_VALIDATE_BOOLEAN)
            : ($step === 'voice_gu' && $slug === 'xai' && ($this->catalog->provider($step, $slug)['experimental'] ?? false));

        $existing = AiWorkStepSetting::query()->where('step', $step)->first();
        AiWorkStepSetting::query()->updateOrCreate(
            ['step' => $step],
            [
                'provider_slug' => $slug,
                'model' => $keepModel ? $model : ($existing?->model),
                'voice_id' => $keepVoice ? $voice : ($existing?->voice_id),
                'experimental' => $experimental,
                'updated_by' => $user?->id,
            ],
        );

        $this->resolver->forget();
        $this->credentials->refreshRuntime();
        $tested = $this->tester->test($slug, $user);

        return [
            ...$this->present($step),
            'saved' => [
                'status' => $tested['result'],
                'message' => $tested['message'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $step, bool $removeKey, ?User $user): array
    {
        if (! $this->catalog->has($step)) {
            throw new WorkStepException('That work step does not exist.', 'work_step_unknown', 422);
        }

        $row = AiWorkStepSetting::query()->where('step', $step)->first();
        $slug = $row instanceof AiWorkStepSetting ? $row->provider_slug : null;
        $message = 'The choice was removed. This work uses the usual default again.';
        $keyRemoved = false;

        if ($removeKey && is_string($slug) && $slug !== '') {
            $others = AiWorkStepSetting::query()
                ->where('provider_slug', $slug)
                ->where('step', '!=', $step)
                ->pluck('step')
                ->all();
            if ($others !== []) {
                $names = array_map(fn (mixed $other): string => $this->catalog->label((string) $other), $others);
                throw new WorkStepException(
                    'This key is still used by '.implode(', ', $names).'.',
                    'work_step_key_in_use',
                    409,
                    ['steps' => array_values(array_map('strval', $others))],
                );
            }
        }

        if ($row instanceof AiWorkStepSetting) {
            $row->delete();
        }
        $this->resolver->forget();

        if ($removeKey && is_string($slug) && $slug !== '') {
            $status = $this->credentials->statusFor($slug);
            if (($status['source'] ?? null) === 'env') {
                $message = 'The choice was removed. The key in .env was left in place.';
            } else {
                $this->credentials->removeKey($slug, $user);
                $keyRemoved = true;
                $message = 'The choice and the saved key were removed.';
            }
        }

        $this->credentials->refreshRuntime();

        return [
            ...$this->present($step),
            'key_removed' => $keyRemoved,
            'message' => $message,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(string $step): array
    {
        $definition = $this->catalog->get($step);
        $row = AiWorkStepSetting::query()->where('step', $step)->first();
        $saved = $row instanceof AiWorkStepSetting;
        $slug = $saved ? $row->provider_slug : $this->effectiveProvider($step);
        $assignment = $saved ? 'saved' : (is_string($slug) && $slug !== '' ? 'auto' : 'none');
        $credential = is_string($slug) && $slug !== '' ? $this->safeStatus($slug) : null;
        $source = is_array($credential) ? (string) ($credential['source'] ?? 'none') : 'none';
        $configured = is_array($credential) && ($credential['configured'] ?? false) === true;
        $result = is_array($credential) ? ($credential['last_test_result'] ?? null) : null;
        $formatMessage = is_array($credential) && is_string($credential['format_message'] ?? null) ? $credential['format_message'] : null;
        $keyHint = is_array($credential) && is_string($credential['key_hint'] ?? null) ? $credential['key_hint'] : null;
        $status = $this->status($configured, is_string($result) ? $result : null);
        $storedModel = $row instanceof AiWorkStepSetting ? $this->nullableString($row->model) : null;
        $autoModel = is_string($slug) ? $this->catalog->defaultModel($step, $slug) : null;
        $model = $storedModel ?? $autoModel;
        $voiceSet = $row instanceof AiWorkStepSetting && $this->nullableString($row->voice_id) !== null;

        $allowed = [];
        foreach ($this->catalog->allowed($step) as $provider) {
            $meta = $this->catalog->provider($step, $provider);
            $allowed[] = [
                'slug' => $provider,
                'label' => $meta['label'],
                'experimental' => $meta['experimental'],
            ];
        }

        return [
            'step' => $step,
            'label' => is_string($definition['label'] ?? null) ? $definition['label'] : $step,
            'description' => is_string($definition['description'] ?? null) ? $definition['description'] : '',
            'needs_voice' => ($definition['voice'] ?? false) === true,
            'model_required' => is_string($slug) && $model === null,
            'allowed_providers' => $allowed,
            'provider_slug' => $slug,
            'provider_label' => is_string($slug) && $slug !== '' ? $this->catalog->providerLabel($slug) : null,
            'assignment' => $assignment,
            'source' => $slug === null ? 'none' : $source,
            'configured' => $configured,
            'masked' => is_array($credential) ? ($credential['masked'] ?? null) : null,
            'status' => $status,
            'format_message' => $formatMessage,
            'key_hint' => $keyHint,
            'last_tested_at' => is_array($credential) && is_string($credential['last_tested_at'] ?? null) ? $credential['last_tested_at'] : null,
            'model' => $model,
            'model_auto' => $storedModel === null && $model !== null,
            'voice_id_set' => $voiceSet,
            'used_by_steps' => $this->usedBy($step, $slug),
            'env_override' => $source === 'env',
            'experimental' => $row instanceof AiWorkStepSetting && $row->experimental === true,
            'updated_at' => $row?->updated_at instanceof Carbon ? $row->updated_at->toIso8601String() : null,
        ];
    }

    /**
     * Provider this step will use when the owner has not saved a box.
     * Read-only: it does not write a row and does not change routing.
     */
    private function effectiveProvider(string $step): ?string
    {
        if (str_starts_with($step, 'voice_')) {
            $language = substr($step, 6);
            $slug = app(StoryVoiceProviderSelector::class)->providerFor($language);

            return $this->catalog->allows($step, $slug) ? $slug : null;
        }
        if ($step === 'text') {
            $chosen = StoryRoleProvider::text(null);
            if (is_string($chosen) && $this->catalog->allows($step, $chosen)) {
                return $chosen;
            }

            return $this->routed($step, true);
        }
        if ($step === 'character_image' || $step === 'style_image') {
            $chosen = StoryRoleProvider::image(null, $step);
            if (is_string($chosen) && $this->catalog->allows($step, $chosen)) {
                return $chosen;
            }

            return $this->routed($step, true);
        }
        if ($step === 'video') {
            return $this->routedVideo();
        }

        return null;
    }

    private function routed(string $step, bool $image): ?string
    {
        $ready = [];
        foreach ($this->catalog->allowed($step) as $slug) {
            $status = $this->safeStatus($slug);
            if (! is_array($status) || ($status['configured'] ?? false) !== true) {
                continue;
            }
            if ($image && $step !== 'text') {
                $models = config('ai.providers.'.$slug.'.image_models');
                if ($slug !== 'xai' && (! is_array($models) || $models === [])) {
                    continue;
                }
            }
            $ready[] = $slug;
        }
        if ($ready === []) {
            return null;
        }
        usort($ready, function (string $left, string $right): int {
            return $this->priority($right) <=> $this->priority($left);
        });

        return $ready[0];
    }

    private function routedVideo(): ?string
    {
        $order = config('story_video.routing.preferred_order', []);
        $slugs = [];
        if (is_array($order)) {
            foreach ($order as $key) {
                if (! is_string($key) || $key === '') {
                    continue;
                }
                $slug = str_starts_with($key, 'video.') ? substr($key, 6) : $key;
                if ($this->catalog->allows('video', $slug)) {
                    $slugs[] = $slug;
                }
            }
        }
        foreach ($this->catalog->allowed('video') as $slug) {
            if (! in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }
        foreach ($slugs as $slug) {
            $status = $this->safeStatus($slug);
            if (is_array($status) && ($status['configured'] ?? false) === true) {
                return $slug;
            }
        }

        return null;
    }

    private function priority(string $slug): int
    {
        $configured = config('ai.providers.'.$slug.'.priority');
        if (is_numeric($configured)) {
            return (int) $configured;
        }

        return match ($slug) {
            'openai' => 100,
            'claude' => 90,
            'gemini' => 80,
            'openrouter' => 70,
            'elevenlabs' => 60,
            'xai' => 50,
            default => 0,
        };
    }

    private function resolveSlug(string $step, ?string $chosen, ?string $apiKey): string
    {
        $detected = $apiKey !== null ? $this->detector->detect($apiKey) : null;
        $detectedSlug = is_array($detected) ? $detected['provider'] : null;
        $ambiguous = is_array($detected) && $detected['ambiguous'] === true;

        if ($chosen !== null && is_string($detectedSlug) && ! $ambiguous && $chosen !== $detectedSlug) {
            $name = $this->catalog->providerLabel($detectedSlug);
            $article = preg_match('/^[aeiou]/i', $name) === 1 ? 'an' : 'a';
            throw new WorkStepException(
                'This key looks like '.$article.' '.$name.' key.',
                'work_step_key_mismatch',
                422,
            );
        }

        $slug = $chosen ?? ($ambiguous ? null : $detectedSlug);
        if ($slug === null) {
            throw new WorkStepException('Pick the platform for this key.', 'work_step_platform', 422);
        }
        if (! $this->catalog->allows($step, $slug)) {
            throw new WorkStepException($this->catalog->rejection($step, $slug), 'work_step_provider', 422);
        }

        return $slug;
    }

    /**
     * @return list<string>
     */
    private function usedBy(string $step, ?string $slug): array
    {
        if ($slug === null || $slug === '') {
            return [];
        }

        return AiWorkStepSetting::query()
            ->where('provider_slug', $slug)
            ->where('step', '!=', $step)
            ->orderBy('id')
            ->pluck('step')
            ->map(static fn (mixed $value): string => (string) $value)
            ->values()
            ->all();
    }

    private function status(bool $configured, ?string $result): string
    {
        if (! $configured) {
            return 'none';
        }
        $known = ['connected', 'invalid_key', 'unreachable', 'not_tested', 'not_verifiable', 'rate_limited'];
        if ($result !== null && in_array($result, $known, true)) {
            return $result;
        }

        return 'not_tested';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function safeStatus(string $slug): ?array
    {
        try {
            return $this->credentials->statusFor($slug);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
