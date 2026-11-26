<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Un tipo di titolo abilitativo: SCIA, permesso di costruire, agibilità…
 *
 * È un catalogo, come i tipi di documento: i titoli che servono dipendono
 * dall'intervento, e non si possono prevedere tutti.
 *
 * `client_explanation` esiste perché «SCIA» non vuol dire niente a chi non fa
 * questo lavoro: un elenco di sigle in Area Cliente si traduce in una
 * telefonata per ogni riga.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string|null $client_explanation
 * @property int|null $typical_days
 * @property bool $is_active
 */
class TechnicalRequirementType extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'client_explanation',
        'typical_days',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'typical_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Il testo per il cliente, con un ripiego onesto.
     *
     * Se la spiegazione semplice manca si usa il nome tecnico, e **non** si
     * inventa una parafrasi: una spiegazione sbagliata di un titolo
     * abilitativo è peggio di una sigla da chiedere.
     */
    public function explanationForClient(): string
    {
        return filled($this->client_explanation)
            ? (string) $this->client_explanation
            : $this->name;
    }
}
