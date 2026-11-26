<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * L'imputazione di una riga di fattura a una voce di piano.
 *
 * Una riga può essere **ripartita**: 10.000 euro di impianto su due voci da
 * 6.000 e 4.000. Senza questa tabella quella ripartizione non si potrebbe
 * esprimere, e si finirebbe per spezzare la riga della fattura in due —
 * falsificando il documento per far quadrare il sistema.
 *
 * Vale solo da confermata
 * -----------------------
 * `source` dice da dove viene la proposta (AI, cliente, regole, manuale) e
 * `confirmed_at` se qualcuno l'ha validata. Una proposta non confermata **non
 * imputa niente**: se valesse, la responsabilità della rendicontazione
 * finirebbe su un modello.
 *
 * @property int $id
 * @property int $expense_line_id
 * @property int|null $investment_plan_item_id
 * @property int|null $procurement_id
 * @property int|null $expense_taxonomy_subcategory_id
 * @property float $amount
 * @property string $source
 * @property float|null $confidence
 * @property string|null $explanation
 * @property Carbon|null $confirmed_at
 */
class ExpenseLineAllocation extends Model
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_AI = 'ai';

    /** Proposta da chi ha caricato il documento, cioè l'azienda. */
    public const SOURCE_CLIENT = 'client';

    /** Riconoscimento per parole chiave della tassonomia. */
    public const SOURCE_KEYWORDS = 'keywords';

    /** @var array<string, string> */
    public const SOURCES = [
        self::SOURCE_MANUAL => 'Inserita a mano',
        self::SOURCE_AI => 'Proposta dall\'AI',
        self::SOURCE_CLIENT => 'Indicata da chi ha caricato',
        self::SOURCE_KEYWORDS => 'Riconosciuta per parole chiave',
    ];

    protected $fillable = [
        'expense_line_id',
        'investment_plan_item_id',
        'procurement_id',
        'expense_taxonomy_subcategory_id',
        'amount',
        'source',
        'confidence',
        'explanation',
        'proposed_by',
        'confirmed_by',
        'confirmed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'confidence' => 'float',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ExpenseLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(ExpenseLine::class, 'expense_line_id');
    }

    /** @return BelongsTo<InvestmentPlanItem, $this> */
    public function planItem(): BelongsTo
    {
        return $this->belongsTo(InvestmentPlanItem::class, 'investment_plan_item_id');
    }

    /** @return BelongsTo<Procurement, $this> */
    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'expense_taxonomy_subcategory_id');
    }

    #[Scope]
    protected function confirmed(Builder $query): void
    {
        $query->whereNotNull('confirmed_at');
    }

    #[Scope]
    protected function proposed(Builder $query): void
    {
        $query->whereNull('confirmed_at');
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? $this->source;
    }

    /**
     * La confidenza è bassa abbastanza da chiedere a una persona?
     *
     * La soglia sta in configurazione perché è una scelta operativa, non una
     * proprietà del modello: alzarla manda più righe in coda, abbassarla ne
     * manda meno e ne lascia passare qualcuna sbagliata. Nessuno dei due verso
     * è gratis, quindi lo decide chi guarda la coda.
     */
    public function isLowConfidence(): bool
    {
        if ($this->confidence === null) {
            return true;
        }

        $soglia = (float) config('fianca.classification.low_confidence_below', 70);

        return (float) $this->confidence < $soglia;
    }
}
