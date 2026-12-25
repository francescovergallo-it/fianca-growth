<?php

namespace App\Services\Documents;

use App\Enums\AuditAction;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\Contracts\FileScanner;
use App\Services\Drive\DriveCopyService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Archivio documentale dei clienti: caricamento, versioni, verifica.
 *
 * Tre decisioni che reggono tutto il resto:
 *
 * 1. **I file stanno sul disco privato, mai su `public`.** Il percorso non
 *    esce verso il frontend e il download passa da un controller che verifica
 *    la policy e registra l'accesso. Un documento d'identità raggiungibile da
 *    URL è un incidente, non un disservizio.
 *
 * 2. **Il tipo MIME si verifica sul contenuto, non sull'estensione.** Un file
 *    rinominato `.pdf` resta ciò che era.
 *
 * 3. **Le versioni non si sovrascrivono.** Una visura sostituita resta a
 *    database, perché potrebbe essere quella allegata a una domanda già
 *    presentata: cancellarla renderebbe la domanda non più ricostruibile.
 */
class ClientDocumentService
{
    public function __construct(
        private readonly FileScanner $scanner,
        private readonly AuditLogger $audit,
        private readonly ClientNotifier $notifier,
        private readonly DocumentRequestService $requests,
        private readonly DriveCopyService $driveCopies,
    ) {}

    /**
     * Salva un documento nell'archivio del cliente.
     *
     * @param  array<string, mixed>  $data
     */
    public function store(
        Client $client,
        DocumentType $type,
        UploadedFile $file,
        array $data,
        User $actor,
        string $source = ClientDocument::SOURCE_STAFF,
    ): ClientDocument {
        $this->assertAcceptable($file);

        /*
         * L'estratto conto si rifiuta se non e' davvero oscurato.
         *
         * Coprire i movimenti con rettangoli neri non nasconde niente: il
         * testo resta sotto e si copia. Chi lo ha preparato e' convinto del
         * contrario, perche' a schermo i rettangoli si vedono - e il documento
         * finisce in una pratica con i movimenti di un conto in chiaro.
         *
         * Il controllo sta QUI e non nella validazione del modulo perche'
         * questa e' la porta unica: un estratto conto importato da una
         * cartella, o allegato da un job, deve passare dallo stesso filtro.
         */
        $this->assertRedactedIfBankStatement($type, $file);

        $disk = (string) config('finanza.documents.disk', 'local');
        $directory = $this->directoryFor($client);
        $filename = $this->safeFilename($file);

        $path = $file->storeAs($directory, $filename, $disk);

        if ($path === false) {
            throw new RuntimeException('Il file non è stato salvato. Riprova.');
        }

        $documentDate = $this->toDate($data['document_date'] ?? null);

        return DB::transaction(function () use (
            $client, $type, $file, $data, $actor, $source, $disk, $path, $documentDate
        ): ClientDocument {
            // Il documento precedente dello stesso tipo (e anno, se il tipo
            // lo richiede) smette di essere quello corrente, ma resta.
            $previous = $this->currentFor($client, $type, $data['reference_year'] ?? null);

            // Una versione vecchia, arrivata dopo: si conserva, ma non prende
            // il posto di quella che c'è.
            $isPast = $previous !== null && ($data['past_version'] ?? false) === true;

            $document = ClientDocument::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'document_type_id' => $type->id,
                'title' => $this->titleFor($data, $type, $file),
                'reference_year' => $this->toYear($data['reference_year'] ?? null),
                'document_date' => $documentDate,

                /*
                 * La scadenza: calcolata dal tipo, oppure trascritta.
                 *
                 * Per visura e DURC è una formula sulla data del documento.
                 * Per il documento d'identità e il titolo di disponibilità
                 * della sede nessuna formula la conosce: sta stampata sul
                 * documento, e chi lo carica la scrive. Senza questo ramo
                 * quei due risultavano eterni - validi, requisito
                 * soddisfatto, pratica presentata con una carta scaduta.
                 */
                'expires_at' => $type->expiresOnDocument()
                    ? ($data['has_no_expiry'] ?? false
                        ? null
                        : $this->toDate($data['expires_at'] ?? null))
                    : $type->expiryFor($documentDate),

                'version' => ($previous->version ?? 0) + 1,
                'supersedes_id' => $isPast ? null : $previous?->id,
                'is_current' => ! $isPast,

                'disk' => $disk,
                'path' => $path,
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'file_hash' => hash_file('sha256', $file->getRealPath() ?: $file->getPathname()),

                'source' => $source,
                'import_batch_id' => $data['import_batch_id'] ?? null,
                'uploaded_by' => $actor->id,

                // Nessun documento è verificato all'arrivo, nemmeno se lo
                // carica lo staff: la verifica è un atto separato.
                'verification_status' => ClientDocument::VERIFICATION_PENDING,

                'notes' => $data['notes'] ?? null,
            ]);

            if (! $isPast) {
                $previous?->update(['is_current' => false]);
            }

            $this->runScan($document);

            $this->audit->logDocument(
                action: AuditAction::DocumentUploaded,
                subject: $document,
                filename: $document->original_filename,
                clientId: $client->id,
                actor: $actor,
            );

            /*
             * Le richieste che aspettavano questo documento si chiudono qui.
             *
             * Qui e non nel controller: i documenti entrano da quattro strade
             * diverse - staff, Area Cliente, Drive, estrazione - e una
             * chiusura agganciata a una sola lascerebbe aperte le richieste
             * soddisfatte dalle altre. Una richiesta che resta aperta dopo che
             * il documento e' arrivato fa sollecitare un cliente che ha gia'
             * risposto.
             */
            if (! $isPast) {
                $this->requests->markReceived($document);
            }

            // Un file arrivato dal Drive è già là: si ricorda quale, e basta.
            filled($data['drive_file_id'] ?? null)
                ? $this->driveCopies->rememberOrigin($document, (string) $data['drive_file_id'])
                : $this->driveCopies->request($document);

            return $document->fresh() ?? $document;
        });
    }

    /**
     * Dichiara verificato un documento.
     *
     * È l'atto che rende il documento utilizzabile su una pratica, quindi
     * resta scritto chi l'ha compiuto.
     */
    /**
     * @param  array<string, mixed>  $dates  la data che mancava, se chi verifica la scrive ora
     */
    public function verify(ClientDocument $document, User $actor, array $dates = []): ClientDocument
    {
        // Un file che lo scanner ha trovato infetto non si verifica: sarebbe
        // una conferma a propagarlo sulle pratiche.
        if ($document->scan_status === ClientDocument::SCAN_INFECTED) {
            throw new RuntimeException(
                'Il file è stato segnalato come infetto dalla scansione: non può essere verificato.'
            );
        }

        $missing = $document->missingDate();
        $date = $missing === null ? null : $this->toDate($dates[$missing] ?? null);

        if ($missing !== null && $date === null && ! ($missing === 'expires_at' && ($dates['has_no_expiry'] ?? false))) {
            throw new RuntimeException($missing === 'expires_at'
                ? 'Scrivi la scadenza indicata sul documento, o segna che non scade: senza, varrebbe per sempre.'
                : 'Scrivi la data del documento: senza, non si sa quando scade e varrebbe per sempre.');
        }

        $document->update(($missing === null || $date === null ? [] : [
            $missing => $date,
            'expires_at' => $missing === 'expires_at' ? $date : $document->documentType?->expiryFor($date),
        ]) + [
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
            'verification_note' => null,
            'verified_by' => $actor->id,
            'verified_at' => Carbon::now(),
        ]);

        $this->notifyVerdict($document, true);

        return $document->refresh();
    }

    /**
     * Rifiuta un documento.
     *
     * La motivazione è OBBLIGATORIA: un documento rifiutato senza spiegazione
     * è un vicolo cieco per il cliente, che ricaricherà lo stesso file.
     */
    public function reject(ClientDocument $document, string $reason, User $actor, bool $email = true): ClientDocument
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException('Indica il motivo del rifiuto: il cliente lo legge.');
        }

        $document->update([
            'verification_status' => ClientDocument::VERIFICATION_REJECTED,
            'verification_note' => $reason,
            'verified_by' => $actor->id,
            'verified_at' => Carbon::now(),
        ]);

        $this->notifyVerdict($document, false, $reason, $email);

        return $document->refresh();
    }

    /**
     * Avvisa il cliente dell'esito.
     *
     * Il rifiuto porta il motivo, perché è scritto per lui: `verification_note`
     * è l'unico campo di questa tabella che esce dall'Area Cliente, ed esce
     * solo quando il documento è rifiutato. Su un documento verificato
     * quella colonna contiene appunti interni, e non deve uscire.
     */
    private function notifyVerdict(
        ClientDocument $document,
        bool $accepted,
        ?string $reason = null,
        bool $email = true,
    ): void {
        $client = $document->client;

        if ($client === null) {
            return;
        }

        $this->notifier->documentVerdict(
            client: $client,
            documentId: $document->id,
            documentTitle: $document->title ?? ($document->documentType->name ?? 'documento'),
            accepted: $accepted,
            reason: $reason,
            email: $email,
        );
    }

    /**
     * Elimina un documento dall'archivio.
     *
     * Soft delete: il file resta sul disco e la riga resta a database. Un
     * documento allegato a una domanda presentata non deve sparire perché
     * qualcuno ha premuto il pulsante sbagliato.
     */
    public function delete(ClientDocument $document, User $actor): void
    {
        DB::transaction(function () use ($document, $actor): void {
            $this->audit->logDocument(
                action: AuditAction::DocumentDeleted,
                subject: $document,
                filename: $document->original_filename,
                clientId: $document->client_id,
                actor: $actor,
            );

            $document->delete();

            // Se era la versione corrente, torna corrente la precedente:
            // altrimenti il cliente si vedrebbe chiedere di nuovo un
            // documento che in archivio c'è.
            if ($document->is_current && $document->supersedes_id !== null) {
                ClientDocument::query()
                    ->whereKey($document->supersedes_id)
                    ->update(['is_current' => true]);
            }
        });
    }

    /**
     * Registra il download. Chiamato dal controller PRIMA di servire il file.
     */
    public function recordDownload(ClientDocument $document, User $actor): void
    {
        $this->audit->logDocument(
            action: AuditAction::DocumentDownloaded,
            subject: $document,
            filename: $document->original_filename,
            clientId: $document->client_id,
            actor: $actor,
        );
    }

    /**
     * Documenti dell'azienda che stanno per scadere.
     *
     * @return Collection<int, ClientDocument>
     */
    public function expiringDocuments(Client $client, ?int $days = null): Collection
    {
        $days ??= max([0, ...app(DocumentValidity::class)->reminderDays()]);

        return ClientDocument::query()
            ->where('client_id', $client->id)
            ->expiringWithin($days)
            ->with('documentType')
            ->orderBy('expires_at')
            ->get();
    }

    /**
     * Esegue la scansione e registra l'esito sul documento.
     */
    private function runScan(ClientDocument $document): void
    {
        $absolute = Storage::disk($document->disk)->path($document->path);

        $verdict = $this->scanner->scan($absolute);

        $document->update([
            'scan_status' => $verdict->status,
            'scan_result' => $verdict->detail,
        ]);
    }

    /**
     * Il documento corrente dello stesso tipo, che la nuova versione
     * sostituisce.
     */
    private function currentFor(Client $client, DocumentType $type, mixed $referenceYear): ?ClientDocument
    {
        /*
         * Un tipo che si accumula non ha un «precedente» da sostituire.
         *
         * Dieci fatture sono dieci fatture: trattarle come dieci versioni
         * della stessa lasciava corrente solo l'ultima, e l'archivio
         * dell'Area Cliente ne mostrava una.
         */
        if (! $type->is_versioned) {
            return null;
        }

        $year = $this->toYear($referenceYear);

        return ClientDocument::query()
            ->where('client_id', $client->id)
            ->where('document_type_id', $type->id)
            ->current()
            // Bilanci e dichiarazioni di anni diversi non si sostituiscono a
            // vicenda: il bilancio 2025 non rimpiazza quello 2024.
            ->when(
                $type->requires_year,
                fn ($query) => $query->where('reference_year', $year)
            )
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Verifica dimensione e tipo MIME REALE del file.
     *
     * L'estensione dichiarata non conta: un eseguibile rinominato `.pdf`
     * resta un eseguibile, e qui dentro i file li carica il cliente.
     */
    /**
     * Un estratto conto deve essere rasterizzato.
     *
     * Si riconosce dal tipo di documento (`estratto_conto`), e il controllo e'
     * strutturale: un PDF di sole immagini non dichiara font. La presenza di
     * una risorsa font significa che il testo c'e' ancora.
     *
     * In dubbio si rifiuta: un falso allarme costa un caricamento rifatto, un
     * silenzio costa i movimenti bancari di un cliente in mano a chi legge la
     * pratica.
     */
    private function assertRedactedIfBankStatement(DocumentType $type, UploadedFile $file): void
    {
        if ($type->code !== 'estratto_conto') {
            return;
        }

        if (! (bool) config('finanza.documents.enforce_bank_statement_redaction', true)) {
            return;
        }

        $esito = app(RedactionGuard::class)->inspect(
            $file->getRealPath() ?: $file->getPathname()
        );

        if ($esito['rasterised'] === true) {
            return;
        }

        throw new RuntimeException((string) $esito['message']);
    }

    private function assertAcceptable(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new RuntimeException('Il caricamento del file non è andato a buon fine.');
        }

        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        if ($file->getSize() > $maxKb * 1024) {
            throw new RuntimeException(sprintf(
                'Il file supera la dimensione massima di %d MB.',
                (int) round($maxKb / 1024)
            ));
        }

        /** @var array<int, string> $allowed */
        $allowed = (array) config('finanza.documents.allowed_mime_types', []);

        // getMimeType() legge il contenuto; getClientMimeType() si fida del
        // browser. Qui serve il primo.
        $mime = (string) $file->getMimeType();

        if ($allowed !== [] && ! in_array($mime, $allowed, true)) {
            throw new RuntimeException(sprintf(
                'Tipo di file non ammesso (%s). Ammessi: PDF, XML, P7M, immagini, Office, ZIP.',
                $mime
            ));
        }
    }

    /**
     * Cartella del cliente sul disco privato.
     */
    private function directoryFor(Client $client): string
    {
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/');

        return $prefix.'/'.$client->id;
    }

    /**
     * Nome file normalizzato.
     *
     * Non si riusa il nome originale: contiene spazi, accenti e a volte
     * percorsi. Il nome che il cliente riconosce resta in
     * `original_filename` e si usa al download.
     */
    private function safeFilename(UploadedFile $file): string
    {
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: 'bin'));
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'bin';

        return Str::ulid().'.'.$extension;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function titleFor(array $data, DocumentType $type, UploadedFile $file): string
    {
        $title = trim((string) ($data['title'] ?? ''));

        if ($title !== '') {
            return $title;
        }

        // Senza titolo, il nome del tipo è più utile del nome del file:
        // «Visura camerale» si cerca, «scan_0012.pdf» no.
        $year = $this->toYear($data['reference_year'] ?? null);

        return $type->requires_year && $year !== null
            ? $type->name.' '.$year
            : $type->name;
    }

    private function toDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value);
    }

    private function toYear(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
