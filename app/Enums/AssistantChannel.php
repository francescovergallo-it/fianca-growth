<?php

namespace App\Enums;

/**
 * Da quale canale arriva una domanda all'assistente.
 *
 * Non è un'etichetta per le statistiche: **decide cosa può uscire**. Il canale
 * web è protetto da password e secondo fattore obbligatorio a ogni accesso;
 * Telegram è un `chat_id`, cioè un numero legato a una SIM, con i messaggi in
 * chiaro sui server di un terzo. Dare le stesse risposte ai due canali
 * significherebbe che il perimetro vale quanto il suo punto più debole.
 *
 * `ClientArea` è il terzo, e si distingue dagli altri due per il verso
 * opposto: non limita gli importi — sono i soldi del cliente — ma limita
 * **di chi** si parla e **con quali parole**. Gli strumenti sono un catalogo
 * suo, e i dati passano dalle stesse Resource delle sue pagine: l'assistente
 * non può dire più di quanto il cliente già legge da sé.
 */
enum AssistantChannel: string
{
    case Web = 'web';

    case Telegram = 'telegram';

    /** L'assistente dentro l'Area Cliente: parla all'azienda, non allo studio. */
    case ClientArea = 'client_area';

    public function label(): string
    {
        return match ($this) {
            self::Web => 'Assistente web',
            self::Telegram => 'Telegram',
            self::ClientArea => 'Area Cliente',
        };
    }

    /**
     * Il canale parla al cliente e non allo studio?
     *
     * Da qui dipendono tre cose che non si possono dedurre altrove: quale
     * catalogo di strumenti vale, quale istruzione di sistema si usa, e se il
     * gateway AI accetta un utente con ruolo `client` - che altrimenti e'
     * bloccato sempre.
     */
    public function isClientFacing(): bool
    {
        return $this === self::ClientArea;
    }

    /**
     * Gli importi in euro vengono rimossi dai dati prima che il modello li
     * veda?
     *
     * Rimossi **dai dati**, non dal testo: se il modello non vede il valore,
     * non può scriverlo. Un filtro sul testo finale sarebbe una rete da
     * aggirare con una formattazione diversa.
     */
    public function hidesAmounts(): bool
    {
        return match ($this) {
            self::Web => false,

            // Gli importi del cliente sono i suoi: nasconderglieli renderebbe
            // l'assistente inutile proprio sulle domande che gli farebbe.
            self::ClientArea => false,

            self::Telegram => (bool) config('telegram.answer.hide_amounts', true),
        };
    }

    /**
     * Lunghezza massima della risposta, o null se non c'è limite.
     */
    public function maxAnswerChars(): ?int
    {
        return match ($this) {
            self::Web => null,
            self::ClientArea => null,
            self::Telegram => max(500, (int) config('telegram.answer.max_chars', 3500)),
        };
    }

    /**
     * Suffisso per l'etichetta in `ai_interactions`.
     *
     * Il canale finisce nel registro: se un giorno si deve ricostruire chi ha
     * chiesto cosa, un canale indistinguibile dal web sarebbe un buco nero.
     */
    public function auditSuffix(): string
    {
        return match ($this) {
            self::Web => '',
            self::Telegram => ' (Telegram)',
            self::ClientArea => ' (Area Cliente)',
        };
    }
}
