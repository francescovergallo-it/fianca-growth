<?php

namespace App\Services\Gemini;

use App\Support\SecretSanitizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiSurveyReportService
{
    private ?string $lastErrorMessage = null;

    public function analyzeSurveyPdf(string $pdfBinary, string $context = ''): ?array
    {
        $this->lastErrorMessage = null;
        $prompt = <<<PROMPT
Sei un consulente senior del modello 4A (Ascolto, Analisi, Azioni, Assistenza), con focus su AI, marketing, governance e conformita` normativa.
Analizza il PDF del Wizard Ascolto e restituisci SOLO JSON valido con questa struttura:
{
  "executive_summary": "max 1200 caratteri",
  "phase_focus": {
    "ascolto": "testo breve",
    "analisi": "testo breve",
    "azioni": "testo breve",
    "assistenza": "testo breve"
  },
  "critical_points": [
    {
      "title": "criticita`",
      "severity": "low|medium|high|critical",
      "normative_ref": "UNI/ISO o altro riferimento",
      "why_it_matters": "impatto"
    }
  ],
  "improvement_points": [
    {
      "title": "opportunita`",
      "priority": "quick_win|short_term|mid_term",
      "recommended_action": "azione suggerita",
      "expected_benefit": "beneficio"
    }
  ],
  "top_priorities_30_60_90": {
    "next_30_days": ["..."],
    "next_60_days": ["..."],
    "next_90_days": ["..."]
  }
}

Regole:
- Cita dove possibile norme UNI/ISO coerenti (es. ISO 9001, ISO 27001, ISO/IEC 42001) senza inventare articoli.
- Bilancia conformita` e crescita marketing/AI.
- Se i dati sono parziali, dichiaralo nella summary.
- Niente testo fuori dal JSON.

Contesto aggiuntivo:
{$context}
PROMPT;

        return $this->send([
            ['text' => $prompt],
            [
                'inlineData' => [
                    'mimeType' => 'application/pdf',
                    'data' => base64_encode($pdfBinary),
                ],
            ],
        ]);
    }

    public function reviewCompilationDraft(string $section, array $draft, string $focus = ''): ?array
    {
        $this->lastErrorMessage = null;
        $draftJson = json_encode($draft, JSON_UNESCAPED_UNICODE);
        if (! is_string($draftJson)) {
            $this->lastErrorMessage = 'Bozza non serializzabile.';

            return null;
        }

        $prompt = <<<PROMPT
Sei un assistente di compilazione per la sezione "{$section}" del progetto PAN4A.
L'utente chiede supporto per correggere e migliorare i contenuti inseriti.

Bozza attuale (JSON):
{$draftJson}

Focus utente:
{$focus}

Restituisci SOLO JSON valido con struttura:
{
  "quality_score": 0,
  "strengths": ["..."],
  "issues_found": [
    {
      "field": "nome_campo",
      "issue": "problema individuato",
      "suggested_fix": "correzione proposta"
    }
  ],
  "improved_texts": {
    "nome_campo": "testo migliorato"
  },
  "next_steps": ["..."]
}

Regole:
- quality_score da 0 a 100
- suggerimenti pratici, sintetici e immediatamente applicabili
- Se section = "Mappatura Processi", usa in improved_texts le chiavi esatte del form (es. name, description, criticalities, improvement_opportunities, ecc.).
- Se section = "Wizard Ascolto", usa in improved_texts uno di questi due formati:
  1) "question_{id}_response_value": "testo"
  2) "question_{id}_consultant_notes": "testo"
  oppure un oggetto annidato: "question_{id}": {"response_value":"...", "consultant_notes":"..."}
- nessun testo fuori dal JSON.
PROMPT;

        return $this->send([
            ['text' => $prompt],
        ]);
    }

    public function suggestProcessOwnerFromOrgChart(
        string $documentBinary,
        string $mimeType,
        array $processDraft,
        string $focus = ''
    ): ?array {
        $this->lastErrorMessage = null;
        $draftJson = json_encode($processDraft, JSON_UNESCAPED_UNICODE);
        if (! is_string($draftJson)) {
            $this->lastErrorMessage = 'Bozza processo non serializzabile.';

            return null;
        }

        $prompt = <<<PROMPT
Analizza l'organigramma allegato e proponi il ruolo owner piu` adatto per il processo descritto.
Se possibile, suggerisci anche il nominativo operatore coerente con il ruolo.

Bozza processo:
{$draftJson}

Focus:
{$focus}

Restituisci SOLO JSON valido con struttura:
{
  "suggested_owner_role": "ruolo consigliato",
  "suggested_operator_name": "nome e cognome operatore (se presente in organigramma, altrimenti stringa vuota)",
  "supporting_function": "funzione aziendale di supporto",
  "confidence": 0,
  "reason": "motivazione sintetica",
  "notes": ["nota 1", "nota 2"]
}

Regole:
- confidence intero 0-100
- non inventare ruoli non coerenti con organigramma
- se il nominativo non e` ricavabile in modo affidabile, usa stringa vuota in suggested_operator_name
- nessun testo fuori dal JSON.
PROMPT;

        return $this->send([
            ['text' => $prompt],
            [
                'inlineData' => [
                    'mimeType' => $mimeType,
                    'data' => base64_encode($documentBinary),
                ],
            ],
        ]);
    }

    public function redrawOrgChartDiagram(
        string $documentBinary,
        string $mimeType,
        string $companyName = ''
    ): ?array {
        $this->lastErrorMessage = null;

        $prompt = <<<PROMPT
Analizza l'organigramma allegato e ridisegnalo in formato SVG pulito, leggibile e professionale.
L'obiettivo e` ottenere un organigramma standardizzato ma fedele ai ruoli presenti nel documento.

Nome azienda (se disponibile): {$companyName}

Restituisci SOLO JSON valido con struttura:
{
  "title": "titolo organigramma",
  "svg": "<svg ...>...</svg>",
  "operators": [
    {
      "full_name": "nome cognome",
      "role": "ruolo",
      "department": "reparto/funzione"
    }
  ],
  "notes": ["nota 1", "nota 2"]
}

Regole obbligatorie:
- Nel campo "svg" inserisci SVG completo e valido (con tag <svg> root).
- Layout top-down, riquadri per ruolo/persona e linee di collegamento.
- Mantieni i nomi e i ruoli leggibili.
- Vietato sovrapporre riquadri o testi: lascia sempre uno spazio orizzontale minimo di 24px tra box fratelli.
- Se un testo e` lungo, vai a capo su piu` righe (`<text>` multipli) e mantienilo dentro il riquadro.
- Evita di far uscire il testo dai bordi dei box (riduci font-size se necessario, minimo 11px per i nomi).
- Estrai in "operators" un elenco persone senza duplicati (se nome assente, non inserirlo).
- Non usare script, iframe o riferimenti esterni.
- Nessun testo fuori dal JSON.
PROMPT;

        return $this->send([
            ['text' => $prompt],
            [
                'inlineData' => [
                    'mimeType' => $mimeType,
                    'data' => base64_encode($documentBinary),
                ],
            ],
        ]);
    }

    public function generateOrgChartFromProjectData(
        string $companyName,
        array $context,
        string $focus = ''
    ): ?array {
        $this->lastErrorMessage = null;
        $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE);
        if (! is_string($contextJson)) {
            $this->lastErrorMessage = 'Contesto progetto non serializzabile.';

            return null;
        }

        $prompt = <<<PROMPT
Genera un nuovo organigramma aziendale in base ai dati strutturati del progetto.
Fonte primaria obbligatoria: elenco "operators" del contesto.
Non devi analizzare immagini o PDF: usa solo il contesto testuale fornito.

Azienda: {$companyName}
Focus opzionale utente:
{$focus}

Contesto completo progetto (JSON):
{$contextJson}

Restituisci SOLO JSON valido con struttura:
{
  "title": "titolo organigramma",
  "svg": "<svg ...>...</svg>",
  "operators": [
    {
      "full_name": "nome cognome",
      "role": "ruolo",
      "department": "reparto/funzione"
    }
  ],
  "notes": ["nota 1", "nota 2"]
}

Regole obbligatorie:
- Costruisci la gerarchia partendo obbligatoriamente dall'elenco operators.
- Non usare o inferire strutture da eventuali immagini/caricamenti organigramma.
- Usa processi/strumenti/canali solo come contesto secondario di supporto.
- Se mancano dati gerarchici, proponi una struttura ragionevole ma esplicita l'assunzione in "notes".
- SVG valido completo con root <svg>, layout top-down, box separati e collegamenti leggibili.
- Testo sempre dentro i box; evita sovrapposizioni.
- In "operators" inserisci elenco senza duplicati.
- Nessun testo fuori dal JSON.
PROMPT;

        return $this->send([
            ['text' => $prompt],
        ]);
    }

    public function generateHoldingOrgChartFromProjectData(
        string $companyName,
        array $context,
        string $focus = ''
    ): ?array {
        $this->lastErrorMessage = null;
        $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE);
        if (! is_string($contextJson)) {
            $this->lastErrorMessage = 'Contesto holding non serializzabile.';

            return null;
        }

        $holdingName = (string) data_get($context, 'holding_structure.holding_name', 'Gruppo DBR (Holding)');
        $companies = data_get($context, 'holding_structure.companies', []);
        $companiesList = is_array($companies) ? implode(' | ', array_map('strval', $companies)) : '';

        $prompt = <<<PROMPT
Genera un organigramma HOLDING multi-società allineato alla mappatura processi reale del progetto.

Struttura OBBLIGATORIA (4 livelli, top-down):
1) Livello HOLDING: "{$holdingName}"
2) Livello SOCIETÀ (affiancate): {$companiesList}
3) Livello FUNZIONI/REPARTI per ogni società (es. CGE, CCA, GOC, UGA, TEC, SIC, RES)
4) Livello PERSONE con ruolo reale odierno (da operators.role + owner_role + mapped_processes)

Azienda/progetto: {$companyName}
Focus utente:
{$focus}

Contesto JSON (fonte primaria — NON inventare persone non presenti in operators):
{$contextJson}

Restituisci SOLO JSON valido:
{
  "title": "Organigramma Holding Gruppo DBR",
  "svg": "<svg ...>...</svg>",
  "operators": [
    {"full_name":"...", "role":"...", "department":"...", "company":"DBR|FBI|2F|multi"}
  ],
  "notes": ["nota strutturale 1", "nota 2"]
}

Regole obbligatorie:
- Ogni persona in "operators" deve esistere nel contesto operators.
- Posiziona ogni persona nella società indicata in "companies" (se multi-società, mostra collegamento trasversale con nota).
- Il ruolo nel box persona deve riflettere il lavoro reale (mapped_processes + real_work_summary), non solo il titolo formale.
- Riporta codici processo principali (es. GOC.P01, UGA.PR08) come sottotesto quando utili.
- Persone con mapped_processes_count = 0 vanno comunque inserite con ruolo formale.
- SVG valido, layout leggibile, box non sovrapposti, testo dentro i riquadri.
- Colori distinti per le 3 società (tonalità diverse ma professionali).
- Nessun testo fuori dal JSON.
PROMPT;

        return $this->send([
            ['text' => $prompt],
        ]);
    }

    private function send(array $parts): ?array
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');

        if (! $apiKey) {
            Log::warning('GEMINI_API_KEY non configurata per survey report.');
            $this->lastErrorMessage = 'GEMINI_API_KEY non configurata.';

            return null;
        }

        try {
            $response = Http::timeout(180)
                ->withOptions([
                    'verify' => $this->resolveSslVerify(),
                ])
                ->retry(2, 500)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                    'contents' => [['parts' => $parts]],
                ]);
        } catch (\Throwable $exception) {
            $this->lastErrorMessage = SecretSanitizer::sanitize($exception->getMessage());
            Log::warning('Errore connessione Gemini su survey report.', [
                'message' => $this->lastErrorMessage,
            ]);

            return null;
        }

        if (! $response->ok()) {
            $this->lastErrorMessage = sprintf(
                'Gemini HTTP %d: %s',
                $response->status(),
                SecretSanitizer::sanitize((string) $response->body())
            );
            Log::warning('Risposta Gemini non valida su survey report.', [
                'status' => $response->status(),
                'body' => SecretSanitizer::sanitize((string) $response->body()),
            ]);

            return null;
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text)) {
            $this->lastErrorMessage = 'Gemini non ha restituito testo.';

            return null;
        }

        $cleaned = trim($text);
        $cleaned = preg_replace('/^```json\s*|\s*```$/m', '', $cleaned) ?? $cleaned;
        $decoded = json_decode(trim($cleaned), true);

        if (! is_array($decoded)) {
            $this->lastErrorMessage = 'Gemini ha restituito JSON non valido.';

            return null;
        }

        return [
            ...$decoded,
            '_raw_response' => $cleaned,
            '_model' => $model,
        ];
    }

    private function resolveSslVerify(): bool
    {
        $sslVerify = config('services.gemini.ssl_verify');
        if ($sslVerify === null || $sslVerify === '') {
            return ! app()->environment('local');
        }

        return filter_var($sslVerify, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }
}
