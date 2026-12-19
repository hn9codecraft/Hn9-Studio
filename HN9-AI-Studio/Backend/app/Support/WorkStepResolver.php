<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AiWorkStepSetting;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Per-request cache of the work-step boxes. refreshRuntime() calls forget().
 * A missing box returns null so the existing .env selector and defaults apply.
 */
final class WorkStepResolver
{
    /** @var array<string, AiWorkStepSetting>|null */
    private ?array $rows = null;

    public function forget(): void
    {
        $this->rows = null;
    }

    public function providerFor(string $step): ?string
    {
        $row = $this->row($step);
        if (! $row instanceof AiWorkStepSetting) {
            return null;
        }
        $slug = strtolower(trim($row->provider_slug));

        return $slug === '' ? null : $slug;
    }

    public function modelFor(string $step): ?string
    {
        $row = $this->row($step);
        if ($row instanceof AiWorkStepSetting && is_string($row->model) && trim($row->model) !== '') {
            return trim($row->model);
        }
        $provider = $this->providerFor($step);
        if ($provider === null) {
            return null;
        }

        return app(WorkStepCatalog::class)->defaultModel($step, $provider);
    }

    public function voiceFor(string $step): ?string
    {
        $row = $this->row($step);
        if (! $row instanceof AiWorkStepSetting || ! is_string($row->voice_id)) {
            return null;
        }
        $voice = trim($row->voice_id);

        return $voice === '' ? null : $voice;
    }

    public function experimental(string $step): bool
    {
        $row = $this->row($step);

        return $row instanceof AiWorkStepSetting && $row->experimental === true;
    }

    private function row(string $step): ?AiWorkStepSetting
    {
        $this->load();

        return $this->rows[$step] ?? null;
    }

    private function load(): void
    {
        if ($this->rows !== null) {
            return;
        }
        $this->rows = [];

        try {
            if (! Schema::hasTable('ai_work_step_settings')) {
                return;
            }
            foreach (AiWorkStepSetting::query()->get() as $row) {
                if ($row instanceof AiWorkStepSetting) {
                    $this->rows[$row->step] = $row;
                }
            }
        } catch (Throwable) {
            $this->rows = [];
        }
    }
}
