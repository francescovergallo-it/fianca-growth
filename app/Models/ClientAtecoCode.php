<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un codice ATECO secondario di un'azienda o di una sua unità locale.
 *
 * Il principale sta su `clients.ateco_code` (visura) e
 * `clients.ateco_effective_code` (quello reale). Qui stanno gli altri: una
 * tabella e non una colonna JSON perché il matching con i bandi li interroga,
 * e un confronto su un JSON non usa indici.
 *
 * @property int $id
 * @property int $client_id
 * @property int|null $client_site_id
 * @property string $code
 * @property bool $is_primary
 */
class ClientAtecoCode extends Model
{
    use BelongsToTenant;

    public const SOURCE_VISURA = 'visura';

    public const SOURCE_DECLARED = 'dichiarato';

    public const SOURCE_INVOICES = 'fatture';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'client_site_id',
        'code',
        'description',
        'is_primary',
        'source',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<ClientSite, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(ClientSite::class, 'client_site_id');
    }
}
