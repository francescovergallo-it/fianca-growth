<?php

namespace App\Services\Ai\Contracts;

use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;

/**
 * Contratto di un provider AI.
 *
 * Esiste per poter passare da Gemini API a Vertex AI in regione UE senza
 * toccare il codice applicativo: cambia solo l'implementazione legata nel
 * container in base a `fianca.ai.provider`.
 */
interface AiProvider
{
    /**
     * Identificativo salvato in ai_interactions.provider.
     */
    public function name(): string;

    /**
     * Vero quando la chiave API è presente: il gateway non prova nemmeno a
     * chiamare un provider non configurato.
     */
    public function isConfigured(): bool;

    public function defaultModel(): string;

    /**
     * Il prompt ricevuto è già mascherato dal gateway.
     */
    public function generate(AiRequest $request): AiResponse;
}
