<?php

namespace App\Models;

use App\Enums\GrantApplicationStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una richiesta di documento fatta al cliente.
 *
 * Non è un documento e non è un requisito di bando: è **l'atto della
 * richiesta**, con data, scadenza e solleciti. Serve a rispondere alla domanda
 * che arriva quando una pratica si chiude male — «ma voi me l'avevate
 * chiesto?» — con una data invece che con un ricordo.
 *
 * @property int $id
 * @property int $client_id
 * @property int|null $grant_application_id
 * @property int|null $document_type_id
 * @property string $title
 * @property string $status
 * @property Carbon|null $due_at
 * @property Carbon|null $requested_at
 * @property string|null $instructions
 * @property string|null $resolution_note
 * @property int $reminder_count
 * @property Carbon|null $last_reminder_at
 * @property Carbon|null $fulfilled_at
 */
class DocumentRequest extends Model
{
    use BelongsToTenant;

    /** Chiesto, non ancora arrivato. */
    public const STATUS_PENDING = 'pending';

    /** Il documento è arrivato: si chiude da sé quando entra in archivio. */
    public const STATUS_RECEIVED = 'received';

    /** Non serve più: lo decide una persona e scrive perché. */
    public const STATUS_WAIVED = 'waived';

    /** Chiesto per errore. Distinto da «non serve più»: la storia è diversa. */
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'In attesa',
        self::STATUS_RECEIVED => 'Ricevuto',
        self::STATUS_WAIVED => 'Non più necessario',
        self::STATUS_CANCELLED => 'Annullata',
    ];

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'document_type_id',
        'title',
        'instructions',
        'status',
        'due_at',
        'requested_by',
        'requested_at',
        'reminder_count',
        'last_reminder_at',
        'fulfilled_document_id',
        'fulfilled_at',
        'resolution_note',
        'resolved_by',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'date',
            'requested_at' => 'datetime',
            'last_reminder_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'reminder_count' => 'integer',
        ];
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

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function fulfilledDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'fulfilled_document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Scaduta: chiesta, non arrivata, e la data è passata.
     *
     * `whereDate`/confronto su data e non su datetime: una richiesta con
     * scadenza **oggi** non è in ritardo, scade a fine giornata.
     */
    public function isOverdue(?Carbon $reference = null): bool
    {
        if (! $this->isPending() || $this->due_at === null) {
            return false;
        }

        return $this->due_at->lt(($reference ?? Carbon::today())->startOfDay());
    }

    public function daysOverdue(?Carbon $reference = null): ?int
    {
        if (! $this->isOverdue($reference)) {
            return null;
        }

        return (int) $this->due_at->diffInDays($reference ?? Carbon::today());
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Servono ancora: la pratica che le ha fatte nascere non è conclusa.
     */
    #[Scope]
    protected function stillNeeded(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('grant_application_id')
            ->orWhereHas('application', fn ($a) => $a->whereIn('status', array_column(GrantApplicationStatus::open(), 'value'))));
    }

    /**
     * Scadute a una certa data.
     */
    #[Scope]
    protected function overdue(Builder $query, ?Carbon $reference = null): void
    {
        $query->where('status', self::STATUS_PENDING)
            ->whereNotNull('due_at')
            ->whereDate('due_at', '<', ($reference ?? Carbon::today())->toDateString());
    }
}
