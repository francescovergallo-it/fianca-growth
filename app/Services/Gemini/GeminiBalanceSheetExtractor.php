<?php

namespace App\Services\Gemini;

use App\Models\Client;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Facades\Log;

/**
 * Estrazione dei dati di bilancio da un PDF.
 *
 * Quali dati, e perché solo questi
 * --------------------------------
 * Fatturato, totale attivo, ULA e utile d'esercizio. Non l'intero bilancio:
 * questi quattro valori sono quelli che determinano la **classe dimensionale**
 * dell'impresa, e la classe dimensionale decide l'intensità di aiuto.
 * Estrarre il resto significherebbe mandare a un modello la contabilità di
 * un'azienda per dati che nessuno userebbe.
 *
 * Due anni, non uno
 * -----------------
 * Un bilancio riporta l'esercizio e il **comparativo precedente**. Si estraggono
 * entrambi: raddoppia lo storico a parità di documenti caricati, e lo storico
 * serve perché la classe dimensionale si consolida su due esercizi
 * consecutivi — una regola che con un anno solo non si può applicare.
 *
 * Niente entra in uso senza conferma
 * ----------------------------------
 * `ClientFinancial::isUsableForSizing()` rifiuta un dato estratto e non
 * confermato. È il presidio che conta: una classe dimensionale sbagliata
 * cambia l'intensità di aiuto, e l'errore emergerebbe **solo dal
 * provvedimento**.
 */
class GeminiBalanceSheetExtractor
{
    public function __construct(private readonly AiGateway $gateway) {}

    /**
     * @param  array{mime_type?: string, content?: string}  $document
     * @return array<string, mixed>|null
     */
    public function extract(array $document, Client $client): ?array
    {
        $content = $document['content'] ?? null;

        if (! is_string($content) || $content === '') {
            return null;
        }

        $prompt = <<<'PROMPT'
Analizza il bilancio allegato ed estrai un JSON valido con questa forma:

{
  "company_name": "",
  "years": [
    {
      "year": 2024,
      "revenue": 1234567.89,
      "balance_sheet_total": 2345678.90,
      "employees_ula": 12.5,
      "net_profit": 45678.90
    }
  ]
}

Significato dei campi:
- revenue: ricavi delle vendite e delle prestazioni (voce A1 del conto
  economico), NON il valore della produzione
- balance_sheet_total: totale dell'attivo dello stato patrimoniale
- employees_ula: unita lavorative annue, cioe' il numero medio di dipendenti
  nell'esercizio. Se il bilancio riporta solo il numero puntuale dei
  dipendenti, usa quello
- net_profit: utile (o perdita) dell'esercizio

Regole, in ordine di importanza:

1. NON INVENTARE. Se un valore non e' leggibile usa null. Un numero
   plausibile ma sbagliato cambia la classe dimensionale dell'impresa e quindi
   l'intensita' di aiuto: l'errore emergerebbe solo dal provvedimento.
2. Includi TUTTI gli esercizi presenti nel documento, compreso il comparativo
   dell'anno precedente, ognuno con il proprio anno.
3. Gli importi in euro, numeri decimali con il punto come separatore, senza
   simbolo di valuta e senza separatore delle migliaia. Se il bilancio e' in
   migliaia di euro, riporta il valore INTERO in euro.
4. year deve essere l'anno dell'esercizio (quattro cifre).
5. Rispondi SOLO con JSON puro, senza markdown e senza testo intorno.
PROMPT;

        $response = $this->gateway->tryGenerate(new AiRequest(
            purpose: 'estrazione_bilancio',
            prompt: $prompt,
            documents: [[
                'mime_type' => $document['mime_type'] ?? 'application/pdf',
                'content' => $content,
            ]],
            client: $client,
            expectsJson: true,
            timeoutSeconds: 90,
            temperature: 0.0,
        ));

        if ($response === null) {
            return null;
        }

        $decoded = $response->json();

        if (! is_array($decoded)) {
            Log::warning('[AI] Bilancio: risposta non interpretabile come JSON.', [
                'client_id' => $client->id,
            ]);

            return null;
        }

        $anni = $this->normalizeYears($decoded['years'] ?? []);

        if ($anni === []) {
            return null;
        }

        return [
            'company_name' => $this->toText($decoded['company_name'] ?? null),
            'years' => $anni,
            '_model' => $response->model,
            '_interaction_id' => $response->interactionId,
        ];
    }

    /**
     * Normalizza gli esercizi, scartando quelli inutilizzabili.
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeYears(mixed $anni): array
    {
        if (! is_array($anni)) {
            return [];
        }

        $righe = [];

        foreach ($anni as $riga) {
            if (! is_array($riga)) {
                continue;
            }

            $anno = $this->toYear($riga['year'] ?? null);

            if ($anno === null) {
                continue;
            }

            $valori = [
                'revenue' => $this->toNumber($riga['revenue'] ?? null),
                'balance_sheet_total' => $this->toNumber($riga['balance_sheet_total'] ?? null),
                'employees_ula' => $this->toNumber($riga['employees_ula'] ?? null),
                'net_profit' => $this->toNumber($riga['net_profit'] ?? null),
            ];

            /*
             * Un esercizio senza nessun valore si scarta.
             *
             * Registrarlo creerebbe una riga vuota che l'interfaccia mostra
             * come «dato presente, da confermare»: qualcuno la confermerebbe
             * senza accorgersi che non contiene niente.
             */
            if (array_filter($valori, fn ($v): bool => $v !== null) === []) {
                continue;
            }

            $righe[$anno] = ['year' => $anno, ...$valori];
        }

        // Dal più recente: è quello che interessa per la classe dimensionale.
        krsort($righe);

        return array_values($righe);
    }

    private function toYear(mixed $valore): ?int
    {
        if (! is_numeric($valore)) {
            return null;
        }

        $anno = (int) $valore;

        /*
         * Un anno fuori dal plausibile si scarta.
         *
         * Un modello che legge male una cifra può produrre il 2203: una riga
         * su un anno futuro resterebbe in elenco per sempre, e nessuno
         * saprebbe da dove viene.
         */
        return $anno >= 1990 && $anno <= (int) now()->year ? $anno : null;
    }

    private function toNumber(mixed $valore): ?float
    {
        if (is_int($valore) || is_float($valore)) {
            return (float) $valore;
        }

        if (! is_string($valore)) {
            return null;
        }

        $testo = trim((string) preg_replace('/[^0-9,.\-]/', '', $valore));

        if ($testo === '' || $testo === '-') {
            return null;
        }

        $ultimaVirgola = strrpos($testo, ',');
        $ultimoPunto = strrpos($testo, '.');

        if ($ultimaVirgola !== false && ($ultimoPunto === false || $ultimaVirgola > $ultimoPunto)) {
            $testo = str_replace(['.', ','], ['', '.'], $testo);
        } else {
            $testo = str_replace(',', '', $testo);
        }

        return is_numeric($testo) ? (float) $testo : null;
    }

    private function toText(mixed $valore): ?string
    {
        if (! is_string($valore)) {
            return null;
        }

        $testo = trim($valore);

        return $testo === '' ? null : mb_substr($testo, 0, 255);
    }
}
