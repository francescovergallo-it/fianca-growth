<?php

namespace App\Services\Grants;

/**
 * Date e importi di una pratica che non possono stare insieme.
 *
 * Un posto solo: valgono per il modulo, per l'elenco di pratiche già avviate e
 * per i dati letti dai documenti.
 */
class PracticeCoherence
{
    private const DATES = [
        ['requested_at', 'submitted_at', 'La presentazione non può precedere la richiesta.'],
        ['submitted_at', 'granted_at', 'La concessione non può precedere la presentazione.'],
        ['investment_start_date', 'investment_end_date', 'La fine dell\'investimento non può precedere l\'inizio.'],
    ];

    /**
     * @param  array<string, mixed>  $data  date AAAA-MM-GG e importi già in forma canonica
     * @return array<string, string> campo => che cosa non torna
     */
    public static function problems(array $data): array
    {
        $problems = [];

        // Date fuori ordine producono scadenze impossibili, e avvisi che nessuno sa leggere.
        foreach (self::DATES as [$earlier, $later, $message]) {
            $from = $data[$earlier] ?? null;
            $to = $data[$later] ?? null;

            if (is_string($from) && is_string($to) && $from !== '' && $to !== '' && $to < $from) {
                $problems[$later] = $message;
            }
        }

        $requested = $data['requested_aid_amount'] ?? null;
        $granted = $data['granted_aid_amount'] ?? null;
        $disbursed = $data['disbursed_aid_amount'] ?? null;

        // Quasi sempre un errore di battitura, e falserebbe il calcolo del de minimis.
        if (is_numeric($requested) && is_numeric($granted) && (float) $granted > (float) $requested) {
            $problems['granted_aid_amount'] = 'L\'agevolazione concessa risulta superiore a quella richiesta: verifica gli importi.';
        }

        if (is_numeric($granted) && is_numeric($disbursed) && (float) $disbursed > (float) $granted) {
            $problems['disbursed_aid_amount'] = 'L\'importo erogato risulta superiore a quello concesso: verifica gli importi.';
        }

        return $problems;
    }
}
