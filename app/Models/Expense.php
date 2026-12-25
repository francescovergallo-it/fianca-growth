<?php

namespace App\Models;

use App\Enums\ExpenseStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\SyncsDriveCopies;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Una spesa della pratica: di norma una fattura di acquisto.
 *
 * Due coppie di colonne che sembrano ridondanti e non lo sono:
 *
 * - `taxable_amount` (imponibile fatturato) e `eligible_amount` (quanto
 *   l'ente ammette). L'ente può ammettere meno di quanto fatturato, e senza
 *   due colonne quella differenza andrebbe perduta o scritta sopra il dato
 *   reale.
 *
 * - `suggested_category_id` (ciò che il sistema propone) e
 *   `grant_expense_category_id` (ciò che una persona ha confermato). Tenerli
 *   insieme renderebbe impossibile distinguere una classificazione verificata
 *   da una indovinata.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property int|null $procurement_id
 * @property int|null $grant_expense_category_id
 * @property int|null $investment_plan_item_id
 * @property int|null $supplier_id
 * @property string|null $invoice_number
 * @property Carbon|null $invoice_date
 * @property int|null $invoice_year
 * @property float $taxable_amount
 * @property float $vat_amount
 * @property float $total_amount
 * @property float|null $eligible_amount
 * @property string|null $eligible_amount_note
 * @property ExpenseStatus $status
 * @property string|null $discard_reason
 * @property string $source
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $original_filename
 * @property string|null $file_hash
 * @property int|null $suggested_category_id
 * @property float|null $suggestion_confidence
 * @property string|null $suggestion_source
 * @property string|null $suggestion_reason
 * @property Carbon|null $due_date
 * @property string|null $cup
 * @property string|null $cig
 * @property Carbon|null $codes_notified_at
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property string|null $notes
 * @property-read GrantApplication|null $application
 * @property-read GrantExpenseCategory|null $category
 * @property-read GrantExpenseCategory|null $suggestedCategory
 * @property-read ExpenseOpinion|null $opinion
 * @property-read InvestmentPlanItem|null $planItem
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, ExpenseLine> $lines
 * @property-read Collection<int, ExpensePayment> $payments
 * @property-read DriveCopy|null $driveCopy
 */
class Expense extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use SoftDeletes;
    use SyncsDriveCopies;

    public const SOURCE_STAFF = 'staff_upload';

    public const SOURCE_CLIENT = 'client_upload';

    public const SOURCE_DRIVE = 'drive_import';

    /** Import tramite gestionale o canale SDI: predisposizione, §3.11. */
    public const SOURCE_CONNECTOR = 'connector';

    /** Inserita a mano, senza file. */
    public const SOURCE_MANUAL = 'manual';

    /**
     * Estratta da un PDF con l'AI.
     *
     * Fonte distinta perche' l'attendibilita' e' diversa: i dati di una
     * FatturaPA sono esatti, quelli letti da un PDF sono una bozza da
     * confrontare col documento. Senza la distinzione, in elenco le due
     * spese sarebbero indistinguibili - e un numero plausibile non si nota.
     */
    public const SOURCE_AI_PDF = 'ai_pdf';

    protected $fillable = [
        'tenant_id',
        'grant_application_id',

        /*
         * L'acquisto a cui la fattura appartiene.
         *
         * Nullable: le fatture esistenti non hanno un acquisto, e crearne uno
         * finto per ognuna avrebbe inventato acquisti che nessuno ha
         * registrato. Ma deve stare fra i campi assegnabili, altrimenti il
         * collegamento viene scartato in silenzio e ogni acquisto risulta
         * senza fatture.
         */
        'procurement_id',

        'grant_expense_category_id',
        'investment_plan_item_id',
        'supplier_id',
        'invoice_number',
        'invoice_date',
        'invoice_year',
        'due_date',
        // Come sono scritti in fattura: possono essere più di uno.
        'cup',
        'cig',
        'codes_notified_at',
        'taxable_amount',
        'vat_amount',
        'total_amount',
        'eligible_amount',
        'eligible_amount_note',
        'status',
        'discard_reason',
        'source',
        'disk',
        'path',
        'original_filename',
        'mime_type',
        'size_bytes',
        'file_hash',
        'suggested_category_id',
        'suggestion_confidence',
        'suggestion_source',
        'suggestion_reason',
        'confirmed_by',
        'confirmed_at',
        'notes',
        'created_by',
        'updated_by',
    ];

    /**
     * Il percorso sul disco non esce verso il frontend.
     *
     * @var list<string>
     */
    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return [
            'status' => ExpenseStatus::class,
            'invoice_date' => 'date',
            'due_date' => 'date',
            'codes_notified_at' => 'datetime',
            'invoice_year' => 'integer',
            'taxable_amount' => 'float',
            'vat_amount' => 'float',
            'total_amount' => 'float',
            'eligible_amount' => 'float',
            'suggestion_confidence' => 'float',
            'confirmed_at' => 'datetime',
            'size_bytes' => 'integer',
        ];
    }

    /**
     * La copia su Drive. Non esce mai verso il cliente.
     *
     * @return MorphOne<DriveCopy, $this>
     */
    public function driveCopy(): MorphOne
    {
        return $this->morphOne(DriveCopy::class, 'source');
    }

    /** @return BelongsTo<Procurement, $this> */
    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /**
     * Chi ha caricato la spesa: serve a riconoscere le fatture dell'impresa.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'grant_expense_category_id');
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function suggestedCategory(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'suggested_category_id');
    }

    /** @return HasOne<ExpenseOpinion, $this> */
    public function opinion(): HasOne
    {
        return $this->hasOne(ExpenseOpinion::class)->latestOfMany();
    }

    /** @return BelongsTo<InvestmentPlanItem, $this> */
    public function planItem(): BelongsTo
    {
        return $this->belongsTo(InvestmentPlanItem::class, 'investment_plan_item_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<ExpenseLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ExpenseLine::class)->orderBy('line_number')->orderBy('id');
    }

    /** @return HasMany<ExpensePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(ExpensePayment::class)->orderBy('paid_at');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Importo che conta per la rendicontazione.
     *
     * L'ammissibile quando è indicato, altrimenti l'imponibile. Il totale
     * documento NON si usa mai: l'IVA di norma non è ammissibile, e sommare
     * i totali gonfierebbe la bussola di circa un quinto.
     */
    public function reportableAmount(): float
    {
        return (float) ($this->eligible_amount ?? $this->taxable_amount);
    }

    /**
     * Il pagato sulla fattura: SOLO i pagamenti verificati.
     *
     * Fino al 29/11/2026 sommava ogni pagamento registrato, anche quelli da
     * verificare e quelli respinti: una fattura con il solo bonifico respinto
     * risultava saldata, e come tale entrava nel riepilogo per l'ente e nella
     * bussola. È la regola della fase 5 («un pagamento senza CRO è una
     * disposizione, non un pagamento»), la stessa di Procurement::paidAmount().
     */
    public function totalPaid(): float
    {
        return (float) $this->payments
            ->where('verification_status', ExpensePayment::VERIFICATION_VERIFIED)
            ->sum('amount');
    }

    /**
     * I pagamenti registrati ma non ancora verificati.
     *
     * Non contano come pagati, ma si dicono: senza questo numero una fattura
     * con il bonifico in attesa sembrerebbe non pagata affatto, e l'impresa
     * verrebbe sollecitata a pagare una seconda volta.
     */
    public function awaitingVerificationPaid(): float
    {
        return (float) $this->payments
            ->where('verification_status', ExpensePayment::VERIFICATION_PENDING)
            ->sum('amount');
    }

    /**
     * Vero se i pagamenti non coprono l'intero documento.
     *
     * Si confronta con il TOTALE documento, non con l'imponibile: il bonifico
     * che il cliente ha fatto comprende l'IVA.
     */
    public function isFullyPaid(): bool
    {
        if ($this->total_amount <= 0) {
            return false;
        }

        // Tolleranza di un centesimo: gli arrotondamenti sui pagamenti
        // rateali fanno mancare pochi centesimi senza che nulla sia sbagliato.
        return $this->totalPaid() >= $this->total_amount - 0.01;
    }

    /**
     * Pagamenti su cui manca il riferimento al bando in causale.
     *
     * Rilevante solo per i bandi che lo pretendono: la verifica se serva o no
     * sta nelle regole del bando, qui c'è solo il dato.
     */
    public function paymentsWithoutGrantReference(): int
    {
        return $this->payments->where('has_grant_reference', false)->count();
    }

    /**
     * La spesa è pronta per essere confermata?
     *
     * @return array<int, string> elenco di ciò che manca, vuoto se è pronta
     */
    public function blockersForConfirmation(): array
    {
        $blockers = [];

        if ($this->grant_expense_category_id === null) {
            $blockers[] = 'Assegna il capitolo di spesa: senza, la spesa non si può rendicontare.';
        }

        if ($this->taxable_amount <= 0) {
            $blockers[] = 'Indica l\'imponibile.';
        }

        if ($this->invoice_date === null) {
            $blockers[] = 'Indica la data della fattura: serve a verificare che rientri nel periodo ammesso.';
        }

        if (
            $this->eligible_amount !== null
            && abs($this->eligible_amount - $this->taxable_amount) > 0.001
            && trim((string) $this->eligible_amount_note) === ''
        ) {
            $blockers[] = 'Spiega perché l\'importo ammissibile differisce dall\'imponibile.';
        }

        return $blockers;
    }

    /**
     * Il suggerimento è abbastanza solido da mostrarlo?
     *
     * Un suggerimento debole fa più danni dell'assenza di suggerimento: porta
     * l'operatore a confermare senza guardare.
     */
    public function hasUsableSuggestion(): bool
    {
        if ($this->suggested_category_id === null) {
            return false;
        }

        $min = (float) config('finanza.expense_suggestion.min_confidence', 0.4);

        return ($this->suggestion_confidence ?? 0.0) >= $min;
    }

    /**
     * Le spese che contano nel totale confermato.
     *
     * @param  Builder<Expense>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereIn('status', array_map(
            fn (ExpenseStatus $status): string => $status->value,
            ExpenseStatus::counted()
        ));
    }

    /**
     * @param  Builder<Expense>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereIn('status', array_map(
            fn (ExpenseStatus $status): string => $status->value,
            ExpenseStatus::pending()
        ));
    }
}
