<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DomainException;
use App\Models\AiModelPrice;
use App\Models\AppSetting;
use App\Models\Project;
use App\Models\StoryAiUsageEvent;
use App\Story\Models\StoryUsageLedgerEntry;
use App\Story\Models\StoryVideoGenerationJob;
use App\Story\Models\StoryWorkspace;
use App\Story\Services\StoryPriceBook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Usage totals for the admin page. Dates are Asia/Kolkata calendar days.
 * Text, image, and voice rows exist only after M22. Older video spend is read
 * from the ledger when no M22 event exists for that job.
 */
final class AiUsageService
{
    private const TZ = 'Asia/Kolkata';

    public function __construct(private StoryPriceBook $prices) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function report(array $filters): array
    {
        $fromDate = $this->date($filters['from'] ?? null) ?? Carbon::now(self::TZ)->toDateString();
        $toDate = $this->date($filters['to'] ?? null) ?? $fromDate;
        $from = Carbon::parse($fromDate, self::TZ)->startOfDay()->utc();
        $to = Carbon::parse($toDate, self::TZ)->endOfDay()->utc();
        $step = $this->text($filters['step'] ?? null);
        $provider = $this->text($filters['provider'] ?? null);
        $projectUuid = $this->text($filters['project'] ?? null);
        $search = $this->text($filters['q'] ?? null);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? ($filters['perPage'] ?? 10))));

        $projectId = null;
        if ($projectUuid !== null) {
            $projectId = Project::query()->where('uuid', $projectUuid)->value('id');
            $projectId = is_numeric($projectId) ? (int) $projectId : 0;
        }
        $searchIds = null;
        if ($search !== null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $searchIds = Project::query()
                ->where(function ($inner) use ($like): void {
                    $inner->where('name', 'like', $like)->orWhere('slug', 'like', $like);
                })
                ->pluck('id')
                ->all();
        }

        $query = StoryAiUsageEvent::query()->whereBetween('occurred_at', [$from, $to]);
        if ($step === 'voice') {
            $query->where('step', 'like', 'voice_%');
        } elseif ($step !== null) {
            $query->where('step', $step);
        }
        if ($provider !== null) {
            $query->where('provider_slug', $provider);
        }
        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        }
        if (is_array($searchIds)) {
            $query->whereIn('project_id', $searchIds === [] ? [0] : $searchIds);
        }
        $events = $query->orderBy('occurred_at')->orderBy('id')->get();
        $rows = $events->concat($this->historicalVideo($from, $to, $events, $step, $provider, $projectId))->values();

        $summary = $this->summary($rows);
        $summary['projects'] = $rows->pluck('project_id')->filter()->unique()->count();
        $byStep = $this->grouped($rows, 'step');
        $byProvider = $this->grouped($rows, 'provider_slug');
        $spent = (float) $summary['spent_usd'];
        $calls = max(1, (int) $summary['calls']);
        foreach ($byProvider as &$item) {
            $share = $spent > 0 ? ((float) $item['spent_usd'] / $spent) * 100 : ((int) $item['calls'] / $calls) * 100;
            $item['share'] = round($share, 1);
        }
        unset($item);

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'timezone' => self::TZ,
            'history_note' => 'Text, image, and voice history starts with this update. Older video spend is included when it was already on the ledger.',
            'has_any' => StoryAiUsageEvent::query()->exists() || StoryUsageLedgerEntry::query()->exists(),
            'summary' => $summary,
            'by_step' => $byStep,
            'by_step_detail' => $this->stepDetails($rows),
            'by_provider' => $byProvider,
            'providers' => $rows->pluck('provider_slug')->unique()->filter()->values()->all(),
            'projects' => $this->projects($rows, $page, $perPage),
            'days' => $this->days($rows, $fromDate, $toDate),
            'prices' => $this->priceRows(),
            'fx' => [
                'usd_inr' => $this->prices->usdInr(),
                'locked' => $this->prices->usdInrLocked(),
                'source' => $this->prices->usdInrLocked() ? 'env' : 'stored',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updatePrices(array $input): array
    {
        if (array_key_exists('usd_inr_rate', $input) && $input['usd_inr_rate'] !== null && $input['usd_inr_rate'] !== '') {
            if ($this->prices->usdInrLocked()) {
                throw new DomainException('The USD to INR rate is set in .env.', 'usage_price_locked', 422);
            }
            $this->assertMoney($input['usd_inr_rate'], 'usd_inr_rate');
            AppSetting::query()->updateOrCreate(
                ['key' => 'usd_inr_rate'],
                ['value' => $this->moneyString($input['usd_inr_rate'])],
            );
        }

        foreach ($input['removed'] ?? [] as $removed) {
            if (! is_array($removed)) {
                throw new DomainException('Each removed price needs a platform, model, and unit.', 'usage_price_invalid', 422);
            }
            $provider = $this->text($removed['provider_slug'] ?? null);
            $model = $this->text($removed['model'] ?? null);
            $unit = $this->text($removed['unit_type'] ?? null);
            if ($provider === null || $model === null || $unit === null) {
                throw new DomainException('Each removed price needs a platform, model, and unit.', 'usage_price_invalid', 422);
            }
            if ($this->prices->locked($provider, $model, $unit)) {
                throw new DomainException('That price is set in .env.', 'usage_price_locked', 422);
            }
            AiModelPrice::query()
                ->where('provider_slug', $provider)
                ->where('model', $model)
                ->where('unit_type', $unit)
                ->delete();
        }

        foreach ($input['prices'] ?? [] as $price) {
            if (! is_array($price)) {
                throw new DomainException('Each price needs a platform, model, and unit.', 'usage_price_invalid', 422);
            }
            $provider = $this->text($price['provider_slug'] ?? null);
            $model = $this->text($price['model'] ?? null);
            $unit = $this->text($price['unit_type'] ?? null);
            if ($provider === null || $model === null || $unit === null) {
                throw new DomainException('Each price needs a platform, model, and unit.', 'usage_price_invalid', 422);
            }
            if (! in_array($unit, ['tokens', 'images', 'seconds', 'characters', 'request'], true)) {
                throw new DomainException('That unit is not supported.', 'usage_price_invalid', 422);
            }
            if ($this->prices->locked($provider, $model, $unit)) {
                throw new DomainException('That price is set in .env.', 'usage_price_locked', 422);
            }
            foreach (['input_usd_per_1m', 'output_usd_per_1m', 'usd_per_unit'] as $field) {
                if (array_key_exists($field, $price) && $price[$field] !== null && $price[$field] !== '') {
                    $this->assertMoney($price[$field], $field);
                }
            }
            AiModelPrice::query()->updateOrCreate(
                ['provider_slug' => $provider, 'model' => $model, 'unit_type' => $unit],
                [
                    'input_usd_per_1m' => $this->nullableMoney($price['input_usd_per_1m'] ?? null),
                    'output_usd_per_1m' => $this->nullableMoney($price['output_usd_per_1m'] ?? null),
                    'usd_per_unit' => $this->nullableMoney($price['usd_per_unit'] ?? null),
                    'source' => 'edited',
                ],
            );
        }

        return [
            'prices' => $this->priceRows(),
            'fx' => [
                'usd_inr' => $this->prices->usdInr(),
                'locked' => $this->prices->usdInrLocked(),
                'source' => $this->prices->usdInrLocked() ? 'env' : 'stored',
            ],
        ];
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $rows
     * @return array<string, mixed>
     */
    private function summary(Collection $rows): array
    {
        $spent = 0.0;
        $reserved = 0.0;
        $notPriced = 0;
        $tokensIn = 0.0;
        $tokensOut = 0.0;
        $images = 0.0;
        $seconds = 0.0;
        $characters = 0.0;
        foreach ($rows as $row) {
            $cost = $this->spentAmount($row);
            if (in_array($row->status, ['ok', 'sent'], true)) {
                if ($cost === null) {
                    $notPriced++;
                } else {
                    $spent += $cost;
                }
            } elseif ($row->status === 'queued' && is_numeric($row->estimated_usd)) {
                $reserved += (float) $row->estimated_usd;
            }
            if ($row->unit_type === 'tokens') {
                $tokensIn += (float) $row->input_units;
                $tokensOut += (float) $row->output_units;
            } elseif ($row->unit_type === 'images') {
                $images += (float) $row->units;
            } elseif ($row->unit_type === 'seconds') {
                $seconds += (float) $row->units;
            } elseif ($row->unit_type === 'characters') {
                $characters += (float) $row->units;
            }
        }
        $rate = $this->prices->usdInr();

        return [
            'calls' => $rows->count(),
            'tokens_in' => (int) round($tokensIn),
            'tokens_out' => (int) round($tokensOut),
            'images' => (int) round($images),
            'seconds' => round($seconds, 2),
            'characters' => (int) round($characters),
            'spent_usd' => round($spent, 6),
            'spent_inr' => round($spent * $rate, 2),
            'reserved_usd' => round($reserved, 6),
            'reserved_inr' => round($reserved * $rate, 2),
            'reserved_label' => 'Reserved (queued, not sent)',
            'not_priced_calls' => $notPriced,
        ];
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $rows
     * @return list<array<string, mixed>>
     */
    private function grouped(Collection $rows, string $field): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = (string) $row->{$field};
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    $field => $key,
                    'calls' => 0,
                    'spent_usd' => 0.0,
                    'reserved_usd' => 0.0,
                    'units' => 0.0,
                ];
            }
            $groups[$key]['calls']++;
            $groups[$key]['units'] += (float) $row->units;
            $spent = $this->spentAmount($row);
            if ($spent !== null && in_array($row->status, ['ok', 'sent'], true)) {
                $groups[$key]['spent_usd'] += $spent;
            } elseif ($row->status === 'queued' && is_numeric($row->estimated_usd)) {
                $groups[$key]['reserved_usd'] += (float) $row->estimated_usd;
            }
        }

        return array_values(array_map(static function (array $group): array {
            $group['spent_usd'] = round($group['spent_usd'], 6);
            $group['reserved_usd'] = round($group['reserved_usd'], 6);
            $group['units'] = round($group['units'], 4);

            return $group;
        }, $groups));
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $rows
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int}
     */
    private function projects(Collection $rows, int $page, int $perPage): array
    {
        $grouped = $rows->groupBy(static fn (StoryAiUsageEvent $row): string => (string) ($row->project_id ?? 0));
        $ids = $grouped->keys()->map(static fn (string $id): int => (int) $id)->filter(static fn (int $id): bool => $id > 0)->all();
        $projects = Project::query()->whereIn('id', $ids)->get()->keyBy('id');
        $languages = $this->languages($ids);
        $items = [];
        foreach ($grouped as $id => $calls) {
            $project = $projects->get((int) $id);
            $calls = $calls->sortByDesc(fn (StoryAiUsageEvent $row): int => $row->occurred_at?->getTimestamp() ?? 0)->values();
            $latest = $calls->first();
            $presented = $calls->map(fn (StoryAiUsageEvent $row): array => $this->call($row))->values();
            $code = $languages[(int) $id] ?? null;
            $items[] = [
                'sort' => $latest?->occurred_at?->getTimestamp() ?? 0,
                'project' => [
                    'id' => $project instanceof Project ? $project->uuid : null,
                    'name' => $project instanceof Project ? $project->name : 'No project',
                    'number' => $project instanceof Project && is_string($project->slug) && $project->slug !== '' ? $project->slug : null,
                    'date' => $latest?->occurred_at?->copy()->timezone(self::TZ)->toDateString(),
                    'language' => $code,
                    'language_label' => $this->languageLabel($code),
                ],
                'steps' => [
                    'text' => $this->chips($calls, 'text'),
                    'character_image' => $this->chips($calls, 'character_image'),
                    'style_image' => $this->chips($calls, 'style_image'),
                    'video' => $this->chips($calls, 'video'),
                    'voice' => $this->chips($calls, 'voice'),
                ],
                'totals' => $this->summary($calls),
                'call_totals' => $this->callTotals($presented),
                'calls' => $presented->all(),
            ];
        }
        usort($items, static fn (array $left, array $right): int => $right['sort'] <=> $left['sort']);
        foreach ($items as &$item) {
            unset($item['sort']);
        }
        unset($item);
        $total = count($items);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return [
            'items' => array_values($slice),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function call(StoryAiUsageEvent $row): array
    {
        $costs = $this->splitCost($row);
        $rate = $this->prices->usdInr();
        $input = (float) $row->input_units;
        $output = (float) $row->output_units;

        return [
            'id' => $row->uuid ?: ('event-'.$row->id),
            'step' => $row->step,
            'step_label' => $this->stepLabel($row->step),
            'action' => $row->action ?: 'generate',
            'action_label' => $this->actionLabel($row->action ?: ($row->status === 'queued' ? 'queue' : 'generate')),
            'provider' => $row->provider_slug,
            'provider_label' => $this->providerLabel($row->provider_slug),
            'model' => $row->model,
            'unit_type' => $row->unit_type,
            'units' => (float) $row->units,
            'input_tokens' => $row->unit_type === 'tokens' ? $input : null,
            'output_tokens' => $row->unit_type === 'tokens' ? $output : null,
            'cached_tokens' => $row->cached_units !== null ? (float) $row->cached_units : null,
            'reasoning_tokens' => $row->reasoning_units !== null ? (float) $row->reasoning_units : null,
            'status' => $row->status,
            'duration_ms' => $row->duration_ms,
            'input_cost_usd' => $costs['input'],
            'output_cost_usd' => $costs['output'],
            'total_cost_usd' => $costs['total'],
            'input_cost_inr' => $costs['input'] === null ? null : round($costs['input'] * $rate, 2),
            'output_cost_inr' => $costs['output'] === null ? null : round($costs['output'] * $rate, 2),
            'total_cost_inr' => $costs['total'] === null ? null : round($costs['total'] * $rate, 2),
            'cost_known' => $costs['total'] !== null,
            'estimated_usd' => is_numeric($row->estimated_usd) ? (float) $row->estimated_usd : null,
            'reported_usd' => is_numeric($row->reported_usd) ? (float) $row->reported_usd : null,
            'occurred_at' => $row->occurred_at?->toIso8601String(),
            'day' => $row->occurred_at?->copy()->timezone(self::TZ)->toDateString(),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function languages(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $map = [];
        $workspaces = StoryWorkspace::query()->with('bible')->whereIn('project_id', $ids)->get();
        foreach ($workspaces as $workspace) {
            $code = $workspace->bible?->language;
            if (is_string($code) && trim($code) !== '') {
                $map[(int) $workspace->project_id] = strtolower(trim($code));
            }
        }

        return $map;
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $calls
     * @return list<array<string, mixed>>
     */
    private function chips(Collection $calls, string $family): array
    {
        $groups = [];
        foreach ($calls as $row) {
            if ($this->family($row->step) !== $family) {
                continue;
            }
            $key = $row->provider_slug.'|'.(string) $row->model;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'provider' => $row->provider_slug,
                    'label' => $this->providerLabel($row->provider_slug),
                    'model' => $row->model,
                    'tokens' => 0.0,
                    'units' => 0.0,
                    'unit_type' => $row->unit_type,
                    'amount_usd' => 0.0,
                    'priced' => false,
                ];
            }
            $groups[$key]['tokens'] += (float) $row->input_units + (float) $row->output_units;
            $groups[$key]['units'] += (float) $row->units;
            $spent = $this->spentAmount($row);
            if ($spent !== null && in_array($row->status, ['ok', 'sent'], true)) {
                $groups[$key]['amount_usd'] += $spent;
                $groups[$key]['priced'] = true;
            }
        }
        $rate = $this->prices->usdInr();

        return array_values(array_map(static function (array $chip) use ($rate): array {
            $chip['tokens'] = (int) round($chip['tokens']);
            $chip['units'] = round($chip['units'], 4);
            $chip['amount_usd'] = $chip['priced'] ? round($chip['amount_usd'], 6) : null;
            $chip['amount_inr'] = $chip['amount_usd'] === null ? null : round($chip['amount_usd'] * $rate, 2);

            return $chip;
        }, $groups));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function callTotals(Collection $calls): array
    {
        $inputTokens = 0.0;
        $outputTokens = 0.0;
        $input = 0.0;
        $output = 0.0;
        $total = 0.0;
        $known = false;
        foreach ($calls as $call) {
            $inputTokens += (float) ($call['input_tokens'] ?? 0);
            $outputTokens += (float) ($call['output_tokens'] ?? 0);
            if (($call['total_cost_inr'] ?? null) !== null && in_array($call['status'], ['ok', 'sent'], true)) {
                $known = true;
                $input += (float) ($call['input_cost_inr'] ?? 0);
                $output += (float) ($call['output_cost_inr'] ?? 0);
                $total += (float) $call['total_cost_inr'];
            }
        }

        return [
            'input_tokens' => (int) round($inputTokens),
            'output_tokens' => (int) round($outputTokens),
            'input_cost_inr' => $known ? round($input, 2) : null,
            'output_cost_inr' => $known ? round($output, 2) : null,
            'total_cost_inr' => $known ? round($total, 2) : null,
        ];
    }

    /**
     * @return array{input: float|null, output: float|null, total: float|null}
     */
    private function splitCost(StoryAiUsageEvent $row): array
    {
        $total = $this->spentAmount($row);
        $input = null;
        $output = null;
        if ($row->unit_type === 'tokens' && is_string($row->model) && $row->model !== '') {
            $inRate = $this->prices->perMillion($row->provider_slug, $row->model, 'input');
            $outRate = $this->prices->perMillion($row->provider_slug, $row->model, 'output');
            if (is_numeric($inRate)) {
                $input = round(((float) $row->input_units / 1_000_000) * (float) $inRate, 6);
            }
            if (is_numeric($outRate)) {
                $output = round(((float) $row->output_units / 1_000_000) * (float) $outRate, 6);
            }
            if ($total === null && ($input !== null || $output !== null)) {
                $total = round(($input ?? 0) + ($output ?? 0), 6);
            }
        }
        if ($total === null && $row->unit_type !== 'tokens' && is_string($row->model) && $row->model !== '') {
            $per = $this->prices->perUnit($row->provider_slug, $row->model, (string) $row->unit_type);
            if (is_numeric($per)) {
                $total = round((float) $per * (float) $row->units, 6);
            }
        }

        return ['input' => $input, 'output' => $output, 'total' => $total];
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $rows
     * @return list<array<string, mixed>>
     */
    private function stepDetails(Collection $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = $row->step.'|'.$row->provider_slug.'|'.(string) $row->model;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'step' => $row->step,
                    'step_label' => $this->stepLabel($row->step),
                    'provider' => $row->provider_slug,
                    'provider_label' => $this->providerLabel($row->provider_slug),
                    'model' => $row->model,
                    'calls' => 0,
                    'tokens' => 0.0,
                    'spent_usd' => 0.0,
                    'priced' => false,
                ];
            }
            $groups[$key]['calls']++;
            $groups[$key]['tokens'] += (float) $row->input_units + (float) $row->output_units;
            $spent = $this->spentAmount($row);
            if ($spent !== null && in_array($row->status, ['ok', 'sent'], true)) {
                $groups[$key]['spent_usd'] += $spent;
                $groups[$key]['priced'] = true;
            }
        }
        $rate = $this->prices->usdInr();

        return array_values(array_map(static function (array $row) use ($rate): array {
            $row['tokens'] = (int) round($row['tokens']);
            $row['cost_inr'] = $row['priced'] ? round($row['spent_usd'] * $rate, 2) : null;
            $row['spent_usd'] = $row['priced'] ? round($row['spent_usd'], 6) : null;
            unset($row['priced']);

            return $row;
        }, $groups));
    }

    private function family(string $step): string
    {
        return str_starts_with($step, 'voice_') ? 'voice' : $step;
    }

    private function stepLabel(string $step): string
    {
        return match ($step) {
            'text' => 'Text / Plan',
            'character_image' => 'Character images',
            'style_image' => 'Style images',
            'video' => 'Video',
            'voice_en' => 'Voice English',
            'voice_hi' => 'Voice Hindi',
            'voice_gu' => 'Voice Gujarati',
            default => str_starts_with($step, 'voice_') ? 'Voice' : $step,
        };
    }

    private function actionLabel(string $action): string
    {
        return match ($action) {
            'queue' => 'Queued',
            'generate' => 'Generate',
            default => ucfirst($action),
        };
    }

    private function providerLabel(string $slug): string
    {
        $slug = str_starts_with($slug, 'video.') ? substr($slug, 6) : $slug;
        $slug = str_starts_with($slug, 'audio.') ? substr($slug, 6) : $slug;

        return match ($slug) {
            'xai' => 'xAI',
            'openai' => 'OpenAI',
            'gemini' => 'Gemini',
            'claude' => 'Claude',
            'openrouter' => 'OpenRouter',
            'elevenlabs' => 'ElevenLabs',
            'runway' => 'Runway',
            'luma' => 'Luma',
            'seedance' => 'Seedance',
            default => ucfirst($slug),
        };
    }

    private function languageLabel(?string $code): string
    {
        return match ($code) {
            'en' => 'English',
            'hi' => 'Hindi',
            'gu' => 'Gujarati',
            null, '' => '—',
            default => strtoupper($code),
        };
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $rows
     * @return list<array<string, mixed>>
     */
    private function days(Collection $rows, string $fromDate, string $toDate): array
    {
        $buckets = [];
        $cursor = Carbon::parse($fromDate, self::TZ)->startOfDay();
        $end = Carbon::parse($toDate, self::TZ)->startOfDay();
        while ($cursor->lte($end)) {
            $buckets[$cursor->toDateString()] = ['day' => $cursor->toDateString(), 'cost_usd' => 0.0, 'units' => 0.0, 'tokens' => 0.0, 'calls' => 0];
            $cursor->addDay();
        }
        foreach ($rows as $row) {
            $day = $row->occurred_at?->copy()->timezone(self::TZ)->toDateString();
            if ($day === null || ! isset($buckets[$day])) {
                continue;
            }
            $buckets[$day]['calls']++;
            $buckets[$day]['units'] += (float) $row->units;
            $buckets[$day]['tokens'] += (float) $row->input_units + (float) $row->output_units;
            $spent = $this->spentAmount($row);
            if ($spent !== null && in_array($row->status, ['ok', 'sent'], true)) {
                $buckets[$day]['cost_usd'] += $spent;
            }
        }

        return array_values(array_map(static function (array $bucket): array {
            $bucket['cost_usd'] = round($bucket['cost_usd'], 6);
            $bucket['units'] = round($bucket['units'], 4);
            $bucket['tokens'] = (int) round($bucket['tokens']);

            return $bucket;
        }, $buckets));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function priceRows(): array
    {
        return AiModelPrice::query()->orderBy('provider_slug')->orderBy('model')->get()->map(function (AiModelPrice $row): array {
            $locked = $this->prices->locked($row->provider_slug, $row->model, $row->unit_type)
                || ($row->unit_type === 'tokens' && $row->provider_slug === 'xai' && ($this->envLockedText()));
            $source = $locked ? 'env' : $row->source;

            return [
                'provider_slug' => $row->provider_slug,
                'model' => $row->model,
                'unit_type' => $row->unit_type,
                'input_usd_per_1m' => is_numeric($row->input_usd_per_1m) ? (float) $row->input_usd_per_1m : null,
                'output_usd_per_1m' => is_numeric($row->output_usd_per_1m) ? (float) $row->output_usd_per_1m : null,
                'usd_per_unit' => is_numeric($row->usd_per_unit) ? (float) $row->usd_per_unit : null,
                'source' => $source === 'env' ? 'env' : ($source === 'edited' ? 'edited' : 'default'),
                'locked' => $locked,
            ];
        })->all();
    }

    private function envLockedText(): bool
    {
        return $this->prices->locked('xai', 'grok-4.3', 'input') || $this->prices->locked('xai', 'grok-4.3', 'output');
    }

    /**
     * @param  Collection<int, StoryAiUsageEvent>  $events
     * @return Collection<int, StoryAiUsageEvent>
     */
    private function historicalVideo(Carbon $from, Carbon $to, Collection $events, ?string $step, ?string $provider, ?int $projectId): Collection
    {
        if ($step !== null && $step !== 'video') {
            return collect();
        }
        $seen = $events
            ->filter(static fn (StoryAiUsageEvent $row): bool => $row->source_type === 'story_video_job')
            ->map(static fn (StoryAiUsageEvent $row): string => (string) $row->source_id)
            ->all();
        $ledger = StoryUsageLedgerEntry::query()
            ->whereBetween('recorded_at', [$from, $to])
            ->get();
        $jobs = StoryVideoGenerationJob::query()
            ->with('workspace')
            ->whereIn('id', $ledger->pluck('story_video_generation_job_id'))
            ->get()
            ->keyBy('id');
        $extra = collect();
        foreach ($ledger as $entry) {
            if (! $entry instanceof StoryUsageLedgerEntry) {
                continue;
            }
            $jobId = (string) $entry->story_video_generation_job_id;
            if (in_array($jobId, $seen, true)) {
                continue;
            }
            $job = $jobs->get($entry->story_video_generation_job_id);
            if (! $job instanceof StoryVideoGenerationJob) {
                continue;
            }
            $slug = str_starts_with((string) $job->provider_key, 'video.') ? substr((string) $job->provider_key, 6) : (string) $job->provider_key;
            if ($provider !== null && $slug !== $provider) {
                continue;
            }
            $jobProject = $job->workspace?->project_id;
            if ($projectId !== null && (int) $jobProject !== $projectId) {
                continue;
            }
            $seconds = is_array($job->request_payload) && is_numeric($job->request_payload['duration_seconds'] ?? null)
                ? (float) $job->request_payload['duration_seconds']
                : 0.0;
            $model = new StoryAiUsageEvent([
                'project_id' => $jobProject,
                'story_workspace_id' => $job->story_workspace_id,
                'step' => 'video',
                'provider_slug' => $slug,
                'model' => $job->model_key,
                'unit_type' => 'seconds',
                'units' => $seconds,
                'input_units' => 0,
                'output_units' => 0,
                'status' => 'sent',
                'estimated_usd' => null,
                'reported_usd' => is_numeric($entry->cost) ? (float) $entry->cost : null,
                'source_type' => 'story_usage_ledger',
                'source_id' => (string) $entry->id,
                'occurred_at' => $entry->recorded_at,
            ]);
            $model->uuid = 'ledger-'.$entry->id;
            $extra->push($model);
        }

        return $extra;
    }

    private function spentAmount(StoryAiUsageEvent $row): ?float
    {
        if (is_numeric($row->reported_usd) && (float) $row->reported_usd > 0) {
            return (float) $row->reported_usd;
        }
        $stored = is_numeric($row->estimated_usd) ? (float) $row->estimated_usd : null;
        if ($stored !== null && $stored > 0) {
            return $stored;
        }
        if ((string) $row->unit_type === 'tokens' && in_array((string) $row->status, ['ok', 'sent'], true)) {
            $repriced = $this->prices->tokenCost(
                (string) $row->provider_slug,
                is_string($row->model) ? $row->model : null,
                (float) $row->input_units,
                (float) $row->output_units,
            );
            if ($repriced !== null && $repriced > 0) {
                return $repriced;
            }
        }

        return $stored;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function assertMoney(mixed $value, string $field): void
    {
        if (! is_numeric($value) || (float) $value < 0) {
            throw new DomainException('Enter a price of zero or more.', 'usage_price_invalid', 422, [$field => 'invalid']);
        }
        $number = (float) $value;
        if (abs($number - round($number, 6)) > 1e-9) {
            throw new DomainException('Use at most 6 decimal places.', 'usage_price_invalid', 422, [$field => 'scale']);
        }
    }

    private function nullableMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $this->assertMoney($value, 'price');

        return $this->moneyString($value);
    }

    private function moneyString(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.') ?: '0';
    }
}
