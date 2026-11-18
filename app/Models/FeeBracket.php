<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uno scaglione del listino: da quanto, fino a quanto, quale percentuale.
 *
 * `to_amount` nullo significa «oltre»: senza un modo di dire «e sopra questa
 * cifra», l'ultimo scaglione avrebbe un tetto, e le agevolazioni che lo
 * superano resterebbero senza percentuale.
 *
 * @property int $id
 * @property int $fee_schedule_id
 * @property float $from_amount
 * @property float|null $to_amount
 * @property float $percent
 */
class FeeBracket extends Model
{
    protected $fillable = [
        'fee_schedule_id',
        'from_amount',
        'to_amount',
        'percent',
    ];

    protected function casts(): array
    {
        return [
            'from_amount' => 'float',
            'to_amount' => 'float',
            'percent' => 'float',
        ];
    }

    /** @return BelongsTo<FeeSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class, 'fee_schedule_id');
    }

    /**
     * L'importo cade in questo scaglione.
     *
     * Il confronto sul limite superiore è **incluso**: uno scaglione «fino a
     * 50.000» comprende i 50.000 esatti. Escluderli lascerebbe l'importo
     * tondo - che è quello che compare nei contratti - in nessuno scaglione.
     */
    public function contains(float $amount): bool
    {
        if ($amount < $this->from_amount) {
            return false;
        }

        return $this->to_amount === null || $amount <= $this->to_amount;
    }
}
