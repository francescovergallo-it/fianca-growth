<?php

namespace App\Support;

/**
 * Normalizza un numero scritto all'italiana in forma canonica (punto
 * decimale, niente separatori di migliaia), pronta per la regola `numeric`.
 *
 * La stessa logica vive anche lato form, in resources/js/utils/number.js:
 * l'anteprima che l'operatore vede prima di salvare e la normalizzazione qui
 * devono dare lo stesso risultato. Se cambi una, cambia l'altra.
 *
 * L'ambiguità che conta: «1.800» all'italiana è milleottocento, non 1,8.
 * Per questo un punto da solo si tratta come separatore di migliaia solo
 * quando il numero ha la forma a gruppi di tre cifre (1.800, 180.000,
 * 1.000.000); altrimenti resta un decimale (180000.50 scritto all'inglese).
 * Il decimale all'italiana si scrive con la virgola, e quella non è mai
 * ambigua.
 */
class ItalianNumber
{
    /**
     * Ritorna la stringa canonica (es. "180000.50") o null se vuota.
     *
     * Se l'input non è un numero riconoscibile lo restituisce com'è, così la
     * regola `numeric` lo segnala invece di nasconderlo.
     */
    public static function toDecimalString(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        // Valori non scalari (un array da un campo manomesso, per esempio): non
        // li tocchiamo. Normalizzarli li farebbe diventare un numero a caso;
        // lasciandoli com'è, la regola `numeric` li boccia.
        if (! is_string($value)) {
            return $value;
        }

        // Via spazi (anche lo spazio unificatore) e simbolo di valuta. Il meno
        // tipografico «−» (U+2212), che si porta dietro un importo incollato da
        // un bilancio in PDF, vale come il meno normale.
        $s = trim(str_replace(["\u{00A0}", ' ', '€', "\u{2212}"], ['', '', '', '-'], $value));

        if ($s === '') {
            return null;
        }

        // Il segno si mette da parte e si rimette alla fine: un importo può
        // essere negativo (un utile in perdita) e il meno non deve disturbare
        // il riconoscimento delle migliaia. Si toglie UN solo segno: se ne
        // resta un altro («+-5», «--5») non è un numero e lo boccia `numeric`.
        $negative = false;

        if ($s[0] === '+' || $s[0] === '-') {
            $negative = $s[0] === '-';
            $s = substr($s, 1);
        }

        if ($s === '' || $s[0] === '+' || $s[0] === '-') {
            return $value;
        }

        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');

        if ($hasComma && $hasDot) {
            // Con entrambi i separatori accettiamo SOLO la forma italiana
            // valida: migliaia a gruppi di tre col punto, poi la virgola
            // decimale. Una forma all'inglese come «1,234.56» non è italiana:
            // la lasciamo com'è e la fa bocciare `numeric`, invece di leggerla
            // 1,23456.
            if (preg_match('/^[1-9]\d{0,2}(\.\d{3})+,\d+$/', $s) === 1) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            }
        } elseif ($hasComma) {
            // Solo virgola: è il decimale. "1,8" -> "1.8".
            $s = str_replace(',', '.', $s);
        } elseif ($hasDot) {
            // Un punto solo è separatore di migliaia solo a gruppi di tre e
            // senza zero iniziale: «1.800» è milleottocento, ma «0.500» è zero
            // virgola cinque, non cinquecento. Altrimenti è un decimale scritto
            // all'inglese (180000.50) e il punto resta.
            if (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $s) === 1) {
                $s = str_replace('.', '', $s);
            }
        }

        return ($negative ? '-' : '').$s;
    }

    /**
     * Normalizza in blocco i campi importo dentro un array di input,
     * seguendo percorsi anche annidati con la wildcard «*»
     * (es. «items.*.planned_amount», «expense_categories.*.max_amount»).
     *
     * Torna una copia con i soli campi indicati normalizzati; serve ai
     * controller che validano in linea, dove non c'è un FormRequest.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $paths
     * @return array<string, mixed>
     */
    public static function normalizeMoneyIn(array $input, array $paths): array
    {
        foreach ($paths as $path) {
            $input = self::applyAtPath($input, explode('.', $path));
        }

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, string>  $segments
     * @return array<string, mixed>
     */
    private static function applyAtPath(array $input, array $segments): array
    {
        $segment = array_shift($segments);

        if ($segment === '*') {
            foreach ($input as $key => $value) {
                if (is_array($value)) {
                    $input[$key] = self::applyAtPath($value, $segments);
                }
            }

            return $input;
        }

        if ($segments === []) {
            if (array_key_exists($segment, $input)) {
                $input[$segment] = self::toDecimalString($input[$segment]);
            }

            return $input;
        }

        if (isset($input[$segment]) && is_array($input[$segment])) {
            $input[$segment] = self::applyAtPath($input[$segment], $segments);
        }

        return $input;
    }
}
