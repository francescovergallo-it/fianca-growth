<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * La copia su Drive di un file di Growth: a che punto è, e dove sta.
 *
 * L'originale resta sul server: questa riga non decide mai se un documento
 * esiste o si può scaricare.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $source_type
 * @property int $source_id
 * @property string $status
 * @property string|null $error
 * @property string|null $drive_file_id
 * @property Carbon|null $copied_at
 * @property Carbon|null $updated_at
 */
class DriveCopy extends Model
{
    use BelongsToTenant;

    public const PENDING = 'in_attesa';

    public const COPIED = 'copiato';

    public const FAILED = 'non_riuscito';

    /** Il file è arrivato dal Drive: si ricorda l'originale e non si ricopia. */
    public const FROM_DRIVE = 'dal_drive';

    /** Dopo questi minuti un'attesa è un lavoro perso, e si può riprovare. */
    private const STALE_MINUTES = 60;

    protected $fillable = [
        'tenant_id', 'source_type', 'source_id', 'status', 'error', 'drive_file_id', 'copied_at',
    ];

    protected function casts(): array
    {
        return ['copied_at' => 'datetime'];
    }

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function isOnDrive(): bool
    {
        return in_array($this->status, [self::COPIED, self::FROM_DRIVE], true);
    }

    public function canRetry(): bool
    {
        return $this->status === self::FAILED
            || ($this->status === self::PENDING
                && $this->updated_at?->lt(Carbon::now()->subMinutes(self::STALE_MINUTES)));
    }

    public function url(): ?string
    {
        return $this->isOnDrive() && filled($this->drive_file_id)
            ? 'https://drive.google.com/file/d/'.rawurlencode((string) $this->drive_file_id).'/view'
            : null;
    }
}
