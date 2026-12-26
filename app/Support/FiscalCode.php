<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Il codice fiscale di una persona: dice quando è nata e come è registrata
 * all'anagrafe. Un codice con un carattere letto male non passa il controllo.
 */
class FiscalCode
{
    private const PATTERN = '/^[A-Z]{6}[\dL-NP-V]{2}[A-EHLMPR-T][\dL-NP-V]{2}[A-Z][\dL-NP-V]{3}[A-Z]$/';

    private const MONTHS = 'ABCDEHLMPRST';

    /** Le lettere che sostituiscono le cifre quando due persone avrebbero lo stesso codice. */
    private const SUBSTITUTES = 'LMNPQRSTUV';

    /** Il valore di «0»-«9» e «A»-«Z» nelle posizioni dispari. */
    private const ODD = [1, 0, 5, 7, 9, 13, 15, 17, 19, 21, 2, 4, 18, 20, 11, 3, 6, 8, 12, 14, 16, 10, 22, 25, 24, 23];

    private function __construct(private readonly string $code) {}

    public static function parse(?string $code): ?self
    {
        $code = strtoupper((string) preg_replace('/\s+/', '', (string) $code));

        if (preg_match(self::PATTERN, $code) !== 1) {
            return null;
        }

        $sum = 0;

        foreach (str_split(substr($code, 0, 15)) as $i => $char) {
            $value = ctype_digit($char) ? (int) $char : ord($char) - 65;
            $sum += $i % 2 === 0 ? self::ODD[$value] : $value;
        }

        $parsed = new self($code);

        return chr(65 + $sum % 26) === $code[15] && $parsed->birthDate() !== null ? $parsed : null;
    }

    public function value(): string
    {
        return $this->code;
    }

    public function isFemale(): bool
    {
        return $this->number(9) > 40;
    }

    public function birthDate(): ?Carbon
    {
        $month = (int) strpos(self::MONTHS, $this->code[8]) + 1;
        $day = $this->number(9) % 40;
        $year = 2000 + $this->number(6);

        // Due cifre per l'anno: chi possiede un'impresa non ha meno di 14 anni.
        if ($year > now()->year - 14) {
            $year -= 100;
        }

        return checkdate($month, $day, $year) ? Carbon::create($year, $month, $day) : null;
    }

    private function number(int $offset): int
    {
        return (int) strtr(substr($this->code, $offset, 2), self::SUBSTITUTES, '0123456789');
    }
}
