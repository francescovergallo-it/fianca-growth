<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un estratto conto caricato.
 *
 * Il file resta: una riga contestata si verifica sul documento, non sulla
 * trascrizione.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $disk
 * @property string $path
 * @property string $original_filename
 * @property string|null $file_hash
 * @property Carbon|null $period_from
 * @property Carbon|null $period_to
 * @property string $status
 * @property string|null $error
 * @property int $lines_count
 * @property int|null $uploaded_by
 * @property Carbon|null $read_at
 * @property-read Collection<int, BankStatementLine> $lines
 */
class BankStatement extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_READ = 'read';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'disk',
        'path',
        'original_filename',
        'file_hash',
        'period_from',
        'period_to',
        'status',
        'error',
        'lines_count',
        'uploaded_by',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'date',
            'period_to' => 'date',
            'read_at' => 'datetime',
            'lines_count' => 'integer',
        ];
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'In lettura',
            self::STATUS_READ => 'Letto',
            self::STATUS_FAILED => 'Non leggibile',
            default => $this->status,
        };
    }

    public function periodLabel(): string
    {
        if ($this->period_from === null && $this->period_to === null) {
            return 'periodo non indicato';
        }

        if ($this->period_from === null || $this->period_to === null) {
            return ($this->period_from ?? $this->period_to)->format('d/m/Y');
        }

        return $this->period_from->format('d/m/Y').' – '.$this->period_to->format('d/m/Y');
    }
}
