<?php

namespace App\Enums;

/**
 * Stato dello sportello di un bando.
 *
 * È quello scritto da una persona; le date lo fanno avanzare da sole
 * (`GrantProgram::effectiveStatus`). Resta impostabile a mano: gli sportelli
 * chiudono anche per esaurimento dei fondi, prima della data pubblicata.
 */
enum GrantProgramStatus: string
{
    case Upcoming = 'upcoming';
    case Open = 'open';
    case Suspended = 'suspended';
    case Closed = 'closed';

    /** Nessuno sa se lo sportello accetta domande: va guardata la fonte. */
    case ToVerify = 'to_verify';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'In arrivo',
            self::Open => 'Aperto',
            self::Suspended => 'Sospeso',
            self::Closed => 'Chiuso',
            self::ToVerify => 'Da verificare',
        };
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
