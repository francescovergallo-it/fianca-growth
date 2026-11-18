<?php

namespace App\Services\Mandates;

use App\Models\FeeSchedule;
use App\Models\Mandate;

/**
 * Quanto si fattura, e perché.
 *
 * Il risultato non è un numero: è un numero **con la spiegazione di come ci si
 * è arrivati**. Una success fee che compare come cifra secca viene contestata
 * al telefono e ricalcolata a mano ogni volta; una che porta con sé
 * «agevolazione 300.000 € × 3% = 9.000 €, sopra il minimo di 2.000 €» chiude
 * la conversazione.
 *
 * I due modi di applicare gli scaglioni
 * -------------------------------------
 * Su 300.000 € con 5% fino a 100.000 e 3% oltre:
 *
 * - **on_total**: lo scaglione in cui cade l'importo si applica a tutto →
 *   9.000 €;
 * - **marginal**: ogni scaglione sulla propria fetta → 5.000 + 6.000 =
 *   11.000 €.
 *
 * Duemila euro di differenza su un solo cliente, e nessuno dei due è «il
 * modo giusto» in assoluto: dipende da come è scritto il contratto. Per questo
 * è un dato del listino e non una scelta del programmatore, e per questo il
 * risultato dice sempre quale modo ha usato.
 */
class FeeCalculator
{
    /**
     * Il compenso di successo su un'agevolazione concessa.
     *
     * @param  array<int, array<string, mixed>>  $brackets
     * @return array<string, mixed>
     */
    public function successFee(
        float $grantedAmount,
        array $brackets,
        float $minimum = 0.0,
        string $mode = FeeSchedule::MODE_ON_TOTAL
    ): array {
        if ($grantedAmount <= 0) {
            return $this->result(0.0, 'Nessuna agevolazione concessa: nessun compenso di successo.', $mode, 0.0);
        }

        $ordinati = $this->sortBrackets($brackets);

        if ($ordinati === []) {
            /*
             * Nessuno scaglione: si applica il minimo, se c'è.
             *
             * Restituire zero sarebbe peggio: un listino incompleto
             * produrrebbe fatture a zero euro senza che nulla lo segnali.
             */
            return $this->result(
                $minimum,
                $minimum > 0
                    ? 'Nessuno scaglione configurato: si applica il minimo.'
                    : 'Nessuno scaglione configurato e nessun minimo: compenso non calcolabile.',
                $mode,
                0.0
            );
        }

        [$calcolato, $spiegazione, $percentuale] = $mode === FeeSchedule::MODE_MARGINAL
            ? $this->marginal($grantedAmount, $ordinati)
            : $this->onTotal($grantedAmount, $ordinati);

        if ($calcolato < $minimum) {
            return $this->result(
                $minimum,
                sprintf(
                    '%s = %s, sotto il minimo di %s: si applica il minimo.',
                    $spiegazione,
                    $this->euro($calcolato),
                    $this->euro($minimum)
                ),
                $mode,
                $percentuale
            );
        }

        return $this->result($calcolato, $spiegazione, $mode, $percentuale);
    }

    /**
     * Il quadro economico completo di un mandato.
     *
     * @return array<string, mixed>
     */
    public function forMandate(Mandate $mandate, float $grantedAmount = 0.0): array
    {
        $success = $this->successFee(
            $grantedAmount,
            $mandate->brackets ?? [],
            (float) $mandate->success_fee_minimum,
            (string) $mandate->bracket_mode
        );

        $rendicontazione = $this->reporting($mandate);

        $totale = (float) $mandate->setup_fee + (float) $success['amount'] + (float) ($rendicontazione['amount'] ?? 0);

        return [
            'setup_fee' => round((float) $mandate->setup_fee, 2),
            'setup_fee_formatted' => $this->euro((float) $mandate->setup_fee),
            'success' => $success,
            'reporting' => $rendicontazione,
            'total' => round($totale, 2),
            'total_formatted' => $this->euro($totale),
        ];
    }

    /**
     * La rendicontazione: inclusa, a parte, o **non deciso**.
     *
     * `null` non è «no». Trattarlo come un no farebbe comparire un importo a
     * parte per un servizio che il cliente credeva compreso, e quella
     * discussione si fa a lavoro finito.
     *
     * @return array<string, mixed>
     */
    private function reporting(Mandate $mandate): array
    {
        if ($mandate->reporting_included === true) {
            return [
                'amount' => 0.0,
                'included' => true,
                'explanation' => 'Rendicontazione compresa nel mandato.',
            ];
        }

        if ($mandate->reporting_included === false) {
            return [
                'amount' => round((float) ($mandate->reporting_fee ?? 0), 2),
                'included' => false,
                'explanation' => $mandate->reporting_fee === null
                    ? 'Rendicontazione esclusa: importo da concordare.'
                    : sprintf('Rendicontazione a parte: %s.', $this->euro((float) $mandate->reporting_fee)),
            ];
        }

        return [
            'amount' => 0.0,
            'included' => null,
            'explanation' => 'Rendicontazione: da decidere. Non è compresa e non è stata '
                .'quotata — va definito prima della firma.',
        ];
    }

    /**
     * La percentuale dello scaglione in cui cade l'importo, su tutto.
     *
     * @param  array<int, array<string, float|null>>  $brackets
     * @return array{0: float, 1: string, 2: float}
     */
    private function onTotal(float $amount, array $brackets): array
    {
        $scelto = null;

        foreach ($brackets as $bracket) {
            if ($amount < $bracket['from']) {
                continue;
            }

            if ($bracket['to'] === null || $amount <= $bracket['to']) {
                $scelto = $bracket;

                break;
            }
        }

        /*
         * Importo fuori da ogni scaglione: si usa l'ultimo.
         *
         * Succede quando il listino si ferma a una cifra e l'agevolazione la
         * supera. L'alternativa - nessuna percentuale, compenso zero - sarebbe
         * un errore silenzioso proprio sui casi più grossi.
         */
        if ($scelto === null) {
            $scelto = $brackets[array_key_last($brackets)];
        }

        $percentuale = (float) $scelto['percent'];
        $importo = round($amount * $percentuale / 100, 2);

        return [
            $importo,
            sprintf(
                'Agevolazione %s × %s%%',
                $this->euro($amount),
                $this->percent($percentuale)
            ),
            $percentuale,
        ];
    }

    /**
     * Ogni scaglione sulla propria fetta.
     *
     * @param  array<int, array<string, float|null>>  $brackets
     * @return array{0: float, 1: string, 2: float}
     */
    private function marginal(float $amount, array $brackets): array
    {
        $totale = 0.0;
        $pezzi = [];

        foreach ($brackets as $bracket) {
            $da = (float) $bracket['from'];

            if ($amount <= $da) {
                break;
            }

            $a = $bracket['to'] === null ? $amount : min($amount, (float) $bracket['to']);
            $fetta = $a - $da;

            if ($fetta <= 0) {
                continue;
            }

            $quota = round($fetta * (float) $bracket['percent'] / 100, 2);
            $totale += $quota;

            $pezzi[] = sprintf(
                '%s × %s%% = %s',
                $this->euro($fetta),
                $this->percent((float) $bracket['percent']),
                $this->euro($quota)
            );
        }

        $percentuale = $amount > 0 ? round($totale / $amount * 100, 3) : 0.0;

        return [
            round($totale, 2),
            implode(' + ', $pezzi),
            $percentuale,
        ];
    }

    /**
     * Scaglioni normalizzati e ordinati.
     *
     * Accetta sia le righe del listino sia la copia congelata sul mandato:
     * sono la stessa cosa in due forme, e trattarle in due modi diversi
     * produrrebbe due risultati per lo stesso contratto.
     *
     * @param  array<int, array<string, mixed>>  $brackets
     * @return array<int, array<string, float|null>>
     */
    private function sortBrackets(array $brackets): array
    {
        $normalizzati = [];

        foreach ($brackets as $bracket) {
            $da = (float) ($bracket['from'] ?? $bracket['from_amount'] ?? 0);
            $a = $bracket['to'] ?? $bracket['to_amount'] ?? null;
            $percentuale = (float) ($bracket['percent'] ?? 0);

            $normalizzati[] = [
                'from' => $da,
                'to' => $a === null ? null : (float) $a,
                'percent' => $percentuale,
            ];
        }

        usort(
            $normalizzati,
            fn (array $a, array $b): int => $a['from'] <=> $b['from']
        );

        return $normalizzati;
    }

    /**
     * @return array<string, mixed>
     */
    private function result(float $amount, string $explanation, string $mode, float $percent): array
    {
        return [
            'amount' => round($amount, 2),
            'amount_formatted' => $this->euro($amount),
            'explanation' => $explanation,
            'mode' => $mode,
            'mode_label' => FeeSchedule::MODE_LABELS[$mode] ?? $mode,
            'effective_percent' => $percent,
        ];
    }

    private function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    }
}
