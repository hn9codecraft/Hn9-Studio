<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property int|null $project_id
 * @property int|null $story_workspace_id
 * @property string $step
 * @property string $provider_slug
 * @property string|null $model
 * @property string $unit_type
 * @property string $status
 * @property string|null $estimated_usd
 * @property string|null $reported_usd
 * @property string|null $source_type
 * @property string|null $source_id
 */
class StoryAiUsageEvent extends Model
{
    use HasUuid;

    protected $fillable = [
        'project_id',
        'story_workspace_id',
        'step',
        'action',
        'provider_slug',
        'model',
        'unit_type',
        'input_units',
        'output_units',
        'cached_units',
        'reasoning_units',
        'units',
        'status',
        'duration_ms',
        'estimated_usd',
        'reported_usd',
        'source_type',
        'source_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'input_units' => 'decimal:4',
            'output_units' => 'decimal:4',
            'cached_units' => 'decimal:4',
            'reasoning_units' => 'decimal:4',
            'units' => 'decimal:4',
            'duration_ms' => 'integer',
            'estimated_usd' => 'decimal:6',
            'reported_usd' => 'decimal:6',
            'occurred_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
