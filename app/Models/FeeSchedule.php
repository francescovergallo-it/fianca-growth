<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Il listino di uno studio, per bando o predefinito.
 *
 * Percentuali, minimi e scaglioni si concordano fra colleghi e cambiano da
 * bando a bando: sono **dati**, non una formula nel codice. Scriverli in PHP
 * vorrebbe dire un rilascio per ogni nuovo accordo, e nessuno saprebbe più da
 * dove viene un numero in fattura.
 *
 * @property int $id
 * @property int|null $grant_program_id
 * @property string $name
 * @property float $setup_fee
 * @property float $success_fee_minimum
 * @property string $bracket_mode
 * @property bool|null $reporting_included
 * @property float|null $reporting_fee
 */
class FeeSchedule extends Model
{
    use BelongsToTenant;

    /** La percentuale dello scaglione si applica a TUTTO l'importo. */
    public const MODE_ON_TOTAL = 'on_total';

    /** Ogni scaglione si applica alla propria fetta, come l'IRPEF. */
    public const MODE_MARGINAL = 'marginal';

    /**
     * @var array<string, string>
     */
    public const MODE_LABELS = [
        self::MODE_ON_TOTAL => 'Percentuale sull\'intero importo',
        self::MODE_MARGINAL => 'Percentuale per scaglioni (come l\'IRPEF)',
    ];

    protected $fillable = [
        'tenant_id',
        'grant_program_id',
        'name',
        'setup_fee',
        'success_fee_minimum',
        'bracket_mode',
        'reporting_included',
        'reporting_fee',
        'notes',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'setup_fee' => 'float',
            'success_fee_minimum' => 'float',
            'reporting_included' => 'boolean',
            'reporting_fee' => 'float',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return HasMany<FeeBracket, $this> */
    public function brackets(): HasMany
    {
        return $this->hasMany(FeeBracket::class)->orderBy('from_amount');
    }

    /**
     * È il listino predefinito dello studio.
     */
    public function isDefault(): bool
    {
        return $this->grant_program_id === null;
    }

    public function modeLabel(): string
    {
        return self::MODE_LABELS[$this->bracket_mode] ?? $this->bracket_mode;
    }
}
