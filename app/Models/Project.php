<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int|null $parent_project_id
 * @property int|null $grant_reference_id
 * @property string $name
 * @property string|null $cig_code
 * @property string|null $description
 * @property string|null $process_coding_convention
 * @property string|null $total_investment_amount
 * @property string|null $intervention_amount
 * @property Carbon|null $final_reporting_due_date
 * @property string $current_phase
 * @property string $status
 * @property Carbon|null $start_date
 * @property Carbon|null $expected_end_date
 * @property Carbon|null $actual_end_date
 * @property string|null $google_drive_folder_id
 * @property string|null $last_visura_drive_file_id
 * @property Carbon|null $last_visura_synced_at
 * @property string $visura_sync_status
 * @property string $grant_practice_analysis_status
 * @property string|null $grant_practice_analysis_error
 * @property Carbon|null $grant_practice_analysis_completed_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * Client usa SoftDeletes: la relazione restituisce null quando l'azienda è
 * stata eliminata, quindi va sempre trattata come nullable.
 * @property-read Client|null $client
 * @property-read Project|null $parentProject
 * @property-read GrantProgram|null $grantProgram
 * @property-read GrantProgram|null $grantReference
 * @property-read User|null $creator
 * @property-read User|null $updater
 */
class Project extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'parent_project_id',
        'grant_reference_id',
        'name',
        'cig_code',
        'description',
        'process_coding_convention',
        'total_investment_amount',
        'intervention_amount',
        'final_reporting_due_date',
        'current_phase',
        'status',
        'start_date',
        'expected_end_date',
        'actual_end_date',
        'google_drive_folder_id',
        'last_visura_drive_file_id',
        'last_visura_synced_at',
        'visura_sync_status',
        'grant_practice_analysis_status',
        'grant_practice_analysis_error',
        'grant_practice_analysis_completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'expected_end_date' => 'date',
            'actual_end_date' => 'date',
            'total_investment_amount' => 'decimal:2',
            'intervention_amount' => 'decimal:2',
            'final_reporting_due_date' => 'date',
            'last_visura_synced_at' => 'datetime',
            'grant_practice_analysis_completed_at' => 'datetime',
        ];
    }

    /**
     * Limita la query ai progetti visibili all'utente.
     *
     * admin        -> tutti
     * editor/viewer-> solo i clienti in client_user_assignments
     * client       -> solo la propria azienda
     * senza ruolo  -> nessuno
     *
     * È l'unico punto da cui passano liste, dashboard, export e select:
     * va usato sempre, anche quando sembra ridondante.
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $clientIds = $user->visibleClientIds();

        // null = nessun limite (admin)
        if ($clientIds === null) {
            return;
        }

        $query->whereIn($query->getModel()->getTable().'.client_id', $clientIds);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function parentProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'parent_project_id');
    }

    /**
     * Bando collegato alla commessa.
     *
     * Il nome della relazione e della colonna restano `grantReference` /
     * `grant_reference_id` finché la fase 3 non è validata in esercizio: il
     * collegamento verrà sostituito dalle pratiche e la colonna rimossa in
     * una migrazione separata.
     *
     * @return BelongsTo<GrantProgram, $this>
     */
    public function grantProgram(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_reference_id');
    }

    /**
     * Alias storico di grantProgram(): resta perché viste e controller
     * esistenti lo usano.
     *
     * @return BelongsTo<GrantProgram, $this>
     */
    public function grantReference(): BelongsTo
    {
        return $this->grantProgram();
    }

    /** @return HasMany<Project, $this> */
    public function childProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'parent_project_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<SurveyResponse, $this> */
    public function surveyResponses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    /** @return HasMany<TechCensus, $this> */
    public function techCensusEntries(): HasMany
    {
        return $this->hasMany(TechCensus::class);
    }

    /** @return HasMany<DigitalChannel, $this> */
    public function digitalChannels(): HasMany
    {
        return $this->hasMany(DigitalChannel::class);
    }

    /** @return HasMany<ProcessMap, $this> */
    public function processes(): HasMany
    {
        return $this->hasMany(ProcessMap::class);
    }

    /** @return HasMany<Intervention, $this> */
    public function interventions(): HasMany
    {
        return $this->hasMany(Intervention::class);
    }

    /** @return HasMany<InterventionReport, $this> */
    public function interventionReports(): HasMany
    {
        return $this->hasMany(InterventionReport::class);
    }

    /** @return HasMany<ComplianceStatus, $this> */
    public function complianceStatuses(): HasMany
    {
        return $this->hasMany(ComplianceStatus::class);
    }

    /** @return HasMany<ProjectPhase, $this> */
    public function phases(): HasMany
    {
        return $this->hasMany(ProjectPhase::class);
    }

    /** @return HasMany<ActionPlan, $this> */
    public function actionPlans(): HasMany
    {
        return $this->hasMany(ActionPlan::class);
    }

    /** @return HasMany<TimeEntry, $this> */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    /** @return HasMany<AiInteraction, $this> */
    public function aiInteractions(): HasMany
    {
        return $this->hasMany(AiInteraction::class);
    }

    /** @return HasMany<ProjectEmailLog, $this> */
    public function emailLogs(): HasMany
    {
        return $this->hasMany(ProjectEmailLog::class);
    }

    /** @return HasMany<ProjectGrantChecklist, $this> */
    public function grantChecklists(): HasMany
    {
        return $this->hasMany(ProjectGrantChecklist::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Relazioni per lo scoping del route model binding
    |--------------------------------------------------------------------------
    |
    | Con ->scopeBindings() Laravel risolve il modello figlio attraverso la
    | relazione il cui nome deriva dal parametro di rotta (Str::plural). Queste
    | tre relazioni esistono perché i parametri {checklist}, {techCensus} e
    | {operator} non corrispondono ai nomi delle relazioni principali.
    | Effetto: un ID appartenente a un'altra commessa dà 404 prima di entrare
    | nel controller, senza dipendere dai controlli scritti a mano.
    |
    */

    /** Alias di grantChecklists() per il parametro di rotta {checklist}. */
    /** @return HasMany<ProjectGrantChecklist, $this> */
    public function checklists(): HasMany
    {
        return $this->grantChecklists();
    }

    /** Alias di techCensusEntries() per il parametro di rotta {techCensus}. */
    /** @return HasMany<TechCensus, $this> */
    public function techCensuses(): HasMany
    {
        return $this->techCensusEntries();
    }

    /**
     * Operatori del cliente a cui appartiene la commessa, per il parametro
     * di rotta {operator}. Gli operatori sono anagrafica del cliente, non
     * del progetto: il collegamento passa da projects.client_id.
     */
    /** @return HasMany<ClientOperator, $this> */
    public function operators(): HasMany
    {
        return $this->hasMany(ClientOperator::class, 'client_id', 'client_id');
    }

    public function contractUploads(): HasMany
    {
        return $this->hasMany(ProjectContractUpload::class);
    }

    /** @return HasMany<ProjectOrgChart, $this> */
    public function orgCharts(): HasMany
    {
        return $this->hasMany(ProjectOrgChart::class);
    }
}
