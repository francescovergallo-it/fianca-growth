<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un cambio di stato o di date di un bando: valore, fonte, quando, chi.
 *
 * I valori sono scritti come si leggono in pagina: lo storico deve restare
 * leggibile anche se domani cambiano i codici.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string|null $source
 * @property string|null $note
 * @property int|null $user_id
 * @property Carbon|null $created_at
 * @property-read User|null $user
 */
class GrantProgramChange extends Model
{
    use BelongsToTenant;

    public const FIELDS = [
        'status' => 'Stato',
        'opens' => 'Apertura',
        'deadline' => 'Scadenza',

        // Quello che dice una fonte, non quello che vale sul bando.
        'read_status' => 'Stato letto sulla fonte',
        'read_deadline' => 'Scadenza letta sulla fonte',
    ];

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'field', 'old_value', 'new_value', 'source', 'note', 'user_id',
    ];

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
