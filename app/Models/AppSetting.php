<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $key
 * @property string|null $value
 * @property bool $is_encrypted
 * @property string $group
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AppSetting extends Model
{
    /**
     * Lo scope di piattaforma: la riserva valida per tutti gli studi.
     *
     * Una stringa e non NULL, per una ragione che si vede solo su MariaDB: un
     * indice unico accetta piu' NULL, quindi `(NULL, 'mail.host')` potrebbe
     * esistere in due copie e il valore in vigore sarebbe deciso dal caso.
     */
    public const PLATFORM = '*';

    protected $fillable = [
        'tenant_id',
        'key',
        'value',
        'is_encrypted',
        'group',
        'updated_by',
    ];

    /**
     * Il valore grezzo non va esposto: per i segreti è un testo cifrato,
     * ma nemmeno i non-segreti servono al frontend in questa forma.
     */
    protected $hidden = [
        'value',
    ];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
