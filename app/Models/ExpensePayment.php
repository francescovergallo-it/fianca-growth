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
 * @property string|null $payer_name
 * @property string|null $beneficiary_name
 * @property string|null $payment_reason
 * @property string $verification_status
 * @property bool $has_invoice_reference
 */
class ExpensePayment extends Model
{
    use HasFactory;

    public const VERIFICATION_PENDING = 'da_verificare';

    public const VERIFICATION_VERIFIED = 'verificato';

    public const VERIFICATION_REJECTED = 'respinto';

    /**
     * Lo stato di verifica predefinito, anche IN MEMORIA.
     *
     * Il default del database non si vede sull'oggetto appena creato: il
     * codice che legge `verification_status` subito dopo `create()` trovava
     * null, e `null !== 'verificato'` e' vero per caso. Un controllo che
     * funziona per caso smette di funzionare quando qualcuno lo scrive meglio.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'verification_status' => self::VERIFICATION_PENDING,
    ];

    protected $fillable = [
        'expense_id',
        'paid_at',
        'amount',
        'method',
        'bank_reference',

        /*
         * Ordinante e beneficiario.
         *
         * Un bonifico pagato da un conto che non e' dell'impresa, o a un
         * soggetto che non e' il fornitore, non e' ammissibile: senza i due
         * nomi quel controllo non si puo' fare.
         */
        'payer_name',
        'beneficiary_name',

        // Il testo della causale: «c'era il CUP» detto a memoria non e' una
        // prova.
        'payment_reason',

        'verification_status',
        'verified_by',
        'verified_at',
        'verification_note',

        'has_grant_reference',
        'has_invoice_reference',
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
            'has_invoice_reference' => 'boolean',
            'verified_at' => 'datetime',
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
     * Il riferimento di esecuzione c'è?
     *
     * CRO/TRN per un bonifico: lo assegna la banca DOPO l'esecuzione, ed è
     * l'unico dato che distingue una disposizione da un pagamento avvenuto.
     */
    public function hasExecutionReference(): bool
    {
        return filled($this->bank_reference);
    }

    public function isVerified(): bool
    {
        return $this->verification_status === self::VERIFICATION_VERIFIED;
    }

    /**
     * Si può considerare verificato?
     *
     * Il CRO/TRN è una **condizione**, non un'opinione: lo assegna la banca
     * dopo l'esecuzione, ed è l'unico dato che distingue una disposizione da
     * un pagamento eseguito. Senza, il bonifico potrebbe essere stato revocato
     * o non avere fondi, e rendicontarlo significa dichiarare una spesa che
     * forse non è mai partita.
     *
     * Permettere la verifica comunque trasformerebbe «verificato» in «qualcuno
     * ha cliccato».
     *
     * La condizione è «c'è un riferimento di esecuzione», non «c'è un CRO»:
     * per un assegno o una carta quel riferimento ha un altro nome.
     */
    public function mayBeVerified(): bool
    {
        return $this->hasExecutionReference();
    }

    /**
     * Che cosa manca per poterlo verificare.
     */
    public function missingForVerification(): ?string
    {
        if ($this->hasExecutionReference()) {
            return null;
        }

        return 'Serve la contabile del bonifico eseguito con CRO/TRN: una disposizione '
            .'inserita e non ancora eseguita non vale come prova.';
    }

    /**
     * @return array<string, string>
     */
    public static function verificationOptions(): array
    {
        return [
            self::VERIFICATION_PENDING => 'Da verificare',
            self::VERIFICATION_VERIFIED => 'Verificato',
            self::VERIFICATION_REJECTED => 'Respinto',
        ];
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
