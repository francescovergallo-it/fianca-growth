<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Il collegamento fra una chat Telegram e un utente.
 *
 * Un collegamento è **attivo** solo se ha una chat, è stato confermato e la
 * conferma non è scaduta. Le tre condizioni insieme, sempre: `isActive()` è
 * l'unico punto che lo decide, così non esistono due definizioni di «attivo»
 * che col tempo si discostano.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $user_id
 * @property string|null $chat_id
 * @property string|null $chat_username
 * @property string|null $code_hash
 * @property Carbon|null $code_expires_at
 * @property int $code_attempts
 * @property Carbon|null $linked_at
 * @property Carbon|null $confirmed_until
 * @property Carbon|null $last_message_at
 * @property int $messages_count
 * @property int|null $assistant_conversation_id
 */
class TelegramLink extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'chat_id',
        'chat_username',
        'code_hash',
        'code_expires_at',
        'code_attempts',
        'linked_at',
        'confirmed_until',
        'last_message_at',
        'messages_count',
        'assistant_conversation_id',
    ];

    /**
     * Il codice non è un attributo leggibile.
     *
     * `code_hash` sta fuori da ogni serializzazione: non deve poter finire in
     * un payload Inertia per distrazione.
     */
    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'code_expires_at' => 'datetime',
            'linked_at' => 'datetime',
            'confirmed_until' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<AssistantConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    /**
     * Il canale risponde?
     */
    public function isActive(): bool
    {
        return $this->chat_id !== null
            && $this->linked_at !== null
            && $this->confirmed_until !== null
            && $this->confirmed_until->isFuture();
    }

    /**
     * Collegato ma con la conferma scaduta.
     *
     * Distinto da «non collegato» perché il messaggio da dare è diverso:
     * «serve un codice nuovo» invece di «questa chat non è collegata».
     */
    public function isExpired(): bool
    {
        return $this->chat_id !== null
            && $this->linked_at !== null
            && ($this->confirmed_until === null || $this->confirmed_until->isPast());
    }

    public function hasPendingCode(): bool
    {
        return $this->code_hash !== null
            && $this->code_expires_at !== null
            && $this->code_expires_at->isFuture();
    }

    /**
     * Quanti giorni restano alla riconferma.
     */
    public function daysLeft(): ?int
    {
        if (! $this->isActive() || $this->confirmed_until === null) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->confirmed_until->startOfDay(), false);
    }

    /**
     * @param  Builder<TelegramLink>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNotNull('chat_id')
            ->whereNotNull('linked_at')
            ->where('confirmed_until', '>', now());
    }
}
