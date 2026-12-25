<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Com'era una bozza prima di una modifica.
 *
 * @phpstan-import-type Section from GrantDraft
 *
 * @property int $id
 * @property int $grant_draft_id
 * @property int|null $user_id
 * @property int $number
 * @property string $reason
 * @property list<Section> $sections
 * @property Carbon|null $created_at
 * @property-read User|null $user
 */
class GrantDraftVersion extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'grant_draft_id', 'user_id', 'number', 'reason', 'sections'];

    protected function casts(): array
    {
        return ['sections' => 'array', 'number' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
