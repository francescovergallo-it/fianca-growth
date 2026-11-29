<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un giro di raccolta del radar.
 *
 * @property int $id
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property int $sources_ok
 * @property int $sources_failed
 * @property int $new_items
 * @property int $updated_items
 * @property int $discarded_items
 * @property array<string, string>|null $detail
 */
class RadarRun extends Model
{
    protected $fillable = [
        'started_at',
        'finished_at',
        'sources_ok',
        'sources_failed',
        'new_items',
        'updated_items',
        'discarded_items',
        'detail',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'detail' => 'array',
        ];
    }
}
