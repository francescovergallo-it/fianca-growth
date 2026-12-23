<?php

namespace App\Models;

use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Capitolo di spesa di un bando (macchinari, innovazione, marketing,
 * consulenze…).
 *
 * È l'unità su cui si rendiconta: il fornitore può cambiare, il capitolo no.
 *
 * `threshold_group` è la colonna che rende le regole di quota un dato: più
 * capitoli con lo stesso gruppo vengono sommati, ed è così che «innovazione +
 * marketing ≥ 10% del totale» si configura invece di scriversi nel codice.
 *
 * @property int $id
 * @property int $grant_program_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property float|null $min_share_percent
 * @property float|null $max_share_percent
 * @property float|null $min_amount
 * @property float|null $max_amount
 * @property bool $counts_toward_threshold
 * @property string|null $threshold_group
 * @property int $sort_order
 * @property bool $is_active
 * @property ValidationState|null $validation_state
 * @property int|null $validated_by
 * @property Carbon|null $validated_at
 * @property-read GrantProgram|null $program
 */
class GrantExpenseCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'grant_program_id',
        'code',
        'name',
        'description',
        'min_share_percent',
        'max_share_percent',
        'min_amount',
        'max_amount',
        'counts_toward_threshold',
        'threshold_group',
        'sort_order',
        'is_active',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'min_share_percent' => 'float',
            'max_share_percent' => 'float',
            'min_amount' => 'float',
            'max_amount' => 'float',
            'counts_toward_threshold' => 'boolean',
            'is_active' => 'boolean',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /**
     * Codice e nome insieme: il codice da solo lo capisce chi ha scritto il
     * bando, il nome da solo non si ritrova nella modulistica.
     */
    public function label(): string
    {
        return implode(' — ', array_unique(array_filter([
            trim((string) $this->code),
            trim((string) $this->name),
        ])));
    }

    /**
     * I limiti del capitolo in euro, dato l'investimento totale.
     *
     * Percentuale e importo possono esserci entrambi: vale il più restrittivo,
     * cioè il massimo più basso e il minimo più alto.
     *
     * @return array{min: float|null, max: float|null}
     */
    public function limitsFor(float $total): array
    {
        $share = fn (?float $percent): ?float => $percent === null || $total <= 0
            ? null
            : round($total * $percent / 100, 2);

        $minimums = array_filter([$share($this->min_share_percent), $this->min_amount], fn (?float $v): bool => $v !== null);
        $maximums = array_filter([$share($this->max_share_percent), $this->max_amount], fn (?float $v): bool => $v !== null);

        return [
            'min' => $minimums === [] ? null : max($minimums),
            'max' => $maximums === [] ? null : min($maximums),
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return HasMany<GrantAidIntensity, $this> */
    public function aidIntensities(): HasMany
    {
        return $this->hasMany(GrantAidIntensity::class);
    }

    /** @return BelongsTo<User, $this> */
    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
