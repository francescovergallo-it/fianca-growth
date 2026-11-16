<?php

namespace App\Models;

use App\Enums\ClientAreaTextKind;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un testo dell'Area Cliente, in una versione precisa.
 *
 * Una versione pubblicata **non si modifica**: si pubblica una versione
 * nuova. La ragione non è di stile. Fra due anni la domanda sulla privacy non
 * sarà «il cliente ha accettato», sarà «cosa aveva accettato»: se il testo
 * della v1 è stato riscritto sul posto, l'accettazione registrata non prova
 * niente.
 *
 * @property int $id
 * @property string $tenant_id
 * @property ClientAreaTextKind $kind
 * @property string $slug
 * @property string $version
 * @property string $title
 * @property string $body
 * @property bool $requires_acceptance
 * @property Carbon|null $published_at
 * @property int $sort_order
 * @property int|null $created_by
 * @property int|null $updated_by
 *
 * Contatori presenti solo quando la query usa `withCount`: li usa l'elenco
 * dell'amministratore, e non esistono sul modello caricato normalmente.
 * @property int|null $accepted_count
 * @property int|null $declined_count
 */
class ClientAreaText extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'kind',
        'slug',
        'version',
        'title',
        'body',
        'requires_acceptance',
        'published_at',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ClientAreaTextKind::class,
            'requires_acceptance' => 'boolean',
            'published_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    /** @return HasMany<ClientAreaTextAcceptance, $this> */
    public function acceptances(): HasMany
    {
        return $this->hasMany(ClientAreaTextAcceptance::class);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * Un testo pubblicato è congelato.
     *
     * Il controllo sta qui e lo applica il service: un vincolo di database su
     * «modificabile solo se non pubblicata» richiederebbe un trigger, e un
     * trigger è una regola che nessuno trova leggendo il codice.
     */
    public function isEditable(): bool
    {
        return ! $this->isPublished();
    }

    /**
     * @param  Builder<ClientAreaText>  $query
     */
    #[Scope]
    protected function published(Builder $query): void
    {
        $query->whereNotNull('published_at');
    }

    /**
     * @param  Builder<ClientAreaText>  $query
     */
    #[Scope]
    protected function ofKind(Builder $query, ClientAreaTextKind $kind): void
    {
        $query->where('kind', $kind->value);
    }
}
