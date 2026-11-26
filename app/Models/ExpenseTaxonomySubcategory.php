<?php

namespace App\Models;

use App\Enums\ExpenseNature;
use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sottocategoria: il livello su cui si classifica davvero.
 *
 * Porta i tre dati che fanno lavorare il resto della rendicontazione:
 *
 * - la **natura** (bene fisico, servizio, software, opera, leasing), da cui
 *   dipende quali documenti servono: il DDT per un bene, non per un software;
 * - i **titoli tecnici possibili**, che generano un *suggerimento* quando la
 *   voce entra nel piano. Una tettoia PUÒ richiedere una SCIA; trasformarlo in
 *   obbligo automatico aprirebbe pratiche edilizie su interventi in edilizia
 *   libera;
 * - la **tolleranza predefinita** sugli scostamenti, che resta nulla finché
 *   qualcuno non la decide: «entro 100 euro è irrilevante» è una scelta dello
 *   studio, non una norma, e inventarla farebbe passare in silenzio differenze
 *   che nessuno ha accettato.
 *
 * @property int $id
 * @property int $expense_taxonomy_category_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property ExpenseNature $nature
 * @property array<int, string>|null $potential_technical_requirements
 * @property float|null $default_tolerance_amount
 * @property float|null $default_tolerance_percent
 * @property int $sort_order
 * @property bool $is_active
 * @property ValidationState|null $validation_state
 * @property string|null $notes
 */
class ExpenseTaxonomySubcategory extends Model
{
    protected $fillable = [
        'expense_taxonomy_category_id',
        'code',
        'name',
        'description',
        'nature',
        'potential_technical_requirements',
        'default_tolerance_amount',
        'default_tolerance_percent',
        'sort_order',
        'is_active',
        'validation_state',
        'validated_by',
        'validated_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'nature' => ExpenseNature::class,
            'potential_technical_requirements' => 'array',
            'default_tolerance_amount' => 'float',
            'default_tolerance_percent' => 'float',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ExpenseTaxonomyCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomyCategory::class, 'expense_taxonomy_category_id');
    }

    /** @return HasMany<ExpenseTaxonomyItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ExpenseTaxonomyItem::class)
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /** @return HasMany<GrantExpenseCategoryMapping, $this> */
    public function mappings(): HasMany
    {
        return $this->hasMany(GrantExpenseCategoryMapping::class);
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Ha una tolleranza dichiarata?
     *
     * Serve a distinguere «entro 100 euro è irrilevante» da «nessuno ha
     * deciso»: nel secondo caso ogni scostamento resta rilevante, che è il
     * verso prudente.
     */
    public function hasTolerance(): bool
    {
        return $this->default_tolerance_amount !== null
            || $this->default_tolerance_percent !== null;
    }

    /**
     * Uno scostamento rientra nella tolleranza dichiarata?
     *
     * Senza tolleranza dichiarata la risposta è **no**: un confronto senza
     * soglia non diventa «va bene tutto».
     */
    public function withinTolerance(float $atteso, float $effettivo): bool
    {
        if (! $this->hasTolerance()) {
            return abs($effettivo - $atteso) < 0.005;
        }

        $scostamento = abs($effettivo - $atteso);

        if ($this->default_tolerance_amount !== null
            && $scostamento <= (float) $this->default_tolerance_amount) {
            return true;
        }

        if ($this->default_tolerance_percent !== null && abs($atteso) > 0.005) {
            $percentuale = $scostamento / abs($atteso) * 100;

            if ($percentuale <= (float) $this->default_tolerance_percent) {
                return true;
            }
        }

        return false;
    }

    /**
     * I titoli tecnici che questa voce potrebbe far nascere.
     *
     * @return array<int, string>
     */
    public function potentialTechnicalRequirements(): array
    {
        return array_values(array_filter((array) ($this->potential_technical_requirements ?? [])));
    }
}
