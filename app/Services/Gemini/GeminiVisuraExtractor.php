<?php

namespace App\Services\Gemini;

use App\Models\Client;
use App\Models\Project;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use Illuminate\Support\Facades\Log;

/**
 * Estrazione dei dati anagrafici da una visura camerale.
 *
 * La visura è un documento intero e non si può mascherare: l'invio passa dal
 * gateway, che pretende il consenso del cliente e registra l'interazione.
 */
class GeminiVisuraExtractor
{
    public function __construct(private AiGateway $gateway) {}

    /**
     * Il contesto (commessa oppure cliente) serve al gateway per risalire al
     * consenso: senza, l'invio del documento viene rifiutato.
     *
     * @param  array{mime_type?: string, content?: string}  $document
     * @return array<array-key, mixed>|null
     */
    public function extractCompanyCensusData(
        array $document,
        ?Project $project = null,
        ?Client $client = null,
    ): ?array {
        $content = $document['content'] ?? null;

        if (! is_string($content) || $content === '') {
            return null;
        }

        $prompt = <<<'PROMPT'
Analizza la visura camerale allegata ed estrai un JSON valido con queste chiavi:
company_name, vat_number, fiscal_code, rea_number, legal_form,
ateco_code, ateco_description, share_capital,
registered_office_address, registered_office_city, registered_office_province,
city, province, pec.

Regole:
- usa stringhe vuote se il dato non e presente
- share_capital deve essere numerico (es: 10000.00) o stringa vuota
- rispondi solo con JSON puro, senza markdown o testo aggiuntivo.
PROMPT;

        $response = $this->gateway->tryGenerate(new AiRequest(
            purpose: 'estrazione_visura',
            prompt: $prompt,
            documents: [[
                'mime_type' => $document['mime_type'] ?? 'application/pdf',
                'content' => $content,
            ]],
            project: $project,
            client: $client,
            expectsJson: true,
        ));

        if ($response === null) {
            return null;
        }

        $decoded = $response->json();

        if ($decoded === null) {
            Log::warning('[AI] Visura: risposta non interpretabile come JSON.', [
                'project_id' => $project?->id,
                'client_id' => $client?->id,
            ]);

            return null;
        }

        return [
            ...$decoded,
            '_raw_response' => $response->text,
            '_model' => $response->model,
        ];
    }
}
