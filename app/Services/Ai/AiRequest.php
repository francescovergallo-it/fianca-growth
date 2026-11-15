<?php

namespace App\Services\Ai;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;

/**
 * Richiesta verso un provider AI, nella forma in cui la compone il
 * chiamante: qui il prompt è ancora in chiaro. La mascheratura la applica
 * AiGateway, non il chiamante, così non si può dimenticare.
 */
class AiRequest
{
    /**
     * @param  string  $purpose  Etichetta del compito, finisce in ai_interactions.
     * @param  string  $prompt  Testo in chiaro: lo maschera il gateway.
     * @param  array<int, array{mime_type: string, content: string, filename?: string}>  $documents
     *                                                                                               Documenti interi da allegare. Non sono mascherabili:
     *                                                                                               richiedono il consenso del cliente.
     */
    public function __construct(
        public string $purpose,
        public string $prompt,
        public array $documents = [],
        public ?Project $project = null,
        public ?Client $client = null,
        public ?User $actor = null,
        public ?RedactionProfile $redaction = null,
        public bool $expectsJson = false,
        public int $timeoutSeconds = 30,
        public ?string $model = null,
        /** Istruzione di sistema: anch'essa mascherata dal gateway. */
        public ?string $systemPrompt = null,
        public ?float $temperature = null,
        public ?int $maxOutputTokens = null,
    ) {}

    public function hasDocuments(): bool
    {
        return $this->documents !== [];
    }

    /**
     * Il cliente di riferimento: indicato esplicitamente oppure dedotto
     * dalla commessa. Serve per il controllo del consenso.
     */
    public function resolveClient(): ?Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        return $this->project?->client;
    }

    public function withPrompt(string $prompt, ?string $systemPrompt = null): self
    {
        $clone = clone $this;
        $clone->prompt = $prompt;
        $clone->systemPrompt = $systemPrompt;

        return $clone;
    }
}
