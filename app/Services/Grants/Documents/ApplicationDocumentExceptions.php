<?php

namespace App\Services\Grants\Documents;

use App\Enums\GrantPhase;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentChange;
use App\Models\GrantDocumentRequirement;
use App\Models\User;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Le eccezioni di una pratica sola: un documento in più, o uno che non serve.
 *
 * Non toccano mai il bando né le altre pratiche. Valgono anche in una fase già
 * presentata, finché la pratica è in corso: un'integrazione chiesta dall'ente
 * si aggiunge a mano.
 */
class ApplicationDocumentExceptions
{
    public function __construct(
        private readonly DocumentInheritance $inheritance,
        private readonly GrantApplicationService $applications,
        private readonly DocumentRequestService $requests,
    ) {}

    /**
     * @throws RuntimeException se c'è già o la pratica è conclusa
     */
    public function add(
        GrantApplication $application,
        DocumentType $type,
        GrantPhase $phase,
        int $number,
        bool $mandatory,
        ?string $instructions,
        User $actor,
    ): GrantApplicationDocument {
        return DB::transaction(function () use ($application, $type, $phase, $number, $mandatory, $instructions, $actor): GrantApplicationDocument {
            $this->lock($application);

            $row = $application->documents()->where('document_type_id', $type->id)->where('phase_number', $number)->get()
                ->filter(fn (GrantApplicationDocument $d): bool => $d->phase->current() === $phase)
                ->sortBy(fn (GrantApplicationDocument $d): int => $d->not_required_at === null ? 0 : 1)
                ->first();

            if ($row !== null && $row->not_required_at === null) {
                throw new RuntimeException('Questa pratica chiede già questo documento nella stessa fase.');
            }

            if ($row !== null && $row->not_required_cause === GrantApplicationDocument::CAUSE_APPLICATION) {
                throw new RuntimeException('Questo documento è segnato «Non richiesto per questo cliente»: riattivalo dall\'elenco.');
            }

            // Una riga tolta dal bando torna in vita con il suo file, ma da qui in poi è di questa pratica.
            $row ??= $application->documents()->make(['status' => GrantApplicationDocument::STATUS_MISSING]);
            $row->fill([
                'origin' => GrantApplicationDocument::ORIGIN_APPLICATION,
                'grant_document_requirement_id' => null,
                'document_type_id' => $type->id,
                'phase' => $phase,
                'phase_number' => $number,
                'is_mandatory' => $mandatory,
                'title' => $type->name,
                'client_instructions' => $instructions,
                'sort_order' => (int) $application->documents()->max('sort_order') + 1,
            ] + GrantApplicationDocument::REQUIRED)->save();

            if (! $row->hasFile() && GrantDocumentRequirement::scopeFor($type) === GrantDocumentRequirement::SCOPE_BASE) {
                $this->applications->linkFromArchive($row, $actor);
            }

            $this->inheritance->record($row, GrantDocumentChange::SCOPE_APPLICATION, GrantDocumentChange::ADDED, $actor);

            return $row;
        });
    }

    public function exclude(GrantApplication $application, int $documentId, ?string $reason, User $actor): GrantApplicationDocument
    {
        return DB::transaction(function () use ($application, $documentId, $reason, $actor): GrantApplicationDocument {
            $this->lock($application);
            $row = $application->documents()->required()->findOrFail($documentId);

            $row->update([
                'not_required_at' => Carbon::now(),
                'not_required_cause' => GrantApplicationDocument::CAUSE_APPLICATION,
                'not_required_reason' => $reason,
                'not_required_by' => $actor->id,
            ]);

            $this->inheritance->record($row, GrantDocumentChange::SCOPE_APPLICATION, GrantDocumentChange::EXCLUDED, $actor, $reason);
            $this->requests->waiveForApplication($row, $actor, 'Non richiesto per questo cliente.');

            return $row;
        });
    }

    public function readmit(GrantApplication $application, int $documentId, User $actor): GrantApplicationDocument
    {
        return DB::transaction(function () use ($application, $documentId, $actor): GrantApplicationDocument {
            $this->lock($application);
            $row = $application->documents()
                ->where('not_required_cause', GrantApplicationDocument::CAUSE_APPLICATION)
                ->with('requirement')
                ->findOrFail($documentId);

            // Il bando nel frattempo può averlo tolto: allora resta come scelta di questa pratica.
            $stillAsked = $row->requirement?->is_active === true;
            $row->update(GrantApplicationDocument::REQUIRED + ($stillAsked ? [] : ['origin' => GrantApplicationDocument::ORIGIN_APPLICATION]));

            $this->inheritance->record($row, GrantDocumentChange::SCOPE_APPLICATION, GrantDocumentChange::READMITTED, $actor);

            return $row;
        });
    }

    /**
     * @throws RuntimeException se la pratica è conclusa
     */
    private function lock(GrantApplication $application): void
    {
        $status = GrantApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail()->status;

        if (! $status->isOpen()) {
            throw new RuntimeException("La pratica è «{$status->label()}»: i documenti richiesti non si modificano più.");
        }
    }
}
