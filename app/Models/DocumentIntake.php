<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un lotto di file da riconoscere, prima che entrino in archivio.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $source
 * @property string $label
 * @property string|null $drive_folder_id
 * @property int|null $client_id
 * @property int|null $grant_application_id
 * @property string $status
 * @property string|null $run_token
 * @property Carbon|null $listed_at
 * @property string|null $error
 * @property list<string>|null $problems
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 * @property-read Client|null $client
 * @property-read GrantApplication|null $application
 */
class DocumentIntake extends Model
{
    use BelongsToTenant;

    public const SOURCE_DRIVE = 'drive';

    public const SOURCE_UPLOAD = 'caricamento';

    public const RUNNING = 'in_corso';

    public const READY = 'pronto';

    public const INTERRUPTED = 'interrotto';

    /** Dopo questi minuti senza passi avanti il lavoro è perso, e si può riprendere. */
    public const STALE_MINUTES = 15;

    protected $fillable = [
        'tenant_id', 'source', 'label', 'drive_folder_id', 'client_id', 'grant_application_id',
        'status', 'run_token', 'listed_at', 'error', 'problems', 'created_by',
    ];

    protected function casts(): array
    {
        return ['listed_at' => 'datetime', 'problems' => 'array'];
    }

    /** @return HasMany<DocumentIntakeFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(DocumentIntakeFile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING
            && $this->updated_at?->gt(Carbon::now()->subMinutes(self::STALE_MINUTES)) === true;
    }

    /** Si è fermato prima di finire. */
    public function isInterrupted(): bool
    {
        return $this->status === self::INTERRUPTED || ($this->status === self::RUNNING && ! $this->isRunning());
    }

    /**
     * Prima della conferma non si sa di chi sono i file: li vede chi ha creato
     * il lotto, e chi vede tutte le aziende.
     *
     * @param  Builder<DocumentIntake>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->visibleClientIds() !== null) {
            $query->where('created_by', $user->id);
        }
    }
}
