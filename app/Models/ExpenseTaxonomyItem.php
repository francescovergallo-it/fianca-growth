<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Bene o servizio tipo: il terzo livello, opzionale.
 *
 * Serve alla **classificazione assistita**, non alla rendicontazione: una
 * pratica vive benissimo con categoria e sottocategoria. Qui stanno i
 * sinonimi e le parole chiave con cui una riga di fattura — «scaffalatura
 * metallica 5 ripiani» — si riconosce.
 *
 * Perché il riconoscimento per parole chiave esiste accanto all'AI
 * ----------------------------------------------------------------
 * Perché è **ripetibile e spiegabile**: a una classificazione sbagliata si può
 * rispondere «ha trovato la parola scaffalatura», e la si corregge
 * aggiungendo o togliendo una parola. Dove basta, costa zero e non manda
 * niente a un provider esterno.
 *
 * @property int $id
 * @property int $expense_taxonomy_subcategory_id
 * @property string $name
 * @property string|null $description
 * @property array<int, string>|null $synonyms
 * @property array<int, string>|null $keywords
 * @property int $sort_order
 * @property bool $is_active
 */
class ExpenseTaxonomyItem extends Model
{
    protected $fillable = [
        'expense_taxonomy_subcategory_id',
        'name',
        'description',
        'synonyms',
        'keywords',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'synonyms' => 'array',
            'keywords' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'expense_taxonomy_subcategory_id');
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Tutti i termini con cui questa voce si riconosce.
     *
     * Nome, sinonimi e parole chiave in un elenco solo, minuscoli e senza
     * duplicati: chi cerca non deve sapere in quale dei tre campi una parola
     * è stata scritta.
     *
     * @return array<int, string>
     */
    public function searchTerms(): array
    {
        $termini = array_merge(
            [$this->name],
            (array) ($this->synonyms ?? []),
            (array) ($this->keywords ?? [])
        );

        $normalizzati = [];

        foreach ($termini as $termine) {
            $termine = Str::lower(trim((string) $termine));

            if ($termine !== '') {
                $normalizzati[$termine] = $termine;
            }
        }

        return array_values($normalizzati);
    }

    /**
     * Questo testo contiene uno dei termini della voce?
     *
     * Confronto su parola intera e non su sottostringa: «arredo» dentro
     * «riarredo» non è una corrispondenza, e una corrispondenza falsa in
     * classificazione costa più di una mancata - perché la prima passa
     * inosservata e la seconda finisce nella coda da abbinare.
     */
    public function matches(string $testo): bool
    {
        $testo = Str::lower($testo);

        foreach ($this->searchTerms() as $termine) {
            if ($termine === '') {
                continue;
            }

            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($termine, '/').'(?![\p{L}\p{N}])/u';

            if (preg_match($pattern, $testo) === 1) {
                return true;
            }
        }

        return false;
    }
}
