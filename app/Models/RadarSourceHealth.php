<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo stato di salute di una fonte del radar.
 *
 * @property int $id
 * @property string $source_key
 * @property Carbon|null $last_success_at
 * @property Carbon|null $last_error_at
 * @property string|null $message
 * @property int $consecutive_failures
 */
class RadarSourceHealth extends Model
{
    protected $table = 'radar_source_health';

    protected $fillable = [
        'source_key',
        'last_success_at',
        'last_error_at',
        'message',
        'consecutive_failures',
    ];

    protected function casts(): array
    {
        return [
            'last_success_at' => 'datetime',
            'last_error_at' => 'datetime',
            'consecutive_failures' => 'integer',
        ];
    }
}
