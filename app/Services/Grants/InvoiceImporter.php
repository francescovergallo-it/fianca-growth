<?php

namespace App\Services\Grants;

use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Gemini\GeminiInvoiceExtractor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Importa una fattura, scegliendo come leggerla.
 *
 * **Il tracciato strutturato viene sempre prima.** Una FatturaPA (XML o P7M) si
 * legge con un parser: fornitore, numero, data, righe e totali sono dati
 * esatti. Mandare a un modello ciò che si può leggere esattamente farebbe
 * uscire la contabilità di un'azienda verso un servizio esterno senza alcun
 * guadagno, e con un margine d'errore in più.
 *
 * L'AI entra **solo** dove l'alternativa è digitare a mano: un PDF, una
 * fattura estera, una ricevuta scansionata.
 *
 * | File | Come si legge | Chi deve controllare |
 * | --- | --- | --- |
 * | `.xml`, `.p7m` | parser, dati esatti | il capitolo di spesa |
 * | `.pdf` | AI, con il consenso del cliente | **ogni numero** |
 *
 * La spesa nasce comunque **non confermata**: la conferma è un atto separato
 * con un responsabile. Per il PDF, però, non basta: gli avvisi di incoerenza
 * finiscono nelle note della spesa, perché un importo sbagliato estratto da un
 * modello è **plausibile**, e un numero plausibile non si nota.
 */
class InvoiceImporter
{
    public function __construct(
        private readonly FatturaPaExpenseImporter $structured,
        private readonly GeminiInvoiceExtractor $extractor,
        private readonly ExpenseService $expenses,
        private readonly InvestmentPlanService $plans,
    ) {}

    /**
     * Importa il file, scegliendo il metodo.
     *
     * @return array{expense: Expense, duplicates: Collection<int, Expense>, method: string, warnings: array<int, string>}
     *
     * @throws RuntimeException quando il file non è leggibile con nessuno dei due metodi
     */
    public function import(GrantApplication $application, UploadedFile $file, User $actor): array
    {
        if ($this->looksStructured($file)) {
            $esito = $this->structured->import($application, $file, $actor);

            return [...$esito, 'method' => 'xml', 'warnings' => []];
        }

        return $this->fromPdf($application, $file, $actor);
    }

    /**
     * È un tracciato strutturato?
     *
     * Si guarda l'estensione **e** l'inizio del contenuto: un `.xml`
     * rinominato in `.pdf` resta leggibile dal parser, e provare prima costa
     * niente. Al contrario, fidarsi della sola estensione manderebbe a un
     * modello una fattura elettronica solo perché qualcuno l'ha salvata male.
     */
    private function looksStructured(UploadedFile $file): bool
    {
        $estensione = mb_strtolower((string) $file->getClientOriginalExtension());

        if (in_array($estensione, ['xml', 'p7m'], true)) {
            return true;
        }

        $percorso = $file->getRealPath() ?: $file->getPathname();
        $inizio = (string) @file_get_contents($percorso, false, null, 0, 512);

        return str_contains($inizio, '<?xml')
            || str_contains($inizio, 'FatturaElettronica');
    }

    /**
     * Il percorso PDF: estrazione con AI, poi bozza di spesa.
     *
     * @return array{expense: Expense, duplicates: Collection<int, Expense>, method: string, warnings: array<int, string>}
     */
    private function fromPdf(GrantApplication $application, UploadedFile $file, User $actor): array
    {
        $client = $application->client;

        if ($client === null) {
            throw new RuntimeException('La pratica non è collegata a un\'azienda.');
        }

        /*
         * Il consenso si verifica PRIMA di leggere il file.
         *
         * Il gateway lo pretende comunque, ma arrivarci dopo aver salvato il
         * documento lascerebbe una spesa a metà: file sul disco, nessun dato.
         * E il messaggio che il gateway produce parla di AI, non di cosa fare.
         */
        if (! $client->ai_processing_consent) {
            throw new RuntimeException(sprintf(
                'Per leggere una fattura PDF serve il consenso al trattamento tramite AI '
                .'di %s: il documento viene mandato intero e non è mascherabile. '
                .'Puoi raccoglierlo dalla scheda azienda, oppure registrare la spesa a '
                .'mano.',
                $client->company_name
            ));
        }

        $contenuto = (string) file_get_contents($file->getRealPath() ?: $file->getPathname());

        $dati = $this->extractor->extract([
            'mime_type' => $file->getMimeType() ?: 'application/pdf',
            'content' => $contenuto,
        ], $client);

        if ($dati === null) {
            throw new RuntimeException(
                'Non è stato possibile leggere la fattura. Se è una fattura elettronica, '
                .'carica l\'XML o il P7M: si legge in modo esatto e senza AI. '
                .'Altrimenti registra la spesa a mano.'
            );
        }

        $stored = $this->storeFile($application, $file);
        $fornitore = $this->resolveSupplier($application, $dati, $actor);

        /** @var array<int, string> $avvisi */
        $avvisi = $dati['warnings'] ?? [];

        $payload = [
            'supplier_id' => $fornitore?->id,
            'invoice_number' => $dati['invoice_number'],
            'invoice_date' => $dati['invoice_date'],
            'due_date' => $dati['due_date'] ?? null,
            'cup' => $dati['cup'] ?? null,
            'cig' => $dati['cig'] ?? null,
            'taxable_amount' => $dati['taxable_amount'] ?? 0,
            'vat_amount' => $dati['vat_amount'] ?? 0,

            /*
             * Il totale del documento quando c'è.
             *
             * Le fatture con ritenuta o bollo hanno un totale diverso da
             * imponibile + IVA: usare la somma calcolata farebbe risultare la
             * fattura mai pagata del tutto.
             */
            'total_amount' => $dati['total_amount']
                ?? (($dati['taxable_amount'] ?? 0) + ($dati['vat_amount'] ?? 0)),

            'disk' => $stored['disk'],
            'path' => $stored['path'],
            'original_filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'file_hash' => $stored['hash'],
            'notes' => $this->buildNotes($dati, $avvisi),
        ];

        // I duplicati si cercano PRIMA di creare, altrimenti la spesa nuova
        // comparirebbe fra i suoi stessi duplicati.
        $duplicati = $this->expenses->findPossibleDuplicates($application, $payload);

        $expense = $this->expenses->create(
            application: $application,
            data: $payload,
            actor: $actor,
            lines: $dati['lines'] ?? [],
            source: Expense::SOURCE_AI_PDF,
        );

        return [
            'expense' => $expense,
            'duplicates' => $duplicati,
            'method' => 'ai',
            'warnings' => $avvisi,
        ];
    }

    /**
     * Le note della spesa.
     *
     * Dichiarano **sempre** che i numeri vengono da un'estrazione automatica.
     * Una spesa che non lo dice verrebbe confermata come se fosse stata
     * digitata da una persona che ha guardato il documento.
     *
     * @param  array<string, mixed>  $dati
     * @param  array<int, string>  $avvisi
     */
    private function buildNotes(array $dati, array $avvisi): string
    {
        $righe = [
            'Dati estratti automaticamente dal PDF: CONTROLLARE OGNI IMPORTO sul documento '
            .'prima di confermare.',
        ];

        if (is_string($dati['description'] ?? null) && $dati['description'] !== '') {
            $righe[] = 'Oggetto: '.$dati['description'];
        }

        if (($dati['currency'] ?? 'EUR') !== 'EUR') {
            $righe[] = 'Valuta del documento: '.$dati['currency'];
        }

        if ($avvisi !== []) {
            $righe[] = '';
            $righe[] = 'Da verificare:';

            foreach ($avvisi as $avviso) {
                $righe[] = '- '.$avviso;
            }
        }

        if (is_string($dati['_model'] ?? null)) {
            $righe[] = '';
            $righe[] = sprintf('Letta da: %s (%s).', $dati['_service'] ?? 'servizio AI', $dati['_model']);
        }

        return implode("\n", $righe);
    }

    /**
     * Trova o crea il fornitore.
     *
     * Senza né nome né partita IVA non si registra niente: un fornitore «senza
     * nome» sporcherebbe l'anagrafica, e con l'estrazione automatica
     * capiterebbe spesso.
     *
     * @param  array<string, mixed>  $dati
     */
    private function resolveSupplier(GrantApplication $application, array $dati, User $actor): ?Supplier
    {
        $nome = trim((string) ($dati['supplier_name'] ?? ''));
        $partitaIva = $dati['supplier_vat_number'] ?? null;

        if ($nome === '' && ($partitaIva === null || trim((string) $partitaIva) === '')) {
            return null;
        }

        return $this->plans->findOrCreateSupplier(
            clientId: (int) $application->client_id,
            data: [
                'tenant_id' => $application->tenant_id ?? 'default',
                'name' => $nome !== '' ? $nome : 'Fornitore P.IVA '.$partitaIva,
                'vat_number' => $partitaIva,
                'fiscal_code' => $dati['supplier_tax_code'] ?? null,

                /*
                 * `manual` e non una fonte nuova: il fornitore estratto da un
                 * PDF ha la stessa attendibilità di uno digitato, cioè va
                 * controllato. Marcarlo come proveniente da un tracciato
                 * ufficiale sarebbe una bugia.
                 */
                'source' => Supplier::SOURCE_MANUAL,
            ],
            actor: $actor,
        );
    }

    /**
     * Salva l'originale sul disco privato.
     *
     * Si salva anche quando l'estrazione riesce: in sede di controllo l'ente
     * chiede l'originale, non i dati che ne abbiamo estratto.
     *
     * @return array{disk: string, path: string, hash: string}
     */
    private function storeFile(GrantApplication $application, UploadedFile $file): array
    {
        $disk = (string) config('finanza.documents.disk', 'local');
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/');

        $directory = sprintf('%s/%d/fatture/%d', $prefix, $application->client_id, $application->id);

        $estensione = mb_strtolower((string) ($file->getClientOriginalExtension() ?: 'pdf'));
        $estensione = preg_replace('/[^a-z0-9]/', '', $estensione) ?: 'pdf';

        $path = $file->storeAs($directory, Str::ulid().'.'.$estensione, $disk);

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
