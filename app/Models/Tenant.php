<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uno studio.
 *
 * Non usa `BelongsToTenant`: è l'entità che definisce il tenant, filtrarla per
 * tenant sarebbe circolare. Chi può leggere questa tabella lo decidono le
 * rotte (solo `role:admin`) e la policy.
 *
 * @property string $id
 * @property string $name
 * @property string|null $vat_number
 * @property bool $is_active
 * @property string|null $notes
 */
class Tenant extends Model
{
    use HasFactory;

    /** Chiave testuale: `tenant_id` è già una stringa su tutte le tabelle. */
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'vat_number',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'tenant_id');
    }

    /** @return HasMany<Client, $this> */
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class, 'tenant_id');
    }

    /**
     * Uno slug accettabile come identificatore di studio.
     *
     * Vincolato perché finisce in ventisette colonne e in confronti stringa:
     * uno spazio o una maiuscola di troppo produce due studi che sembrano lo
     * stesso e non lo sono.
     */
    public static function normalizeId(string $value): string
    {
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', mb_strtolower(trim($value)));
        $slug = trim((string) $slug, '-');

        return mb_substr($slug, 0, 64);
    }
}
