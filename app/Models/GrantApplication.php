<?php

namespace App\Models;

use App\Enums\GrantApplicationStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\SyncsDriveCopies;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pratica di finanza agevolata.
 *
 * Un cliente può averne più di una aperta insieme: è questa la ragione per cui
 * la pratica è un'entità a sé e non una colonna sulla commessa.
 *
 * `internal_notes` non esce MAI verso il cliente: nessun payload dell'Area
 * Cliente include quel campo.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int $grant_program_id
 * @property int|null $project_id
 * @property string|null $code
 * @property string|null $cup
 * @property string|null $cig
 * @property bool|null $requires_cup_in_invoice
 * @property bool|null $requires_cup_in_payment_reason
 * @property bool|null $requires_cig
 * @property string|null $protocol_number
 * @property int|null $owner_user_id
 * @property Carbon|null $requested_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $granted_at
 * @property Carbon|null $import_started_at
 * @property array<int|string, array<string, mixed>>|null $import_facts
 * @property Carbon|null $import_completed_at
 * @property int|null $import_completed_by
 * @property Carbon|null $investment_start_date
 * @property Carbon|null $investment_end_date
 * @property Carbon|null $interim_report_due_date
 * @property Carbon|null $final_reporting_due_date
 * @property float|null $planned_investment_amount
 * @property float|null $admitted_investment_amount
 * @property float|null $requested_aid_amount
 * @property float|null $granted_aid_amount
 * @property float|null $disbursed_aid_amount
 * @property GrantApplicationStatus $status
 * @property string|null $internal_notes
 * @property int|null $migrated_from_project_id
 * @property-read Client|null $client
 * @property-read GrantProgram|null $program
 * @property-read Project|null $project
 * @property-read User|null $owner
 * @property-read Collection<int, GrantApplicationStatusChange> $statusHistory
 * @property-read Collection<int, GrantApplicationDocument> $documents
 * @property-read Collection<int, GrantApplicationCumulation> $cumulations
 * @property-read Collection<int, Expense> $expenses
 * @property-read Collection<int, GrantReport> $grantReports
 * @property-read Collection<int, InvestmentPlanVersion> $planVersions
 * @property-read InvestmentPlanVersion|null $currentPlanVersion
 */
class GrantApplication extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use SoftDeletes;
    use SyncsDriveCopies;

    /**
     * Il default della colonna, visibile anche subito dopo `create()`.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'richiesta',
    ];

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_program_id',
        'project_id',
        'code',
        'cup',
        'cig',
        // Dove i codici vanno riportati: null è «nessuno l'ha indicato».
        'requires_cup_in_invoice',
        'requires_cup_in_payment_reason',
        'requires_cig',
        'protocol_number',
        'owner_user_id',
        'requested_at',
        'submitted_at',
        'granted_at',
        'investment_start_date',
        'investment_end_date',
        'interim_report_due_date',
        'final_reporting_due_date',

        // Una pratica già gestita: inizio dell'import, dati letti da confermare, chiusura.
        'import_started_at',
        'import_facts',
        'import_completed_at',
        'import_completed_by',
        'planned_investment_amount',
        'admitted_investment_amount',
        'requested_aid_amount',
        'granted_aid_amount',
        'disbursed_aid_amount',
        'status',
        'internal_notes',
        'grant_document_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => GrantApplicationStatus::class,
            'requires_cup_in_invoice' => 'boolean',
            'requires_cup_in_payment_reason' => 'boolean',
            'requires_cig' => 'boolean',
            'requested_at' => 'date',
            'submitted_at' => 'date',
            'granted_at' => 'date',
            'investment_start_date' => 'date',
            'investment_end_date' => 'date',
            'interim_report_due_date' => 'date',
            'final_reporting_due_date' => 'date',
            'import_started_at' => 'datetime',
            'import_facts' => 'array',
            'import_completed_at' => 'datetime',
            'planned_investment_amount' => 'float',
            'admitted_investment_amount' => 'float',
            'requested_aid_amount' => 'float',
            'granted_aid_amount' => 'float',
            'disbursed_aid_amount' => 'float',
        ];
    }

    /** Portata in Growth a domanda già presentata, e ancora da completare. */
    public function isBeingImported(): bool
    {
        return $this->import_started_at !== null && $this->import_completed_at === null;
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

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return HasMany<GrantApplicationStatusChange, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(GrantApplicationStatusChange::class)
            ->orderByDesc('changed_at')
            ->orderByDesc('id');
    }

    /**
     * Le attivita' dell'istruttoria.
     *
     * Il nome al plurale conta: la rotta usa `{workItem}` e `scopeBindings()`
     * cerca sul genitore `workItems()`. Senza, l'attivita' di un'altra pratica
     * darebbe 500 invece di 404 - cioe' sarebbe raggiungibile.
     *
     * @return HasMany<WorkItem, $this>
     */
    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class)->orderBy('sort_order');
    }

    /** @return HasMany<GrantApplicationDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(GrantApplicationDocument::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * I documenti che il cliente può vedere: solo quelli delle fasi aperte.
     *
     * @return HasMany<GrantApplicationDocument, $this>
     */
    public function openDocuments(): HasMany
    {
        return $this->documents()->inOpenPhases();
    }

    /**
     * Chi ha cambiato i documenti richiesti, e quando. Solo per lo studio.
     *
     * @return HasMany<GrantDocumentChange, $this>
     */
    public function documentChanges(): HasMany
    {
        return $this->hasMany(GrantDocumentChange::class)->orderByDesc('id');
    }

    /**
     * Il provvedimento di concessione.
     *
     * @return BelongsTo<ClientDocument, $this>
     */
    public function grantDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'grant_document_id');
    }

    /** @return HasMany<GrantApplicationPhase, $this> */
    public function phases(): HasMany
    {
        return $this->hasMany(GrantApplicationPhase::class);
    }

    /** @return HasMany<GrantApplicationCumulation, $this> */
    public function cumulations(): HasMany
    {
        return $this->hasMany(GrantApplicationCumulation::class);
    }

    /**
     * SAL e rendicontazioni finali.
     *
     * Il nome NON e arbitrario: scopeBindings() sulle rotte
     * /pratiche/{grantApplication}/rendicontazioni/{grantReport} cerca una
     * relazione chiamata grantReports. Rinominarla fa rispondere 500.
     *
     * @return HasMany<GrantReport, $this>
     */
    public function grantReports(): HasMany
    {
        return $this->hasMany(GrantReport::class)
            ->orderByDesc('reference_date')
            ->orderByDesc('id');
    }

    /**
     * Il registro di comunicazioni e PEC.
     *
     * @return HasMany<GrantCommunication, $this>
     */
    public function communications(): HasMany
    {
        return $this->hasMany(GrantCommunication::class)->orderByDesc('communicated_at')->orderByDesc('id');
    }

    /**
     * I blocchi del bando superati su questa pratica, anche quelli revocati.
     *
     * @return HasMany<GrantRuleOverride, $this>
     */
    public function ruleOverrides(): HasMany
    {
        return $this->hasMany(GrantRuleOverride::class)->orderByDesc('id');
    }

    /**
     * Spese della pratica, dalla fattura piu' recente.
     *
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class)
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');
    }

    /**
     * Gli acquisti della pratica: l'unità del dossier di spesa.
     *
     * Serve anche a `scopeBindings()`: un `{procurement}` nell'URL deve
     * appartenere alla pratica indicata, altrimenti si aprirebbe il dossier di
     * un'altra pratica cambiando un numero.
     *
     * @return HasMany<Procurement, $this>
     */
    public function procurements(): HasMany
    {
        return $this->hasMany(Procurement::class)->orderBy('id');
    }

    /**
     * @return HasMany<IntegrationRequest, $this>
     */
    public function integrationRequests(): HasMany
    {
        return $this->hasMany(IntegrationRequest::class);
    }

    /**
     * @return HasMany<GrantApplicationTechnicalRequirement, $this>
     */
    public function technicalRequirements(): HasMany
    {
        return $this->hasMany(GrantApplicationTechnicalRequirement::class);
    }

    /**
     * Versioni del piano investimenti, dalla piu' recente.
     *
     * @return HasMany<InvestmentPlanVersion, $this>
     */
    public function planVersions(): HasMany
    {
        return $this->hasMany(InvestmentPlanVersion::class)
            ->orderByDesc('version_number');
    }

    /**
     * La versione vigente del piano: quella su cui la bussola misura
     * l'avanzamento. Le bozze non contano finche' nessuno le conferma.
     *
     * @return HasOne<InvestmentPlanVersion, $this>
     */
    public function currentPlanVersion(): HasOne
    {
        return $this->hasOne(InvestmentPlanVersion::class)
            ->where('is_current', true)
            ->where('is_draft', false);
    }

    /**
     * Da quanti giorni la pratica è nello stato attuale.
     *
     * Serve al motore di avvisi: una pratica ferma da troppo tempo nello
     * stesso stato è una pratica dimenticata, non una pratica lenta.
     */
    public function daysInCurrentStatus(): int
    {
        $lastChange = $this->statusHistory()->value('changed_at')
            ?? $this->updated_at
            ?? $this->created_at;

        if ($lastChange === null) {
            return 0;
        }

        return (int) Carbon::parse($lastChange)->startOfDay()->diffInDays(Carbon::today());
    }

    /**
     * Importo su cui si misura l'avanzamento.
     *
     * L'ammesso vince sul previsto: dal momento in cui l'ente ha deciso, è
     * quello il piano da rispettare, e confrontare le spese con il previsto
     * darebbe percentuali che non significano nulla.
     */
    public function referenceInvestmentAmount(): ?float
    {
        return $this->admitted_investment_amount ?? $this->planned_investment_amount;
    }

    /**
     * Pratiche visibili a un utente.
     *
     * Delega a Client::visibleTo-style: un operatore vede le pratiche delle
     * aziende che gli sono assegnate, un cliente solo le proprie.
     *
     * @param  Builder<GrantApplication>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            // Nessun utente: nessuna pratica. Mai una query senza filtro.
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isClientUser()) {
            $query->where('client_id', $user->client_id);

            return;
        }

        $visible = $user->visibleClientIds();

        // null = nessun limite (admin).
        if ($visible !== null) {
            $query->whereIn('client_id', $visible);
        }
    }

    /**
     * @param  Builder<GrantApplication>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn(
            'status',
            array_map(
                fn (GrantApplicationStatus $status): string => $status->value,
                GrantApplicationStatus::open()
            )
        );
    }
}
