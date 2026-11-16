<?php

namespace App\Enums;

use Illuminate\Support\Carbon;

/**
 * Stato dello sportello di un bando.
 *
 * Deducibile dalle date, ma resta un campo impostabile a mano: gli sportelli
 * chiudono anche per esaurimento dei fondi, prima della data pubblicata.
 */
enum GrantProgramStatus: string
{
    case Upcoming = 'upcoming';
    case Open = 'open';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'In arrivo',
            self::Open => 'Aperto',
            self::Closed => 'Chiuso',
        };
    }

    /**
     * Stato suggerito dalle date dello sportello.
     *
     * È un suggerimento per l'interfaccia, non una verità: chi inserisce il
     * bando può sempre forzare lo stato.
     */
    public static function suggestFromWindow(?Carbon $opensAt, ?Carbon $closesAt): self
    {
        $today = Carbon::today();

        if ($closesAt !== null && $today->greaterThan($closesAt)) {
            return self::Closed;
        }

        if ($opensAt !== null && $today->lessThan($opensAt)) {
            return self::Upcoming;
        }

        return self::Open;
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
