<?php

namespace App\Enums;

/** L'esito del confronto fra un'azienda e un bando, o un suo requisito. */
enum FitOutcome: string
{
    case Compatible = 'compatibile';
    case ToVerify = 'da_verificare';
    case Incompatible = 'non_compatibile';

    public function label(): string
    {
        return match ($this) {
            self::Compatible => 'Compatibile',
            self::ToVerify => 'Da verificare',
            self::Incompatible => 'Non compatibile',
        };
    }

    /**
     * Basta un requisito mancato per escludere, e un dato mancante per dover verificare.
     *
     * @param  array<int, self>  $outcomes
     */
    public static function worst(array $outcomes): self
    {
        return match (true) {
            in_array(self::Incompatible, $outcomes, true) => self::Incompatible,
            $outcomes === [], in_array(self::ToVerify, $outcomes, true) => self::ToVerify,
            default => self::Compatible,
        };
    }
}
