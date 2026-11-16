<?php

namespace App\Models;

use App\Enums\CompanySizeClass;
use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Quanto copre il bando: percentuale e/o massimale.
 *
 * Tabella a sé e non colonne sul bando perché l'intensità varia per dimensione
 * d'impresa e per capitolo di spesa. Le due colonne nullable significano «vale
 * per tutte» e «vale per tutti»: la regola più specifica vince.
 *
 * @property int $id
 * @property int $grant_program_id
 * @property int|null $grant_expense_category_id
 * @property CompanySizeClass|null $company_size
 * @property float|null $percentage
 * @property float|null $max_amount
 * @property string|null $notes
 * @property ValidationState|null $validation_state
 * @property int|null $validated_by
 * @property Carbon|null $validated_at
 * @property-read GrantProgram|null $program
 * @property-read GrantExpenseCategory|null $expenseCategory
 */
class GrantAidIntensity extends Model
{
    use HasFactory;

    protected $fillable = [
        'grant_program_id',
        'grant_expense_category_id',
        'company_size',
        'percentage',
        'max_amount',
        'notes',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'company_size' => CompanySizeClass::class,
            'percentage' => 'float',
            'max_amount' => 'float',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'grant_expense_category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Quanto è specifica questa intensità.
     *
     * Serve a scegliere fra più righe applicabili: fra «media impresa su
     * macchinari» e «qualunque impresa su qualunque capitolo» vince la prima.
     */
    public function specificity(): int
    {
        return ($this->company_size !== null ? 2 : 0)
            + ($this->grant_expense_category_id !== null ? 1 : 0);
    }

    public function describe(): string
    {
        $parts = [];

        if ($this->percentage !== null) {
            $parts[] = rtrim(rtrim(number_format($this->percentage, 2, ',', '.'), '0'), ',').'%';
        }

        if ($this->max_amount !== null) {
            $parts[] = 'max '.number_format($this->max_amount, 2, ',', '.').' EUR';
        }

        return $parts === [] ? 'Intensità non indicata' : implode(' · ', $parts);
    }
}
