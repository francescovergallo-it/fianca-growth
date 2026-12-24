<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un campo del bando letto dai documenti: che cosa si è trovato, dove, e che
 * cosa ha deciso una persona. Il valore che vale sta sul bando, non qui.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $field
 * @property string $status
 * @property array<int, array<string, mixed>>|null $candidates
 * @property array<int, array<string, mixed>>|null $new_candidates
 * @property string|null $issue
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property-read User|null $reviewer
 */
class GrantProgramField extends Model
{
    use BelongsToTenant;

    public const PROPOSED = 'proposto';

    public const CONFIRMED = 'confermato';

    public const CORRECTED = 'corretto';

    public const NOT_FOUND = 'non_trovato';

    public const LABELS = [
        self::PROPOSED => 'Proposto',
        self::CONFIRMED => 'Confermato',
        self::CORRECTED => 'Corretto',
        self::NOT_FOUND => 'Non trovato',
    ];

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'field', 'status', 'candidates', 'new_candidates', 'issue', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['candidates' => 'array', 'new_candidates' => 'array', 'reviewed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Deciso da una persona: una lettura nuova non lo tocca. */
    public function isDecided(): bool
    {
        return in_array($this->status, [self::CONFIRMED, self::CORRECTED], true);
    }
}
