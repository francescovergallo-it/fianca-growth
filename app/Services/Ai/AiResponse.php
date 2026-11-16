<?php

namespace App\Services\Ai;

/**
 * Risposta di un provider AI, già riportata ai valori reali dal gateway.
 */
class AiResponse
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $text,
        public string $model,
        public string $provider,
        public array $raw = [],
        public ?int $tokensInput = null,
        public ?int $tokensOutput = null,
        public int $durationMs = 0,
        /*
         * Id della riga in `ai_interactions`, scritto dal gateway.
         *
         * Serve a chi deve collegare il feedback dell'utente alla richiesta
         * che lo ha prodotto: senza, l'unico modo sarebbe cercare «l'ultima
         * interazione di questo utente», che con due richieste in parallelo
         * attacca il feedback a quella sbagliata.
         */
        public ?int $interactionId = null,
    ) {}

    /**
     * Risposta attesa in JSON: ripulisce i delimitatori markdown che i
     * modelli aggiungono spesso nonostante le istruzioni.
     *
     * @return array<array-key, mixed>|null
     */
    public function json(): ?array
    {
        $cleaned = trim($this->text);
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $cleaned) ?? $cleaned;

        $decoded = json_decode(trim($cleaned), true);

        return is_array($decoded) ? $decoded : null;
    }

    public function isEmpty(): bool
    {
        return trim($this->text) === '';
    }
}
