<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un pagamento di una fattura.
 *
 * Una fattura non pagata non si rendiconta: è per questo che i pagamenti sono
 * una tabella e non una colonna «pagata sì/no». I pagamenti rateali sono la
 * norma, e sapere quanto resta da pagare su una fattura già emessa cambia il
 * residuo della bussola.
 *
 * `has_grant_reference` registra se la causale del bonifico riporta il CUP o
 * il riferimento al bando. Alcuni bandi lo pretendono, e scoprirlo in
 * rendicontazione è troppo tardi per rifare il bonifico.
 *
 * @property int $id
 * @property int $expense_id
 * @property Carbon $paid_at
 * @property float $amount
 * @property string|null $method
 * @property string|null $bank_reference
 * @property bool $has_grant_reference
 * @property int|null $proof_document_id
 * @property string|null $notes
 */
class ExpensePayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'expense_id',
        'paid_at',
        'amount',
        'method',
        'bank_reference',
        'has_grant_reference',
        'proof_document_id',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'paid_at' => 'date',
            'amount' => 'float',
            'has_grant_reference' => 'boolean',
        ];
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function proofDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'proof_document_id');
    }

    /**
     * Metodi di pagamento tracciabili.
     *
     * I bandi pretendono quasi sempre un pagamento tracciabile: il contante
     * non è fra le opzioni perché registrarlo come metodo valido darebbe
     * l'impressione che sia rendicontabile.
     *
     * @return array<string, string>
     */
    public static function methodOptions(): array
    {
        return [
            'bonifico' => 'Bonifico bancario',
            'sepa' => 'Addebito SEPA / RID',
            'riba' => 'RiBa',
            'carta' => 'Carta aziendale',
            'assegno' => 'Assegno non trasferibile',
            'altro' => 'Altro (tracciabile)',
        ];
    }
}
