<?php

namespace App\Services\Ai\Exceptions;

use RuntimeException;

/**
 * Errori del gateway AI, con un messaggio già pronto per l'operatore.
 *
 * I controller mostrano `userMessage()`: niente dettagli tecnici, nessuna
 * chiave API, nessun frammento di prompt.
 */
class AiGatewayException extends RuntimeException
{
    private function __construct(
        string $message,
        private string $userMessage,
        private string $reason,
    ) {
        parent::__construct($message);
    }

    public function userMessage(): string
    {
        return $this->userMessage;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public static function notConfigured(string $provider): self
    {
        return new self(
            "Provider AI '{$provider}' non configurato.",
            'Nessuna chiave API configurata per l\'intelligenza artificiale. '
            .'Impostala nell\'Area Configurazioni.',
            'not_configured',
        );
    }

    public static function unknownProvider(string $provider): self
    {
        return new self(
            "Provider AI '{$provider}' non riconosciuto.",
            'Il provider AI configurato non è disponibile. Controlla l\'Area Configurazioni.',
            'unknown_provider',
        );
    }

    public static function clientRoleForbidden(): self
    {
        return new self(
            'Un utente con ruolo client ha tentato di avviare un\'elaborazione AI.',
            'Le elaborazioni con intelligenza artificiale sono riservate allo staff. '
            .'I caricamenti del cliente vengono messi in coda e verificati da un operatore.',
            'client_role_forbidden',
        );
    }

    /**
     * L'assistente dell'Area Cliente esiste nel codice ma non e' attivo.
     *
     * Messaggio distinto da `clientRoleForbidden`: la' il divieto e' la
     * regola, qui e' un interruttore spento. Confonderli direbbe a un cliente
     * «non ti e' permesso» quando la verita' e' «non e' ancora acceso», e a
     * chi configura la piattaforma direbbe di cercare nel posto sbagliato.
     */
    public static function clientAssistantDisabled(): self
    {
        return new self(
            'Assistente dell\'Area Cliente non attivo (fianca.client_assistant.enabled).',
            'L\'assistente non è ancora attivo per l\'area riservata. '
            .'Per qualunque domanda puoi scrivere allo studio dalla pagina dei contatti.',
            'client_assistant_disabled',
        );
    }

    public static function consentMissing(string $companyName): self
    {
        return new self(
            "Consenso AI mancante per il cliente '{$companyName}'.",
            'Per inviare documenti interi all\'intelligenza artificiale serve il consenso '
            ."dell'azienda ({$companyName}). Registralo nella scheda cliente.",
            'consent_missing',
        );
    }

    public static function rateLimited(int $availableInSeconds): self
    {
        return new self(
            "Limite di richieste AI raggiunto, riprovare in {$availableInSeconds} secondi.",
            'Troppe richieste AI in poco tempo. Riprova tra '
            .max(1, (int) ceil($availableInSeconds / 60)).' minuti.',
            'rate_limited',
        );
    }

    public static function providerUnreachable(string $provider, string $detail): self
    {
        return new self(
            "Provider AI '{$provider}' non raggiungibile: {$detail}",
            'Il servizio di intelligenza artificiale non risponde. Riprova più tardi.',
            'provider_unreachable',
        );
    }

    public static function providerError(string $provider, int $status): self
    {
        return new self(
            "Provider AI '{$provider}' ha risposto con HTTP {$status}.",
            'Il servizio di intelligenza artificiale ha restituito un errore. Riprova più tardi.',
            'provider_error',
        );
    }
}
