<?php

declare(strict_types=1);

namespace App\Story\Services;

use App\Models\AiModelPrice;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Price lookup. A non-empty STORY_COST_* environment value wins, then an edited
 * row, then the config value (which already includes the code default), then a
 * default row, then null.
 */
final class StoryPriceBook
{
    /** @var array<string, string> */
    private const ENV = [
        'runway|gen4.5|seconds' => 'STORY_COST_RUNWAY_GEN45_PER_SECOND',
        'runway|aleph2|seconds' => 'STORY_COST_RUNWAY_ALEPH2_PER_SECOND',
        'luma|ray-3.2|seconds' => 'STORY_COST_LUMA_PER_SECOND',
        'seedance|dreamina-seedance-2-0-260128|seconds' => 'STORY_COST_SEEDANCE_PER_SECOND',
        'xai|grok-imagine-video-1.5-lite|seconds' => 'STORY_COST_XAI_VIDEO_LITE_PER_SECOND',
        'xai|grok-imagine-video-1.5|seconds' => 'STORY_COST_XAI_VIDEO_15_PER_SECOND',
        'elevenlabs|*|characters' => 'STORY_COST_ELEVENLABS_PER_1K_CHARS',
        'xai|tts|characters' => 'STORY_COST_XAI_TTS_PER_1K_CHARS',
        'xai|grok-imagine-image|images' => 'STORY_COST_XAI_IMAGE_PER_IMAGE',
        'xai|grok-imagine-image-2.0|images' => 'STORY_COST_XAI_IMAGE_2_PER_IMAGE',
        'xai|grok-4.3|input' => 'STORY_COST_XAI_TEXT_INPUT_PER_1M_TOKENS',
        'xai|grok-4.3|output' => 'STORY_COST_XAI_TEXT_OUTPUT_PER_1M_TOKENS',
        '*|*|tokens' => 'STORY_COST_TEXT_PER_1K_TOKENS',
    ];

    public function usdInr(): float
    {
        if ($this->envSet('STORY_COST_USD_INR')) {
            return (float) config('story_cost.fx.USD_INR', 94);
        }
        $stored = $this->setting('usd_inr_rate');
        if (is_numeric($stored)) {
            return (float) $stored;
        }

        return (float) config('story_cost.fx.USD_INR', 94);
    }

    public function usdInrLocked(): bool
    {
        return $this->envSet('STORY_COST_USD_INR');
    }

    public function perUnit(string $provider, string $model, string $unit): ?float
    {
        $provider = $this->slug($provider);
        $model = $unit === 'characters' && $provider === 'xai' ? 'tts' : $model;
        if ($this->locked($provider, $model, $unit)) {
            return $this->configAmount($provider, $model, $unit);
        }
        $row = $this->row($provider, $model, $unit);
        if ($row instanceof AiModelPrice && $row->source === 'edited' && is_numeric($row->usd_per_unit)) {
            return (float) $row->usd_per_unit;
        }

        return $this->configAmount($provider, $model, $unit);
    }

    /**
     * Cost of one logged call from the rates above.
     * Token rows use the actual input and output counts. A stored 0 is not a price.
     */
    /**
     * Price one logged call. Token rows use input and output counts.
     * Images and seconds use the unit count. Voice uses characters per thousand.
     */
    public function callCost(string $provider, ?string $model, string $unit, float $inputUnits, float $outputUnits, float $units): ?float
    {
        if ($unit === 'tokens') {
            return $this->tokenCost($provider, $model, $inputUnits, $outputUnits);
        }
        $rate = $this->perUnit($provider, is_string($model) ? $model : '', $unit);
        if (! is_numeric($rate)) {
            return null;
        }
        $quantity = $unit === 'characters' ? $units / 1000 : $units;

        return round($quantity * (float) $rate, 6);
    }

    public function tokenCost(string $provider, ?string $model, float $inputUnits, float $outputUnits): ?float
    {
        if (! is_string($model) || trim($model) === '') {
            return null;
        }
        $inputRate = $this->perMillion($provider, $model, 'input');
        $outputRate = $this->perMillion($provider, $model, 'output');
        if (! is_numeric($inputRate) && ! is_numeric($outputRate)) {
            return null;
        }
        $input = is_numeric($inputRate) ? round(($inputUnits / 1_000_000) * (float) $inputRate, 6) : 0.0;
        $output = is_numeric($outputRate) ? round(($outputUnits / 1_000_000) * (float) $outputRate, 6) : 0.0;

        return round($input + $output, 6);
    }

    public function perMillion(string $provider, string $model, string $side): ?float
    {
        $provider = $this->slug($provider);
        $column = $side === 'output' ? 'output_usd_per_1m' : 'input_usd_per_1m';
        $envName = self::ENV[$provider.'|'.$model.'|'.$side] ?? null;
        if (is_string($envName) && $this->envSet($envName)) {
            return $this->configMillion($side);
        }
        $row = $this->row($provider, $model, 'tokens');
        if ($row instanceof AiModelPrice && $row->source === 'edited' && is_numeric($row->{$column})) {
            return (float) $row->{$column};
        }

        return $provider === 'xai' ? $this->configMillion($side) : null;
    }

    public function locked(string $provider, string $model, string $unit): bool
    {
        $provider = $this->slug($provider);
        if ($unit === 'tokens' && $provider === 'xai') {
            return $this->envSet('STORY_COST_XAI_TEXT_INPUT_PER_1M_TOKENS')
                || $this->envSet('STORY_COST_XAI_TEXT_OUTPUT_PER_1M_TOKENS');
        }
        $name = $this->envName($provider, $model, $unit);

        return is_string($name) && $this->envSet($name);
    }

    public function envName(string $provider, string $model, string $unit): ?string
    {
        $provider = $this->slug($provider);
        if ($unit === 'characters' && $provider === 'elevenlabs') {
            return self::ENV['elevenlabs|*|characters'];
        }
        if ($unit === 'characters' && $provider === 'xai') {
            return self::ENV['xai|tts|characters'];
        }
        if ($unit === 'tokens' && $provider !== 'xai') {
            return self::ENV['*|*|tokens'];
        }

        return self::ENV[$provider.'|'.$model.'|'.$unit] ?? null;
    }

    /**
     * @return array{amount: float|null, source: string, locked: bool}
     */
    public function describe(string $provider, string $model, string $unit): array
    {
        $provider = $this->slug($provider);
        $locked = $this->locked($provider, $model, $unit) || ($unit === 'tokens' && $provider === 'xai' && ($this->envSet('STORY_COST_XAI_TEXT_INPUT_PER_1M_TOKENS') || $this->envSet('STORY_COST_XAI_TEXT_OUTPUT_PER_1M_TOKENS')));
        $row = $this->row($provider, $model, $unit);
        $source = $locked ? 'env' : ($row instanceof AiModelPrice ? $row->source : 'missing');

        return [
            'amount' => $unit === 'tokens' ? $this->perMillion($provider, $model, 'input') : $this->perUnit($provider, $model, $unit),
            'source' => $source,
            'locked' => $locked,
        ];
    }

    private function row(string $provider, string $model, string $unit): ?AiModelPrice
    {
        try {
            if (! Schema::hasTable('ai_model_prices')) {
                return null;
            }
            $exact = AiModelPrice::query()
                ->where('provider_slug', $provider)
                ->where('model', $model)
                ->where('unit_type', $unit)
                ->first();
            if ($exact instanceof AiModelPrice) {
                return $exact;
            }
            if ($unit === 'characters') {
                $fallback = AiModelPrice::query()
                    ->where('provider_slug', $provider)
                    ->where('unit_type', $unit)
                    ->first();

                return $fallback instanceof AiModelPrice ? $fallback : null;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function configAmount(string $provider, string $model, string $unit): ?float
    {
        if ($unit === 'seconds') {
            $video = config('story_cost.video');
            $table = is_array($video) ? ($video['video.'.$provider] ?? null) : null;
            $rate = is_array($table) ? ($table[$model] ?? null) : null;

            return is_numeric($rate) ? (float) $rate : null;
        }
        if ($unit === 'characters') {
            $audio = config('story_cost.audio');
            $key = $provider === 'xai' ? 'audio.xai' : 'audio.elevenlabs';
            $rate = is_array($audio) ? ($audio[$key] ?? null) : null;

            return is_numeric($rate) ? (float) $rate : null;
        }
        if ($unit === 'images' && $provider === 'xai') {
            $table = config('story_cost.image.xai');
            $rate = is_array($table) ? ($table[$model] ?? null) : null;

            return is_numeric($rate) ? (float) $rate : null;
        }
        if ($unit === 'images') {
            $rate = config('story_cost.image.default');

            return is_numeric($rate) ? (float) $rate : null;
        }
        if ($unit === 'tokens') {
            $rate = config('story_cost.text.per_1k_tokens');

            return is_numeric($rate) ? (float) $rate : null;
        }

        return null;
    }

    private function configMillion(string $side): ?float
    {
        $key = $side === 'output' ? 'story_cost.xai_text.output_per_1m' : 'story_cost.xai_text.input_per_1m';
        $rate = config($key);

        return is_numeric($rate) ? (float) $rate : null;
    }

    private function slug(string $provider): string
    {
        if (str_starts_with($provider, 'video.')) {
            return substr($provider, 6);
        }
        if (str_starts_with($provider, 'audio.')) {
            return substr($provider, 6);
        }

        return $provider;
    }

    private function envSet(string $name): bool
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && trim($value) !== '';
    }

    private function setting(string $key): ?string
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return null;
            }
            $value = AppSetting::query()->where('key', $key)->value('value');

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
