<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un messaggio di una conversazione con l'assistente.
 *
 * `tools_used` è la parte che rende la risposta **verificabile**: dice quali
 * strumenti sono stati chiamati, con quali parametri e quante righe hanno
 * restituito. Una risposta senza quella traccia non si può controllare, e un
 * numero che non si può controllare non si usa per decidere.
 *
 * Non conserva il risultato intero degli strumenti: su una domanda ampia sono
 * centinaia di righe, duplicherebbero dati che stanno già nelle loro tabelle
 * e che nel frattempo cambiano. Quello che serve è sapere *cosa è stato letto
 * e quando*.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $assistant_conversation_id
 * @property string $role
 * @property string $content
 * @property array<int, array<string, mixed>>|null $tools_used
 * @property int|null $ai_interaction_id
 * @property string|null $error
 * @property Carbon $created_at
 */
class AssistantMessage extends Model
{
    use BelongsToTenant;

    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    protected $fillable = [
        'tenant_id',
        'assistant_conversation_id',
        'role',
        'content',
        'tools_used',
        'ai_interaction_id',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'tools_used' => 'array',
        ];
    }

    /** @return BelongsTo<AssistantConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    /** @return BelongsTo<AiInteraction, $this> */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(AiInteraction::class, 'ai_interaction_id');
    }

    public function isFromAssistant(): bool
    {
        return $this->role === self::ROLE_ASSISTANT;
    }

    /**
     * Il feedback dell'utente, da `ai_interactions`.
     *
     * Non è una colonna di questa tabella: la colonna esisteva già là, e
     * duplicarla avrebbe prodotto due valori da tenere allineati.
     */
    public function feedback(): ?string
    {
        return $this->interaction?->user_feedback;
    }
}
