<?php

namespace App\Models;

use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quanto scostamento è irrilevante, e per che cosa.
 *
 * «Entro 100 euro è irrilevante» è l'esempio della riunione, **non una norma**:
 * sta in tabella perché è una scelta dello studio, con la possibilità di un
 * override per bando. Dove non c'è una riga, ogni scostamento è rilevante.
 *
 * Perché il verso prudente è quello
 * ---------------------------------
 * Una soglia inventata fa passare in silenzio differenze che nessuno ha
 * accettato: il confronto dice «entro tolleranza», nessuno guarda, e la
 * differenza si scopre quando l'ente la contesta. Una soglia mancante fa
 * comparire un avviso in più, che si chiude in dieci secondi guardando i due
 * numeri.
 *
 * @property int $id
 * @property int|null $expense_taxonomy_category_id
 * @property int|null $expense_taxonomy_subcategory_id
 * @property int|null $grant_program_id
 * @property string $comparison
 * @property float|null $amount_threshold
 * @property float|null $percent_threshold
 * @property RuleSeverity $severity
 * @property string|null $note
 * @property bool $is_active
 * @property ValidationState|null $validation_state
 */
class ToleranceRule extends Model
{
    public const COMPARISON_AMOUNT = 'importo_assoluto';

    public const COMPARISON_PERCENT = 'percentuale';

    public const COMPARISON_BOTH = 'entrambi';

    /** @var array<string, string> */
    public const COMPARISONS = [
        self::COMPARISON_AMOUNT => 'Solo importo in euro',
        self::COMPARISON_PERCENT => 'Solo percentuale',
        self::COMPARISON_BOTH => 'Basta che una delle due sia rispettata',
    ];

    protected $fillable = [
        'expense_taxonomy_category_id',
        'expense_taxonomy_subcategory_id',
        'grant_program_id',
        'comparison',
        'amount_threshold',
        'percent_threshold',
        'severity',
        'note',
        'is_active',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_threshold' => 'float',
            'percent_threshold' => 'float',
            'severity' => RuleSeverity::class,
            'is_active' => 'boolean',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ExpenseTaxonomyCategory, $this> */
    public function taxonomyCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomyCategory::class, 'expense_taxonomy_category_id');
    }

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function taxonomySubcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'expense_taxonomy_subcategory_id');
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Quanto è specifica questa riga: serve a ordinare le risposte.
     *
     * Più alto vince. Bando + sottocategoria batte bando, che batte
     * sottocategoria, che batte categoria, che batte la riga generale. Senza
     * un ordine, la tolleranza applicata dipenderebbe da quale riga il
     * database restituisce prima — e cambierebbe senza che nessuno abbia
     * cambiato niente.
     */
    public function specificity(): int
    {
        $punti = 0;

        if ($this->grant_program_id !== null) {
            $punti += 4;
        }

        if ($this->expense_taxonomy_subcategory_id !== null) {
            $punti += 2;
        }

        if ($this->expense_taxonomy_category_id !== null) {
            $punti += 1;
        }

        return $punti;
    }

    /**
     * Uno scostamento rientra in questa tolleranza?
     *
     * `entrambi` significa che **basta una delle due** soglie: è la lettura
     * che la riunione ha dato dell'esempio, e la più generosa delle due
     * possibili. L'altra lettura — servono entrambe — renderebbe la
     * percentuale inutile su importi piccoli.
     */
    public function accepts(float $atteso, float $effettivo): bool
    {
        $scostamento = abs($effettivo - $atteso);

        $perImporto = $this->amount_threshold !== null
            && $scostamento <= (float) $this->amount_threshold;

        $perPercentuale = false;

        if ($this->percent_threshold !== null && abs($atteso) > 0.005) {
            $perPercentuale = ($scostamento / abs($atteso) * 100) <= (float) $this->percent_threshold;
        }

        return match ($this->comparison) {
            self::COMPARISON_AMOUNT => $perImporto,
            self::COMPARISON_PERCENT => $perPercentuale,
            default => $perImporto || $perPercentuale,
        };
    }

    /**
     * La riga descritta a parole, per la pagina e per gli avvisi.
     */
    public function describe(): string
    {
        $pezzi = [];

        if ($this->amount_threshold !== null) {
            $pezzi[] = number_format((float) $this->amount_threshold, 2, ',', '.').' €';
        }

        if ($this->percent_threshold !== null) {
            $pezzi[] = rtrim(rtrim(number_format((float) $this->percent_threshold, 2, ',', '.'), '0'), ',').'%';
        }

        if ($pezzi === []) {
            return 'Nessuna soglia impostata: ogni scostamento è rilevante.';
        }

        return sprintf(
            '%s (%s)',
            implode(' oppure ', $pezzi),
            self::COMPARISONS[$this->comparison] ?? $this->comparison
        );
    }
}
