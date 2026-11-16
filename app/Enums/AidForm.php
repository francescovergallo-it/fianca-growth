<?php

namespace App\Enums;

/**
 * Forma dell'agevolazione. Un bando può averne più di una insieme (es. fondo
 * perduto più finanziamento agevolato): sul bando è una lista, non un valore
 * singolo.
 */
enum AidForm: string
{
    case Grant = 'grant';
    case TaxCredit = 'tax_credit';
    case SubsidizedLoan = 'subsidized_loan';
    case Guarantee = 'guarantee';
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::Grant => 'Fondo perduto',
            self::TaxCredit => "Credito d'imposta",
            self::SubsidizedLoan => 'Finanziamento agevolato',
            self::Guarantee => 'Garanzia',
            self::Mixed => 'Mista',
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

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
