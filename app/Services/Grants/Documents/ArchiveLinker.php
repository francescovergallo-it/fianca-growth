<?php

namespace App\Services\Grants\Documents;

use App\Enums\GrantApplicationStatus;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\User;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantPhaseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * I file già in archivio e i documenti che una pratica chiede.
 */
class ArchiveLinker
{
    public function __construct(
        private readonly DocumentRequestService $requests,
        private readonly GrantPhaseService $phases,
    ) {}

    /**
     * Per ogni documento richiesto, i file dell'archivio che si possono collegare.
     *
     * @return array<int, list<array{id: int, title: string, date: string|null, valid_until: string|null, verified: bool}>>
     */
    public function candidates(GrantApplication $application): array
    {
        $rows = $application->documents()->required()->with(['documentType', 'requirement'])->get();
        $files = ClientDocument::query()
            ->where('client_id', $application->client_id)
            ->whereIn('document_type_id', $rows->pluck('document_type_id')->filter()->unique())
            ->current()
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->get();
        $elsewhere = $this->usedElsewhere($files, $application);

        return $rows->mapWithKeys(fn (GrantApplicationDocument $row): array => [
            $row->id => $files
                ->filter(fn (ClientDocument $file): bool => $file->id !== $row->client_document_id
                    && $this->refusal($row, $file, in_array($file->id, $elsewhere, true)) === null)
                ->map(fn (ClientDocument $file): array => [
                    'id' => $file->id,
                    'title' => $file->title,
                    'date' => $file->document_date?->toDateString(),
                    'valid_until' => $file->validUntil($row->maxAgeDays())?->toDateString(),
                    'verified' => $file->isVerified(),
                ])->values()->all(),
        ])->filter()->all();
    }

    /**
     * @throws RuntimeException se quel file non può rispondere a quel documento
     */
    public function link(GrantApplication $application, int $rowId, int $fileId, User $actor): GrantApplicationDocument
    {
        return DB::transaction(function () use ($application, $rowId, $fileId, $actor): GrantApplicationDocument {
            $status = GrantApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail()->status;

            if (! $status->isOpen()) {
                throw new RuntimeException("La pratica è «{$status->label()}»: i suoi documenti non si cambiano più.");
            }

            $row = $application->documents()->required()->with(['documentType', 'requirement'])->findOrFail($rowId);
            $file = ClientDocument::query()->where('client_id', $application->client_id)->current()->findOrFail($fileId);
            $refusal = $this->refusal($row, $file, $this->usedElsewhere(new Collection([$file]), $application) !== []);

            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }

            $row->attach($file, $actor);
            $this->requests->markReceivedForApplication($row, $file);

            return $row;
        });
    }

    /**
     * Una versione nuova prende il posto della vecchia nelle pratiche in corso.
     *
     * Solo documenti aziendali e fasi ancora aperte: quello che è già stato
     * presentato resta com'era.
     */
    public function adoptNewVersion(ClientDocument $file, ?User $actor): int
    {
        $type = $file->documentType;

        if (! $file->isUsable() || ! $file->is_current || $type === null || $type->isPerApplication()
            || GrantDocumentRequirement::scopeFor($type) !== GrantDocumentRequirement::SCOPE_BASE) {
            return 0;
        }

        $rows = GrantApplicationDocument::query()
            ->required()
            ->where('document_type_id', $type->id)
            ->whereHas('application', fn ($query) => $query
                ->where('client_id', $file->client_id)
                ->whereIn('status', array_column(GrantApplicationStatus::open(), 'value')))
            ->with(['application', 'requirement', 'clientDocument'])
            ->get()
            ->filter(fn (GrantApplicationDocument $row): bool => $this->needsNewVersion($row, $file));

        foreach ($rows as $row) {
            $row->attach($file, $actor);
        }

        return $rows->count();
    }

    private function needsNewVersion(GrantApplicationDocument $row, ClientDocument $file): bool
    {
        $old = $row->clientDocument;

        if ($old?->id === $file->id || $row->application === null || $row->statusFor($file) !== GrantApplicationDocument::STATUS_VERIFIED) {
            return false;
        }

        // Il bilancio di un altro anno non è una versione nuova di questo.
        if ($old !== null && $old->reference_year !== $file->reference_year) {
            return false;
        }

        $working = $old !== null && $old->is_current
            && in_array($row->statusFor($old), [GrantApplicationDocument::STATUS_VERIFIED, GrantApplicationDocument::STATUS_PROVIDED], true);

        return ! $working && $this->phases->frozenReason($row->application, $row->phase, $row->phase_number) === null;
    }

    private function refusal(GrantApplicationDocument $row, ClientDocument $file, bool $usedElsewhere): ?string
    {
        $status = $row->statusFor($file);

        return match (true) {
            (int) $row->document_type_id !== (int) $file->document_type_id => 'Il file è di un altro tipo: scegline uno dello stesso documento.',
            $file->scan_status === ClientDocument::SCAN_INFECTED => 'Il file è segnalato come infetto: non si può collegare.',
            $status === GrantApplicationDocument::STATUS_REJECTED => 'Il file è stato rifiutato: serve una versione nuova.',
            $status === GrantApplicationDocument::STATUS_EXPIRED => 'Il file è scaduto, o troppo vecchio per questo bando: serve una versione nuova.',
            $row->maxAgeDays() !== null && $file->document_date === null => 'Il bando vuole un documento recente e di questo file manca la data: scrivila nell\'archivio.',
            $usedElsewhere && ! $this->isShared($row) => 'Il file è di un\'altra pratica: questo documento ne vuole uno suo.',
            default => null,
        };
    }

    /**
     * Un documento aziendale vale per tutte le pratiche; gli altri per una sola.
     */
    private function isShared(GrantApplicationDocument $row): bool
    {
        return $row->documentType?->isPerApplication() !== true
            && GrantDocumentRequirement::scopeFor($row->documentType) === GrantDocumentRequirement::SCOPE_BASE;
    }

    /**
     * @param  Collection<int, ClientDocument>  $files
     * @return list<int>
     */
    private function usedElsewhere(Collection $files, GrantApplication $application): array
    {
        return GrantApplicationDocument::query()
            ->whereIn('client_document_id', $files->modelKeys())
            ->where('grant_application_id', '!=', $application->id)
            ->pluck('client_document_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()->values()->all();
    }
}
