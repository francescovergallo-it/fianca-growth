<?php

namespace App\Models;

use App\Enums\AlertType;
use App\Enums\RuleSeverity;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un avviso.
 *
 * `client_message` nullable non è una dimenticanza: se è vuoto, il cliente non
 * vede l'avviso. La maggior parte degli avvisi è lavoro interno dello studio —
 * «pratica ferma da 50 giorni» — e girarlo al cliente produrrebbe ansia senza
 * dargli nulla da fare.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int|null $client_id nullo = riguarda lo studio (es. un bando), non un'azienda
 * @property int|null $grant_application_id
 * @property int|null $grant_program_id
 * @property AlertType $type
 * @property RuleSeverity $severity
 * @property string $staff_message
 * @property string|null $client_message
 * @property Carbon|null $due_date
 * @property string $status
 * @property string|null $resolution_note
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property int|null $assigned_to
 * @property string $dedupe_key
 * @property array<string, mixed>|null $context
 */
class Alert extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const STATUS_OPEN = 'aperto';

    public const STATUS_TAKEN = 'preso_in_carico';

    public const STATUS_RESOLVED = 'risolto';

    /** Ignorato: richiede una motivazione, altrimenti torna ogni giorno. */
    public const STATUS_IGNORED = 'ignorato';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'grant_program_id',
        'type',
        'severity',
        'staff_message',
        'client_message',
        'due_date',
        'status',
        'resolution_note',
        'resolved_by',
        'resolved_at',
        'assigned_to',
        'dedupe_key',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'severity' => RuleSeverity::class,
            'due_date' => 'date',
            'resolved_at' => 'datetime',
            'context' => 'array',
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

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_TAKEN], true);
    }

    /**
     * Visibile al cliente.
     *
     * Serve il testo E lo stato aperto: un avviso risolto non deve restare
     * nell'Area Cliente a ricordare un problema che non c'è più.
     */
    public function isVisibleToClient(): bool
    {
        return $this->client_message !== null
            && trim($this->client_message) !== ''
            && $this->isOpen();
    }

    public function isOverdue(?Carbon $at = null): bool
    {
        if ($this->due_date === null) {
            return false;
        }

        return $this->due_date->lessThan($at ?? Carbon::today());
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_OPEN => 'Aperto',
            self::STATUS_TAKEN => 'Preso in carico',
            self::STATUS_RESOLVED => 'Risolto',
            self::STATUS_IGNORED => 'Ignorato',
        ];
    }

    public function statusLabel(): string
    {
        return self::statusOptions()[$this->status] ?? $this->status;
    }

    /**
     * @param  Builder<Alert>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_TAKEN]);
    }

    /**
     * Avvisi visibili a un utente.
     *
     * @param  Builder<Alert>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->isClientUser()) {
            // Il cliente vede solo i propri avvisi, e solo quelli con un
            // testo scritto per lui.
            $query->where('client_id', $user->client_id)
                ->whereNotNull('client_message')
                ->whereIn('status', [self::STATUS_OPEN, self::STATUS_TAKEN]);

            return;
        }

        if (! $user->canValidateGrants()) {
            $query->where('type', '!=', AlertType::ProgramsToValidate->value);
        }

        $visible = $user->visibleClientIds();

        if ($visible !== null) {
            // I file in attesa li vede chi li ha caricati, e chi vede tutte le aziende.
            $query->where(fn (Builder $query) => $query
                ->where('type', '!=', AlertType::DocumentsToRecognize->value)
                ->orWhere('assigned_to', $user->id));

            // Quelli senza azienda riguardano lo studio: li vede chi ci lavora.
            $query->where(fn (Builder $query) => $query
                ->whereIn('client_id', $visible)
                ->orWhereNull('client_id'));
        }
    }
}
