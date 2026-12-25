<?php

namespace App\Services\Grants;

use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Invoices\FatturaPaParser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import di fatture elettroniche come spese della pratica.
 *
 * **Nessuna AI.** Il contenuto di una FatturaPA è già strutturato: fornitore,
 * numero, data, righe e totali si leggono dall'XML. Mandare a un modello dati
 * che si possono leggere con un parser significherebbe far uscire la
 * contabilità di un'azienda senza alcun guadagno.
 *
 * Il `.p7m` è gestito dal parser, che estrae il contenuto firmato con OpenSSL.
 *
 * Il file viene salvato anche quando il parsing riesce: in sede di controllo
 * l'ente chiede l'originale firmato, non i dati che ne abbiamo estratto.
 */
class FatturaPaExpenseImporter
{
    public function __construct(
        private readonly FatturaPaParser $parser,
        private readonly ExpenseService $expenses,
        private readonly InvestmentPlanService $plans,
    ) {}

    /**
     * Importo e data, senza salvare niente. Null se non è una fattura elettronica.
     *
     * @return array{amount: float, date: string|null}|null
     */
    public function peek(UploadedFile $file): ?array
    {
        $invoice = $this->parser->parse((string) file_get_contents($file->getRealPath() ?: $file->getPathname()), $file->getClientOriginalName());

        return $invoice === null ? null : [
            'amount' => (float) ($invoice['amounts']['taxable'] ?? 0),
            'date' => $invoice['document']['date'] ?? null,
        ];
    }

    /**
     * Importa un file.
     *
     * @return array{expense: Expense, duplicates: Collection<int, Expense>}
     *
     * @throws RuntimeException quando il file non è una fattura elettronica leggibile
     */
    public function import(GrantApplication $application, UploadedFile $file, User $actor): array
    {
        $content = (string) file_get_contents($file->getRealPath() ?: $file->getPathname());

        $invoice = $this->parser->parse($content, $file->getClientOriginalName());

        if ($invoice === null) {
            throw new RuntimeException(
                'Il file non sembra una fattura elettronica leggibile (XML o P7M). '
                .'Se è un PDF, caricalo come spesa e compila i dati a mano.'
            );
        }

        $stored = $this->storeFile($application, $file);

        $supplier = $this->resolveSupplier($application, $invoice, $actor);

        $amounts = $invoice['amounts'] ?? [];
        $document = $invoice['document'] ?? [];

        $data = [
            'supplier_id' => $supplier?->id,
            'invoice_number' => $document['number'] ?? null,
            'invoice_date' => $document['date'] ?? null,
            // Con più rate conta l'ultima: è quando la fattura va saldata del tutto.
            'due_date' => collect($invoice['payments'] ?? [])->pluck('due_date')->filter()->max(),
            'cup' => $invoice['codes']['cup'] ?? null,
            'cig' => $invoice['codes']['cig'] ?? null,
            'taxable_amount' => $amounts['taxable'] ?? 0,
            'vat_amount' => $amounts['vat'] ?? 0,
            // Il totale del documento quando c'è: le fatture con ritenuta o
            // bollo hanno un totale diverso da imponibile + IVA, e usare la
            // somma calcolata farebbe risultare la fattura mai pagata del
            // tutto.
            'total_amount' => $document['total'] ?? ($amounts['total'] ?? 0),
            'disk' => $stored['disk'],
            'path' => $stored['path'],
            'original_filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'file_hash' => $stored['hash'],
        ];

        // I duplicati si cercano PRIMA di creare, altrimenti la spesa nuova
        // comparirebbe fra i suoi stessi duplicati.
        $duplicates = $this->expenses->findPossibleDuplicates($application, $data);

        $expense = $this->expenses->create(
            application: $application,
            data: $data,
            actor: $actor,
            lines: $invoice['lines'] ?? [],
            source: Expense::SOURCE_STAFF,
        );

        return ['expense' => $expense, 'duplicates' => $duplicates];
    }

    /**
     * Trova o crea il fornitore dai dati della fattura.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function resolveSupplier(
        GrantApplication $application,
        array $invoice,
        User $actor
    ): ?Supplier {
        $data = $invoice['supplier'] ?? [];

        $name = trim((string) ($data['name'] ?? ''));
        $vat = $data['vat_number'] ?? null;

        // Senza né nome né partita IVA non c'è un fornitore da registrare:
        // crearne uno «senza nome» sporcherebbe l'anagrafica.
        if ($name === '' && ($vat === null || trim((string) $vat) === '')) {
            return null;
        }

        return $this->plans->findOrCreateSupplier(
            clientId: (int) $application->client_id,
            data: [
                'tenant_id' => $application->tenant_id ?? 'default',
                'name' => $name !== '' ? $name : 'Fornitore P.IVA '.$vat,
                'vat_number' => $vat,
                'fiscal_code' => $data['fiscal_code'] ?? null,
                'source' => Supplier::SOURCE_FATTURAPA,
            ],
            actor: $actor,
        );
    }

    /**
     * Salva l'originale sul disco privato.
     *
     * @return array{disk: string, path: string, hash: string}
     */
    private function storeFile(GrantApplication $application, UploadedFile $file): array
    {
        $disk = (string) config('finanza.documents.disk', 'local');
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/');

        $directory = sprintf('%s/%d/fatture/%d', $prefix, $application->client_id, $application->id);

        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: 'xml'));
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'xml';

        $path = $file->storeAs($directory, Str::ulid().'.'.$extension, $disk);

        if ($path === false) {
            throw new RuntimeException('Il file della fattura non è stato salvato. Riprova.');
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'hash' => (string) hash_file('sha256', Storage::disk($disk)->path($path)),
        ];
    }
}
