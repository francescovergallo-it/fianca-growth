<?php

namespace App\Models;

use App\Enums\TechnicalRequirementStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Un titolo abilitativo su una pratica.
 *
 * `origin` dice da dove viene: dichiarato in domanda, suggerito dalla
 * tassonomia, o aggiunto a mano. Serve a sapere se qualcuno l'ha **deciso** o
 * se l'ha proposto il sistema — un requisito suggerito e mai confermato non è
 * un requisito, e l'origine lo ricorda.
 *
 * `start_decision` registra la decisione sull'avvio dell'attività in attesa del
 * titolo. Non c'è **nessuna logica** dietro: la riunione non ha definito una
 * regola comune, e inventarla autorizzerebbe un avvio che nessuno ha
 * autorizzato.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property int $technical_requirement_type_id
 * @property TechnicalRequirementStatus $status
 * @property string $origin
 * @property Carbon|null $expected_date
 * @property Carbon|null $actual_date
 * @property string|null $protocol_reference
 * @property int|null $protocol_document_id
 * @property string|null $not_needed_reason
 * @property string $start_decision
 */
class GrantApplicationTechnicalRequirement extends Model
{
    use BelongsToTenant;

    public const ORIGIN_APPLICATION = 'domanda';

    public const ORIGIN_TAXONOMY = 'tassonomia';

    public const ORIGIN_MANUAL = 'manuale';

    public const START_WAIT = 'attendere';

    public const START_PROCEED = 'procedere_in_deroga';

    public const START_UNDECIDED = 'da_decidere';

    /** @var array<string, string> */
    public const START_DECISIONS = [
        self::START_WAIT => 'Attendere il titolo',
        self::START_PROCEED => 'Procedere in deroga',
        self::START_UNDECIDED => 'Da decidere',
    ];

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'technical_requirement_type_id',
        'status',
        'origin',
        'expected_date',
        'actual_date',
        'protocol_reference',
        'protocol_document_id',
        'obtained_document_id',
        'not_needed_reason',
        'start_decision',
        'start_decision_note',
        'start_decided_by',
        'start_decided_at',
        'notes',
        'created_by',
    ];

    /**
     * I valori predefiniti anche in memoria.
     *
     * Il default del database non si vede sull'oggetto appena creato, e il
     * codice che legge lo stato subito dopo `create()` troverebbe null.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'suggerito',
        'start_decision' => self::START_UNDECIDED,
        'origin' => self::ORIGIN_MANUAL,
    ];

    protected function casts(): array
    {
        return [
            'status' => TechnicalRequirementStatus::class,
            'expected_date' => 'date',
            'actual_date' => 'date',
            'start_decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<TechnicalRequirementType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(TechnicalRequirementType::class, 'technical_requirement_type_id');
    }

    /** @return BelongsToMany<InvestmentPlanItem, $this> */
    public function planItems(): BelongsToMany
    {
        return $this->belongsToMany(
            InvestmentPlanItem::class,
            'technical_requirement_items',
            'grant_application_technical_requirement_id',
            'investment_plan_item_id'
        );
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function protocolDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'protocol_document_id');
    }

    #[Scope]
    protected function confirmed(Builder $query): void
    {
        $query->where('status', '!=', TechnicalRequirementStatus::Suggerito->value);
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereIn('status', [
            TechnicalRequirementStatus::NonAvviato->value,
            TechnicalRequirementStatus::InPreparazione->value,
            TechnicalRequirementStatus::Presentato->value,
        ]);
    }

    public function isSuggestion(): bool
    {
        return $this->status === TechnicalRequirementStatus::Suggerito;
    }

    /**
     * Il titolo è presentato ma senza protocollo registrato?
     *
     * «Presentato» è lo stato che permette di proseguire in attesa, e la
     * protocollazione è la prova che la presentazione è avvenuta: senza,
     * «presentato» è un'affermazione senza documento, e il dossier
     * proseguirebbe su una parola.
     */
    public function presentedWithoutProtocol(): bool
    {
        return $this->status === TechnicalRequirementStatus::Presentato
            && blank($this->protocol_reference)
            && $this->protocol_document_id === null;
    }

    /**
     * Il titolo è in attesa e la scadenza della pratica si avvicina?
     */
    public function pendingNearDeadline(?Carbon $scadenzaPratica, int $giorni = 60): bool
    {
        if ($scadenzaPratica === null || ! $this->status->isPending()) {
            return false;
        }

        return Carbon::today()->diffInDays($scadenzaPratica, false) <= $giorni;
    }

    public function startDecisionLabel(): string
    {
        return self::START_DECISIONS[$this->start_decision] ?? $this->start_decision;
    }

    /**
     * Il tenant si deriva dalla pratica.
     */
    protected static function booted(): void
    {
        static::creating(function (self $riga): void {
            if (blank($riga->tenant_id) && filled($riga->grant_application_id)) {
                $tenant = GrantApplication::withoutTenancy()
                    ->whereKey($riga->grant_application_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $riga->tenant_id = (string) $tenant;
                }
            }
        });
    }
}
