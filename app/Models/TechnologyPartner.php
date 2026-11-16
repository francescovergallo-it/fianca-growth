<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Partner tecnologico: una soluzione o un fornitore proponibile per un
 * bisogno dell'azienda (es. recupero degli scarti produttivi).
 *
 * SOLO DATI in questa fase, nessuna logica di abbinamento: serve in futuro al
 * dossier TecnoNidi e ai temi ESG / economia circolare. Le chiavi in
 * `need_categories` e `tags` sono le stesse usate sui bandi, cosi' il
 * confronto sara' possibile senza migrazioni.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $website
 * @property string|null $description
 * @property array<int, string>|null $need_categories
 * @property array<int, string>|null $tags
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $notes
 * @property bool $is_active
 */
class TechnologyPartner extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'website',
        'description',
        'need_categories',
        'tags',
        'contact_name',
        'contact_email',
        'notes',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'need_categories' => 'array',
            'tags' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<TechnologyPartner>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Partner che servono una categoria di bisogno.
     *
     * @param  Builder<TechnologyPartner>  $query
     */
    #[Scope]
    protected function forNeedCategory(Builder $query, string $category): void
    {
        // Ricerca testuale sul JSON: funziona su SQLite e MySQL senza
        // estensioni, e l'elenco dei partner e' di poche decine di righe.
        $query->active()->where('need_categories', 'like', '%"'.$category.'"%');
    }
}
