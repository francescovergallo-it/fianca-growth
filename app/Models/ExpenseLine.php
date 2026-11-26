<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una riga di fattura.
 *
 * Serve al suggerimento del capitolo di spesa: è la descrizione della riga,
 * non il totale, che dice se un pagamento è marketing o macchinari. Una
 * fattura con «sviluppo sito web» e «acquisto server» sulla stessa testata
 * andrebbe altrimenti classificata a occhio.
 *
 * @property int $id
 * @property int $expense_id
 * @property int|null $line_number
 * @property string|null $description
 * @property float|null $quantity
 * @property float|null $unit_price
 * @property float|null $total
 * @property float|null $vat_rate
 * @property int|null $expense_taxonomy_subcategory_id
 * @property string|null $classification_source
 * @property float|null $classification_confidence
 */
class ExpenseLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'expense_id',
        'line_number',
        'description',

        /*
         * La classificazione della riga: CHE COSA e' questo bene.
         *
         * Separata dall'imputazione (su quale voce di piano va), perche' sono
         * due informazioni diverse: tenerle insieme obbligherebbe a inventare
         * una voce di piano per poter classificare una riga.
         */
        'expense_taxonomy_subcategory_id',
        'classification_source',
        'classification_confidence',

        'quantity',
        'unit_price',
        'total',
        'vat_rate',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'quantity' => 'float',
            'unit_price' => 'float',
            'total' => 'float',
            'vat_rate' => 'float',
        ];
    }

    /** @return HasMany<ExpenseLineAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(ExpenseLineAllocation::class);
    }

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'expense_taxonomy_subcategory_id');
    }

    /**
     * Quanto di questa riga e' imputato, contando solo le imputazioni
     * CONFERMATE.
     *
     * Le proposte non contano: se contassero, una riga con una proposta
     * dell'AI risulterebbe imputata e il totale «non imputato» direbbe zero
     * su una fattura che nessuno ha ancora guardato.
     */
    public function allocatedAmount(): float
    {
        return round((float) $this->allocations()->confirmed()->sum('amount'), 2);
    }

    /**
     * Quanto resta senza destinazione.
     *
     * Resta VISIBILE come tale: azzerarlo d'ufficio, o ripartirlo in
     * proporzione, produrrebbe un totale che quadra su numeri che nessuno ha
     * scelto - e l'ente leggerebbe quei numeri come una dichiarazione
     * dell'impresa.
     */
    public function unallocatedAmount(): float
    {
        return round((float) ($this->total ?? 0) - $this->allocatedAmount(), 2);
    }

    public function isFullyAllocated(): bool
    {
        return abs($this->unallocatedAmount()) < 0.005;
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
