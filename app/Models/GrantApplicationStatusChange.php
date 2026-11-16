<?php

namespace App\Models;

use App\Enums\GrantApplicationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un passaggio di stato della pratica.
 *
 * Non è un log tecnico: è la risposta a «da quanto è ferma e chi l'ha mossa
 * l'ultima volta», che è ciò che serve per accorgersi di una pratica
 * dimenticata. Per questo ha un utente e una nota, non solo un timestamp.
 *
 * La tabella si chiama `grant_application_status_history` (singolare
 * "history"): il nome della classe non la deduce, quindi è dichiarata.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property GrantApplicationStatus|null $from_status
 * @property GrantApplicationStatus $to_status
 * @property int|null $user_id
 * @property string|null $note
 * @property Carbon $changed_at
 * @property-read User|null $user
 */
class GrantApplicationStatusChange extends Model
{
    use HasFactory;

    protected $table = 'grant_application_status_history';

    protected $fillable = [
        'grant_application_id',
        'from_status',
        'to_status',
        'user_id',
        'note',
        'changed_at',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => GrantApplicationStatus::class,
            'to_status' => GrantApplicationStatus::class,
            'changed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
