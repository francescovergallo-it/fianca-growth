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

    /**
     * Il giro in corso, se c'è.
     *
     * Un giro che si è interrotto per un errore resta senza `finished_at`:
     * oltre le due ore non si considera più in corso, altrimenti il tasto per
     * forzarlo resterebbe bloccato per sempre.
     */
    public static function current(): ?self
    {
        return self::query()
            ->whereNull('finished_at')
            ->where('started_at', '>=', now()->subHours(2))
            ->latest('started_at')
            ->first();
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'detail' => 'array',
        ];
    }
}
