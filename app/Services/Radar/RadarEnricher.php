<?php

namespace App\Services\Radar;

use App\Models\RadarItem;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Carbon;

/**
 * La scheda operativa di un avviso: da pagina web a campi leggibili.
 *
 * Passa dal gateway AI come ogni altra chiamata (mascheratura, limite,
 * registro): nessuna chiave a parte. Gira solo sulle voci sopra la soglia,
 * perché ogni scheda costa.
 *
 * Il modello non deve interpretare né consigliare: estrae quello che c'è
 * scritto e dichiara ciò che non trova. La scheda è un aiuto alla lettura e
 * NON entra nel catalogo da sola: alla promozione l'amministratore decide
 * cosa riportare, e il bando nasce comunque da validare.
 */
class RadarEnricher
{
    private const INSTRUCTIONS = <<<'TXT'
Sei un analista di finanza agevolata. Ricevi il testo grezzo della pagina web di un avviso pubblico italiano.

Estrai SOLO le informazioni effettivamente presenti nel testo. Questa è la regola più importante: se un dato non c'è, scrivi null. Non dedurre, non completare con quello che di solito prevedono bandi simili, non usare conoscenze pregresse sulla misura. Una scheda con molti null è corretta; una scheda inventata fa perdere giornate di lavoro a chi la legge.

Rispondi SOLO con un oggetto JSON valido, senza testo prima o dopo, con esattamente queste chiavi:

{
  "e_un_bando": true/false,
  "ente_erogatore": string|null,
  "oggetto": string|null,
  "beneficiari": string|null,
  "dimensione_impresa": string|null,
  "settori_ammessi": string|null,
  "territorio": string|null,
  "spese_ammissibili": [string],
  "spese_escluse": [string],
  "dotazione_finanziaria": string|null,
  "contributo_min": string|null,
  "contributo_max": string|null,
  "intensita_aiuto": string|null,
  "forma_agevolazione": string|null,
  "regime_aiuto": string|null,
  "apertura": "yyyy-mm-dd"|null,
  "scadenza": "yyyy-mm-dd"|null,
  "modalita": "sportello"|"graduatoria"|"altro"|null,
  "documenti_richiesti": [string],
  "piattaforma_presentazione": string|null,
  "cumulabilita": string|null,
  "note_operative": string|null,
  "confidenza": "alta"|"media"|"bassa"
}

"e_un_bando": false se la pagina è una notizia, una delibera, una gara d'appalto, un concorso per personale o altro che non sia un avviso di finanza agevolata per imprese.
"confidenza": "bassa" se il testo è parziale o rimanda ad allegati che non hai.
TXT;

    public function __construct(private readonly AiGateway $gateway) {}

    /**
     * Le schede per le voci in coda sopra soglia che non l'hanno ancora.
     *
     * @return array{done: int, not_a_call: int, failed: int}
     */
    public function enrichPending(?int $limit = null, ?User $actor = null): array
    {
        $limit ??= (int) config('radar.enrich_daily_limit', 20);
        $result = ['done' => 0, 'not_a_call' => 0, 'failed' => 0];

        $items = RadarItem::query()
            ->open()
            ->whereNull('sheet_generated_at')
            ->where('score', '>=', (float) config('radar.enrich_min_score', 6.0))
            ->orderByDesc('score')
            ->limit($limit)
            ->get();

        foreach ($items as $item) {
            $sheet = $this->sheet($item, $actor);

            if (isset($sheet['errore'])) {
                $result['failed']++;
            } elseif (($sheet['e_un_bando'] ?? null) === false) {
                $result['not_a_call']++;
            } else {
                $result['done']++;
            }
        }

        return $result;
    }

    /**
     * La scheda di una voce, salvata sulla voce.
     *
     * @return array<string, mixed>
     */
    public function sheet(RadarItem $item, ?User $actor = null): array
    {
        $text = mb_substr((string) ($item->body ?: $item->summary), 0, 30000);

        if (mb_strlen($text) < 120) {
            // Niente chiamata: con due righe il modello inventerebbe.
            return $this->save($item, ['errore' => 'testo insufficiente per l\'analisi', 'confidenza' => 'bassa']);
        }

        $prompt = "TITOLO: {$item->title}\n"
            ."FONTE: {$item->source_name} ({$item->level})\n"
            ."URL: {$item->url}\n\n"
            ."TESTO DELLA PAGINA:\n{$text}";

        $response = $this->gateway->tryGenerate(new AiRequest(
            purpose: 'radar_scheda_bando',
            prompt: $prompt,
            actor: $actor,
            expectsJson: true,
            timeoutSeconds: 60,
            systemPrompt: self::INSTRUCTIONS,
            temperature: 0.0,
            maxOutputTokens: 2000,
        ));

        if ($response === null) {
            // Il motivo l'ha già registrato il gateway. La voce resta senza
            // scheda e il giro di domani riprova.
            return ['errore' => 'chiamata non eseguita'];
        }

        return $this->save($item, self::parseJson($response->text));
    }

    /**
     * Il modello ogni tanto incarta il JSON in un blocco markdown.
     *
     * @return array<string, mixed>
     */
    public static function parseJson(string $raw): array
    {
        $raw = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($raw)));
        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $raw, $m)) {
            $decoded = json_decode($m[0], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return ['errore' => 'risposta non interpretabile', 'grezzo' => mb_substr($raw, 0, 500)];
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @return array<string, mixed>
     */
    private function save(RadarItem $item, array $sheet): array
    {
        $item->forceFill([
            'sheet' => $sheet,
            'sheet_generated_at' => Carbon::now(),
        ])->save();

        return $sheet;
    }
}
