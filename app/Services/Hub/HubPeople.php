<?php

namespace App\Services\Hub;

use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;

/**
 * Le persone del cliente sull'hub: invitare, dare e togliere l'accesso a
 * Growth (contratto, «Le due rotte sulle persone»).
 *
 * Si chiama con il gettone di chi è collegato, e l'hub vuole che sia
 * l'**amministratore** del cliente: chi gestisce le persone sull'hub, che
 * non è il ruolo «Amministratore studio» di Growth. Il cliente non si passa
 * mai: l'hub lo ricava dal gettone.
 *
 * Un rifiuto diventa un errore di convalida con la frase giusta, perché chi
 * ha premuto «Invita» deve sapere cosa fare, non leggere un codice.
 */
class HubPeople
{
    public function __construct(
        private HubClient $hub,
        private HubSession $sessione,
    ) {}

    /**
     * @return array{id: int, gia_attiva: bool, invito_inviato: bool}
     */
    public function invita(string $nome, string $email, string $ruolo): array
    {
        $risposta = $this->chiama(fn (string $token) => $this->hub->invita($token, $nome, $email, $ruolo));
        $corpo = (array) $risposta->json();

        if (! isset($corpo['id'])) {
            $this->rifiuta($risposta);
        }

        return [
            'id' => (int) $corpo['id'],
            'gia_attiva' => (bool) ($corpo['gia_attiva'] ?? false),
            'invito_inviato' => (bool) ($corpo['invito_inviato'] ?? false),
        ];
    }

    public function abilita(int $hubUtenteId, string $ruolo): void
    {
        $this->chiama(fn (string $token) => $this->hub->abilita($token, $hubUtenteId, $ruolo));
    }

    public function disabilita(int $hubUtenteId): void
    {
        $this->chiama(fn (string $token) => $this->hub->disabilita($token, $hubUtenteId));
    }

    /**
     * @param  callable(string): Response  $chiamata
     */
    private function chiama(callable $chiamata): Response
    {
        $token = $this->sessione->token();

        if ($token === null) {
            throw ValidationException::withMessages([
                'email' => 'La sessione FIANCA non è più valida: esci e rientra, poi riprova.',
            ]);
        }

        try {
            $risposta = $chiamata($token);
        } catch (HubUnavailable) {
            throw ValidationException::withMessages([
                'email' => 'Il servizio FIANCA non risponde: riprova fra qualche minuto.',
            ]);
        }

        if (! $risposta->successful()) {
            $this->rifiuta($risposta);
        }

        return $risposta;
    }

    private function rifiuta(Response $risposta): never
    {
        $esito = (string) ($risposta->json('esito') ?? $risposta->json('errore') ?? '');

        $frase = match (true) {
            $esito === 'non_amministratore' => 'Per invitare o togliere accessi devi essere chi gestisce le persone della tua azienda su FIANCA. Chiedilo a chi le gestisce, o fallo dal profilo FIANCA.',
            $esito === 'email_altrove' => 'Questa email è già usata su FIANCA da un\'altra azienda: serve un altro indirizzo.',
            $esito === 'non_si_tocca' => 'Questa è un\'utenza dello staff FIANCA: non si modifica da qui.',
            $esito === 'ultimo_amministratore' => 'È l\'ultima persona che gestisce le utenze della tua azienda: prima nominane un\'altra su FIANCA.',
            $risposta->status() === 429 => 'Troppe richieste in poco tempo: riprova fra un po\'.',
            $risposta->status() === 404 => 'Questa persona non risulta fra quelle della tua azienda su FIANCA.',
            $risposta->status() === 401 => 'La sessione FIANCA non è più valida: esci e rientra, poi riprova.',
            default => 'FIANCA ha rifiutato la richiesta. Riprova, e se si ripete avvisa l\'assistenza.',
        };

        throw ValidationException::withMessages(['email' => $frase]);
    }
}
