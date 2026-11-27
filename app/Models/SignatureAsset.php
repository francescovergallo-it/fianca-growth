<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Il timbro o la firma grafica di un cliente, cifrati sul disco.
 *
 * La riga non contiene l'immagine: contiene il percorso del file CIFRATO e
 * l'impronta dell'originale. Il file non si serve mai da un indirizzo
 * pubblico, non va all'AI, e dopo il caricamento il cliente non lo rivede.
 *
 * @property int $id
 * @property int $client_id
 * @property string $kind
 * @property string $disk
 * @property string $path
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $plain_sha256
 * @property string $uploaded_via
 * @property ?int $uploaded_by
 * @property ?Carbon $revoked_at
 * @property ?string $revoke_reason
 */
class SignatureAsset extends Model
{
    use BelongsToTenant;

    public const KIND_STAMP = 'timbro';

    public const KIND_SIGNATURE = 'firma';

    public const KINDS = [
        self::KIND_STAMP => 'Timbro',
        self::KIND_SIGNATURE => 'Firma (grafica)',
    ];

    public const VIA_CLIENT = 'cliente';

    public const VIA_STUDIO = 'studio';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'kind',
        'disk',
        'path',
        'mime_type',
        'size_bytes',
        'plain_sha256',
        'uploaded_via',
        'uploaded_by',
        'revoked_at',
        'revoked_by',
        'revoke_reason',
    ];

    /**
     * Il percorso del file cifrato non esce mai in una risposta JSON.
     *
     * @var list<string>
     */
    protected $hidden = ['disk', 'path', 'plain_sha256'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<SignatureUsage, $this> */
    public function usages(): HasMany
    {
        return $this->hasMany(SignatureUsage::class);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
