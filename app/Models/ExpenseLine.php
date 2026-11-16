<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 */
class ExpenseLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'expense_id',
        'line_number',
        'description',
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

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
