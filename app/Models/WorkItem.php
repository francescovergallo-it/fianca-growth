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
 * Un'attività dell'istruttoria: un pezzo di pratica, con un peso.
 *
 * Il peso è quello che permette di dire «questa persona è piena» invece di
 * «questa persona ha otto pratiche»: otto pratiche possono essere due
 * settimane o due mesi.
 *
 * Fatto e verificato sono due stati diversi
 * -----------------------------------------
 * `completed_at` lo scrive chi esegue, `verified_at` chi controlla. Fonderli
 * in un solo campo significherebbe che il controllo lo fa chi ha fatto il
 * lavoro, cioè non si fa.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property string $title
 * @property int $weight
 * @property string $status
 * @property string|null $blocked_reason
 * @property int|null $assigned_to
 * @property Carbon|null $due_at
 * @property string $due_source
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $verified_at
 * @property string|null $description
 * @property string|null $notes
 */
class WorkItem extends Model
{
    use BelongsToTenant;

    public const STATUS_TODO = 'todo';

    public const STATUS_IN_PROGRESS = 'in_progress';

    /** Fermo per una causa esterna: è il dato che il supervisore cerca. */
    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_DONE = 'done';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_TODO => 'Da fare',
        self::STATUS_IN_PROGRESS => 'In corso',
        self::STATUS_BLOCKED => 'Bloccata',
        self::STATUS_DONE => 'Fatta',
        self::STATUS_CANCELLED => 'Annullata',
    ];

    /** Gli stati che occupano una persona: quelli che contano nel carico. */
    public const OPEN_STATUSES = [
        self::STATUS_TODO,
        self::STATUS_IN_PROGRESS,
        self::STATUS_BLOCKED,
    ];

    /** Scadenza calcolata dalla cascata. */
    public const DUE_DERIVED = 'derived';

    /** Scadenza scelta a mano: non si ricalcola. */
    public const DUE_MANUAL = 'manual';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'work_item_template_id',
        'title',
        'description',
        'category',
        'weight',
        'status',
        'blocked_reason',
        'assigned_to',
        'assigned_at',
        'assigned_by',
        'due_at',
        'due_source',
        'started_at',
        'completed_at',
        'completed_by',
        'verified_at',
        'verified_by',
        'verification_note',
        'sort_order',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'integer',
            'sort_order' => 'integer',
            'due_at' => 'date',
            'assigned_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Chi ha concluso l'attivita'.
     *
     * Distinto dall'incaricato: il lavoro puo' passare di mano, e le
     * statistiche devono contarlo a chi l'ha davvero chiuso.
     *
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Il modello da cui nasce, se nasce da un modello.
     *
     * Serve al ricalcolo delle scadenze: e' li' che stanno i giorni di
     * anticipo, e senza la relazione la cascata non saprebbe di quanto
     * spostare ogni attivita'.
     *
     * @return BelongsTo<WorkItemTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkItemTemplate::class, 'work_item_template_id');
    }

    /** @return HasMany<WorkItemHandover, $this> */
    public function handovers(): HasMany
    {
        return $this->hasMany(WorkItemHandover::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isDone(): bool
    {
        return $this->status === self::STATUS_DONE;
    }

    /**
     * Fatta ma non ancora controllata.
     *
     * È la coda del supervisore: senza questo stato intermedio, «fatto»
     * significherebbe «fatto e corretto», che è una promessa che nessuno ha
     * fatto.
     */
    public function awaitsVerification(): bool
    {
        return $this->isDone() && $this->verified_at === null;
    }

    /**
     * In ritardo: aperta e con la scadenza passata.
     *
     * Una scadenza **oggi** non è un ritardo: scade a fine giornata, e
     * segnalarla la mattina sposta l'attenzione su un lavoro che è ancora nei
     * tempi.
     */
    public function isLate(?Carbon $reference = null): bool
    {
        if (! $this->isOpen() || $this->due_at === null) {
            return false;
        }

        return $this->due_at->lt(($reference ?? Carbon::today())->startOfDay());
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', self::OPEN_STATUSES);
    }

    #[Scope]
    protected function assignedTo(Builder $query, int $userId): void
    {
        $query->where('assigned_to', $userId);
    }

    /**
     * Da controllare: fatte e non verificate.
     */
    #[Scope]
    protected function awaitingVerification(Builder $query): void
    {
        $query->where('status', self::STATUS_DONE)->whereNull('verified_at');
    }
}
