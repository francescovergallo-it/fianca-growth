<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fornitore di un'azienda.
 *
 * Per cliente e non globale: la stessa partita IVA può essere fornitore di due
 * aziende diverse, e un'anagrafica condivisa farebbe trasparire da chi compra
 * un cliente verso chi guarda l'altro.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property string $name
 * @property string|null $vat_number
 * @property string|null $fiscal_code
 * @property string $country
 * @property string|null $address
 * @property string|null $city
 * @property string|null $province
 * @property string|null $postal_code
 * @property string|null $email
 * @property string|null $phone
 * @property string $source
 * @property string|null $notes
 * @property-read Client|null $client
 */
class Supplier extends Model
{
    use BelongsToTenant;
    use HasFactory;

    /** Inserito a mano da un operatore. */
    public const SOURCE_MANUAL = 'manual';

    /** Creato dall'import di una fattura elettronica. */
    public const SOURCE_FATTURAPA = 'fatturapa';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'name',
        'vat_number',
        'fiscal_code',
        'country',
        'address',
        'city',
        'province',
        'postal_code',
        'email',
        'phone',
        'source',
        'notes',
        'created_by',
    ];

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<InvestmentPlanItem, $this> */
    public function planItems(): HasMany
    {
        return $this->hasMany(InvestmentPlanItem::class);
    }

    /**
     * Partita IVA normalizzata per il confronto.
     *
     * Le fatture elettroniche la scrivono con e senza prefisso «IT», con
     * spazi e con punti. Confrontare le stringhe grezze creerebbe un
     * fornitore nuovo a ogni variante di scrittura, e lo stesso fornitore
     * comparirebbe tre volte sulla bussola.
     */
    public static function normalizeVatNumber(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));

        // «IT03288020732» e «03288020732» sono lo stesso soggetto.
        if (str_starts_with($clean, 'IT') && strlen($clean) === 13) {
            $clean = substr($clean, 2);
        }

        return $clean === '' ? null : $clean;
    }

    public function describe(): string
    {
        return $this->vat_number !== null
            ? $this->name.' (P.IVA '.$this->vat_number.')'
            : $this->name;
    }
}
