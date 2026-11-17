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
 */
enum AssistantChannel: string
{
    case Web = 'web';

    case Telegram = 'telegram';

    public function label(): string
    {
        return match ($this) {
            self::Web => 'Assistente web',
            self::Telegram => 'Telegram',
        };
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
        };
    }
}
