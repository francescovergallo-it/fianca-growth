<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un obiettivo di fatturato: annuale, con quattro tappe.
 *
 * `user_id` nullo è l'obiettivo dello studio, che non è la somma di quelli
 * delle persone — quella somma di solito è più bassa, di proposito.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int|null $user_id
 * @property int $year
 * @property string $measure
 * @property float $amount
 * @property float|null $q1_amount
 * @property float|null $q2_amount
 * @property float|null $q3_amount
 * @property float|null $q4_amount
 * @property string|null $notes
 * @property-read User|null $user
 */
class SalesTarget extends Model
{
    use BelongsToTenant;

    /** Fatturato maturato: premia chi vende. */
    public const MEASURE_ACCRUED = 'accrued';

    /** Incassato: premia chi fa rientrare i soldi. */
    public const MEASURE_COLLECTED = 'collected';

    /**
     * @var array<string, string>
     */
    public const MEASURE_LABELS = [
        self::MEASURE_ACCRUED => 'Fatturato maturato',
        self::MEASURE_COLLECTED => 'Incassato',
    ];

    protected $fillable = [
        'tenant_id',
        'user_id',
        'year',
        'measure',
        'amount',
        'q1_amount',
        'q2_amount',
        'q3_amount',
        'q4_amount',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount' => 'float',
            'q1_amount' => 'float',
            'q2_amount' => 'float',
            'q3_amount' => 'float',
            'q4_amount' => 'float',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isStudioWide(): bool
    {
        return $this->user_id === null;
    }

    public function measureLabel(): string
    {
        return self::MEASURE_LABELS[$this->measure] ?? $this->measure;
    }

    /**
     * Le quattro tappe, come valori cumulati.
     *
     * Cumulati e non per trimestre: la domanda è «a che punto dovrei essere
     * oggi», e per risponderle serve il totale atteso da inizio anno. Con i
     * valori per trimestre chi legge deve sommare a mente, e a metà maggio
     * sbaglia.
     *
     * @return array<int, float|null> indicizzato 1..4
     */
    public function cumulativeMilestones(): array
    {
        $tappe = [
            1 => $this->q1_amount,
            2 => $this->q2_amount,
            3 => $this->q3_amount,
            4 => $this->q4_amount,
        ];

        $cumulato = [];
        $somma = 0.0;
        $qualcuna = false;

        foreach ($tappe as $trimestre => $valore) {
            if ($valore === null) {
                $cumulato[$trimestre] = null;

                continue;
            }

            $qualcuna = true;
            $somma += (float) $valore;
            $cumulato[$trimestre] = round($somma, 2);
        }

        return $qualcuna ? $cumulato : [1 => null, 2 => null, 3 => null, 4 => null];
    }

    /**
     * Quanto dovrebbe essere maturato a oggi, secondo le tappe.
     *
     * Null quando non ci sono tappe: in quel caso non si inventa una
     * proporzione sul tempo passato. «Siamo a maggio quindi dovresti essere al
     * 42%» è un calcolo che il sistema può fare e che non significa niente su
     * un anno in cui i bandi aprono a settembre — e detto con un numero
     * preciso verrebbe creduto.
     */
    public function expectedByNow(?Carbon $reference = null): ?float
    {
        $oggi = $reference ?? Carbon::today();

        if ($oggi->year !== $this->year) {
            // Anno chiuso: l'atteso è il totale. Anno futuro: niente.
            return $oggi->year > $this->year ? (float) $this->amount : null;
        }

        $cumulato = $this->cumulativeMilestones();

        $trimestreCorrente = (int) ceil($oggi->month / 3);

        // L'ultima tappa conclusa: dentro il trimestre in corso l'atteso è
        // quello della fine del trimestre precedente.
        for ($trimestre = $trimestreCorrente - 1; $trimestre >= 1; $trimestre--) {
            if ($cumulato[$trimestre] !== null) {
                return $cumulato[$trimestre];
            }
        }

        return null;
    }

    /**
     * Il trimestre di una data.
     */
    public static function quarterOf(Carbon $date): int
    {
        return (int) ceil($date->month / 3);
    }
}
