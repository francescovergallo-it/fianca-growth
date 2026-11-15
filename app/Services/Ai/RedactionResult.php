<?php

namespace App\Services\Ai;

/**
 * Esito di una mascheratura: il testo da inviare al provider, la mappa per
 * ricostruire i valori originali e il conteggio per categoria.
 *
 * La mappa vive solo lato server, per la durata della richiesta: non viene
 * salvata a database né inviata al provider.
 */
class RedactionResult
{
    /**
     * @param  array<string, string>  $map  placeholder => valore originale
     * @param  array<string, int>  $counts  categoria => quante occorrenze
     */
    public function __construct(
        public string $text,
        public array $map = [],
        public array $counts = [],
    ) {}

    public function hasRedactions(): bool
    {
        return $this->map !== [];
    }

    public function placeholderCount(): int
    {
        return count($this->map);
    }

    /**
     * Rimette i valori originali al posto dei segnaposto nella risposta del
     * provider. Si parte dai segnaposto più lunghi, così `[EMAIL_10]` non
     * viene intaccato dalla sostituzione di `[EMAIL_1]`.
     */
    public function restore(string $text): string
    {
        if ($this->map === []) {
            return $text;
        }

        $placeholders = array_keys($this->map);
        usort($placeholders, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($placeholders as $placeholder) {
            $text = str_replace($placeholder, $this->map[$placeholder], $text);
        }

        return $text;
    }

    /**
     * Riepilogo da salvare in ai_interactions: dice quanto è stato mascherato
     * senza rivelare che cosa.
     *
     * @return array<string, int>
     */
    public function summary(): array
    {
        return $this->counts;
    }
}
