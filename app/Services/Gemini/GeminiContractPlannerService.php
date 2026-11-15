<?php

namespace App\Services\Gemini;

use App\Models\Project;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Exceptions\AiGatewayException;

class GeminiContractPlannerService
{
    private ?string $lastErrorMessage = null;

    /**
     * Commessa di riferimento: serve al gateway per risalire al cliente e
     * quindi al consenso. Si imposta con forProject() prima dell'uso.
     */
    private ?Project $project = null;

    public function __construct(private AiGateway $gateway) {}

    /**
     * Collega il service a una commessa, così il gateway sa a quale cliente
     * appartiene l'elaborazione.
     */
    public function forProject(?Project $project): self
    {
        $this->project = $project;

        return $this;
    }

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

        return $this->sendPromptWithDocument($prompt, $documentBinary, $mimeType);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function sendPromptWithDocument(string $prompt, string $binaryContent, string $mimeType): ?array
    {
        return $this->send($prompt, [[
            'mime_type' => $mimeType,
            'content' => $binaryContent,
        ]]);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function sendPrompt(string $prompt): ?array
    {
        return $this->send($prompt);
    }

    /**
     * Unico invio del service: passa dal gateway, che maschera i dati
     * personali, controlla il consenso quando ci sono documenti allegati e
     * registra l'interazione.
     *
     * @param  array<int, array{mime_type: string, content: string}>  $documents
     * @return array<array-key, mixed>|null
     */
    private function send(string $prompt, array $documents = []): ?array
    {
        try {
            $response = $this->gateway->generate(new AiRequest(
                purpose: 'pianificazione_contratto',
                prompt: $prompt,
                documents: $documents,
                project: $this->project,
                expectsJson: true,
                timeoutSeconds: 20,
            ));
        } catch (AiGatewayException $exception) {
            $this->lastErrorMessage = $exception->userMessage();

            return null;
        }

        $decoded = $response->json();

        if ($decoded === null) {
            $this->lastErrorMessage = 'La risposta del servizio AI non è un JSON valido.';

            return null;
        }

        return [
            ...$decoded,
            '_raw_response' => $response->text,
            '_model' => $response->model,
        ];
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }
}
