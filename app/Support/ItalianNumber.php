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
    public static function toDecimalString(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        // Via spazi (anche lo spazio unificatore) e simbolo di valuta.
        $s = trim(str_replace(["\u{00A0}", ' ', '€'], '', $value));

        if ($s === '') {
            return null;
        }

        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');

        if ($hasComma && $hasDot) {
            // Italiano pieno: il punto raggruppa le migliaia, la virgola
            // separa i decimali. "180.000,50" -> "180000.50".
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($hasComma) {
            // Solo virgola: è il decimale. "1,8" -> "1.8".
            $s = str_replace(',', '.', $s);
        } elseif ($hasDot) {
            // Solo punto: migliaia solo se il numero è a gruppi di tre cifre
            // (1.800, 180.000, 1.000.000). Altrimenti è un decimale scritto
            // all'inglese (180000.50) e il punto resta.
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s) === 1) {
                $s = str_replace('.', '', $s);
            }
        }

        return $s;
    }
}
