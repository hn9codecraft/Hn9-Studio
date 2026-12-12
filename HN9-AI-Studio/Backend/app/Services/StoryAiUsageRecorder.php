<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\StoryAiUsageEvent;
use App\Story\Models\StoryVideoGenerationJob;
use App\Story\Services\StoryPriceBook;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Writes one usage row per provider call. Failures are swallowed so a generation
 * never stops because the usage table could not be written.
 */
final class StoryAiUsageRecorder
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(array $attributes): void
    {
        try {
            if (! Schema::hasTable('story_ai_usage_events')) {
                return;
            }
            $sourceType = $this->stringOrNull($attributes['source_type'] ?? null);
            $sourceId = $this->stringOrNull($attributes['source_id'] ?? null);
            $payload = [
                'project_id' => $attributes['project_id'] ?? null,
                'story_workspace_id' => $attributes['story_workspace_id'] ?? null,
                'step' => (string) ($attributes['step'] ?? 'text'),
                'action' => $this->stringOrNull($attributes['action'] ?? null) ?? 'generate',
                'provider_slug' => $this->slug((string) ($attributes['provider_slug'] ?? 'unknown')),
                'model' => $this->stringOrNull($attributes['model'] ?? null),
                'unit_type' => (string) ($attributes['unit_type'] ?? 'request'),
                'input_units' => $attributes['input_units'] ?? 0,
                'output_units' => $attributes['output_units'] ?? 0,
                'cached_units' => $attributes['cached_units'] ?? null,
                'reasoning_units' => $attributes['reasoning_units'] ?? null,
                'units' => $attributes['units'] ?? 0,
                'status' => (string) ($attributes['status'] ?? 'ok'),
                'duration_ms' => isset($attributes['duration_ms']) && is_numeric($attributes['duration_ms']) ? (int) $attributes['duration_ms'] : null,
                'estimated_usd' => $this->priced($attributes, $attributes['estimated_usd'] ?? null),
                'reported_usd' => $attributes['reported_usd'] ?? null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'occurred_at' => $attributes['occurred_at'] ?? now(),
            ];
            if ($sourceType !== null && $sourceId !== null) {
                StoryAiUsageEvent::query()->updateOrCreate(
                    ['source_type' => $sourceType, 'source_id' => $sourceId],
                    $payload,
                );

                return;
            }
            StoryAiUsageEvent::query()->create($payload);
        } catch (Throwable) {
            Log::warning('AI usage was not recorded.');
        }
    }

    public function fromVideoJob(StoryVideoGenerationJob $job, ?float $reportedUsd = null): void
    {
        $meta = is_array($job->provider_metadata) ? $job->provider_metadata : [];
        $estimate = is_array($meta['cost_estimate'] ?? null) ? $meta['cost_estimate'] : [];
        $amount = is_numeric($estimate['amount_usd'] ?? null) ? (float) $estimate['amount_usd'] : null;
        $payload = is_array($job->request_payload) ? $job->request_payload : [];
        $requestMeta = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $language = is_string($requestMeta['voice_language'] ?? null) ? $requestMeta['voice_language'] : 'en';
        if (! in_array($language, ['en', 'hi', 'gu'], true)) {
            $language = 'en';
        }
        $isAudio = (string) $job->capability === 'audio';
        $seconds = is_numeric($payload['duration_seconds'] ?? null)
            ? (float) $payload['duration_seconds']
            : (float) ($estimate['quantity'] ?? 0);
        $status = $this->jobStatus((string) $job->status);
        $step = $isAudio ? 'voice_'.$language : 'video';
        $units = $isAudio ? (float) mb_strlen((string) ($payload['prompt'] ?? '')) : $seconds;
        $unitType = $isAudio ? 'characters' : 'seconds';
        $workspaceId = $job->story_workspace_id;
        $projectId = null;
        try {
            $job->loadMissing('workspace');
            $projectId = $job->workspace?->project_id;
        } catch (Throwable) {
            $projectId = null;
        }

        $this->record([
            'project_id' => $projectId,
            'story_workspace_id' => $workspaceId,
            'step' => $step,
            'action' => $status === 'queued' ? 'queue' : 'generate',
            'provider_slug' => (string) ($job->provider_key ?: 'unknown'),
            'model' => $job->model_key,
            'unit_type' => $unitType,
            'units' => $units,
            'status' => $status,
            'estimated_usd' => $status === 'error' ? null : $amount,
            'reported_usd' => $reportedUsd,
            'source_type' => 'story_video_job',
            'source_id' => (string) $job->id,
            'occurred_at' => $job->created_at ?? now(),
        ]);
    }

    /**
     * The dispatcher stores a routing estimate, and xAI's adapter price map is empty,
     * so grok-4.3 arrives here as 0. Price the actual token counts from the book instead.
     */
    private function priced(array $attributes, mixed $given): mixed
    {
        $amount = is_numeric($given) ? (float) $given : null;
        if ($amount !== null && $amount > 0) {
            return $amount;
        }
        if (! in_array((string) ($attributes['status'] ?? 'ok'), ['ok', 'sent'], true)) {
            return $amount;
        }
        if ((string) ($attributes['unit_type'] ?? '') !== 'tokens') {
            return $amount;
        }
        $model = $this->stringOrNull($attributes['model'] ?? null);
        $cost = app(StoryPriceBook::class)->tokenCost(
            $this->slug((string) ($attributes['provider_slug'] ?? '')),
            $model,
            (float) ($attributes['input_units'] ?? 0),
            (float) ($attributes['output_units'] ?? 0),
        );

        return $cost !== null && $cost > 0 ? $cost : $amount;
    }

    private function jobStatus(string $status): string
    {
        return match ($status) {
            'submitted', 'processing', 'rendering', 'completed', 'running' => 'sent',
            'failed', 'cancelled' => 'error',
            default => 'queued',
        };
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

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
