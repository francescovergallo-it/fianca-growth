<?php

namespace App\Models;

use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Il ponte fra il capitolo di spesa di un bando e la tassonomia comune.
 *
 * Qui vive l'**ammissibilità per bando**, e qui deve vivere: una
 * sottocategoria ammissibile in un bando può non esserlo in un altro, e la
 * differenza non si deduce da niente — sta nell'Avviso. Un flag
 * «ammissibile» sulla sottocategoria avrebbe significato «ammissibile
 * sempre», che è falso e, soprattutto, invisibile: nessuno va a rileggere un
 * campo che sembra già deciso.
 *
 * La riga generica e quella specifica
 * -----------------------------------
 * Senza sottocategoria la riga vale per **tutta** la categoria della
 * tassonomia; con sottocategoria vale per quella sola e **vince** sulla
 * generica. Serve per il caso «la categoria sì, ma questa voce no», che è il
 * caso che fa cadere le domande.
 *
 * @property int $id
 * @property int $grant_expense_category_id
 * @property int $expense_taxonomy_category_id
 * @property int|null $expense_taxonomy_subcategory_id
 * @property bool $is_eligible
 * @property string|null $eligibility_note
 * @property string|null $source_reference
 * @property ValidationState|null $validation_state
 */
class GrantExpenseCategoryMapping extends Model
{
    protected $fillable = [
        'grant_expense_category_id',
        'expense_taxonomy_category_id',
        'expense_taxonomy_subcategory_id',
        'is_eligible',
        'eligibility_note',
        'source_reference',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_eligible' => 'boolean',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function grantCategory(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'grant_expense_category_id');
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

    /**
     * Questa riga riguarda una sola sottocategoria?
     *
     * Le righe specifiche vincono su quelle generiche: la domanda serve a
     * ordinare le risposte, non a descriverle.
     */
    public function isSpecific(): bool
    {
        return $this->expense_taxonomy_subcategory_id !== null;
    }
}
