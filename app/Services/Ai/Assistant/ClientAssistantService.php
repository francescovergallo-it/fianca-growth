<?php

namespace App\Services\Ai\Assistant;

use App\Enums\AssistantChannel;
use App\Models\AssistantConversation;
use App\Models\User;
use RuntimeException;

/**
 * L'assistente dentro l'Area Cliente: le condizioni per rispondere.
 *
 * Non riscrive l'orchestrazione — quella è una sola, in `AssistantService`, e
 * due copie sarebbero divergite — ma decide **se** si può rispondere, e lo fa
 * prima di arrivare al gateway.
 *
 * Tre condizioni, tutte verificabili senza chiamare nessuno:
 *
 * 1. **l'interruttore è acceso.** Spento per default: l'Area Cliente è un
 *    perimetro chiuso di proposito;
 * 2. **chi chiede è un utente cliente** con un'azienda. Un operatore che
 *    arrivasse qui userebbe il catalogo sbagliato;
 * 3. **l'azienda ha dato il consenso AI**, quello della sua pagina privacy.
 *    I dati sono suoi, ma a elaborarli è un provider esterno, e il consenso
 *    per quella cosa esiste già con una sua schermata: dedurlo dal fatto che
 *    il cliente ha scritto nella chat sarebbe comodo e non sarebbe un
 *    consenso.
 *
 * Il messaggio di rifiuto dice **quale** delle tre manca, perché «non posso
 * rispondere» porta una telefonata allo studio e un consenso mancante si
 * risolve in due clic dalla pagina accanto.
 */
class ClientAssistantService
{
    public function __construct(private readonly AssistantService $assistant) {}

    /**
     * Si può usare l'assistente?
     *
     * @return array{allowed: bool, reason: string|null, needs_consent: bool}
     */
    public function readiness(User $user): array
    {
        if (! (bool) config('fianca.client_assistant.enabled', false)) {
            return [
                'allowed' => false,
                'needs_consent' => false,
                'reason' => 'L\'assistente non è ancora attivo. Per qualunque domanda '
                    .'scrivi allo studio: ti risponde chi segue la tua pratica.',
            ];
        }

        if (! $user->isClientUser() || $user->client_id === null) {
            return [
                'allowed' => false,
                'needs_consent' => false,
                'reason' => 'Questo assistente è quello dell\'area riservata delle aziende.',
            ];
        }

        if ((bool) config('fianca.client_assistant.requires_consent', true)) {
            $client = $user->client;

            if ($client === null || ! $client->ai_processing_consent) {
                return [
                    'allowed' => false,
                    'needs_consent' => true,
                    'reason' => 'Per usare l\'assistente serve il consenso al trattamento con '
                        .'intelligenza artificiale: lo trovi nella pagina Privacy della tua area, '
                        .'e si può revocare quando vuoi.',
                ];
            }
        }

        return ['allowed' => true, 'needs_consent' => false, 'reason' => null];
    }

    /**
     * Pone una domanda, dal perimetro del cliente.
     */
    public function ask(
        User $user,
        string $question,
        ?AssistantConversation $conversation = null,
    ): AssistantConversation {
        $prontezza = $this->readiness($user);

        if (! $prontezza['allowed']) {
            throw new RuntimeException((string) $prontezza['reason']);
        }

        return $this->assistant->ask(
            $user,
            $question,
            $conversation,
            AssistantChannel::ClientArea,
        );
    }

    /**
     * Le domande di esempio, scritte come le farebbe il cliente.
     *
     * Non sono decorazione: sono il modo in cui si impara cosa l'assistente
     * sa fare. Quelle dello staff («quali pratiche hanno la rendicontazione
     * entro 60 giorni e la spesa sotto il 70%») insegnerebbero al cliente un
     * linguaggio che qui non serve, e lo porterebbero a chiedere cose a cui
     * questo catalogo non risponde.
     *
     * @return array<int, string>
     */
    public function suggestedQuestions(): array
    {
        return [
            'A che punto è la mia domanda?',
            'Cosa vi serve da me?',
            'Quanto ho speso finora sul progetto?',
            'Quanto mi manca da fatturare?',
            'Cosa scade nei prossimi trenta giorni?',
            'Che contributo mi è stato concesso?',
        ];
    }
}
