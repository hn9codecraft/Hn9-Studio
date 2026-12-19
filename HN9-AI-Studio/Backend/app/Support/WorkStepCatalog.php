<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\WorkStepException;

final class WorkStepCatalog
{
    /**
     * @return list<string>
     */
    public function steps(): array
    {
        $steps = config('ai_work_steps.steps', []);

        return is_array($steps) ? array_values(array_keys($steps)) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $step): array
    {
        $row = config('ai_work_steps.steps.'.$step);
        if (! is_array($row)) {
            throw new WorkStepException('That work step does not exist.', 'work_step_unknown', 422);
        }

        return $row;
    }

    public function has(string $step): bool
    {
        return is_array(config('ai_work_steps.steps.'.$step));
    }

    public function label(string $step): string
    {
        $label = $this->get($step)['label'] ?? $step;

        return is_string($label) && $label !== '' ? $label : $step;
    }

    public function description(string $step): string
    {
        $text = $this->get($step)['description'] ?? '';

        return is_string($text) ? $text : '';
    }

    public function kind(string $step): string
    {
        $kind = $this->get($step)['kind'] ?? 'text';

        return is_string($kind) ? $kind : 'text';
    }

    public function needsVoice(string $step): bool
    {
        return ($this->get($step)['voice'] ?? false) === true;
    }

    /**
     * @return list<string>
     */
    public function allowed(string $step): array
    {
        $providers = $this->get($step)['providers'] ?? [];

        return is_array($providers) ? array_values(array_keys($providers)) : [];
    }

    /**
     * @return array{label: string, experimental: bool, model: string|null}
     */
    public function provider(string $step, string $slug): array
    {
        $providers = $this->get($step)['providers'] ?? [];
        $row = is_array($providers) ? ($providers[$slug] ?? null) : null;
        if (! is_array($row)) {
            throw new WorkStepException($this->rejection($step, $slug), 'work_step_provider', 422);
        }

        $model = $row['model'] ?? null;

        return [
            'label' => is_string($row['label'] ?? null) && $row['label'] !== '' ? $row['label'] : $slug,
            'experimental' => ($row['experimental'] ?? false) === true,
            'model' => is_string($model) && trim($model) !== '' ? trim($model) : null,
        ];
    }

    public function allows(string $step, string $slug): bool
    {
        return in_array($slug, $this->allowed($step), true);
    }

    public function defaultModel(string $step, string $slug): ?string
    {
        if (! $this->allows($step, $slug)) {
            return null;
        }

        return $this->provider($step, $slug)['model'];
    }

    public function providerLabel(string $slug): string
    {
        foreach ($this->steps() as $step) {
            $providers = $this->get($step)['providers'] ?? [];
            if (is_array($providers) && isset($providers[$slug]['label']) && is_string($providers[$slug]['label'])) {
                $label = $providers[$slug]['label'];
                if (! str_contains($label, '(')) {
                    return $label;
                }
            }
        }

        return match ($slug) {
            'openai' => 'OpenAI',
            'gemini' => 'Gemini',
            'claude' => 'Claude',
            'openrouter' => 'OpenRouter',
            'elevenlabs' => 'ElevenLabs',
            'runway' => 'Runway',
            'luma' => 'Luma',
            'seedance' => 'Seedance',
            'xai' => 'xAI',
            default => ucfirst($slug),
        };
    }

    public function rejection(string $step, string $slug): string
    {
        $name = $this->providerLabel($slug);
        $choices = $this->choiceList($step);
        $kind = $this->kind($step);
        $work = match ($kind) {
            'image' => 'make images',
            'video' => 'make video',
            'voice' => 'speak',
            default => 'write story text',
        };

        return $name.' cannot '.$work.'. Pick '.$choices.'.';
    }

    public function choiceList(string $step): string
    {
        $labels = [];
        foreach ($this->allowed($step) as $slug) {
            $labels[] = $this->provider($step, $slug)['label'];
        }
        if ($labels === []) {
            return 'another platform';
        }
        if (count($labels) === 1) {
            return $labels[0];
        }
        $last = array_pop($labels);

        return implode(', ', $labels).' or '.$last;
    }
}
