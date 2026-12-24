<?php

namespace App\Models;

use App\Enums\GrantPhase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una fase dei documenti aperta su una pratica.
 *
 * Finché la riga non c'è la fase è chiusa, e il cliente non ne vede niente.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property GrantPhase $phase
 * @property int $number
 * @property int|null $opened_by
 * @property Carbon|null $opened_at
 * @property-read GrantApplication|null $application
 * @property-read User|null $openedBy
 */
class GrantApplicationPhase extends Model
{
    protected $fillable = ['grant_application_id', 'phase', 'number', 'opened_by', 'opened_at'];

    protected function casts(): array
    {
        return [
            'phase' => GrantPhase::class,
            'number' => 'integer',
            'opened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<User, $this> */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }
}
