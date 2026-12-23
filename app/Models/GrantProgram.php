<?php

namespace App\Models;

use App\Enums\AidForm;
use App\Enums\AidScheme;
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
 * @property bool|null $requires_cup_in_payment_reason
 * @property bool|null $requires_invoice_in_payment_reason
 * @property int|null $integration_response_days
 * @property bool|null $requires_supplier_release
 * @property bool|null $requires_sworn_appraisal_related
 * @property string|null $incentive_reference_event
 * @property Carbon|null $incentive_reference_date
 * @property string|null $supplier_release_template
 * @property Carbon|null $window_opens_at
 * @property Carbon|null $window_closes_at
 * @property GrantProgramStatus $status
 * @property array<int, string>|null $eligible_company_sizes
 * @property array<int, string>|null $ateco_included
 * @property array<int, string>|null $ateco_excluded
 * @property array<int, string>|null $need_categories
 * @property array<int, string>|null $tags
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
 * @property-read Collection<int, GrantExpenseCategory> $expenseCategories
 * @property-read Collection<int, GrantAidIntensity> $aidIntensities
 * @property-read Collection<int, GrantRule> $rules
 * @property-read Collection<int, GrantDocumentRequirement> $documentRequirements
 */
class GrantProgram extends Model
{
    /** Gli eventi da cui può decorrere l'effetto incentivazione. */
    public const INCENTIVE_FROM_SUBMISSION = 'presentazione_domanda';

    public const INCENTIVE_FROM_GRANT = 'concessione';

    public const INCENTIVE_FROM_FIXED_DATE = 'data_fissa';

    /** @var array<string, string> */
    public const INCENTIVE_EVENTS = [
        self::INCENTIVE_FROM_SUBMISSION => 'Presentazione della domanda',
        self::INCENTIVE_FROM_GRANT => "Concessione dell'agevolazione",
        self::INCENTIVE_FROM_FIXED_DATE => "Una data fissa indicata dall'Avviso",
    ];

    use BelongsToTenant, HasFactory;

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
        'window_opens_at',
        'window_closes_at',
        'status',
        'eligible_company_sizes',
        'ateco_included',
        'ateco_excluded',
        'need_categories',
        'tags',
        'notes',
        'validation_state',
        'validated_by',
        'validated_at',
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
            'retention_months' => 'integer',
            'spending_constraint' => SpendingConstraint::class,
            'requires_cup_in_payment_reason' => 'boolean',
            'requires_invoice_in_payment_reason' => 'boolean',
            'integration_response_days' => 'integer',
            'requires_supplier_release' => 'boolean',
            'requires_sworn_appraisal_related' => 'boolean',
            'incentive_reference_date' => 'date',
            'aid_forms' => 'array',
            'status' => GrantProgramStatus::class,
            'eligible_company_sizes' => 'array',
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
            ->where('phase', $phase)
            ->values();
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
                if (! ($item->validation_state?->isValidated() ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Lo stato che vale oggi: la data di chiusura passata vince su quello
     * scritto a mano, come in `openOrUpcoming`.
     */
    public function effectiveStatus(): GrantProgramStatus
    {
        return $this->window_closes_at !== null && $this->window_closes_at->lt(Carbon::today())
            ? GrantProgramStatus::Closed
            : $this->status;
    }

    /**
     * Bandi che accettano domande, o che le accetteranno.
     *
     * Lo stato lo scrive una persona e nessuno lo cambia il giorno dopo la
     * scadenza: se la data di chiusura è passata, comanda la data.
     */
    #[Scope]
    protected function openOrUpcoming(Builder $query): void
    {
        $query->where('is_active', true)->whereIn('status', [
            GrantProgramStatus::Open->value,
            GrantProgramStatus::Upcoming->value,
        ])->where(fn (Builder $query) => $query
            ->whereNull('window_closes_at')
            ->orWhereDate('window_closes_at', '>=', Carbon::today()));
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
