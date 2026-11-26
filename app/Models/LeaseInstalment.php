<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un canone del piano di leasing.
 *
 * Il piano deve risultare DAL CONTRATTO: `source_document_id` lo dice. Un
 * piano inserito a mano senza il contratto che lo conferma e' una
 * dichiarazione dell'operatore su numeri che l'ente leggera' come dell'impresa.
 *
 * `is_eligible` e' NULLABLE di proposito: quali canoni siano rendicontabili
 * dipende dal bando, e dare per ammissibile ogni canone gonfierebbe la
 * rendicontazione con quote che il bando esclude - interessi, maxicanone,
 * riscatto.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $procurement_id
 * @property int $number
 * @property Carbon|null $due_date
 * @property float $amount
 * @property string $status
 * @property bool|null $is_eligible
 * @property int|null $source_document_id
 */
class LeaseInstalment extends Model
{
    use BelongsToTenant;

    public const STATUS_EXPECTED = 'atteso';

    public const STATUS_PAID = 'pagato';

    public const STATUS_NOT_ELIGIBLE = 'non_ammissibile';

    protected $fillable = [
        'tenant_id',
        'procurement_id',
        'number',
        'due_date',
        'amount',
        'status',
        'is_eligible',
        'eligibility_note',
        'source_document_id',
        'expense_payment_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'amount' => 'float',
            'is_eligible' => 'boolean',
        ];
    }

    /** @return BelongsTo<Procurement, $this> */
    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'source_document_id');
    }

    /** @return BelongsTo<ExpensePayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ExpensePayment::class, 'expense_payment_id');
    }

    /**
     * Il canone e' scaduto e non pagato?
     *
     * Senza data di scadenza la risposta e' NO: un canone senza data non e'
     * in ritardo, e dichiararlo tale produrrebbe un avviso su un piano
     * incompleto invece che su un pagamento mancato - due problemi diversi,
     * che si risolvono in due modi diversi.
     */
    public function isOverdue(?Carbon $riferimento = null): bool
    {
        if ($this->due_date === null || $this->status === self::STATUS_PAID) {
            return false;
        }

        return $this->due_date->lessThan($riferimento ?? Carbon::today());
    }

    /**
     * Il tenant si deriva dall'acquisto.
     */
    protected static function booted(): void
    {
        static::creating(function (self $riga): void {
            if (blank($riga->tenant_id) && filled($riga->procurement_id)) {
                $tenant = Procurement::withoutTenancy()
                    ->whereKey($riga->procurement_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $riga->tenant_id = (string) $tenant;
                }
            }
        });
    }
}
