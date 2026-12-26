<?php

namespace App\Services\Documents\Intake;

use App\Enums\AuditAction;
use App\Jobs\ProcessDocumentIntake;
use App\Models\Client;
use App\Models\DocumentIntake;
use App\Models\DocumentIntakeFile;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * I lotti di file da riconoscere: apertura, lavoro a pezzi, ripresa.
 *
 * Il lavoro avanza un file alla volta e lo stato sta nel database: se si
 * interrompe, riparte da dov'era senza riscaricare né raddoppiare niente.
 * Qui nessun file entra in archivio: lo fa IntakeFiling, su conferma.
 */
class DocumentIntakeService
{
    /** Quanto dura un pezzo di lavoro prima di lasciare il posto agli altri in coda. */
    private const SLICE_SECONDS = 50;

    /** Un file che ha fatto cadere il lavoro due volte non si riapre. */
    private const MAX_ATTEMPTS = 2;

    public function __construct(
        private readonly DriveFolderLister $drive,
        private readonly DriveFolderProvisioner $folders,
        private readonly GoogleDriveVisuraFetcher $fetcher,
        private readonly DocumentRecognizer $recognizer,
        private readonly AlertEngine $alerts,
        private readonly AuditLogger $audit,
    ) {}

    public function openUpload(User $user, ?Client $client = null, ?GrantApplication $application = null): DocumentIntake
    {
        return DocumentIntake::query()->create([
            'tenant_id' => $user->tenant_id,
            'source' => DocumentIntake::SOURCE_UPLOAD,
            'label' => 'File caricati il '.Carbon::now('Europe/Rome')->format('d/m/Y \a\l\l\e H:i'),
            'client_id' => $application->client_id ?? $client?->id,
            'grant_application_id' => $application?->id,
            'status' => DocumentIntake::READY,
            'created_by' => $user->id,
        ]);
    }

    /**
     * La stessa cartella, per la stessa persona e la stessa destinazione, è lo
     * stesso lotto: si ricontrolla e si aggiunge solo quello che è nuovo.
     *
     * @throws RuntimeException se lo studio non ha un suo Drive collegato
     */
    public function openDrive(User $user, string $folderId, ?Client $client = null, ?GrantApplication $application = null): DocumentIntake
    {
        if ($this->folders->readinessProblem() !== null) {
            throw new RuntimeException('Il Drive dello studio non è collegato: lo collega un amministratore, dalle Configurazioni.');
        }

        $intake = DocumentIntake::query()->firstOrCreate([
            'tenant_id' => $user->tenant_id,
            'source' => DocumentIntake::SOURCE_DRIVE,
            'drive_folder_id' => $folderId,
            'client_id' => $application->client_id ?? $client?->id,
            'grant_application_id' => $application?->id,
            'created_by' => $user->id,
        ], ['label' => 'Cartella del Drive', 'status' => DocumentIntake::READY]);

        $this->start($intake, relist: true);

        return $intake;
    }

    /**
     * Aggiunge un file caricato. Ripetere un caricamento interrotto non lo raddoppia.
     *
     * @return bool false se nel lotto c'era già
     */
    public function addUpload(DocumentIntake $intake, UploadedFile $file, ?string $folder = null): bool
    {
        $hash = (string) hash_file('sha256', $file->getPathname());
        $name = mb_substr($file->getClientOriginalName(), -500);

        return DB::transaction(function () use ($intake, $file, $hash, $name, $folder): bool {
            DocumentIntake::query()->whereKey($intake->id)->lockForUpdate()->first();

            if ($intake->files()->where('file_hash', $hash)->where('filename', $name)->where('folder_path', filled($folder) ? $folder : null)->exists()) {
                return false;
            }

            $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $row = [
                'tenant_id' => $intake->tenant_id,
                'filename' => $name,
                'folder_path' => filled($folder) ? $folder : null,
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'file_hash' => $hash,
            ];

            if (! in_array($extension, DocumentFolderImporter::ESTENSIONI, true)) {
                $intake->files()->create([...$row, 'status' => DocumentIntakeFile::EXCLUDED, 'error' => 'Formato non ammesso in archivio.']);

                return true;
            }

            $path = $file->storeAs($this->directory($intake), Str::uuid().'.'.$extension, $this->disk());

            if ($path === false) {
                throw new RuntimeException('Il file non è stato salvato. Riprova.');
            }

            $intake->files()->create([...$row, 'disk' => $this->disk(), 'path' => $path, 'status' => DocumentIntakeFile::QUEUED]);

            return true;
        });
    }

    /**
     * Avvia o riprende. Un solo lavoro per lotto: il gettone nuovo spegne quello vecchio.
     *
     * @return bool false se è già in corso
     */
    public function start(DocumentIntake $intake, bool $relist = false): bool
    {
        $token = DB::transaction(function () use ($intake, $relist): ?string {
            $locked = DocumentIntake::query()->whereKey($intake->id)->lockForUpdate()->firstOrFail();

            if ($locked->isRunning()) {
                return null;
            }

            $locked->files()->where('status', DocumentIntakeFile::FAILED)
                ->update(['status' => DocumentIntakeFile::QUEUED, 'attempts' => 0, 'error' => null]);

            $token = Str::random(32);
            $locked->fill(['status' => DocumentIntake::RUNNING, 'run_token' => $token, 'error' => null]);

            if ($relist) {
                $locked->listed_at = null;
            }

            $locked->touch();

            return $token;
        });

        if ($token === null) {
            return false;
        }

        ProcessDocumentIntake::dispatch($intake->id, $token);
        $intake->refresh();

        return true;
    }

    /**
     * Un pezzo di lavoro.
     *
     * @param  bool  $list  se cercare i file nella cartella, prima
     * @return bool true se resta altro da fare
     */
    public function work(DocumentIntake $intake, string $token, bool $list = true): bool
    {
        if (! $this->holds($intake, $token)) {
            return false;
        }

        if ($list && $intake->source === DocumentIntake::SOURCE_DRIVE && $intake->listed_at === null) {
            $this->listDrive($intake);
        }

        $until = Carbon::now()->addSeconds(self::SLICE_SECONDS);

        while (($file = $intake->files()->where('status', DocumentIntakeFile::QUEUED)->orderBy('id')->first()) !== null) {
            if (! $this->holds($intake, $token)) {
                return false;
            }

            if (Carbon::now()->gte($until)) {
                return true;
            }

            $this->process($file, $intake);
        }

        $this->finish($intake, $token);

        return false;
    }

    /** Il lavoro è caduto: quello che è fatto resta, il resto si riprende. */
    public function interrupt(int $intakeId, string $token): void
    {
        DocumentIntake::query()->withoutGlobalScopes()
            ->whereKey($intakeId)->where('run_token', $token)->where('status', DocumentIntake::RUNNING)
            ->update(['status' => DocumentIntake::INTERRUPTED, 'error' => 'Il lavoro si è interrotto. I file già pronti restano: premi «Riprendi».']);
    }

    private function holds(DocumentIntake $intake, string $token): bool
    {
        $mine = DocumentIntake::query()->whereKey($intake->id)
            ->where('run_token', $token)->where('status', DocumentIntake::RUNNING);

        // Non si conta l'aggiornamento: MySQL risponde zero se l'orario era già quello.
        if (! $mine->exists()) {
            return false;
        }

        // Ogni passo aggiorna l'orario: è così che si vede se il lavoro è vivo.
        $mine->update(['updated_at' => Carbon::now()]);

        return true;
    }

    private function listDrive(DocumentIntake $intake): void
    {
        try {
            $result = $this->drive->walk((string) $intake->drive_folder_id, $intake->creator, function (array $files) use ($intake): void {
                foreach ($files as $file) {
                    $this->remember($intake, $file);
                }

                $intake->touch();
            });
        } catch (RuntimeException $exception) {
            $intake->update(['error' => $exception->getMessage()]);

            return;
        }

        $intake->update([
            'label' => mb_substr($result['name'], 0, 500),
            'listed_at' => $result['complete'] ? Carbon::now() : null,
            'error' => $result['complete'] ? null : 'Alcune cartelle non si sono lette: premi «Riprendi».',
            'problems' => $result['problems'] === [] ? null : array_slice($result['problems'], 0, 50),
        ]);
    }

    /** @param  array{id: string, name: string, path: string, stamp: string, size: int, accepted: bool}  $found */
    private function remember(DocumentIntake $intake, array $found): void
    {
        $known = $intake->files()->where('drive_file_id', $found['id'])->latest('id')->first();

        if ($known?->drive_stamp === $found['stamp']) {
            return;
        }

        $tooBig = $found['size'] > $this->maxBytes();
        $row = [
            'tenant_id' => $intake->tenant_id,
            'filename' => mb_substr($found['name'], -500),
            'folder_path' => mb_substr($found['path'], 0, 1000),
            'drive_file_id' => $found['id'],
            'drive_stamp' => $found['stamp'],
            'size_bytes' => $found['size'],
            'status' => $found['accepted'] && ! $tooBig ? DocumentIntakeFile::QUEUED : DocumentIntakeFile::EXCLUDED,
            'error' => match (true) {
                ! $found['accepted'] => 'Formato non ammesso in archivio.',
                $tooBig => $this->tooBig(),
                default => null,
            },
        ];

        // Cambiato sul Drive mentre aspettava: si rilegge quello, non se ne aggiunge un altro.
        if ($known !== null && ! in_array($known->status, [DocumentIntakeFile::CONFIRMED, DocumentIntakeFile::DISCARDED], true)) {
            $this->removeStored($known);
            $known->update([
                ...$row,
                ...array_fill_keys([
                    'path', 'disk', 'file_hash', 'client_id', 'document_type_id', 'grant_application_document_id',
                    'document_date', 'expires_at', 'reference_year', 'flags', 'reasons', 'ai_status', 'ai_service',
                ], null),
                'attempts' => 0,
                'has_no_expiry' => false,
                'ai_whole' => false,
            ]);

            return;
        }

        $intake->files()->create($row);
    }

    private function process(DocumentIntakeFile $file, DocumentIntake $intake): void
    {
        if ($file->attempts >= self::MAX_ATTEMPTS) {
            $this->giveUp($file);

            return;
        }

        // Prima di aprirlo: se il file fa cadere il lavoro, al giro dopo si sa.
        $file->increment('attempts');

        try {
            $content = $file->path === null
                ? $this->download($file, $intake)
                : (string) Storage::disk((string) $file->disk)->get($file->path);

            if ($content === null) {
                return;
            }

            $this->recognizer->recognize($file, $intake, $content);
            $file->error = null;
            $file->save();
        } catch (Throwable $exception) {
            // Niente nome né testo del file nei log: solo dove cercarlo.
            Log::warning('[Documenti] File in attesa non riconosciuto.', [
                'document_intake_file_id' => $file->id,
                'error' => $exception::class,
            ]);
            $this->giveUp($file->refresh());
        }
    }

    /** @return string|null null se non è arrivato: lo stato del file dice già perché */
    private function download(DocumentIntakeFile $file, DocumentIntake $intake): ?string
    {
        $fetched = $this->fetcher->fetchDocumentByFileId((string) $file->drive_file_id);
        $content = $fetched['content'] ?? null;

        if (! is_string($content) || $content === '') {
            $file->update(['status' => DocumentIntakeFile::FAILED, 'error' => 'Il Drive non lo ha consegnato: premi «Riprendi».']);

            return null;
        }

        if (strlen($content) > $this->maxBytes()) {
            $file->update(['status' => DocumentIntakeFile::EXCLUDED, 'error' => $this->tooBig()]);

            return null;
        }

        $path = $this->directory($intake).'/'.Str::uuid().'.'.mb_strtolower(pathinfo($file->filename, PATHINFO_EXTENSION));

        if (! Storage::disk($this->disk())->put($path, $content)) {
            throw new RuntimeException('File non salvato.');
        }

        $file->update([
            'disk' => $this->disk(),
            'path' => $path,
            'size_bytes' => strlen($content),
            'mime_type' => Storage::disk($this->disk())->mimeType($path) ?: null,
            'file_hash' => hash('sha256', $content),
        ]);

        return $content;
    }

    private function giveUp(DocumentIntakeFile $file): void
    {
        $file->path === null
            ? $file->update(['status' => DocumentIntakeFile::FAILED, 'error' => 'Il Drive non lo ha consegnato: premi «Riprendi».'])
            : $file->update([
                'status' => DocumentIntakeFile::UNSURE,
                'flags' => [
                    DocumentIntakeFile::FLAG_UNREADABLE,
                    DocumentIntakeFile::FLAG_NO_TEXT,
                    ...($this->recognizer->looksReserved($file, '') ? [DocumentIntakeFile::FLAG_MAYBE_RESERVED] : []),
                ],
                'reasons' => ['Il file non si riesce a leggere: aprilo e scegli tu.'],
            ]);
    }

    private function finish(DocumentIntake $intake, string $token): void
    {
        $intake->refresh();
        $partial = $intake->files()->where('status', DocumentIntakeFile::FAILED)->exists()
            || ($intake->source === DocumentIntake::SOURCE_DRIVE && $intake->listed_at === null);

        DocumentIntake::query()->whereKey($intake->id)->where('run_token', $token)
            ->update(['status' => $partial ? DocumentIntake::INTERRUPTED : DocumentIntake::READY]);

        $this->alerts->syncDocumentsToRecognize($intake->tenant_id);
    }

    /**
     * Elimina il lotto e i file che aspettano ancora. Quello già confermato sta in
     * archivio per conto suo e ci resta; gli originali sul Drive non si toccano.
     *
     * @throws RuntimeException se un lavoro ci sta passando sopra
     */
    public function remove(DocumentIntake $intake, User $actor): void
    {
        $stored = DB::transaction(function () use ($intake, $actor) {
            $locked = DocumentIntake::query()->whereKey($intake->id)->lockForUpdate()->firstOrFail();
            $reading = $locked->files()
                ->whereIn('ai_status', [DocumentIntakeFile::AI_QUEUED, DocumentIntakeFile::AI_RUNNING])
                ->where('updated_at', '>=', Carbon::now()->subHour())->exists();

            if ($reading || $locked->isRunning()) {
                throw new RuntimeException('La lettura è ancora in corso: aspetta che finisca, poi elimina.');
            }

            $pending = $locked->files()->whereNotIn('status', [DocumentIntakeFile::CONFIRMED, DocumentIntakeFile::DISCARDED])->get();

            if ($locked->files()->open()->count() !== $locked->files()->open()->visibleTo($actor)->count()) {
                throw new RuntimeException('Alcuni file riguardano aziende che non segui: può eliminare il gruppo solo un amministratore.');
            }

            foreach ($pending->whereNotNull('path') as $file) {
                $this->audit->logDocument(AuditAction::DocumentDeleted, $file, $file->filename, $file->client_id, $actor);
            }

            $locked->delete();

            return $pending;
        });

        $stored->each($this->removeStored(...));
        Storage::disk($this->disk())->deleteDirectory($this->directory($intake));
        $this->alerts->syncDocumentsToRecognize($intake->tenant_id);
    }

    public function removeStored(DocumentIntakeFile $file): void
    {
        if ($file->path !== null) {
            Storage::disk((string) $file->disk)->delete($file->path);
        }
    }

    private function disk(): string
    {
        return (string) config('finanza.documents.disk', 'local');
    }

    private function directory(DocumentIntake $intake): string
    {
        return 'private/intake/'.$intake->id;
    }

    /** @return array{max_mb: int, extensions: list<string>} */
    public function uploadLimits(): array
    {
        return ['max_mb' => intdiv($this->maxBytes(), 1048576), 'extensions' => DocumentFolderImporter::ESTENSIONI];
    }

    /** Si può incollare il link di una cartella: lo studio ha il suo Drive collegato. */
    public function readsDrive(): bool
    {
        return $this->folders->isReady();
    }

    public function maxBytes(): int
    {
        return (int) config('finanza.documents.max_file_size_kb', 20480) * 1024;
    }

    private function tooBig(): string
    {
        return 'Supera i '.(int) round($this->maxBytes() / 1048576).' MB.';
    }
}
