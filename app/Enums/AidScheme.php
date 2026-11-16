<?php

namespace App\Enums;

/**
 * Regime di aiuto sotto cui il bando concede l'agevolazione.
 *
 * Serve a sapere SE un aiuto consuma il plafond de minimis dell'impresa. Non
 * contiene massimali: quelli stanno in `config/finanza.php`, perché cambiano
 * per norma e non devono richiedere una modifica al codice.
 */
enum AidScheme: string
{
    case DeMinimis = 'de_minimis';
    case Exemption = 'exemption';
    case Other = 'other';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::DeMinimis => 'De minimis',
            self::Exemption => 'Regolamento di esenzione',
            self::Other => 'Altro regime',
            self::NotApplicable => 'Non applicabile',
        };
    }

    /**
     * Se vero, l'importo concesso va sommato al plafond de minimis.
     */
    public function consumesDeMinimisCeiling(): bool
    {
        return $this === self::DeMinimis;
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
}
