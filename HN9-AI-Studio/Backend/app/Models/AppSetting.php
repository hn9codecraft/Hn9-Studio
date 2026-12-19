<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $key
 * @property string|null $value
 */
class AppSetting extends Model
{
    protected $fillable = [
        'key',
        'value',
    ];
}
