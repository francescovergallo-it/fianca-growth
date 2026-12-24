<?php

namespace App\Services\Drive;

use App\Jobs\CopyFileToDrive;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\DriveCopy;
use App\Models\Expense;
use App\Models\GrantProgramDocument;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Copia su Drive i file di Growth: documenti dei clienti, fatture e documenti
 * ufficiali dei bandi.
 *
 * Si carica una volta sola, in piattaforma. La copia parte dopo, in coda: se
 * Drive non risponde il documento è comunque salvo, e si riprova.
 */
class DriveCopyService
{
    /** L'attesa prima di copiare: intanto il documento viene collegato alla pratica. */
    private const DELAY_SECONDS = 60;

    public function __construct(
        private readonly DriveFolderProvisioner $folders,
        private readonly DriveDocumentRouter $router,
        private readonly GoogleDriveUploader $uploader,
        private readonly TenantContext $tenants,
        private readonly TenantRuntime $runtime,
    ) {}

    /**
     * Mette in coda la copia. Non solleva mai: il salvataggio del documento
     * non dipende da Drive.
     */
    public function request(ClientDocument|Expense|GrantProgramDocument $source): ?DriveCopy
    {
        try {
            if ($this->exclusion($source) !== null || ! $this->isReadyFor($source)) {
                return null;
            }

            $copy = $this->find($source) ?? $this->newCopy($source);

            if ($copy->isOnDrive()) {
                return $copy;
            }

            $copy->fill(['status' => DriveCopy::PENDING, 'error' => null]);
            $copy->updated_at = Carbon::now();
            $copy->save();

            CopyFileToDrive::dispatch($copy->id)->delay(self::DELAY_SECONDS)->afterCommit();

            return $copy;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * Il documento è arrivato dal Drive: si ricorda da quale file.
     */
    public function rememberOrigin(ClientDocument $document, string $driveFileId): DriveCopy
    {
        $copy = $this->find($document) ?? $this->newCopy($document);
        $copy->fill(['status' => DriveCopy::FROM_DRIVE, 'error' => null, 'drive_file_id' => $driveFileId])->save();

        return $copy;
    }

    /**
     * Esegue la copia. Va chiamata nello studio del file.
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function copy(DriveCopy $copy): void
    {
        // Già copiato, oppure eliminato fra l'accodamento e adesso.
        if ($copy->status !== DriveCopy::PENDING || $copy->isOrphan()) {
            return;
        }

        $source = $copy->sourceWithTrashed();

        if ($source === null) {
            return;
        }

        // Spento mentre era in coda: non è un guasto, quindi si ferma senza
        // riprovare. Se si riaccende, la riprende `drive-copy-existing`.
        if ($this->isSwitchedOff($source)) {
            DriveCopy::query()->withoutGlobalScopes()->whereKey($copy->id)
                ->where('status', DriveCopy::PENDING)
                ->update(['status' => DriveCopy::FAILED, 'error' => DriveFolderProvisioner::CLIENTS_OFF]);
            $copy->refresh();

            return;
        }

        $excluded = $this->exclusion($source);

        if ($excluded !== null) {
            throw new RuntimeException($excluded);
        }

        $disk = Storage::disk((string) $source->disk);

        if (! $disk->exists((string) $source->path)) {
            throw new RuntimeException('Il file non è più sul server di Growth.');
        }

        $content = (string) $disk->get((string) $source->path);

        $folderId = $this->folderFor($source);
        $copy->content_hash = hash('sha256', $content);
        $row = fn () => DriveCopy::query()->withoutGlobalScopes()->whereKey($copy->id);

        // Un contenuto alla volta: chi toglie un file condiviso deve vedere
        // tutte le copie che lo usano.
        Cache::lock($copy->contentLockKey(), 400)->block(60, function () use ($copy, $source, $content, $folderId, $row): void {
            // L'impronta si scrive prima di inviare: se l'invio si interrompe, o
            // il documento si elimina intanto, la copia si ritrova e si toglie.
            $row()->where('status', DriveCopy::PENDING)->update(['content_hash' => $copy->content_hash]);

            // Si rilegge lo stato: MariaDB conta solo le righe cambiate, e alla
            // seconda prova l'impronta è già la stessa.
            if ($row()->value('status') !== DriveCopy::PENDING) {
                return;
            }

            $fileId = $this->uploader->uploadOnce(
                folderId: $folderId,
                name: $this->nameFor($source),
                content: $content,
                mimeType: $source->mime_type ?: 'application/octet-stream',
            );

            $row()->update(['drive_file_id' => $fileId, 'copied_at' => Carbon::now()]);
            // Lo stato no, se nel frattempo il documento è stato eliminato.
            $row()->where('status', DriveCopy::PENDING)->update(['status' => DriveCopy::COPIED, 'error' => null]);
        });
        $copy->refresh();
    }

    /**
     * Perché questo file non si copia, o null se si può copiare.
     */
    public function exclusion(ClientDocument|Expense|GrantProgramDocument $source): ?string
    {
        if (blank($source->path)) {
            return 'Nessun file da copiare.';
        }

        // Un documento pubblico: quello infetto non viene nemmeno archiviato.
        if ($source instanceof Expense || $source instanceof GrantProgramDocument) {
            return null;
        }

        return match (true) {
            $source->scan_status === ClientDocument::SCAN_INFECTED => 'Segnalato dall\'antivirus: resta fuori dal Drive.',
            // Dentro c'è l'immagine del timbro e della firma del cliente.
            $source->source === ClientDocument::SOURCE_SIGNED_MODULE => 'Contiene timbro e firma: resta solo in Growth.',
            in_array($source->documentType?->code, DocumentType::RESERVED_CODES, true) => 'Riservato: resta solo in Growth.',
            default => null,
        };
    }

    /**
     * Lo stato da mostrare agli operatori. Null se non c'è niente da dire.
     *
     * @return array{status: string, label: string, error: string|null, url: string|null, can_retry: bool}|null
     */
    public function describe(ClientDocument|Expense|GrantProgramDocument $source): ?array
    {
        $copy = $source->driveCopy;
        $row = fn (string $status, string $label, ?string $error = null, ?string $url = null, bool $retry = false): array => [
            'status' => $status, 'label' => $label, 'error' => $error, 'url' => $url, 'can_retry' => $retry,
        ];

        if ($copy !== null && $copy->isOnDrive()) {
            return $row(
                $copy->status,
                $copy->status === DriveCopy::COPIED ? 'Copiato sul Drive' : 'Arriva dal Drive',
                url: $copy->url()
            );
        }

        $ready = $this->isReadyFor($source);

        // Da spento non si parla di Drive accanto ai documenti dei clienti.
        if ((! $ready && $copy === null) || $this->isSwitchedOff($source)) {
            return null;
        }

        $excluded = $this->exclusion($source);

        if ($excluded !== null) {
            return $row('escluso', $excluded);
        }

        return match ($copy?->status) {
            DriveCopy::PENDING => $row(DriveCopy::PENDING, 'In attesa di copia sul Drive', $copy->error, retry: $ready && $copy->canRetry()),
            DriveCopy::FAILED => $row(DriveCopy::FAILED, 'Copia sul Drive non riuscita', $copy->error, retry: $ready),
            default => $row('assente', 'Non ancora sul Drive', retry: true),
        };
    }

    /**
     * Lo studio ha un Drive condiviso utilizzabile per questo file? Per quelli
     * dei clienti serve anche che lo studio abbia acceso la copia.
     */
    private function isReadyFor(ClientDocument|Expense|GrantProgramDocument $source): bool
    {
        return $this->inStudioOf($source, fn (): bool => ($source instanceof GrantProgramDocument
            ? $this->folders->readinessProblem()
            : $this->folders->clientDocumentsProblem()) === null);
    }

    private function isSwitchedOff(ClientDocument|Expense|GrantProgramDocument $source): bool
    {
        return ! $source instanceof GrantProgramDocument
            && ! $this->inStudioOf($source, fn (): bool => $this->folders->allowsClientDocuments());
    }

    /**
     * @param  callable(): bool  $check
     */
    private function inStudioOf(ClientDocument|Expense|GrantProgramDocument $source, callable $check): bool
    {
        $tenantId = (string) $source->tenant_id;

        return $this->tenants->tenantId() === $tenantId ? $check() : $this->runtime->forTenant($tenantId, $check);
    }

    private function find(ClientDocument|Expense|GrantProgramDocument $source): ?DriveCopy
    {
        return DriveCopy::query()->withoutGlobalScopes()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->id)
            ->first();
    }

    private function newCopy(ClientDocument|Expense|GrantProgramDocument $source): DriveCopy
    {
        return new DriveCopy([
            'tenant_id' => $source->tenant_id,
            'source_type' => $source->getMorphClass(),
            'source_id' => $source->id,
        ]);
    }

    private function folderFor(ClientDocument|Expense|GrantProgramDocument $source): string
    {
        if ($source instanceof GrantProgramDocument) {
            $program = $source->program ?? throw new RuntimeException('Il bando non c\'è più.');

            return $this->folders->ensureForProgram($program)[match ($source->kind) {
                GrantProgramDocument::RETTIFICA, GrantProgramDocument::FAQ => DriveFolderBlueprint::PROGRAM_RETTIFICHE,
                GrantProgramDocument::MODULISTICA, GrantProgramDocument::LIBERATORIA => DriveFolderBlueprint::PROGRAM_MODULISTICA,
                default => DriveFolderBlueprint::PROGRAM_AVVISO,
            }];
        }

        if ($source instanceof Expense) {
            $application = $source->application ?? throw new RuntimeException('La spesa non ha più una pratica.');

            return $this->folders->ensureForApplication($application)[DriveFolderBlueprint::APPLICATION_FATTURE];
        }

        ['node' => $node, 'application' => $application] = $this->router->route($source);

        if ($application !== null) {
            return $this->folders->ensureForApplication($application)[$node];
        }

        $client = $source->client ?? throw new RuntimeException('Il documento non ha più un\'azienda.');

        return $this->folders->ensureForClient($client)[$node];
    }

    /**
     * Il nome sul Drive: il titolo che si legge in Growth, non «scan_0012».
     */
    private function nameFor(ClientDocument|Expense|GrantProgramDocument $source): string
    {
        $original = (string) $source->original_filename;

        if ($source instanceof Expense) {
            return $original !== '' ? $original : 'Fattura '.$source->id;
        }

        $extension = mb_strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $title = trim((string) $source->title) ?: pathinfo($original, PATHINFO_FILENAME);
        $title = trim((string) preg_replace('#[/\\\\\s]+#', ' ', $title));

        if ($extension !== '' && str_ends_with(mb_strtolower($title), '.'.$extension)) {
            $title = mb_substr($title, 0, -mb_strlen('.'.$extension));
        }

        return mb_substr($title, 0, 120)
            .($source->version > 1 ? ' (versione '.$source->version.')' : '')
            .($extension !== '' ? '.'.$extension : '');
    }
}
