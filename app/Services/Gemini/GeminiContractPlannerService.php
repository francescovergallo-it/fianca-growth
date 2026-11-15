<?php

namespace App\Services\Gemini;

use App\Support\SecretSanitizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiContractPlannerService
{
    private ?string $lastErrorMessage = null;

    public function extractPlanFromDocument(string $binaryContent, string $mimeType): ?array
    {
        $this->lastErrorMessage = null;
        $prompt = <<<'PROMPT'
Analizza il preventivo/contratto allegato e restituisci SOLO JSON valido con questa struttura:
{
  "tasks": [
    {
      "title": "titolo azione",
      "description": "azione",
      "sub_actions": ["sotto azione 1", "sotto azione 2"],
      "expected_output": "output atteso",
      "planned_days": 3.5,
      "scope": "ambito/servizio contrattuale",
      "quote_item": "riferimento quotazione/voce economica"
    }
  ]
}

Regole:
- planned_days numerico (0 se non presente)
- sub_actions array (vuoto se non presenti)
- se un valore manca usa stringa vuota o array vuoto
- non aggiungere testo extra.
PROMPT;

        return $this->sendPromptWithDocument($prompt, $binaryContent, $mimeType);
    }

    public function suggestTaskAdjustments(string $context, array $currentTasks): ?array
    {
        $this->lastErrorMessage = null;
        $tasksJson = json_encode($currentTasks, JSON_UNESCAPED_UNICODE);
        if (! is_string($tasksJson)) {
            $this->lastErrorMessage = 'Impossibile serializzare i task correnti.';

            return null;
        }

        $prompt = <<<PROMPT
Contesto progettuale aggiornato:
{$context}

Task attuali contrattuali:
{$tasksJson}

Genera SOLO JSON valido con struttura:
{
  "suggestions": [
    {
      "task_title": "titolo task esistente",
      "suggested_title": "eventuale nuovo titolo",
      "suggested_description": "modifica proposta",
      "reason": "motivazione",
      "keep_planned_days": true,
      "keep_scope": true,
      "keep_quote_item": true
    }
  ]
}

Regole:
- proponi cambi solo se utili (esempio CRM -> ERP)
- preserva tempi, ambito e quotazione come vincolo
- se non servono modifiche restituisci suggestions array vuoto
- nessun testo extra oltre al JSON.
PROMPT;

        return $this->sendPrompt($prompt);
    }

    public function summarizeClosedGrantPractice(
        string $documentBinary,
        string $mimeType,
        array $contractTasks,
        string $contractContext = ''
    ): ?array {
        $this->lastErrorMessage = null;

        $tasksJson = json_encode($contractTasks, JSON_UNESCAPED_UNICODE);
        if (! is_string($tasksJson)) {
            $this->lastErrorMessage = 'Impossibile serializzare i task contrattuali.';

            return null;
        }

        $prompt = <<<PROMPT
Analizza il documento della "pratica evasa" (testo finanziato/approvato dal bando) e confrontalo con i task/contratto gia` presenti.
Restituisci SOLO JSON valido con questa struttura:
{
  "technical_summary": "riassunto tecnico sintetico",
  "funded_scope_points": ["punto 1", "punto 2"],
  "alignment_with_contract": [
    {
      "task_title": "titolo task",
      "alignment": "aligned|partial|missing|extra",
      "notes": "motivazione tecnica"
    }
  ],
  "gaps_to_manage": ["gap 1", "gap 2"],
  "recommended_next_actions": ["azione 1", "azione 2"]
}

Task/contratto correnti:
{$tasksJson}

Contesto aggiuntivo:
{$contractContext}

Regole:
- nessun testo fuori dal JSON
- usa note operative concrete utili al confronto con contratto/task.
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

    private function sendPromptWithDocument(string $prompt, string $binaryContent, string $mimeType): ?array
    {
        return $this->send([
            ['text' => $prompt],
            [
                'inlineData' => [
                    'mimeType' => $mimeType,
                    'data' => base64_encode($binaryContent),
                ],
            ],
        ]);
    }

    private function sendPrompt(string $prompt): ?array
    {
        return $this->send([
            ['text' => $prompt],
        ]);
    }

    private function send(array $parts): ?array
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');

        if (! $apiKey) {
            Log::warning('GEMINI_API_KEY non configurata per contract planner.');
            $this->lastErrorMessage = 'GEMINI_API_KEY non configurata.';

            return null;
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withOptions([
                    'verify' => $this->resolveSslVerify(),
                ])
                ->retry(0, 0)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                    'contents' => [['parts' => $parts]],
                ]);
        } catch (\Throwable $exception) {
            $message = SecretSanitizer::sanitize($exception->getMessage());
            Log::warning('Errore connessione Gemini su contract planner.', [
                'message' => $message,
            ]);
            $this->lastErrorMessage = $message;

            return null;
        }

        if (! $response->ok()) {
            $rawBody = (string) $response->body();
            $body = SecretSanitizer::sanitize($rawBody);
            $this->lastErrorMessage = sprintf(
                'Gemini HTTP %d: %s',
                $response->status(),
                trim($body) !== '' ? $body : 'risposta non valida'
            );
            Log::warning('Risposta Gemini non valida su contract planner.', [
                'status' => $response->status(),
                'body' => $body,
            ]);

            return null;
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text)) {
            $this->lastErrorMessage = 'Gemini non ha restituito testo nella risposta.';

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

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    private function resolveSslVerify(): bool
    {
        $sslVerify = config('services.gemini.ssl_verify');
        if ($sslVerify === null || $sslVerify === '') {
            return ! app()->environment('local');
        }

        return filter_var($sslVerify, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
