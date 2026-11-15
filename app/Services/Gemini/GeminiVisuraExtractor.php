<?php

namespace App\Services\Gemini;

use App\Support\SecretSanitizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiVisuraExtractor
{
    public function extractCompanyCensusData(array $document, int $projectId): ?array
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');

        if (! $apiKey) {
            Log::warning('GEMINI_API_KEY non configurata: ingest visura non eseguito.', [
                'project_id' => $projectId,
            ]);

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

        $parts = [['text' => $prompt]];

        $mimeType = $document['mime_type'] ?? 'application/pdf';
        $content = $document['content'] ?? null;

        if (! is_string($content) || $content === '') {
            return null;
        }

        $parts[] = [
            'inlineData' => [
                'mimeType' => $mimeType,
                'data' => base64_encode($content),
            ],
        ];

        try {
            $response = Http::timeout(30)
                ->withOptions([
                    'verify' => $this->resolveSslVerify(),
                ])
                ->retry(2, 500)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                    'contents' => [
                        [
                            'parts' => $parts,
                        ],
                    ],
                ]);
        } catch (\Throwable $exception) {
            Log::warning('Errore connessione Gemini durante ingest visura.', [
                'project_id' => $projectId,
                'message' => SecretSanitizer::sanitize($exception->getMessage()),
            ]);

            return null;
        }

        if (! $response->ok()) {
            Log::warning('Risposta Gemini non valida durante ingest visura.', [
                'project_id' => $projectId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text)) {
            return null;
        }

        $cleaned = trim($text);
        $cleaned = preg_replace('/^```json\s*|\s*```$/m', '', $cleaned) ?? $cleaned;

        $decoded = json_decode(trim($cleaned), true);
        if (! is_array($decoded)) {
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
}
