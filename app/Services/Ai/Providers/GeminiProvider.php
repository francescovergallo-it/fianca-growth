<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Unico punto in cui si parla HTTP con Gemini.
 *
 * Prima ogni service aveva la sua copia di questa chiamata: cinque varianti
 * della stessa cosa, con cinque modi diversi di gestire gli errori.
 */
class GeminiProvider implements AiProvider
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function name(): string
    {
        return 'gemini_api';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.gemini.api_key'));
    }

    public function defaultModel(): string
    {
        return (string) config('services.gemini.model', 'gemini-2.5-flash');
    }

    public function generate(AiRequest $request): AiResponse
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = $request->model ?? $this->defaultModel();

        $parts = [['text' => $request->prompt]];

        foreach ($request->documents as $document) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $document['mime_type'],
                    'data' => base64_encode($document['content']),
                ],
            ];
        }

        $payload = ['contents' => [['role' => 'user', 'parts' => $parts]]];

        if (filled($request->systemPrompt)) {
            $payload['systemInstruction'] = ['parts' => [['text' => $request->systemPrompt]]];
        }

        $generationConfig = [];

        if ($request->temperature !== null) {
            $generationConfig['temperature'] = $request->temperature;
        }

        if ($request->maxOutputTokens !== null) {
            $generationConfig['maxOutputTokens'] = $request->maxOutputTokens;
        }

        if ($request->expectsJson) {
            $generationConfig['responseMimeType'] = 'application/json';
        }

        if ($generationConfig !== []) {
            $payload['generationConfig'] = $generationConfig;
        }

        $startedAt = microtime(true);

        try {
            $response = Http::timeout($request->timeoutSeconds)
                ->withOptions(['verify' => TlsVerification::for('gemini')])
                ->retry(2, 500, throw: false)
                ->post(self::ENDPOINT."/{$model}:generateContent?key={$apiKey}", $payload);
        } catch (Throwable $exception) {
            throw AiGatewayException::providerUnreachable(
                $this->name(),
                SecretSanitizer::sanitize($exception->getMessage()),
            );
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (! $response->ok()) {
            throw AiGatewayException::providerError($this->name(), $response->status());
        }

        $body = (array) $response->json();
        $text = data_get($body, 'candidates.0.content.parts.0.text');

        return new AiResponse(
            text: is_string($text) ? $text : '',
            model: $model,
            provider: $this->name(),
            raw: $body,
            tokensInput: $this->intOrNull(data_get($body, 'usageMetadata.promptTokenCount')),
            tokensOutput: $this->intOrNull(data_get($body, 'usageMetadata.candidatesTokenCount')),
            durationMs: $durationMs,
        );
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
