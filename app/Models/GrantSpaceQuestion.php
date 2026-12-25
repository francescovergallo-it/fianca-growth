<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una domanda sui documenti di un bando, con la risposta e le sue fonti.
 *
 * La vede tutto lo studio: una risposta già pagata serve anche ai colleghi.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property int|null $user_id
 * @property int|null $follows_id
 * @property int|null $ai_interaction_id
 * @property string $scope
 * @property string $question
 * @property string $status
 * @property string|null $answer
 * @property bool|null $found
 * @property array<int, array{number: int, kind: string, document_id: int, document: string, page: int, passage: string, verified: bool}>|null $citations
 * @property array{pages: int, total: int, left: array<int, string>, blank?: array<int, string>}|null $consulted
 * @property float $estimated_cost
 * @property float|null $cost
 * @property string|null $error
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GrantProgram|null $program
 * @property-read User|null $user
 * @property-read GrantSpaceQuestion|null $follows
 */
class GrantSpaceQuestion extends Model
{
    use BelongsToTenant;

    public const QUEUED = 'in_coda';

    public const READY = 'pronta';

    public const FAILED = 'errore';

    /** Le pagine più vicine alla domanda. */
    public const QUICK = 'mirata';

    /** Tutto quello che entra in una richiesta. */
    public const FULL = 'completa';

    /** Dopo questi minuti il lavoro è perso, e si può richiedere. */
    public const STALE_MINUTES = 10;

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'user_id', 'follows_id', 'ai_interaction_id', 'scope', 'question', 'status', 'answer', 'found',
        'citations', 'consulted', 'estimated_cost', 'cost', 'error', 'answered_at',
    ];

    protected function casts(): array
    {
        return [
            'found' => 'boolean',
            'citations' => 'array',
            'consulted' => 'array',
            'estimated_cost' => 'float',
            'cost' => 'float',
            'answered_at' => 'datetime',
        ];
    }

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

    /** @return BelongsTo<GrantSpaceQuestion, $this> */
    public function follows(): BelongsTo
    {
        return $this->belongsTo(self::class, 'follows_id');
    }

    /** La risposta dice che non c'è altro: le fonti ritrovate non lo provano. */
    public function claimsComplete(): bool
    {
        return preg_match('/(*UCP)\b(?:non\s+(?:ci\s+sono|esistono|sono\s+previst[ei]|prevede|ho\s+trovato|risultano)\s+altr[eiao]|nessun[\'’ao]?\s*altr[ao]|(?:è|sono)\s+(?:l[\'’]|gli\s+|le\s+)?unic[aoih]+|(?:prevede|ammette|consente)\s+(?:solo|soltanto|unicamente|esclusivamente))\b/iu', (string) $this->answer) === 1;
    }

    public function isRunning(): bool
    {
        return $this->status === self::QUEUED && $this->created_at?->greaterThan(Carbon::now()->subMinutes(self::STALE_MINUTES)) === true;
    }
}
