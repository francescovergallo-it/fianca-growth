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

    // ------------------------------------------------------------------
    // AI dall'hub FIANCA: un esito per causa, perché i rimedi sono diversi
    // (AVVISO_MODULI_ai.md). Nessuno di questi va riprovato in ciclo.
    // ------------------------------------------------------------------

    /** Nessuna persona dietro la richiesta: né un gettone né una delega. */
    public static function hubNoPerson(): self
    {
        return new self(
            'AI dall\'hub chiesta senza gettone né delega di una persona.',
            'L\'intelligenza artificiale si usa solo su richiesta di una persona collegata: '
            .'avvia l\'operazione dalla pagina, non da un lavoro automatico.',
            'hub_no_person',
        );
    }

    /** 403 non_abilitata: l'AI non è concessa a questo cliente. È un cartello. */
    public static function hubNotEnabled(): self
    {
        return new self(
            'AI non concessa al cliente sull\'hub (non_abilitata).',
            'L\'intelligenza artificiale non è attiva per la tua azienda: si attiva dal cruscotto FIANCA.',
            'hub_not_enabled',
        );
    }

    /** 402 saldo_insufficiente. */
    public static function hubCreditExhausted(): self
    {
        return new self(
            'Credito AI esaurito sull\'hub (saldo_insufficiente).',
            'Il credito per l\'intelligenza artificiale è esaurito: si ricarica dal cruscotto FIANCA.',
            'hub_credit_exhausted',
        );
    }

    /** 429 tetto_superato o tetto_delega_superato. */
    public static function hubCapReached(bool $delega): self
    {
        return new self(
            $delega ? 'Tetto della delega AI superato.' : 'Tetto giornaliero AI superato.',
            $delega
                ? 'Questa elaborazione ha raggiunto il tetto di spesa che le era stato concesso. Rilanciala se serve.'
                : 'È stato raggiunto il tetto giornaliero dell\'intelligenza artificiale. Riprova domani.',
            'hub_cap_reached',
        );
    }

    /** 422: richiesta rifiutata (PDF protetto, troppe pagine, file troppo grandi). Non si riprova uguale. */
    public static function hubRejected(string $motivo): self
    {
        return new self(
            'Richiesta AI rifiutata: '.$motivo,
            'L\'intelligenza artificiale non ha potuto leggere la richiesta: '.$motivo,
            'hub_rejected',
        );
    }

    /** 401 delega_non_valida: scaduta, revocata, persona spenta. */
    public static function hubDelegationInvalid(string $motivo): self
    {
        return new self(
            'Delega AI non valida: '.$motivo,
            'Il permesso per l\'intelligenza artificiale di questa elaborazione non vale più. Rilanciala dalla pagina.',
            'hub_delegation_invalid',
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
