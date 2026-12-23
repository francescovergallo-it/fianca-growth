<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un «Blocco» del bando superato su una pratica: da chi, quando e perché.
 *
 * Non si cancella: si revoca, e la riga resta.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property int|null $grant_rule_id
 * @property string $rule_fingerprint
 * @property string $violation
 * @property string $reason
 * @property int|null $user_id
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property Carbon|null $created_at
 * @property-read User|null $user
 */
class GrantRuleOverride extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'grant_application_id', 'grant_rule_id', 'rule_fingerprint',
        'violation', 'reason', 'user_id', 'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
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
