<?php

namespace App\Models;

use App\Enums\OpportunityStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * L'abbinamento fra un'azienda e un bando.
 *
 * `reasons` non è decorazione: il punteggio da solo non convince nessuno, e
 * all'operatore serve sapere perché, per poterlo spiegare al cliente. Un
 * numero senza spiegazione si ignora.
 *
 * `client_message` è scritto dall'operatore, non generato: il punteggio del
 * matcher non è un testo da mostrare a un imprenditore.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int $grant_program_id
 * @property float $score
 * @property array<int, array<string, mixed>>|null $reasons
 * @property OpportunityStatus $status
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $sent_by
 * @property Carbon|null $sent_at
 * @property Carbon|null $client_decision_at
 * @property string|null $client_decision_note
 * @property string|null $discard_reason
 * @property string|null $client_message
 * @property int|null $grant_application_id
 */
class GrantOpportunity extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_program_id',
        'score',
        'reasons',
        'status',
        'approved_by',
        'approved_at',
        'sent_by',
        'sent_at',
        'client_decision_at',
        'client_decision_note',
        'discard_reason',
        'client_message',
        'grant_application_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'reasons' => 'array',
            'status' => OpportunityStatus::class,
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'client_decision_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsToMany<ClientNeed, $this> */
    public function needs(): BelongsToMany
    {
        return $this->belongsToMany(
            ClientNeed::class,
            'grant_opportunity_needs',
            'grant_opportunity_id',
            'client_need_id'
        )->withTimestamps();
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * Motivazioni leggibili dell'abbinamento.
     *
     * @return array<int, string>
     */
    public function reasonLines(): array
    {
        $lines = [];

        foreach ($this->reasons ?? [] as $reason) {
            if (is_string($reason)) {
                $lines[] = $reason;

                continue;
            }

            if (is_array($reason) && isset($reason['text'])) {
                $lines[] = (string) $reason['text'];
            }
        }

        return $lines;
    }

    /**
     * Opportunità visibili al cliente.
     *
     * `approvata_staff` resta fuori: è approvata internamente ma non ancora
     * comunicata, e mostrarla sarebbe un invio automatico mascherato.
     *
     * @param  Builder<GrantOpportunity>  $query
     */
    #[Scope]
    protected function visibleToClient(Builder $query): void
    {
        $query->whereIn('status', [
            OpportunityStatus::InviataCliente->value,
            OpportunityStatus::Accettata->value,
            OpportunityStatus::Rifiutata->value,
        ]);
    }

    /**
     * @param  Builder<GrantOpportunity>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isClientUser()) {
            $query->where('client_id', $user->client_id)->visibleToClient();

            return;
        }

        $visible = $user->visibleClientIds();

        if ($visible !== null) {
            $query->whereIn('client_id', $visible);
        }
    }

    /**
     * In attesa di una decisione dello studio.
     *
     * @param  Builder<GrantOpportunity>  $query
     */
    #[Scope]
    protected function awaitingStaff(Builder $query): void
    {
        $query->where('status', OpportunityStatus::PropostaSistema->value);
    }
}
