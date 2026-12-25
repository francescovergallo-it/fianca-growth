<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un passo nella storia della validazione di un bando. Si aggiunge, non si corregge.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $event
 * @property int|null $user_id
 * @property string|null $user_name
 * @property string|null $note
 * @property array<string, array{group: string, label: string, value: string|null}>|null $snapshot
 * @property array<int, array{key: string, label: string, before: string|null, after: string|null}>|null $changes
 * @property Carbon|null $created_at
 */
class GrantProgramValidation extends Model
{
    use BelongsToTenant;

    public const VALIDATED = 'validated';

    public const CHANGED = 'changed';

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'event', 'user_id', 'user_name', 'note', 'snapshot', 'changes',
    ];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'changes' => 'array'];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }
}
