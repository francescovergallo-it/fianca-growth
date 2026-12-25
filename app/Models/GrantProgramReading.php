<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A che punto è la lettura dei documenti di un bando. Una riga per bando.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $status
 * @property string|null $error
 * @property array<int, array{title: string, url?: string|null, reason: string}>|null $problems
 * @property float|null $estimated_cost spesa stimata, solo se la lettura aspetta un sì
 * @property int|null $requested_by
 * @property Carbon|null $finished_at
 * @property Carbon|null $updated_at
 * @property-read User|null $requester
 */
class GrantProgramReading extends Model
{
    use BelongsToTenant;

    public const QUEUED = 'in_coda';

    public const DOWNLOADING = 'download';

    public const READING = 'lettura';

    public const TO_CONFIRM = 'da_confermare';

    public const FAILED = 'errore';

    public const LABELS = [
        self::QUEUED => 'In coda',
        self::DOWNLOADING => 'Sto scaricando i documenti',
        self::READING => 'Sto leggendo i documenti',
        self::TO_CONFIRM => 'Da confermare',
        self::FAILED => 'Lettura non riuscita',
    ];

    public const RUNNING = [self::QUEUED, self::DOWNLOADING, self::READING];

    /** Dopo questi minuti senza passi avanti il lavoro è perso, e si può riprovare. */
    public const STALE_MINUTES = 45;

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'status', 'error', 'problems', 'estimated_cost', 'requested_by', 'finished_at',
    ];

    protected function casts(): array
    {
        return ['problems' => 'array', 'estimated_cost' => 'float', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true)
            && $this->updated_at?->gt(Carbon::now()->subMinutes(self::STALE_MINUTES)) === true;
    }
}
