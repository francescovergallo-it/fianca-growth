<?php

namespace App\Models;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\SpendingConstraint;
use App\Enums\ValidationState;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Bando o misura di finanza agevolata.
 *
 * Era `GrantReference` e la tabella era `grant_references`: stessa entità,
 * nome sbagliato. Qui dentro non c'è nessuna regola normativa scritta nel
 * codice — percentuali, capitoli, intensità e scadenze sono righe nelle
 * tabelle collegate.
 *
 * @property int $id
 * @property string $name
 * @property string $tenant_id
 * @property string|null $slug
 * @property string|null $code
 * @property string|null $edition
 * @property int|null $radar_item_id
 * @property string|null $funding_entity
 * @property string|null $measure
 * @property string|null $territory
 * @property string|null $description
 * @property string|null $official_url
 * @property AidScheme $aid_scheme
 * @property string|null $de_minimis_sector
 * @property array<int, string>|null $aid_forms
 * @property string|null $cumulation_notes
 * @property int|null $retention_months
 * @property string $partial_payment_reporting
 * @property SpendingConstraint $spending_constraint
 * @property string|null $spending_constraint_note
 * @property bool|null $requires_cup_in_payment_reason non si legge più: CUP e CIG si decidono sulla pratica
 * @property bool|null $requires_invoice_in_payment_reason
 * @property int|null $integration_response_days
 * @property bool|null $requires_supplier_release
 * @property bool|null $requires_sworn_appraisal_related
 * @property string|null $incentive_reference_event
 * @property Carbon|null $incentive_reference_date
 * @property string|null $supplier_release_template
 * @property string|null $supplier_release_url
 * @property string|null $supplier_release_file_path
 * @property string|null $supplier_release_file_name
 * @property float|null $max_aid_amount
 * @property float|null $min_aid_amount
 * @property float|null $expected_aid_amount
 * @property string|null $cumulation_source
 * @property bool|null $requires_cup_in_invoice non si legge più, vedi sopra
 * @property string|null $sworn_appraisal
 * @property string|null $sworn_appraisal_condition
 * @property array<string, array{source?: string|null, note?: string|null}>|null $reporting_sources
 * @property Carbon|null $window_opens_at
 * @property Carbon|null $window_closes_at
 * @property GrantDeadlineType|null $deadline_type
 * @property string|null $window_closes_time
 * @property GrantProgramStatus $status
 * @property bool $status_locked
 * @property string|null $window_source
 * @property string|null $window_note
 * @property array<int, string>|null $eligible_company_sizes
 * @property array<int, string>|null $ownership_requirements
 * @property array<int, string>|null $ateco_included
 * @property array<int, string>|null $ateco_excluded
 * @property array<int, string>|null $need_categories
 * @property array<int, string>|null $tags
 * @property string|null $territory_level
 * @property string|null $selection_mode
 * @property string|null $beneficiaries
 * @property float|null $total_budget
 * @property float|null $min_investment_amount
 * @property float|null $max_investment_amount
 * @property string|null $amount_notes
 * @property string|null $excluded_expenses
 * @property string|null $reporting_rules
 * @property bool|null $requires_cig non si legge più, vedi sopra
 * @property string|null $notes
 *                              Puo' essere null quando il modello e' stato caricato con un sottoinsieme
 *                              di colonne: il codice che la legge deve trattarla come assente, non come
 *                              validata.
 * @property ValidationState|null $validation_state
 * @property int|null $validated_by
 * @property Carbon|null $validated_at
 * @property string|null $google_drive_folder_id
 * @property string|null $awarded_practice_drive_file_id
 * @property string|null $closed_practice_drive_file_id
 * @property bool $is_active
 * @property bool $has_interim_reports
 * @property array<int, string>|null $phases_without_documents
 * @property-read Collection<int, GrantExpenseCategory> $expenseCategories
 * @property-read Collection<int, GrantAidIntensity> $aidIntensities
 * @property-read Collection<int, GrantRule> $rules
 * @property-read RadarItem|null $radarItem
 * @property bool $sources_conflict
 * @property int|null $previous_edition_id
 * @property-read Collection<int, GrantProgramChange> $windowChanges
 * @property-read GrantProgram|null $previousEdition
 * @property-read Collection<int, GrantDocumentRequirement> $documentRequirements
 */
class GrantProgram extends Model
{
    /** Gli eventi da cui può decorrere l'effetto incentivazione. */
    public const INCENTIVE_FROM_SUBMISSION = 'presentazione_domanda';

    public const INCENTIVE_FROM_GRANT = 'concessione';

    public const INCENTIVE_FROM_FIXED_DATE = 'data_fissa';

    public const APPRAISAL_REQUIRED = 'required';

    public const APPRAISAL_NOT_REQUIRED = 'not_required';

    public const APPRAISAL_CONDITIONAL = 'conditional';

    /** Perizia giurata: vuoto = nessuno l'ha letto sull'Avviso. */
    public const APPRAISALS = [
        self::APPRAISAL_REQUIRED => 'Richiesta',
        self::APPRAISAL_NOT_REQUIRED => 'Non richiesta',
        self::APPRAISAL_CONDITIONAL => 'Solo in certi casi',
    ];

    /** Chi deve possedere l'azienda. Se sono richieste tutte e due, ne basta una. */
    public const OWNERSHIP = [
        'giovanile' => 'Solo imprese giovanili',
        'femminile' => 'Solo imprese femminili',
        'giovanile_premiale' => 'Premia le imprese giovanili',
        'femminile_premiale' => 'Premia le imprese femminili',
        'non_richiesto' => 'Nominate, ma senza requisito né premio',
    ];

    public const TERRITORY_LEVELS = [
        'europeo' => 'Europeo',
        'nazionale' => 'Nazionale',
        'regionale' => 'Regionale',
        'provinciale' => 'Provinciale',
        'comunale' => 'Comunale',
    ];

    /** Come l'ente sceglie le domande: vuoto = nessuno l'ha letto sull'Avviso. */
    public const SELECTION_MODES = [
        'sportello' => 'A sportello',
        'graduatoria' => 'A graduatoria',
        'click_day' => 'Click day',
    ];

    /** Le regole di rendicontazione che possono citare la fonte nel bando. */
    public const REPORTING_RULES = [
        'partial_payment' => 'Spese pagate in parte',
        'variations' => 'Variazioni',
        'spending_start' => 'Avvio delle spese',
        'invoice_in_payment' => 'Numero di fattura nella causale',
        'sworn_appraisal' => 'Perizia giurata',
        'supplier_release' => 'Liberatoria del fornitore',
    ];

    /** @var array<string, string> */
    public const INCENTIVE_EVENTS = [
        self::INCENTIVE_FROM_SUBMISSION => 'Presentazione della domanda',
        self::INCENTIVE_FROM_GRANT => "Concessione dell'agevolazione",
        self::INCENTIVE_FROM_FIXED_DATE => "Una data fissa indicata dall'Avviso",
    ];

    use BelongsToTenant, HasFactory;

    /** Gli stessi valori della tabella, che lo stato si legge anche prima di rileggere la riga. */
    protected $attributes = [
        'status' => 'open',
        'status_locked' => false,
        'sources_conflict' => false,
    ];

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'code',
        'edition',
        'radar_item_id',
        'funding_entity',
        'measure',
        'territory',
        'description',
        'official_url',
        'aid_scheme',
        'de_minimis_sector',
        'aid_forms',
        'cumulation_notes',
        'cumulation_source',
        'retention_months',

        /*
         * Quanta parte di una spesa pagata a meta' e' rendicontabile.
         *
         * Fra gli assegnabili perche' altrimenti l'aggiornamento si perde in
         * silenzio e il bando resta sul default `none`: si rendiconterebbe
         * zero su spese che il bando ammette pro quota, e nessuno capirebbe
         * perche'.
         */
        'partial_payment_reporting',

        /*
         * Quanto strettamente il bando lega la spesa al previsto.
         *
         * Decide se un acquisto diverso da quello in piano e' una variazione
         * da chiedere o un fatto normale: sbagliarlo nel verso permissivo fa
         * perdere la spesa in rendicontazione.
         */
        'spending_constraint',
        'spending_constraint_note',

        /*
         * Che cosa il bando pretende nella causale del bonifico.
         *
         * NULLABLE e non `false`: nullo significa «nessuno l'ha letto», e il
         * controllo lo dichiara non fatto. Un `false` predefinito direbbe «non
         * serve», che e' un'affermazione su una regola che non e' stata
         * verificata.
         */
        'requires_cup_in_payment_reason',
        'requires_invoice_in_payment_reason',

        /*
         * Il termine standard per rispondere a una richiesta d'integrazione.
         *
         * Nullable: si PROPONE quando c'e' e non si calcola. Un termine
         * calcolato sbagliato e' peggio di un termine assente, perche' fa
         * organizzare il lavoro su una data che l'ente non riconosce.
         */
        'integration_response_days',

        /*
         * La liberatoria del fornitore e' obbligatoria su questo bando?
         *
         * NULLABLE: nullo significa «nessuno l'ha letto nell'Avviso», e la
         * liberatoria resta consigliata senza bloccare. Un `true` predefinito
         * bloccherebbe acquisti che il bando considera a posto; un `false`
         * affermerebbe che non serve, su una regola non verificata.
         */
        'requires_supplier_release',

        // Perizia giurata per le forniture da collegate: nullo = si pretende.
        'requires_sworn_appraisal_related',

        // L'evento da cui decorre l'effetto incentivazione: nullo = presentazione.
        'incentive_reference_event',
        'incentive_reference_date',
        'supplier_release_template',
        'supplier_release_url',
        'supplier_release_file_path',
        'supplier_release_file_name',
        'max_aid_amount',
        'min_aid_amount',

        // Il contributo medio atteso è una stima dello studio, non un dato del bando.
        'expected_aid_amount',
        'requires_cup_in_invoice',
        'sworn_appraisal',
        'sworn_appraisal_condition',
        'reporting_sources',
        'territory_level',
        'selection_mode',
        'beneficiaries',
        'total_budget',
        'min_investment_amount',
        'max_investment_amount',
        'amount_notes',
        'excluded_expenses',
        'reporting_rules',
        'requires_cig',
        'window_opens_at',
        'window_closes_at',
        'deadline_type',
        'window_closes_time',
        'status',
        'status_locked',
        'window_source',
        'window_note',
        'eligible_company_sizes',
        'ownership_requirements',
        'ateco_included',
        'ateco_excluded',
        'need_categories',
        'tags',
        'notes',
        'validation_state',
        'validated_by',
        'validated_at',

        // «SAL» è facoltativa; `phases_without_documents` sono le fasi per cui
        // qualcuno ha dichiarato che non serve nessun documento.
        'has_interim_reports',
        'phases_without_documents',
        'google_drive_folder_id',
        'awarded_practice_drive_file_id',
        'closed_practice_drive_file_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'aid_scheme' => AidScheme::class,
            'sources_conflict' => 'boolean',
            'retention_months' => 'integer',
            'spending_constraint' => SpendingConstraint::class,
            'requires_cup_in_payment_reason' => 'boolean',
            'requires_invoice_in_payment_reason' => 'boolean',
            'integration_response_days' => 'integer',
            'requires_supplier_release' => 'boolean',
            'max_aid_amount' => 'float',
            'min_aid_amount' => 'float',
            'expected_aid_amount' => 'float',
            'total_budget' => 'float',
            'min_investment_amount' => 'float',
            'max_investment_amount' => 'float',
            'requires_cig' => 'boolean',
            'requires_cup_in_invoice' => 'boolean',
            'reporting_sources' => 'array',
            'requires_sworn_appraisal_related' => 'boolean',
            'incentive_reference_date' => 'date',
            'aid_forms' => 'array',
            'has_interim_reports' => 'boolean',
            'phases_without_documents' => 'array',
            'status' => GrantProgramStatus::class,
            'status_locked' => 'boolean',
            'deadline_type' => GrantDeadlineType::class,
            'eligible_company_sizes' => 'array',
            'ownership_requirements' => 'array',
            'ateco_included' => 'array',
            'ateco_excluded' => 'array',
            'need_categories' => 'array',
            'tags' => 'array',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
            'window_opens_at' => 'date',
            'window_closes_at' => 'date',
            'is_active' => 'boolean',
        ];
    }

    /**
     * In uso: ha almeno una pratica, anche cestinata.
     *
     * Da quel momento i codici dei capitoli non si cambiano più: spese, voci
     * di piano e modulistica già inviata li citano.
     */
    public function isInUse(): bool
    {
        return $this->exists
            && GrantApplication::query()->withTrashed()->where('grant_program_id', $this->id)->exists();
    }

    /** @return HasMany<GrantExpenseCategory, $this> */
    public function expenseCategories(): HasMany
    {
        return $this->hasMany(GrantExpenseCategory::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<GrantAidIntensity, $this> */
    public function aidIntensities(): HasMany
    {
        return $this->hasMany(GrantAidIntensity::class);
    }

    /** @return HasMany<GrantRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(GrantRule::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<GrantDocumentRequirement, $this> */
    public function documentRequirements(): HasMany
    {
        return $this->hasMany(GrantDocumentRequirement::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return HasMany<GrantProgramDocument, $this> */
    public function officialDocuments(): HasMany
    {
        return $this->hasMany(GrantProgramDocument::class)->orderByDesc('is_current')->orderBy('id');
    }

    /**
     * I documenti aggiunti dallo studio allo Spazio AI.
     *
     * @return HasMany<GrantSpaceFile, $this>
     */
    public function spaceFiles(): HasMany
    {
        return $this->hasMany(GrantSpaceFile::class)->orderBy('id');
    }

    /** @return HasMany<GrantDraft, $this> */
    public function drafts(): HasMany
    {
        return $this->hasMany(GrantDraft::class);
    }

    /** @return HasOne<GrantProgramReading, $this> */
    public function reading(): HasOne
    {
        return $this->hasOne(GrantProgramReading::class);
    }

    /** @return HasMany<GrantProgramField, $this> */
    public function readFields(): HasMany
    {
        return $this->hasMany(GrantProgramField::class);
    }

    /** @return BelongsTo<User, $this> */
    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Commesse 4A collegate al bando.
     *
     * La colonna si chiama ancora `grant_reference_id`: viene rimossa in una
     * migrazione separata dopo la validazione della fase 3, quando le pratiche
     * avranno sostituito questo collegamento.
     *
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'grant_reference_id');
    }

    /**
     * Documenti richiesti in una fase specifica.
     *
     * @return Collection<int, GrantDocumentRequirement>
     */
    public function requirementsForPhase(GrantPhase $phase): Collection
    {
        return $this->documentRequirements
            ->where('is_active', true)
            ->filter(fn (GrantDocumentRequirement $r): bool => $r->phase->current() === $phase->current())
            ->values();
    }

    /**
     * Le fasi di questo bando, in ordine.
     *
     * @return array<int, GrantPhase>
     */
    public function documentPhases(): array
    {
        return $this->has_interim_reports
            ? [GrantPhase::Application, GrantPhase::InterimReport, GrantPhase::FinalReport]
            : [GrantPhase::Application, GrantPhase::FinalReport];
    }

    /**
     * La fase che si apre quando l'ente concede.
     */
    public function phaseAfterGrant(): GrantPhase
    {
        return $this->has_interim_reports ? GrantPhase::InterimReport : GrantPhase::FinalReport;
    }

    /**
     * Configurata: ha documenti, o qualcuno ha dichiarato che non ne servono.
     */
    public function isPhaseConfigured(GrantPhase $phase): bool
    {
        return $this->requirementsForPhase($phase)->isNotEmpty()
            || in_array($phase->current()->value, $this->phases_without_documents ?? [], true);
    }

    /**
     * Etichette leggibili delle forme di agevolazione.
     *
     * @return array<int, string>
     */
    public function aidFormLabels(): array
    {
        $labels = [];

        foreach ($this->aid_forms ?? [] as $value) {
            $form = AidForm::tryFrom((string) $value);

            if ($form !== null) {
                $labels[] = $form->label();
            }
        }

        return $labels;
    }

    /**
     * Vero se il bando, o una qualunque delle sue regole, contiene dati non
     * ancora verificati su fonte normativa.
     *
     * L'interfaccia lo usa per mostrare l'avviso «Regola da validare»: un
     * massimale non confermato non deve sembrare un dato certo.
     */
    public function hasUnvalidatedRules(): bool
    {
        // Fail-closed: uno stato assente (colonna non caricata, riga vecchia)
        // vale come «da validare». Il contrario rassicurerebbe su un dato che
        // nessuno ha verificato.
        if (! ($this->validation_state?->isValidated() ?? false)) {
            return true;
        }

        foreach ([$this->rules, $this->expenseCategories, $this->aidIntensities] as $related) {
            foreach ($related as $item) {
                // Un capitolo o una regola spenti non valgono più per nessuno.
                if ($item->getAttribute('is_active') === false) {
                    continue;
                }

                if (! ($item->validation_state?->isValidated() ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Se cambia la data senza dire di che tipo è, il tipo la segue: una data
     * scritta è certa, una data tolta è da ritrovare.
     */
    protected static function booted(): void
    {
        static::saving(function (GrantProgram $program): void {
            // Letto con poche colonne: non si deduce niente da ciò che manca.
            if ($program->exists && ! array_key_exists('window_closes_at', $program->getAttributes())) {
                return;
            }

            if ($program->deadline_type === null
                || ($program->isDirty('window_closes_at') && ! $program->isDirty('deadline_type'))) {
                $program->deadline_type = match (true) {
                    $program->window_closes_at === null && $program->deadline_type === GrantDeadlineType::UntilExhausted => GrantDeadlineType::UntilExhausted,
                    $program->window_closes_at === null => GrantDeadlineType::Unknown,
                    $program->deadline_type === null, $program->deadline_type === GrantDeadlineType::Unknown => GrantDeadlineType::Fixed,
                    default => $program->deadline_type,
                };
            }

            if ($program->window_closes_at === null) {
                $program->window_closes_time = null;
            }
        });
    }

    /** @return HasMany<GrantProgramSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(GrantProgramSource::class)->orderBy('id');
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function previousEdition(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_edition_id');
    }

    /** @return HasMany<GrantProgram, $this> */
    public function nextEditions(): HasMany
    {
        return $this->hasMany(self::class, 'previous_edition_id')->orderBy('id');
    }

    /** @return HasMany<GrantProgramValidation, $this> */
    public function validations(): HasMany
    {
        return $this->hasMany(GrantProgramValidation::class)->orderByDesc('id');
    }

    #[Scope]
    protected function toValidate(Builder $query): void
    {
        $query->where('validation_state', '!=', ValidationState::Validata->value);
    }

    /** @return HasMany<GrantProgramChange, $this> */
    public function windowChanges(): HasMany
    {
        return $this->hasMany(GrantProgramChange::class)->orderByDesc('id');
    }

    /** @return BelongsTo<RadarItem, $this> */
    public function radarItem(): BelongsTo
    {
        return $this->belongsTo(RadarItem::class);
    }

    /** Le scadenze dei bandi sono in ora italiana, il server lavora in UTC. */
    public static function nowInItaly(): Carbon
    {
        return Carbon::now('Europe/Rome');
    }

    public function deadlineType(): GrantDeadlineType
    {
        return $this->deadline_type
            ?? ($this->window_closes_at !== null ? GrantDeadlineType::Fixed : GrantDeadlineType::Unknown);
    }

    /**
     * La scadenza è passata? Senza un'ora indicata vale tutto il giorno. Se le
     * fonti non concordano la data non basta a chiudere il bando.
     */
    public function hasPassedDeadline(): bool
    {
        if ($this->window_closes_at === null || $this->deadlineType() === GrantDeadlineType::Conflicting) {
            return false;
        }

        $now = self::nowInItaly();
        $day = $this->window_closes_at->toDateString();

        // Alle 12:00 si è ancora in tempo, alle 12:01 no.
        return $day < $now->toDateString()
            || ($day === $now->toDateString()
                && $this->window_closes_time !== null
                && $this->window_closes_time < $now->format('H:i'));
    }

    /**
     * Lo stato che vale adesso.
     *
     * Le date fanno avanzare lo stato scritto: da «In arrivo» ad «Aperto» e
     * poi a «Chiuso». Se una persona ha scelto uno stato che le date
     * contraddicono (`status_locked`), vale la sua scelta.
     */
    public function effectiveStatus(): GrantProgramStatus
    {
        if ($this->status_locked) {
            return $this->status;
        }

        if ($this->hasPassedDeadline()) {
            return GrantProgramStatus::Closed;
        }

        if ($this->window_opens_at !== null
            && in_array($this->status, [GrantProgramStatus::Upcoming, GrantProgramStatus::Open], true)) {
            return $this->window_opens_at->toDateString() <= self::nowInItaly()->toDateString()
                ? GrantProgramStatus::Open
                : GrantProgramStatus::Upcoming;
        }

        return $this->status;
    }

    /**
     * Qualcuno deve cercare la scadenza? Su un bando chiuso non serve più.
     */
    public function deadlineMissing(): bool
    {
        return $this->deadlineType()->needsCheck()
            && $this->effectiveStatus() !== GrantProgramStatus::Closed;
    }

    /**
     * Da guardare anche quando la data c'è, ma le fonti si contraddicono.
     */
    public function needsDeadlineCheck(): bool
    {
        return $this->deadlineMissing()
            || ($this->sources_conflict && $this->effectiveStatus() !== GrantProgramStatus::Closed);
    }

    /**
     * La scadenza in parole: non deve mai sembrare che non ci sia nulla da dire.
     */
    public function deadlineText(): string
    {
        $date = $this->window_closes_at?->format('d/m/Y');

        if ($date !== null && $this->window_closes_time !== null) {
            $date .= ' alle '.$this->window_closes_time;
        }

        return match ($this->deadlineType()) {
            GrantDeadlineType::Fixed => $date ?? 'Da verificare, non trovata',
            GrantDeadlineType::UntilExhausted => 'Fino a esaurimento delle risorse'.($date === null ? '' : ', al massimo il '.$date),
            GrantDeadlineType::Unknown => 'Da verificare, non trovata',
            GrantDeadlineType::Conflicting => 'Da verificare, le fonti non concordano'.($date === null ? '' : ' (una indica il '.$date.')'),
        };
    }

    /**
     * Quello che ogni pagina mostra di stato e scadenza.
     *
     * @return array<string, mixed>
     */
    public function windowPayload(): array
    {
        $status = $this->effectiveStatus();

        return [
            'status' => $status->value,
            'status_label' => $status->label(),
            'window_opens_at' => $this->window_opens_at?->toDateString(),
            'window_closes_at' => $this->window_closes_at?->toDateString(),
            'window_closes_time' => $this->window_closes_time,
            'deadline_type' => $this->deadlineType()->value,
            'deadline_text' => $this->deadlineText(),
            'needs_deadline_check' => $this->needsDeadlineCheck(),
            'deadline_missing' => $this->deadlineMissing(),
            'sources_conflict' => $this->sources_conflict && $this->effectiveStatus() !== GrantProgramStatus::Closed,
        ];
    }

    /**
     * Bandi da proporre: accettano domande, le accetteranno, o non si sa. Il
     * dubbio si mostra a chi valuta, non si traduce in «chiuso».
     */
    #[Scope]
    protected function openOrUpcoming(Builder $query): void
    {
        $query->where('is_active', true)->whereIn('status', [
            GrantProgramStatus::Open->value,
            GrantProgramStatus::Upcoming->value,
            GrantProgramStatus::ToVerify->value,
        ])->whereNot(fn (Builder $query) => $this->closedByDate($query));
    }

    /**
     * Come `effectiveStatus`, ma per filtrare un elenco.
     */
    #[Scope]
    protected function withEffectiveStatus(Builder $query, GrantProgramStatus $status): void
    {
        if ($status === GrantProgramStatus::Closed) {
            $query->where(fn (Builder $query) => $query
                ->where('status', $status->value)
                ->orWhere(fn (Builder $query) => $this->closedByDate($query)));

            return;
        }

        $query->whereNot(fn (Builder $query) => $this->closedByDate($query));

        if (! in_array($status, [GrantProgramStatus::Open, GrantProgramStatus::Upcoming], true)) {
            $query->where('status', $status->value);

            return;
        }

        $today = self::nowInItaly()->toDateString();

        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->where('status', $status->value)
                ->where(fn (Builder $query) => $query->where('status_locked', true)->orWhereNull('window_opens_at')))
            ->orWhere(fn (Builder $query) => $query
                ->where('status_locked', false)
                ->whereIn('status', [GrantProgramStatus::Open->value, GrantProgramStatus::Upcoming->value])
                ->whereDate('window_opens_at', $status === GrantProgramStatus::Open ? '<=' : '>', $today)));
    }

    /**
     * I bandi di cui va cercata la scadenza.
     */
    #[Scope]
    protected function deadlineToCheck(Builder $query): void
    {
        $query->where('status', '!=', GrantProgramStatus::Closed->value)
            ->where(fn (Builder $query) => $query
                ->whereIn('deadline_type', [GrantDeadlineType::Unknown->value, GrantDeadlineType::Conflicting->value])
                ->orWhere('sources_conflict', true)
                // I bandi di prima che esistesse il tipo.
                ->orWhere(fn (Builder $query) => $query->whereNull('deadline_type')->whereNull('window_closes_at')));
    }

    /**
     * La condizione di `hasPassedDeadline`, senza stato scritto a mano.
     *
     * Dentro un NOT un confronto con NULL darebbe NULL e farebbe sparire la
     * riga: ogni colonna facoltativa ha qui il suo caso.
     *
     * @param  Builder<*>  $query
     */
    private function closedByDate(Builder $query): void
    {
        $now = self::nowInItaly();

        $query->where('status_locked', false)
            ->whereNotNull('window_closes_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('deadline_type')
                ->orWhereNotIn('deadline_type', [GrantDeadlineType::Conflicting->value]))
            ->where(fn (Builder $query) => $query
                ->whereDate('window_closes_at', '<', $now->toDateString())
                ->orWhere(fn (Builder $query) => $query
                    ->whereDate('window_closes_at', $now->toDateString())
                    ->whereNotNull('window_closes_time')
                    ->where('window_closes_time', '<', $now->format('H:i'))));
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
