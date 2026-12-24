<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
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
 * @property string|null $content_hash impronta di quello che si è inviato, o si stava inviando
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

    /** Il file è stato eliminato in Growth: la copia va tolta. */
    public const REMOVING = 'da_togliere';

    public const REMOVED = 'tolto';

    public const NOT_REMOVED = 'non_tolto';

    /** Dopo questi minuti un'attesa è un lavoro perso, e si può riprovare. */
    private const STALE_MINUTES = 60;

    protected $fillable = [
        'tenant_id', 'source_type', 'source_id', 'status', 'error', 'drive_file_id', 'content_hash', 'copied_at',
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
        return in_array($this->status, [self::FAILED, self::REMOVED], true)
            || ($this->status === self::PENDING
                && $this->updated_at?->lt(Carbon::now()->subMinutes(self::STALE_MINUTES)));
    }

    public function isBeingRemoved(): bool
    {
        return in_array($this->status, [self::REMOVING, self::REMOVED, self::NOT_REMOVED], true);
    }

    public function isRemovalUnderWay(): bool
    {
        return $this->status === self::REMOVING
            && $this->updated_at?->gte(Carbon::now()->subMinutes(self::STALE_MINUTES));
    }

    public function sourceWithTrashed(): ClientDocument|Expense|GrantProgramDocument|null
    {
        $class = Relation::getMorphedModel($this->source_type) ?? $this->source_type;

        return in_array($class, [ClientDocument::class, Expense::class, GrantProgramDocument::class], true)
            ? $class::query()->withoutGlobalScopes()->find($this->source_id)
            : null;
    }

    /** Un documento ufficiale di un bando: non appartiene a nessuna azienda. */
    public function isOfProgram(): bool
    {
        return $this->source_type === (new GrantProgramDocument)->getMorphClass();
    }

    public function clientWithTrashed(): ?Client
    {
        $source = $this->sourceWithTrashed();

        if ($source instanceof GrantProgramDocument) {
            return null;
        }

        $clientId = $source instanceof Expense
            ? $this->applicationOf($source)?->client_id
            : $source?->client_id;

        return $clientId === null ? null : Client::query()->withoutGlobalScopes()->find($clientId);
    }

    /**
     * La copia va tolta: in Growth è stato eliminato il file, la sua pratica o
     * l'azienda.
     */
    public function isOrphan(): bool
    {
        // I PDF dei bandi restano sempre sul Drive, anche se il bando si elimina.
        if ($this->isOfProgram()) {
            return false;
        }

        $source = $this->sourceWithTrashed();

        if (! ($source instanceof ClientDocument || $source instanceof Expense) || $source->trashed()) {
            return true;
        }

        if ($source instanceof Expense && ($this->applicationOf($source)?->trashed() ?? true)) {
            return true;
        }

        return $this->clientWithTrashed()?->trashed() ?? true;
    }

    /** Copia e rimozione dello stesso file non girano mai insieme. */
    public static function jobLockKey(int $id): string
    {
        return 'drive-copy:'.$id;
    }

    /** Due documenti con lo stesso contenuto possono condividere il file. */
    public function contentLockKey(): string
    {
        return 'drive-content:'.$this->tenant_id.':'.$this->content_hash;
    }

    private function applicationOf(Expense $expense): ?GrantApplication
    {
        return GrantApplication::query()->withoutGlobalScopes()->find($expense->grant_application_id);
    }

    public function url(): ?string
    {
        return $this->isOnDrive() && filled($this->drive_file_id)
            ? 'https://drive.google.com/file/d/'.rawurlencode((string) $this->drive_file_id).'/view'
            : null;
    }
}
