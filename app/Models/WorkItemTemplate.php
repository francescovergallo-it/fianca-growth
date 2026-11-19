<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un modello di attivita': cosa va fatto, quanto pesa, quanto prima scade.
 *
 * E' un dato e non codice: cosa serve per un bando lo sa chi lo lavora, non
 * chi scrive il programma. `grant_program_id` nullo e' il modello generico
 * dello studio, usato quando il bando non ne ha uno proprio - senza, ogni
 * bando nuovo partirebbe senza attivita' e la pratica resterebbe un blocco
 * unico assegnato a una persona sola.
 *
 * @property int $id
 * @property int|null $grant_program_id
 * @property string $title
 * @property string|null $description
 * @property string $category
 * @property int $weight
 * @property int $days_before_reference
 * @property int $sort_order
 */
class WorkItemTemplate extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'grant_program_id',
        'title',
        'description',
        'category',
        'weight',
        'days_before_reference',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'days_before_reference' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    public function isGeneric(): bool
    {
        return $this->grant_program_id === null;
    }
}
