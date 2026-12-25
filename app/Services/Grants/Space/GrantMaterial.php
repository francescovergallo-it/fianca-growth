<?php

namespace App\Services\Grants\Space;

use App\Services\Grants\Reading\PdfText;
use Illuminate\Support\Str;

/**
 * Le pagine da cui l'AI può attingere, con un riferimento breve per citarle.
 *
 * @phpstan-import-type Page from PageSearch
 *
 * @phpstan-type Source array{kind: string, id: int, label: string, description: string}
 * @phpstan-type Citation array{number: int, kind: string, document_id: int, document: string, page: int, passage: string, verified: bool}
 */
final class GrantMaterial
{
    /** Pubblicato dall'ente. */
    public const OFFICIAL = 'ufficiale';

    /** Aggiunto dallo studio allo spazio del bando. */
    public const STUDIO = 'studio';

    /** Dall'archivio dell'azienda. */
    public const COMPANY = 'azienda';

    /**
     * @param  array<string, Source>  $sources
     * @param  array<string, array<int, string>>  $texts
     * @param  list<string>  $left  documenti senza testo leggibile
     */
    public function __construct(public array $sources = [], public array $texts = [], public array $left = []) {}

    /** @param  array<int, string>  $texts */
    public function add(string $prefix, string $kind, int $id, string $label, string $description, array $texts): void
    {
        $reference = $prefix.(count(array_filter(array_keys($this->sources), fn (string $key): bool => str_starts_with($key, $prefix))) + 1);
        $this->sources[$reference] = ['kind' => $kind, 'id' => $id, 'label' => $label, 'description' => $description];
        $this->texts[$reference] = $texts;
    }

    /**
     * Le pagine senza testo leggibile dentro documenti che per il resto si
     * leggono: fotografie, o caratteri che non si estraggono.
     *
     * @return list<string> per esempio «Allegato 1: 3, 4»
     */
    public function blank(): array
    {
        $blank = [];

        foreach ($this->texts as $reference => $texts) {
            $pages = array_keys(array_filter($texts, fn (string $text): bool => trim($text) === ''));

            if ($pages !== []) {
                $blank[] = $this->sources[$reference]['label'].': '.implode(', ', $pages);
            }
        }

        return $blank;
    }

    /** @return list<Page> */
    public function pages(string ...$kinds): array
    {
        $pages = [];

        foreach ($this->texts as $reference => $texts) {
            if (! in_array($this->sources[$reference]['kind'], $kinds, true)) {
                continue;
            }

            foreach ($texts as $page => $text) {
                if (trim($text) !== '') {
                    $pages[] = ['ref' => $reference, 'page' => $page, 'text' => $text];
                }
            }
        }

        return $pages;
    }

    public function list(): string
    {
        $blank = $this->blank();

        return implode("\n", array_map(
            fn (string $reference, array $source): string => "- {$reference}: {$source['label']} ({$source['description']})",
            array_keys($this->sources), $this->sources,
        )).($blank === [] ? '' : "\nPagine che non si riescono a leggere (se la risposta può stare lì, dillo): ".implode('; ', $blank));
    }

    /**
     * Le pagine scelte, separate: quelle dell'ente sono pubbliche, le altre
     * vanno nel testo della richiesta, che il gateway maschera.
     *
     * @param  list<Page>  $pages
     * @return array{0: string, 1: string}
     */
    public function split(array $pages): array
    {
        $public = [];
        $private = [];

        foreach ($pages as $page) {
            $text = "[{$page['ref']} pagina {$page['page']}]\n{$page['text']}";
            $this->sources[$page['ref']]['kind'] === self::OFFICIAL ? $public[] = $text : $private[] = $text;
        }

        return [implode("\n\n", $public), implode("\n\n", $private)];
    }

    /**
     * Una fonte che stava in un documento sostituito, cercata in quelli di
     * oggi: prima in quelli dello stesso tipo.
     *
     * @param  Citation  $citation
     * @return Citation
     */
    public function relocate(array $citation, PdfText $pdf): array
    {
        $sources = $this->sources;
        uasort($sources, fn (array $a, array $b): int => ($b['kind'] === $citation['kind']) <=> ($a['kind'] === $citation['kind']));

        foreach ($sources as $reference => $source) {
            $page = $pdf->find($citation['passage'], $citation['page'], $this->texts[$reference]);

            if ($page !== null) {
                return ['kind' => $source['kind'], 'document_id' => $source['id'], 'document' => $source['label'], 'page' => $page, 'verified' => true] + $citation;
            }
        }

        return ['verified' => false] + $citation;
    }

    /**
     * Le fonti dichiarate dal modello, ognuna ricercata nella sua pagina.
     *
     * @return list<Citation>
     */
    public function citations(mixed $rows, PdfText $pdf): array
    {
        $citations = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $reference = is_array($row) && is_string($row['documento'] ?? null) ? $row['documento'] : '';
            $source = $this->sources[$reference] ?? null;

            if ($source === null || ! is_string($row['passaggio'] ?? null) || ! is_numeric($row['pagina'] ?? null)) {
                continue;
            }

            $page = $pdf->find($row['passaggio'], (int) $row['pagina'], $this->texts[$reference]);

            $citations[] = [
                'number' => is_numeric($row['numero'] ?? null) ? (int) $row['numero'] : count($citations) + 1,
                'kind' => $source['kind'],
                'document_id' => $source['id'],
                'document' => $source['label'],
                // La pagina vera, se il modello ha sbagliato a contarla.
                'page' => $page ?? (int) $row['pagina'],
                'passage' => Str::limit(trim($row['passaggio']), 400),
                'verified' => $page !== null,
            ];
        }

        return $citations;
    }
}
