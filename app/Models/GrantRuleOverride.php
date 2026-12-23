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
 * @property float|null $accepted_gap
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

    /**
     * Sotto questa differenza lo sforamento è lo stesso: è la precisione con
     * cui le pagine mostrano i numeri (un decimale per le quote, euro interi).
     */
    private const SHARE_TOLERANCE = 0.05;

    private const AMOUNT_TOLERANCE = 1.0;

    protected $fillable = [
        'tenant_id', 'grant_application_id', 'grant_rule_id', 'rule_fingerprint',
        'accepted_gap', 'violation', 'reason', 'user_id', 'revoked_at', 'revoked_by',
    ];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'accepted_gap' => 'float'];
    }

    /**
     * Il superamento copre ancora la situazione di oggi?
     *
     * Vale per la regola com'era e per lo sforamento accettato: se il bando
     * cambia i numeri o lo sforamento cresce, il blocco torna. Se una delle due
     * misure manca non si possono confrontare, e nel dubbio il blocco torna.
     */
    public function covers(GrantRule $rule, ?float $gap): bool
    {
        if ($this->rule_fingerprint !== $rule->fingerprint()) {
            return false;
        }

        if ($gap === null || $this->accepted_gap === null) {
            return $gap === $this->accepted_gap;
        }

        $tolerance = $rule->param('percent') !== null ? self::SHARE_TOLERANCE : self::AMOUNT_TOLERANCE;

        return $gap <= $this->accepted_gap + $tolerance;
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
