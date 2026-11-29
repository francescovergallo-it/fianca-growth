<?php

namespace App\Models;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\InvoicingMode;
use App\Enums\ProcurementDocumentRole;
use App\Enums\ProcurementStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Un acquisto: tutti i documenti della stessa spesa, nel loro ordine.
 *
 * È il livello che mancava sopra le fatture. Un acquisto da 500.000 euro con
 * un acconto da 30.000 è *una* spesa con due fatture, un DDT, due bonifici e
 * una liberatoria: guardando le fatture una per una non si può rispondere alla
 * domanda che conta — «questa spesa è completa?». Si vede una fattura pagata e
 * si conclude di sì, mentre restano 470.000 da fatturare.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property int|null $investment_plan_item_id
 * @property int|null $supplier_id
 * @property int|null $expense_taxonomy_subcategory_id
 * @property string $description
 * @property float|null $contract_amount
 * @property ExpenseNature $nature
 * @property InvoicingMode $invoicing_mode
 * @property ProcurementStatus $status
 * @property string|null $notes
 */
class Procurement extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'investment_plan_item_id',
        'supplier_id',
        'expense_taxonomy_subcategory_id',
        'description',
        'contract_amount',
        'nature',
        'invoicing_mode',
        'status',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'contract_amount' => 'float',
            'nature' => ExpenseNature::class,
            'invoicing_mode' => InvoicingMode::class,
            'status' => ProcurementStatus::class,
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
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

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'expense_taxonomy_subcategory_id');
    }

    /** @return HasMany<ProcurementDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(ProcurementDocument::class);
    }

    /** @return HasOne<SupplierRelease, $this> */
    public function supplierRelease(): HasOne
    {
        return $this->hasOne(SupplierRelease::class);
    }

    /** @return HasMany<LeaseInstalment, $this> */
    public function leaseInstalments(): HasMany
    {
        return $this->hasMany(LeaseInstalment::class)->orderBy('number');
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', [
            ProcurementStatus::Aperto->value,
            ProcurementStatus::DocumentazioneInCorso->value,
            ProcurementStatus::PagamentiParziali->value,
        ]);
    }

    #[Scope]
    protected function reportable(Builder $query): void
    {
        $query->whereIn('status', [
            ProcurementStatus::Completo->value,
            ProcurementStatus::Rendicontato->value,
        ]);
    }

    // ------------------------------------------------------------------
    // Gli importi: contrattuale, fatturato, pagato, residuo
    // ------------------------------------------------------------------

    /**
     * Il totale fatturato, sulle fatture non scartate.
     *
     * Si somma l'imponibile e non il totale con IVA: l'IVA non è una spesa
     * ammissibile, e sommarla gonfierebbe il fatturato oltre il contrattuale
     * facendo risultare fuori tolleranza un acquisto in regola.
     */
    public function invoicedAmount(): float
    {
        return (float) $this->expenses()
            ->where('status', '!=', ExpenseStatus::Scartata->value)
            ->sum('taxable_amount');
    }

    /**
     * Il totale delle fatture IVA inclusa, sulle fatture non scartate.
     *
     * Serve SOLO per il confronto con i pagamenti: il bonifico comprende
     * l'IVA, come per il saldo della singola fattura (Expense::isFullyPaid()).
     * Per la rendicontazione e per il confronto con il contrattuale vale
     * l'imponibile, invoicedAmount().
     */
    public function invoicedTotalAmount(): float
    {
        return (float) $this->expenses()
            ->where('status', '!=', ExpenseStatus::Scartata->value)
            ->sum('total_amount');
    }

    /**
     * Il totale pagato, su tutte le fatture dell'acquisto: SOLO i pagamenti
     * verificati.
     *
     * Fino al 27/11/2026 sommava ogni pagamento registrato, anche senza CRO e
     * anche respinto: un acquisto risultava «pagato» — e poi «completo», ed
     * entrava nel riepilogo per l'ente — su un bonifico che nessuno aveva
     * visto, o che lo studio aveva già rifiutato. Era il contrario della regola
     * della fase 5 («un pagamento senza CRO è una disposizione, non un
     * pagamento»), che valeva per il saldo della fattura e non per l'acquisto.
     *
     * Si confronta con il TOTALE delle fatture IVA inclusa
     * (invoicedTotalAmount()), regola dello studio del 29/11/2026. Fino ad
     * allora il confronto era con l'imponibile, e un bonifico da 10.000 € su
     * una fattura da 12.200 € (10.000 + IVA) chiudeva l'acquisto come pagato.
     */
    public function paidAmount(): float
    {
        return (float) ExpensePayment::query()
            ->whereIn('expense_id', $this->expenses()->select('id'))
            ->where('verification_status', ExpensePayment::VERIFICATION_VERIFIED)
            ->sum('amount');
    }

    /**
     * I pagamenti registrati ma non ancora verificati.
     *
     * Non contano come pagati, ma si dicono: senza questo numero un acquisto
     * con il bonifico in attesa di verifica sembrerebbe non pagato affatto, e
     * l'impresa verrebbe sollecitata a pagare una seconda volta.
     */
    public function awaitingVerificationAmount(): float
    {
        return (float) ExpensePayment::query()
            ->whereIn('expense_id', $this->expenses()->select('id'))
            ->where('verification_status', ExpensePayment::VERIFICATION_PENDING)
            ->sum('amount');
    }

    /**
     * Quanto resta da fatturare rispetto al contrattuale.
     *
     * Nullo se il contrattuale non è noto: un residuo calcolato senza
     * contrattuale sarebbe l'opposto del fatturato, e sembrerebbe un dato.
     */
    public function remainingToInvoice(): ?float
    {
        if ($this->contract_amount === null) {
            return null;
        }

        return round((float) $this->contract_amount - $this->invoicedAmount(), 2);
    }

    /**
     * Quanto resta da pagare sul fatturato.
     *
     * Attenzione: è sul **fatturato**, non sul contrattuale. Un acquisto da
     * 500.000 con un acconto da 30.000 pagato ha zero da pagare e 470.000 da
     * fatturare: due numeri diversi, e confonderli è il modo in cui un ciclo
     * aperto sembra chiuso.
     *
     * Ed è IVA inclusa: è quello che l'impresa deve ancora bonificare.
     */
    public function remainingToPay(): float
    {
        return round($this->invoicedTotalAmount() - $this->paidAmount(), 2);
    }

    public function isFullyPaid(): bool
    {
        if ($this->expenses()->count() === 0) {
            return false;
        }

        return $this->remainingToPay() <= 0.009;
    }

    /**
     * Tutto quello che il contratto prevedeva è stato fatturato?
     *
     * Senza contrattuale la risposta è **no**: non si può dichiarare completo
     * un acquisto di cui non si conosce la misura.
     */
    public function isFullyInvoiced(): bool
    {
        $residuo = $this->remainingToInvoice();

        if ($residuo === null) {
            return false;
        }

        return $residuo <= 0.009;
    }

    /**
     * I documenti con un certo ruolo.
     *
     * @param  array<int, ProcurementDocumentRole>|ProcurementDocumentRole  $ruoli
     */
    public function hasRole(array|ProcurementDocumentRole $ruoli): bool
    {
        $valori = array_map(
            fn ($r) => $r->value,
            is_array($ruoli) ? $ruoli : [$ruoli]
        );

        return $this->documents()->whereIn('role', $valori)->exists();
    }
}
