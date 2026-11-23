<?php

namespace App\Services\Gemini;

use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Facades\Log;

/**
 * Trascrizione delle righe di un estratto conto bancario.
 *
 * Il modello TRASCRIVE, non abbina
 * --------------------------------
 * Qui si chiede una cosa sola: leggere le righe del PDF e restituirle come
 * dati — data, descrizione, importo, segno. **Non** a quale fattura
 * corrispondono: quello lo fa `ReconciliationMatcher`, in PHP.
 *
 * La divisione non è pignoleria. A un modello a cui si chiede «a quale
 * fattura corrisponde questo bonifico» risponde sempre qualcosa, anche quando
 * la risposta non c'è, e la risposta sembra buona; mentre un errore di
 * trascrizione si vede confrontando con il PDF, che resta allegato.
 *
 * I nomi dei clienti escono dal perimetro
 * ---------------------------------------
 * Va detto chiaro: l'estratto conto è un documento **nostro**, quindi il
 * consenso AI delle aziende non c'entra — ma le ragioni sociali di chi ha
 * pagato sono dentro le descrizioni, e sono proprio il dato con cui si
 * abbina. Mandando il PDF al provider, quei nomi escono. Non c'è modo di
 * mascherarli e abbinare allo stesso tempo.
 *
 * Per questo la lettura è spegnibile (`fianca.statement_reading.ai_enabled`):
 * spenta, le righe si inseriscono a mano e tutto il resto funziona identico.
 */
class GeminiStatementExtractor
{
    public function __construct(private readonly AiGateway $gateway) {}

    /**
     * @param  array{mime_type?: string, content?: string}  $document
     * @return array<int, array<string, mixed>>|null
     */
    public function extract(array $document): ?array
    {
        $content = $document['content'] ?? null;

        if (! is_string($content) || $content === '') {
            return null;
        }

        $prompt = <<<'PROMPT'
Trascrivi i movimenti dell'estratto conto bancario allegato. Restituisci un
JSON valido con questa forma:

{
  "lines": [
    {"date": "2026-11-20", "description": "BONIFICO DA ALFA SRL FATT 12", "amount": 1220.00},
    {"date": "2026-11-21", "description": "COMMISSIONI", "amount": -2.50}
  ]
}

Significato dei campi:
- date: la data valuta del movimento, in formato AAAA-MM-GG. Se l'estratto
  riporta sia data contabile sia data valuta, usa la VALUTA.
- description: la causale cosi' come sta sull'estratto, per intero, compreso
  il nome di chi ha pagato e il riferimento alla fattura se c'e'.
- amount: l'importo. POSITIVO per le entrate (accrediti), NEGATIVO per le
  uscite (addebiti). Numero decimale con il punto, senza simbolo di valuta e
  senza separatore delle migliaia.

Regole, in ordine di importanza:

1. NON INVENTARE e NON INTERPRETARE. Devi trascrivere quello che c'e'
   scritto. Non dedurre a quale fattura si riferisce un bonifico, non
   correggere nomi, non completare abbreviazioni: a questo pensa il
   programma, e un nome "sistemato" fa fallire l'abbinamento.
2. TUTTI i movimenti, comprese le uscite, le commissioni e i giroconti. Una
   trascrizione che salta delle righe sembra completa ed e' sbagliata: chi
   confronta con il PDF non si fida piu'.
3. NON riportare il saldo iniziale, il saldo finale e i totali di colonna:
   non sono movimenti.
4. Se una riga e' illeggibile, mettila con description "riga illeggibile" e
   amount null, invece di saltarla o di indovinare.
5. Mantieni l'ordine in cui le righe stanno sull'estratto.
6. Rispondi SOLO con JSON puro, senza markdown e senza testo intorno.
PROMPT;

        $response = $this->gateway->tryGenerate(new AiRequest(
            purpose: 'estrazione_estratto_conto',
            prompt: $prompt,
            documents: [[
                'mime_type' => $document['mime_type'] ?? 'application/pdf',
                'content' => $content,
            ]],

            /*
             * Nessun `client`: l'estratto conto è nostro.
             *
             * È anche la ragione per cui il controllo del consenso non
             * scatta: non esiste un cliente di cui questo documento sia.
             */
            expectsJson: true,
            timeoutSeconds: 120,
            temperature: 0.0,
        ));

        if ($response === null) {
            return null;
        }

        $decoded = $response->json();

        if (! is_array($decoded)) {
            Log::warning('[AI] Estratto conto: risposta non interpretabile come JSON.');

            return null;
        }

        $righe = $decoded['lines'] ?? $decoded['movimenti'] ?? $decoded;

        if (! is_array($righe)) {
            return null;
        }

        return $this->normalize($righe);
    }

    /**
     * @param  array<array-key, mixed>  $righe
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $righe): array
    {
        $pulite = [];

        foreach ($righe as $riga) {
            if (! is_array($riga)) {
                continue;
            }

            $pulite[] = [
                'date' => $riga['date'] ?? $riga['data'] ?? null,
                'description' => (string) ($riga['description'] ?? $riga['causale'] ?? ''),
                'amount' => $riga['amount'] ?? $riga['importo'] ?? null,
            ];
        }

        return $pulite;
    }
}
