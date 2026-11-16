<?php

namespace App\Models;

use App\Enums\AidScheme;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Altro aiuto che insiste sugli stessi costi di questa pratica.
 *
 * Il sistema somma e avvisa quando l'intensità complessiva supera il massimo
 * configurato. La valutazione finale resta all'operatore: il cumulo non è
 * calcolabile senza leggere i due provvedimenti, e un avviso sbagliato che
 * blocca una pratica fa più danni di un avviso assente.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property string $description
 * @property string|null $authority
 * @property AidScheme $aid_scheme
 * @property float|null $amount
 * @property string|null $overlapping_costs_note
 */
class GrantApplicationCumulation extends Model
{
    use HasFactory;

    protected $fillable = [
        'grant_application_id',
        'description',
        'authority',
        'aid_scheme',
        'amount',
        'overlapping_costs_note',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'aid_scheme' => AidScheme::class,
            'amount' => 'float',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }
}
