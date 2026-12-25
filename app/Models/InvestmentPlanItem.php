<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una voce del piano investimenti.
 *
 * Il fornitore previsto è un'informazione di CONTROLLO, non un vincolo:
 * cambiare fornitore è ammesso, il criterio di rendicontazione è il capitolo
 * di spesa. Se arriva una fattura da un fornitore diverso il sistema avvisa,
 * non blocca.
 *
 * @property int $id
 * @property int $investment_plan_version_id
 * @property int|null $previous_item_id la voce della versione precedente da cui è stata copiata
 * @property int $grant_expense_category_id
 * @property string $description
 * @property float $planned_amount
 * @property int|null $supplier_id
 * @property string|null $quote_reference
 * @property int|null $quote_document_id
 * @property Carbon|null $expected_invoice_date
 * @property string|null $notes
 * @property int $sort_order
 * @property-read InvestmentPlanVersion|null $version
 * @property-read GrantExpenseCategory|null $category
 * @property-read Supplier|null $supplier
 */
class InvestmentPlanItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'investment_plan_version_id',
        'previous_item_id',
        'grant_expense_category_id',
        'description',
        'planned_amount',
        'supplier_id',
        'quote_reference',
        'quote_document_id',
        'expected_invoice_date',
        'notes',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'planned_amount' => 'float',
            'expected_invoice_date' => 'date',
        ];
    }

    /** @return BelongsTo<InvestmentPlanVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(InvestmentPlanVersion::class, 'investment_plan_version_id');
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'grant_expense_category_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function quoteDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'quote_document_id');
    }

    /**
     * Spese imputate a questa voce.
     *
     * @return HasMany<Expense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Quanto resta da fatturare su questa voce.
     *
     * E' il numero che alimenta le «fatture attese»: preventivo da 70.000,
     * arrivata la prima fattura da 20.000, ne mancano 50.000. Senza questo,
     * una voce con una fattura parziale sembrerebbe conclusa.
     */
    public function remainingToInvoice(): float
    {
        $invoiced = (float) $this->expenses()
            ->whereNot('status', 'scartata')
            ->sum('taxable_amount');

        return max(0.0, (float) $this->planned_amount - $invoiced);
    }
}
