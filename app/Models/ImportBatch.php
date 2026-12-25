<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un import di documenti in una pratica.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property string $source
 * @property string $source_label
 * @property string $status
 * @property int $files_imported
 * @property int $files_skipped
 * @property int|null $document_intake_id
 * @property ?int $created_by
 * @property ?Carbon $confirmed_at
 * @property ?Carbon $cancelled_at
 * @property ?string $cancel_note
 */
class ImportBatch extends Model
{
    use BelongsToTenant;

    public const SOURCE_FOLDER = 'cartella';

    public const SOURCE_DRIVE = 'drive';

    public const STATUS_PENDING = 'da_confermare';

    public const STATUS_CONFIRMED = 'confermato';

    public const STATUS_CANCELLED = 'annullato';

    public const STATUSES = [
        self::STATUS_PENDING => 'Da confermare',
        self::STATUS_CONFIRMED => 'Confermato',
        self::STATUS_CANCELLED => 'Annullato',
    ];

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'document_intake_id',
        'source',
        'source_label',
        'status',
        'files_imported',
        'files_skipped',
        'created_by',
        'confirmed_by',
        'confirmed_at',
        'cancelled_by',
        'cancelled_at',
        'cancel_note',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'files_imported' => 0,
        'files_skipped' => 0,
    ];

    protected function casts(): array
    {
        return [
            'files_imported' => 'integer',
            'files_skipped' => 'integer',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<GrantApplication, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /**
     * I documenti dell'import, compresi quelli già eliminati: l'annullamento
     * deve sapere anche quanti ne sono stati tolti a mano.
     *
     * @return HasMany<ClientDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
