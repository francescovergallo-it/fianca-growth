<?php

namespace App\Services\Gemini;

use App\Models\Client;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Carbon;

/**
 * La lettura assistita della domanda proponente (§11.1).
 *
 * Passa dallo stesso gateway delle fatture: il gateway rifiuta senza il
 * consenso AI dell'impresa, maschera i dati personali prima dell'invio e li
 * rimette al loro posto solo lato server, e registra ogni richiesta.
 *
 * Restituisce DATI, non decisioni: il servizio che lo usa ne fa una bozza del
 * piano e dei suggerimenti, che diventano validi solo con una conferma.
 */
class GeminiApplicationExtractor
{
    public function __construct(private readonly AiGateway $gateway) {}

    /**
     * @param  array{content: string, mime_type?: string}  $document
     * @param  array<int, array{code: string, name: string}>  $capitoli  i capitoli del bando, gli unici ammessi
     * @return array<string, mixed>
     */
    public function extract(array $document, Client $client, array $capitoli): array
    {
        $elenco = implode("\n", array_map(
            fn (array $c): string => sprintf('- %s: %s', $c['code'], $c['name']),
            $capitoli
        ));

        $prompt = <<<PROMPT
Analizza la domanda di agevolazione allegata ed estrai un JSON valido con queste chiavi:

items, investment_start_date, investment_end_date, schedule, technical_titles

Capitoli di spesa del bando (usa SOLO questi codici):
{$elenco}

Regole, in ordine di importanza:

1. NON INVENTARE. Se un dato non è leggibile, usa stringa vuota per i testi e
   null per numeri e date. Un valore plausibile ma sbagliato è peggio di un
   valore mancante, perché diventa il piano su cui si rendiconta.
2. items: array di voci d'investimento, ognuna con chapter_code (uno dei
   codici sopra, oppure stringa vuota se non è chiaro), description,
   amount (numero decimale con il punto, senza simbolo di valuta),
   supplier_name (stringa vuota se non indicato).
3. investment_start_date e investment_end_date in formato AAAA-MM-GG.
4. schedule: array di fasi del cronoprogramma con phase, start_date, end_date.
5. technical_titles: array di titoli abilitativi o certificazioni citati come
   necessari (es. SCIA, permesso di costruire, agibilità), come stringhe.
   Solo quelli scritti nel documento.
6. Rispondi SOLO con JSON puro, senza markdown e senza testo intorno.
PROMPT;

        $risposta = $this->gateway->generate(new AiRequest(
            purpose: 'lettura_domanda_proponente',
            prompt: $prompt,
            documents: [[
                'mime_type' => $document['mime_type'] ?? 'application/pdf',
                'content' => $document['content'],
            ]],
            client: $client,
            expectsJson: true,
            timeoutSeconds: 120,
            temperature: 0.0,
        ));

        $dati = $risposta->json();

        if (! is_array($dati)) {
            return ['items' => [], 'schedule' => [], 'technical_titles' => [], 'unreadable' => true];
        }

        $codiciAmmessi = array_column($capitoli, 'code');

        $voci = [];

        foreach ((array) ($dati['items'] ?? []) as $voce) {
            if (! is_array($voce)) {
                continue;
            }

            $descrizione = trim((string) ($voce['description'] ?? ''));

            if ($descrizione === '') {
                continue;
            }

            $codice = (string) ($voce['chapter_code'] ?? '');

            $voci[] = [
                // Un codice che il bando non ha non si accetta: si tratta come «non chiaro».
                'chapter_code' => in_array($codice, $codiciAmmessi, true) ? $codice : '',
                'description' => mb_substr($descrizione, 0, 500),
                'amount' => is_numeric($voce['amount'] ?? null) && (float) $voce['amount'] > 0
                    ? round((float) $voce['amount'], 2)
                    : null,
                'supplier_name' => mb_substr(trim((string) ($voce['supplier_name'] ?? '')), 0, 255),
            ];
        }

        return [
            'items' => $voci,
            'investment_start_date' => $this->data($dati['investment_start_date'] ?? null),
            'investment_end_date' => $this->data($dati['investment_end_date'] ?? null),
            'schedule' => array_values(array_filter(array_map(fn ($f): ?array => is_array($f) && filled($f['phase'] ?? null) ? [
                'phase' => mb_substr(trim((string) $f['phase']), 0, 255),
                'start_date' => $this->data($f['start_date'] ?? null),
                'end_date' => $this->data($f['end_date'] ?? null),
            ] : null, (array) ($dati['schedule'] ?? [])))),
            'technical_titles' => array_values(array_unique(array_filter(array_map(
                fn ($t): string => mb_substr(trim((string) $t), 0, 120),
                (array) ($dati['technical_titles'] ?? [])
            )))),
            'unreadable' => false,
            '_model' => $risposta->model,
        ];
    }

    /**
     * Una data plausibile, o null: un anno assurdo si scarta invece di finire
     * nel cronoprogramma.
     */
    private function data(mixed $valore): ?string
    {
        if (! is_string($valore) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) !== 1) {
            return null;
        }

        try {
            $data = Carbon::parse($valore);
        } catch (\Throwable) {
            return null;
        }

        return $data->year >= 2000 && $data->year <= 2100 ? $data->toDateString() : null;
    }
}
