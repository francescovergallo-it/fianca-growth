<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Una conversazione con l'assistente.
 *
 * Appartiene a **una persona**, non a un cliente: le domande che un operatore
 * fa all'assistente sono il suo modo di lavorare, e renderle visibili ai
 * colleghi trasformerebbe uno strumento in un registro di cosa chiede chi.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $user_id
 * @property int|null $client_id L'azienda di cui si parla, se a chiedere è un cliente.
 * @property string $title
 * @property Carbon|null $last_message_at
 */
class AssistantConversation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'client_id',
        'title',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AssistantMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'assistant_conversation_id');
    }

    /**
     * Le conversazioni di un utente.
     *
     * Non esiste uno scope per leggere quelle di un altro, nemmeno per
     * l'admin: è l'unica garanzia che non ci si arrivi per sbaglio
     * aggiungendo una pagina.
     *
     * @param  Builder<AssistantConversation>  $query
     */
    #[Scope]
    protected function forUser(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }

    /**
     * Un titolo dalla prima domanda.
     *
     * Troncato a parola intera: «Quali pratiche hanno la rendicontazi…» si
     * legge peggio di «Quali pratiche hanno la…».
     */
    public static function titleFrom(string $question): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $question) ?? $question);

        if ($clean === '') {
            return 'Nuova domanda';
        }

        return Str::limit($clean, 70, '…');
    }
}
