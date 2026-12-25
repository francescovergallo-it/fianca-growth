<?php

namespace App\Services\Documents\Intake;

use App\Enums\AuditAction;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentIntakeFile;
use App\Models\GrantApplicationDocument;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\Documents\ArchiveLinker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Le decisioni della persona sui file in attesa: correggere, confermare, scartare.
 *
 * È l'unico punto da cui un file in attesa entra in archivio.
 */
class IntakeFiling
{
    public function __construct(
        private readonly DocumentRecognizer $recognizer,
        private readonly ClientDocumentService $documents,
        private readonly ArchiveLinker $archive,
        private readonly DocumentIntakeService $intakes,
        private readonly AuditLogger $audit,
        private readonly AlertEngine $alerts,
    ) {}

    /**
     * Applica quello che ha scelto la persona. Chi guarda il file scioglie i dubbi.
     *
     * @param  array<string, mixed>  $data
     */
    public function correct(DocumentIntakeFile $file, array $data): void
    {
        $this->assertOpen($file);

        $file->fill($data);
        $moved = $file->isDirty(['client_id', 'document_type_id', 'document_date', 'reference_year']);
        $file->unsetRelation('documentType')->unsetRelation('client');
        $file->flags = array_values(array_diff($file->flags ?? [], DocumentIntakeFile::DOUBTS));

        if ($moved && ! array_key_exists('grant_application_document_id', $data)) {
            $this->recognizer->proposePractice($file, $file->intake);
        }

        if (($data['grant_application_document_id'] ?? null) !== null
            && ($file->client_id === null || ! $this->recognizer->openRows($file->client_id)
                ->where('document_type_id', $file->document_type_id)->contains('id', $file->grant_application_document_id))) {
            throw new RuntimeException('Quel documento della pratica non aspetta un file di questo tipo.');
        }

        $file->status = $file->settledStatus();
        $file->save();
    }

    /**
     * Mette il file in archivio e lo collega alla pratica scelta.
     *
     * @return string|null qualcosa da dire a chi ha confermato
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function confirm(DocumentIntakeFile $file, User $actor): ?string
    {
        $note = DB::transaction(function () use ($file, $actor): ?string {
            $locked = DocumentIntakeFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($locked);

            $client = $locked->client;
            $type = $locked->documentType;

            if ($client === null || $type === null || $locked->status !== DocumentIntakeFile::READY) {
                throw new RuntimeException('Mancano dei dati, o c\'è un dubbio da sciogliere: aprilo e salvalo.');
            }

            if (! $actor->can('update', $client)) {
                throw new RuntimeException('Non segui questa azienda.');
            }

            $existing = $this->alreadyFiled($locked);
            $older = $existing === null && $this->recognizer->isOlder($locked);
            $document = $existing ?? $this->file($locked, $client, $actor, $older);
            $note = match (true) {
                $existing !== null => 'era già in archivio, non l\'ho raddoppiato',
                $older => 'in archivio c\'era già una versione più recente: questo è entrato come versione passata',
                default => null,
            };

            if ($locked->grant_application_document_id !== null && ! $older) {
                $note = $this->link($locked, $document, $actor) ?? $note;
            }

            $locked->update([
                'status' => DocumentIntakeFile::CONFIRMED,
                'client_document_id' => $document->id,
                'handled_by' => $actor->id,
                'handled_at' => Carbon::now(),
            ]);

            return $note;
        });

        $this->intakes->removeStored($file);
        $file->refresh()->update(['path' => null, 'disk' => null]);

        return $note;
    }

    /** Lo toglie dall'attesa. L'originale sul Drive non si tocca. */
    public function discard(DocumentIntakeFile $file, User $actor): void
    {
        DB::transaction(function () use ($file, $actor): void {
            $locked = DocumentIntakeFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            $this->assertOpen($locked);
            $locked->update(['status' => DocumentIntakeFile::DISCARDED, 'handled_by' => $actor->id, 'handled_at' => Carbon::now()]);
            $this->audit->logDocument(AuditAction::DocumentDeleted, $locked, $locked->filename, $locked->client_id, $actor);
        });

        $this->intakes->removeStored($file);
        $file->refresh()->update(['path' => null, 'disk' => null]);
    }

    public function done(string $tenantId): void
    {
        $this->alerts->syncDocumentsToRecognize($tenantId);
    }

    private function alreadyFiled(DocumentIntakeFile $file): ?ClientDocument
    {
        return ClientDocument::query()
            ->where('client_id', $file->client_id)
            ->where('document_type_id', $file->document_type_id)
            ->where('file_hash', $file->file_hash)
            ->orderByDesc('is_current')->latest('id')
            ->first();
    }

    private function file(DocumentIntakeFile $file, Client $client, User $actor, bool $older): ClientDocument
    {
        $disk = Storage::disk((string) $file->disk);

        if ($file->path === null || ! $disk->exists($file->path)) {
            throw new RuntimeException('Il file in attesa non si trova più: caricalo di nuovo.');
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'attesa-');

        try {
            file_put_contents($temporary, (string) $disk->get($file->path));
            $type = $file->documentType()->firstOrFail();

            return $this->documents->store(
                client: $client,
                type: $type,
                file: new UploadedFile($temporary, $file->filename, null, null, true),
                data: [
                    // Dieci fatture si distinguono dal nome del file; una visura è «Visura camerale».
                    'title' => $type->is_versioned ? null : mb_substr(pathinfo($file->filename, PATHINFO_FILENAME), 0, 255),
                    'document_date' => $file->document_date,
                    'expires_at' => $file->expires_at,
                    'has_no_expiry' => $file->has_no_expiry,
                    'reference_year' => $file->reference_year,
                    'drive_file_id' => $file->drive_file_id,
                    'import_batch_id' => $this->batchFor($file, $actor)?->id,
                    'past_version' => $older,
                ],
                actor: $actor,
            );
        } finally {
            @unlink($temporary);
        }
    }

    /** Il percorso di import della pratica conta anche questi file. Già confermati: li ha confermati la persona. */
    private function batchFor(DocumentIntakeFile $file, User $actor): ?ImportBatch
    {
        $intake = $file->intake;

        if ($intake->grant_application_id === null || $intake->application?->client_id !== $file->client_id) {
            return null;
        }

        $batch = ImportBatch::query()->firstOrCreate(['document_intake_id' => $intake->id], [
            'tenant_id' => $intake->tenant_id,
            'grant_application_id' => $intake->grant_application_id,
            'source' => $intake->drive_folder_id === null ? ImportBatch::SOURCE_FOLDER : ImportBatch::SOURCE_DRIVE,
            'source_label' => $intake->label,
            'status' => ImportBatch::STATUS_CONFIRMED,
            'created_by' => $intake->created_by,
            'confirmed_by' => $actor->id,
            'confirmed_at' => Carbon::now(),
        ]);
        $batch->increment('files_imported');

        return $batch;
    }

    /** @return string|null perché non si è collegato: il file resta comunque in archivio */
    private function link(DocumentIntakeFile $file, ClientDocument $document, User $actor): ?string
    {
        $row = GrantApplicationDocument::query()->with('application')->find($file->grant_application_document_id);

        if ($row?->application === null || $row->application->client_id !== $file->client_id
            || ! in_array($row->status, DocumentRecognizer::WAITING, true)) {
            return 'è in archivio, ma la pratica aveva già questo documento e non l\'ho cambiato';
        }

        try {
            $this->archive->link($row->application, $row->id, $document->id, $actor);
        } catch (RuntimeException $exception) {
            return 'è in archivio, ma non collegato alla pratica: '.lcfirst(rtrim(
                $exception::class === RuntimeException::class ? $exception->getMessage() : 'non è la versione corrente',
                '.'
            ));
        }

        return null;
    }

    private function assertOpen(DocumentIntakeFile $file): void
    {
        if (! $file->isOpen()) {
            throw new RuntimeException('È già stato confermato o scartato.');
        }
    }
}
