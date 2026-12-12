<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $step
 * @property string $provider_slug
 * @property string|null $model
 * @property string|null $voice_id
 * @property bool $experimental
 * @property int|null $updated_by
 */
class AiWorkStepSetting extends Model
{
    protected $fillable = [
        'step',
        'provider_slug',
        'model',
        'voice_id',
        'experimental',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'experimental' => 'boolean',
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
