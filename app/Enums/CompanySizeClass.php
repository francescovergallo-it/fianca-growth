<?php

namespace App\Enums;

/**
 * Classificazione dimensionale dell'impresa secondo i parametri europei.
 *
 * DISTINTA da `clients.company_size`, che è il valore DICHIARATO in anagrafica
 * e ammette anche `startup` — che non è una dimensione ma una situazione
 * d'impresa. Questo enum è la classe CALCOLATA dai dati di bilancio, usata per
 * l'intensità di aiuto e per l'ammissibilità al bando.
 *
 * I valori restano in italiano perché coincidono con quelli già a database in
 * `clients.company_size`: cambiarli richiederebbe una migrazione dei dati
 * esistenti senza alcun guadagno.
 *
 * Le SOGLIE non sono qui: stanno in `config/finanza.php`, perché sono un dato
 * normativo e devono essere modificabili senza toccare il codice.
 */
enum CompanySizeClass: string
{
    case Micro = 'micro';
    case Piccola = 'piccola';
    case Media = 'media';
    case Grande = 'grande';

    public function label(): string
    {
        return match ($this) {
            self::Micro => 'Microimpresa',
            self::Piccola => 'Piccola impresa',
            self::Media => 'Media impresa',
            self::Grande => 'Grande impresa',
        };
    }

    /**
     * Le classi che rientrano nella definizione di PMI.
     *
     * @return array<int, self>
     */
    public static function sme(): array
    {
        return [self::Micro, self::Piccola, self::Media];
    }

    public function isSme(): bool
    {
        return in_array($this, self::sme(), true);
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
