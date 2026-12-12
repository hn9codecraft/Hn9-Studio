<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $provider_slug
 * @property string $model
 * @property string $unit_type
 * @property string|null $input_usd_per_1m
 * @property string|null $output_usd_per_1m
 * @property string|null $usd_per_unit
 * @property string $source
 */
class AiModelPrice extends Model
{
    protected $fillable = [
        'provider_slug',
        'model',
        'unit_type',
        'input_usd_per_1m',
        'output_usd_per_1m',
        'usd_per_unit',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'input_usd_per_1m' => 'decimal:6',
            'output_usd_per_1m' => 'decimal:6',
            'usd_per_unit' => 'decimal:6',
        ];
    }
}
