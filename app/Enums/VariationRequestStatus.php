<?php

namespace App\Enums;

/**
 * Lo stato di una richiesta di variazione.
 *
 * La proprieta' che conta: **prima dell'approvazione non modifica nulla**. Una
 * richiesta che cambiasse il piano in attesa di risposta darebbe un piano che
 * non e' ne' quello presentato ne' quello approvato, e in istruttoria non si
 * saprebbe piu' quale si sta rendicontando.
 */
enum VariationRequestStatus: string
{
    case Bozza = 'bozza';
    case InValutazioneInterna = 'in_valutazione_interna';
    case Inviata = 'inviata';
    case Approvata = 'approvata';
    case Respinta = 'respinta';

    public function label(): string
    {
        return match ($this) {
            self::Bozza => 'Bozza',
            self::InValutazioneInterna => 'In valutazione interna',
            self::Inviata => 'Inviata all\'ente',
            self::Approvata => 'Approvata',
            self::Respinta => 'Respinta',
        };
    }

    /**
     * Modifica il piano investimenti?
     *
     * Solo da approvata. E' l'unica porta: nessun altro stato tocca il piano.
     */
    public function changesThePlan(): bool
    {
        return $this === self::Approvata;
    }

    public function isClosed(): bool
    {
        return $this === self::Approvata || $this === self::Respinta;
    }

    /**
     * Gli stati in cui puo' passare da qui.
     *
     * Una macchina a stati e non un campo libero: «approvata» senza essere
     * mai stata inviata sarebbe una variazione che l'ente non ha mai visto, e
     * il piano cambierebbe su un'autorizzazione che non esiste.
     *
     * @return array<int, self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Bozza => [self::InValutazioneInterna, self::Respinta],
            self::InValutazioneInterna => [self::Inviata, self::Bozza, self::Respinta],
            self::Inviata => [self::Approvata, self::Respinta],
            self::Approvata, self::Respinta => [],
        };
    }

    public function canMoveTo(self $altro): bool
    {
        return in_array($altro, $this->allowedNext(), true);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $opzioni = [];

        foreach (self::cases() as $caso) {
            $opzioni[$caso->value] = $caso->label();
        }

        return $opzioni;
    }
}
