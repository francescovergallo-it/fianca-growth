<?php

namespace App\Services\Hub;

use App\Models\User;

/**
 * L'esito di un passo dell'accesso dall'hub.
 *
 * Un esito per causa, perché i rimedi sono diversi: «non hai pagato»,
 * «il tuo titolare ti ha tolto l'accesso», «hai aspettato troppo» e
 * «codice sbagliato» detti con la stessa frase fanno telefonare per niente.
 */
final class HubLoginResult
{
    public const ENTRATO = 'entrato';

    public const SERVE_TOTP = 'serve_totp';

    public const CREDENZIALI = 'credenziali';

    public const DISATTIVATO = 'disattivato';

    public const TOTP_DA_ATTIVARE = 'totp_da_attivare';

    public const CODICE_ERRATO = 'codice_errato';

    public const SFIDA_SCADUTA = 'sfida_scaduta';

    public const SFIDA_SCONOSCIUTA = 'sfida_sconosciuta';

    public const TENTATIVI_FINITI = 'tentativi_finiti';

    public const NON_AUTORIZZATO = 'non_autorizzato';

    public const NON_ABILITATO = 'non_abilitato';

    public const ALTRO_CLIENTE = 'altro_cliente';

    public const HUB_IRRAGGIUNGIBILE = 'hub_irraggiungibile';

    public const RISPOSTA_INATTESA = 'risposta_inattesa';

    /**
     * @param  array<string, mixed>  $dati
     */
    private function __construct(
        public readonly string $esito,
        public readonly array $dati = [],
        public readonly ?User $user = null,
    ) {}

    /**
     * @param  array<string, mixed>  $dati
     */
    public static function di(string $esito, array $dati = []): self
    {
        return new self($esito, $dati);
    }

    public static function entrato(User $user): self
    {
        return new self(self::ENTRATO, [], $user);
    }

    public function riuscito(): bool
    {
        return $this->esito === self::ENTRATO;
    }

    /**
     * La frase per chi guarda la pagina di accesso.
     */
    public function messaggio(): string
    {
        return match ($this->esito) {
            self::CREDENZIALI => 'Email o password non corrette.',
            self::DISATTIVATO => 'Il tuo accesso è stato disattivato. Chiedi a chi gestisce le persone della tua azienda.',
            self::TOTP_DA_ATTIVARE => 'Prima di entrare devi attivare il secondo fattore sul tuo profilo FIANCA.',
            self::CODICE_ERRATO => 'Codice sbagliato.'.(isset($this->dati['tentativi_rimasti'])
                ? ' Tentativi rimasti: '.$this->dati['tentativi_rimasti'].'.'
                : ''),
            self::SFIDA_SCADUTA => 'Sono passati più di cinque minuti: rifai l\'accesso.',
            self::SFIDA_SCONOSCIUTA => 'Rifai l\'accesso.',
            self::TENTATIVI_FINITI => 'Troppi codici sbagliati: rifai l\'accesso.',
            self::NON_AUTORIZZATO => 'La licenza di FIANCA Growth della tua azienda non è attiva. Si rinnova dal cruscotto FIANCA.',
            self::NON_ABILITATO => 'La tua azienda non ti ha dato accesso a FIANCA Growth. Chiedi a chi gestisce le persone.',
            self::ALTRO_CLIENTE => 'Questo FIANCA Growth è di un\'altra azienda: entra dall\'indirizzo della tua.',
            self::HUB_IRRAGGIUNGIBILE => 'Il servizio di accesso FIANCA non risponde. Riprova fra qualche minuto.',
            default => 'L\'accesso non è riuscito per un errore inatteso. Riprova, e se si ripete avvisa l\'assistenza FIANCA.',
        };
    }
}
