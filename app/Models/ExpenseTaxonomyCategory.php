<?php

namespace App\Models;

use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Categoria della tassonomia delle spese: il primo livello.
 *
 * Catalogo **comune a tutti i bandi**: è il linguaggio con cui si dice che
 * cosa è stato comprato, mentre i capitoli di spesa sono del singolo bando e
 * vi si mappano. Senza quel livello comune ogni classificazione ricomincia da
 * zero su ogni pratica.
 *
 * Non ha `tenant_id` di proposito: è un catalogo, come `document_types`.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int $sort_order
 * @property bool $is_active
 * @property ValidationState|null $validation_state
 */
class ExpenseTaxonomyCategory extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'sort_order',
        'is_active',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return HasMany<ExpenseTaxonomySubcategory, $this> */
    public function subcategories(): HasMany
    {
        return $this->hasMany(ExpenseTaxonomySubcategory::class)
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
     * Quante sottocategorie e quante voci dipendono da questa categoria.
     *
     * Serve a chi la vuole disattivare: una categoria con sottocategorie in
     * uso non va cancellata, e l'interfaccia deve poterlo dire prima.
     */
    public function usesCount(): int
    {
        return (int) $this->subcategories()->count();
    }
}
