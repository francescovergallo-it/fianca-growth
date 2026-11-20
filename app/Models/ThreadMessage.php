<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un messaggio dentro un filo di conversazione.
 *
 * Il cliente lo vede: in un filo non ci sono messaggi interni.
 *
 * `side` non si ricava sempre dall'autore. Un messaggio arrivato per email da
 * un indirizzo che non corrisponde a nessun utente non ha autore, e senza
 * `side` non si saprebbe da che parte del tavolo viene.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $message_thread_id
 * @property int|null $author_id
 * @property string $side
 * @property string $body
 * @property string $source
 * @property string|null $external_id
 * @property Carbon|null $created_at
 * @property-read MessageThread|null $thread
 * @property-read User|null $author
 */
class ThreadMessage extends Model
{
    use BelongsToTenant;

    /** Scritto dentro la piattaforma. */
    public const SOURCE_PLATFORM = 'platform';

    /** Arrivato per email: l'innesto esiste, non è ancora collegato. */
    public const SOURCE_EMAIL = 'email';

    /** Trascritto da una telefonata da un operatore. */
    public const SOURCE_PHONE = 'phone';

    protected $fillable = [
        'tenant_id',
        'message_thread_id',
        'author_id',
        'side',
        'body',
        'source',
        'external_id',
    ];

    /** @return BelongsTo<MessageThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(MessageThread::class, 'message_thread_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function isFromClient(): bool
    {
        return $this->side === MessageThread::SIDE_CLIENT;
    }

    /**
     * Come si firma il messaggio verso il cliente.
     *
     * Il nome dell'operatore non esce: esce «lo studio». Un cliente che si
     * abitua a cercare una persona chiama quella persona, e quando è in ferie
     * conclude che non gli risponde nessuno.
     */
    public function clientAuthorLabel(): string
    {
        return $this->isFromClient()
            ? ($this->author->name ?? 'La vostra azienda')
            : 'Lo studio';
    }

    /**
     * Come si firma verso lo studio.
     *
     * Qui il nome serve: sapere chi ha risposto l'ultima volta evita due
     * risposte diverse allo stesso cliente nello stesso giorno.
     */
    public function staffAuthorLabel(): string
    {
        if ($this->author !== null) {
            return $this->author->name;
        }

        return $this->source === self::SOURCE_EMAIL
            ? 'Email in arrivo'
            : 'Autore non registrato';
    }

    /**
     * Si dice da dove arriva, quando non è la piattaforma.
     *
     * «L'ho scritto io in piattaforma» e «me l'ha detto al telefono e l'ho
     * trascritto» hanno un valore diverso quando tre mesi dopo si discute di
     * cosa era stato detto.
     */
    public function sourceLabel(): ?string
    {
        return match ($this->source) {
            self::SOURCE_EMAIL => 'arrivato per email',
            self::SOURCE_PHONE => 'trascritto da una telefonata',
            default => null,
        };
    }
}
