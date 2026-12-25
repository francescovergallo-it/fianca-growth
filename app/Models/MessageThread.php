<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Un filo di conversazione con il cliente.
 *
 * Tutto ciò che sta in un filo **il cliente lo vede**: non esistono messaggi
 * interni qui dentro, e la nota fra colleghi ha il suo posto altrove. È una
 * regola che si verifica guardando lo schema invece di leggere il codice che
 * lo usa.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int|null $grant_application_id
 * @property string $subject
 * @property string $status
 * @property int|null $assigned_to
 * @property int|null $opened_by
 * @property string $opened_side
 * @property Carbon|null $last_message_at
 * @property Carbon|null $client_read_at
 * @property Carbon|null $staff_read_at
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property-read Client|null $client
 * @property-read GrantApplication|null $application
 * @property-read User|null $assignee
 * @property-read ExpenseOpinion|null $opinion
 * @property-read Collection<int, ThreadMessage> $messages
 */
class MessageThread extends Model
{
    use BelongsToTenant;

    /** Aspetta una risposta dello studio. */
    public const STATUS_WAITING_STUDIO = 'waiting_studio';

    /** Lo studio ha risposto e aspetta il cliente. */
    public const STATUS_WAITING_CLIENT = 'waiting_client';

    public const STATUS_CLOSED = 'closed';

    public const SIDE_CLIENT = 'client';

    public const SIDE_STUDIO = 'studio';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'subject',
        'status',
        'assigned_to',
        'opened_by',
        'opened_side',
        'last_message_at',
        'client_read_at',
        'staff_read_at',
        'closed_at',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'client_read_at' => 'datetime',
            'staff_read_at' => 'datetime',
            'closed_at' => 'datetime',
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

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return HasOne<ExpenseOpinion, $this> */
    public function opinion(): HasOne
    {
        return $this->hasOne(ExpenseOpinion::class);
    }

    /** @return HasMany<ThreadMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ThreadMessage::class);
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /**
     * Lo stato, detto allo studio.
     */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_WAITING_STUDIO => 'Da rispondere',
            self::STATUS_WAITING_CLIENT => 'In attesa del cliente',
            self::STATUS_CLOSED => 'Chiuso',
            default => $this->status,
        };
    }

    /**
     * Lo stato, detto al cliente.
     *
     * «Da rispondere» allo studio significa che la palla è nostra; al cliente
     * la stessa riga va detta come «ci stiamo lavorando», perché «da
     * rispondere» letto da lui suona come una cosa che deve fare lui.
     */
    public function clientStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_WAITING_STUDIO => 'Ci stiamo lavorando',
            self::STATUS_WAITING_CLIENT => 'In attesa di una vostra risposta',
            self::STATUS_CLOSED => 'Chiuso',
            default => $this->status,
        };
    }

    /**
     * Ci sono messaggi che questo lato non ha ancora letto?
     */
    public function hasUnreadFor(string $side): bool
    {
        $letto = $side === self::SIDE_CLIENT ? $this->client_read_at : $this->staff_read_at;

        if ($this->last_message_at === null) {
            return false;
        }

        /*
         * L'ultimo messaggio scritto dal proprio lato non è «da leggere».
         *
         * Senza questo controllo, chi scrive vedrebbe il pallino di non letto
         * sul proprio messaggio — e un pallino che non si riesce a spegnere
         * si impara a ignorare.
         */
        $ultimo = $this->messages()->orderByDesc('id')->first();

        if ($ultimo !== null && $ultimo->side === $side) {
            return false;
        }

        return $letto === null || $letto->lt($this->last_message_at);
    }

    /**
     * I fili che aspettano una risposta dello studio.
     *
     * @param  Builder<MessageThread>  $query
     */
    #[Scope]
    protected function waitingStudio(Builder $query): void
    {
        $query->where('status', self::STATUS_WAITING_STUDIO);
    }

    /**
     * @param  Builder<MessageThread>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_WAITING_STUDIO, self::STATUS_WAITING_CLIENT]);
    }

    /**
     * Solo i fili dei clienti che questo utente vede.
     *
     * @param  Builder<MessageThread>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $visibili = $user->visibleClientIds();

        // null = nessun limite (chi vede l'intero portafoglio).
        if ($visibili === null) {
            return;
        }

        $query->whereIn('client_id', $visibili);
    }
}
