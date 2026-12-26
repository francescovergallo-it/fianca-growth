<?php

namespace App\Services\Grants;

use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Documents\PracticeDocuments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Le fatture già in archivio che non sono ancora spese da rendicontare.
 *
 * Caricate in blocco finiscono fra i documenti dell'azienda, ma la bussola e
 * il rendiconto contano le spese. Una per volta: quelle fatte spariscono
 * dall'elenco, e se ci si ferma si riprende da dove si era.
 */
class ArchivedInvoiceService
{
    private const CODES = ['fattura', 'fattura_accompagnatoria'];

    private const ELECTRONIC = ['xml', 'p7m'];

    private const READABLE = [...self::ELECTRONIC, 'pdf', 'jpg', 'jpeg', 'png'];

    public function __construct(
        private readonly PracticeDocuments $documents,
        private readonly InvoiceImporter $importer,
    ) {}

    /** @return list<array{id: int, title: string, file: string|null, date: string|null, tied: bool, electronic: bool, readable: bool}> */
    public function pending(GrantApplication $application): array
    {
        return $this->waiting($application)
            ->map(function (array $row): array {
                $extension = $this->extension($row['document']);

                return [
                    'id' => $row['document']->id,
                    'title' => $row['document']->title,
                    'file' => $row['document']->original_filename,
                    'date' => $row['document']->document_date?->toDateString(),
                    'tied' => $row['tied'],
                    'electronic' => in_array($extension, self::ELECTRONIC, true),
                    'readable' => in_array($extension, self::READABLE, true),
                ];
            })
            // Prima le elettroniche: della copia PDF ci si accorge dopo, dal numero uguale.
            ->sortBy(fn (array $row): string => ($row['tied'] ? '0' : '1').($row['electronic'] ? '0' : '1'))
            ->values()->all();
    }

    /**
     * Registra una fattura dell'archivio come spesa da controllare.
     *
     * @return array{method: string, warnings: list<string>}
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function register(GrantApplication $application, int $documentId, bool $aiAccepted, User $actor): array
    {
        // Due clic, o due persone: la seconda trova la fattura già fatta.
        return Cache::lock("fattura-archivio:{$documentId}", 180)->block(5, function () use ($application, $documentId, $aiAccepted, $actor): array {
            $row = $this->waiting($application)->first(fn (array $row): bool => $row['document']->id === $documentId);

            if ($row === null) {
                throw new RuntimeException('È già fra le spese, oppure è di un\'altra pratica.');
            }

            $document = $row['document'];
            $extension = $this->extension($document);

            if (! in_array($extension, self::READABLE, true)) {
                throw new RuntimeException('Questo formato non si legge: registra la spesa a mano.');
            }

            if (! $aiAccepted && ! in_array($extension, self::ELECTRONIC, true)) {
                throw new RuntimeException('Per leggerla serve l\'AI: conferma la casella prima di cominciare.');
            }

            $content = Storage::disk((string) $document->disk)->get((string) $document->path);

            if (! is_string($content) || $content === '') {
                throw new RuntimeException('Il file non si trova più in archivio.');
            }

            $temporary = (string) tempnam(sys_get_temp_dir(), 'fattura-');

            try {
                file_put_contents($temporary, $content);
                $result = $this->importer->import(
                    $application,
                    new UploadedFile($temporary, (string) $document->original_filename, $document->mime_type, null, true),
                    $actor
                );
            } finally {
                @unlink($temporary);
            }

            $warnings = array_values($result['warnings']);

            if ($result['duplicates']->isNotEmpty()) {
                $warnings[] = 'Sembra una fattura già registrata: se è un doppione, scartala dalle spese.';
            }

            return ['method' => $result['method'], 'warnings' => $warnings];
        });
    }

    /** @return Collection<int, array{document: ClientDocument, tied: bool}> */
    private function waiting(GrantApplication $application): Collection
    {
        $rows = $this->documents->candidates($application, self::CODES);

        // Lo stesso file fra le spese di una qualunque pratica dell'azienda è già stato usato.
        $used = Expense::query()
            ->whereIn('grant_application_id', GrantApplication::query()->where('client_id', $application->client_id)->select('id'))
            ->whereIn('file_hash', $rows->map(fn (array $row): ?string => $row['document']->file_hash)->filter()->all())
            ->pluck('file_hash')->flip();

        return $rows->reject(fn (array $row): bool => $row['document']->file_hash !== null && $used->has($row['document']->file_hash))->values();
    }

    private function extension(ClientDocument $document): string
    {
        return mb_strtolower(pathinfo((string) $document->original_filename, PATHINFO_EXTENSION));
    }
}
