<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\GrantPhase;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Porta bandi e pratiche già scritti ai documenti per fase.
 *
 * Prima l'anteprima, poi l'applicazione di QUELLA anteprima: se nel frattempo i
 * dati cambiano, non si applica niente. Nessun file, nota o collegamento si
 * cancella; dove la fase non è certa il documento resta «da rivedere».
 */
class GrantPhaseConversion
{
    public function __construct(
        private readonly GrantPhaseService $phases,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{programs: array<int, array<string, mixed>>, applications: array<int, array<string, mixed>>, token: string, empty: bool}
     */
    public function preview(string $tenantId): array
    {
        $programs = $this->programs($tenantId)->toBase()
            ->map(fn (GrantProgram $program): array => [
                'id' => $program->id,
                'name' => $program->name,
                'rows' => $this->requirementChanges($program)->map(fn (array $c): array => [
                    'id' => $c['requirement']->id,
                    'document' => $c['requirement']->documentType->name ?? 'Documento',
                    'changes' => $c['changes'],
                    'review' => $c['review'],
                ])->values()->all(),
            ])
            ->filter(fn (array $p): bool => $p['rows'] !== [])
            ->values()->all();

        $applications = $this->applications($tenantId)->toBase()
            ->map(function (GrantApplication $application): array {
                $open = $this->phases->beforePhases($application);
                $changes = $this->documentChanges($application, $open);

                return [
                    'id' => $application->id,
                    'code' => $application->code ?? '#'.$application->id,
                    'client' => $application->client?->company_name,
                    'open' => $open->map(fn (array $p): string => $p['phase']->label($p['number']))->all(),
                    'moved' => $changes->where('move', true)->count(),
                    'review' => $changes->where('review', '!==', null)->map(fn (array $c): array => [
                        'document' => $c['document']->displayTitle(),
                        'reason' => $c['review'],
                    ])->values()->all(),
                ];
            })
            ->values()->all();

        return [
            'programs' => $programs,
            'applications' => $applications,
            'token' => hash('sha256', (string) json_encode([$tenantId, $programs, $applications])),
            'empty' => $programs === [] && $applications === [],
        ];
    }

    /**
     * C'è ancora qualcosa da convertire? Serve all'avviso nel catalogo.
     */
    public function isPending(string $tenantId): bool
    {
        return GrantApplication::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)->whereDoesntHave('phases')->exists()
            || GrantDocumentRequirement::query()
                ->where('is_active', true)
                ->whereHas('program', fn ($q) => $q->withoutGlobalScope('tenant')->where('tenant_id', $tenantId))
                ->where(fn ($q) => $q
                    ->where('phase', GrantPhase::Evaluation->value)
                    ->orWhere(fn ($s) => $s->where('scope', GrantDocumentRequirement::SCOPE_BASE)
                        ->whereRelation('documentType', 'is_base_document', false))
                    ->orWhere(fn ($s) => $s->where('scope', GrantDocumentRequirement::SCOPE_SPECIFIC)
                        ->whereRelation('documentType', 'is_base_document', true)))
                ->exists();
    }

    /**
     * @throws RuntimeException se i dati non sono più quelli dell'anteprima
     */
    public function apply(string $tenantId, string $token, User $actor): void
    {
        DB::transaction(function () use ($tenantId, $token, $actor): void {
            $preview = $this->preview($tenantId);

            if (! hash_equals($preview['token'], $token)) {
                throw new RuntimeException('I dati sono cambiati dopo l\'anteprima: ricontrollala e conferma di nuovo. Non è stato modificato niente.');
            }

            // Prima le pratiche: chi è aperto dipende dai documenti com'erano.
            foreach ($this->applications($tenantId) as $application) {
                foreach ($this->documentChanges($application, $this->phases->beforePhases($application)) as $change) {
                    $change['document']->update([
                        'phase' => $change['document']->phase->current(),
                        'needs_review' => $change['review'] !== null || $change['document']->needs_review,
                    ]);
                }

                $this->phases->materialize($application);
            }

            foreach ($this->programs($tenantId) as $program) {
                $this->convertRequirements($program);
            }

            $this->audit->log(
                action: AuditAction::GrantPhasesConverted,
                meta: ['programs' => count($preview['programs']), 'applications' => count($preview['applications'])],
                actor: $actor,
            );
        });
    }

    private function convertRequirements(GrantProgram $program): void
    {
        foreach ($this->requirementChanges($program) as $change) {
            $requirement = $change['requirement'];
            $twin = $change['twin'];

            if ($twin === null) {
                $requirement->update([
                    'phase' => $requirement->phase->current(),
                    'scope' => GrantDocumentRequirement::scopeFor($requirement->documentType),
                    'needs_review' => $change['review'] !== null || $requirement->needs_review,
                ]);

                continue;
            }

            /*
             * Lo stesso documento era chiesto in «Valutazione» e in «Domanda».
             *
             * Vale la riga di «Domanda»; il testo dell'altra resta fra le note
             * interne e la riga si disattiva, senza cancellarla.
             */
            $other = trim((string) $requirement->client_instructions);
            $twin->update([
                'is_mandatory' => $twin->is_mandatory || $requirement->is_mandatory,
                'needs_review' => $twin->needs_review || $change['review'] !== null,
                'internal_notes' => $other === '' || $other === trim((string) $twin->client_instructions)
                    ? $twin->internal_notes
                    : trim($twin->internal_notes."\nIstruzioni della vecchia fase «Valutazione»: ".$other),
            ]);

            $this->mergeDocuments($requirement, $twin);
            $requirement->update(['is_active' => false]);
        }
    }

    /**
     * Sulle pratiche con entrambe le righe resta quella con il file.
     */
    private function mergeDocuments(GrantDocumentRequirement $from, GrantDocumentRequirement $to): void
    {
        $rows = GrantApplicationDocument::query()->where('grant_document_requirement_id', $from->id)->get();

        foreach ($rows as $row) {
            $twin = GrantApplicationDocument::query()
                ->where('grant_application_id', $row->grant_application_id)
                ->where('grant_document_requirement_id', $to->id)
                ->first();

            if ($twin === null) {
                $row->update(['grant_document_requirement_id' => $to->id]);
            } elseif ($this->isEmpty($row)) {
                $row->delete();
            } elseif ($this->isEmpty($twin)) {
                $twin->delete();
                $row->update(['grant_document_requirement_id' => $to->id]);
            } else {
                // Due file diversi: si tengono entrambi, uno come facoltativo.
                $row->update(['is_mandatory' => false, 'needs_review' => true]);
            }
        }
    }

    private function isEmpty(GrantApplicationDocument $row): bool
    {
        return $row->client_document_id === null && blank($row->google_drive_file_id)
            && blank($row->google_drive_file_url) && blank($row->note) && $row->due_date === null;
    }

    /**
     * @return Collection<int, array{requirement: GrantDocumentRequirement, twin: GrantDocumentRequirement|null, changes: non-empty-array<int, string>, review: string|null}>
     */
    private function requirementChanges(GrantProgram $program): Collection
    {
        /** @var Collection<int, array{requirement: GrantDocumentRequirement, twin: GrantDocumentRequirement|null, changes: array<int, string>, review: string|null}> $all */
        $all = $program->documentRequirements
            // Le righe già disattivate restano com'erano.
            ->where('is_active', true)
            ->toBase()
            ->map(function (GrantDocumentRequirement $r) use ($program): array {
                $changes = [];
                $review = null;
                $twin = null;

                if ($r->phase === GrantPhase::Evaluation) {
                    $changes[] = 'Fase: da «Valutazione» a «Domanda».';
                    $twin = $program->documentRequirements->first(fn (GrantDocumentRequirement $o): bool => $o->phase === GrantPhase::Application
                        && $o->document_type_id === $r->document_type_id && $o->is_active);

                    if ($twin !== null) {
                        $changes[] = 'Era già chiesto anche in «Domanda»: le due righe diventano una.';

                        if (trim((string) $r->client_instructions) !== trim((string) $twin->client_instructions)) {
                            $review = 'Le istruzioni delle due righe erano diverse: resta quella di «Domanda», l\'altra va fra le note interne.';
                        }
                    } elseif (in_array($r->documentType?->code, DocumentType::SPENDING_CODES, true)) {
                        $review = 'È un documento di spesa: forse serve in rendicontazione, non nella domanda.';
                    }
                }

                $scope = GrantDocumentRequirement::scopeFor($r->documentType);

                if ($twin === null && $r->scope !== $scope) {
                    $labels = GrantDocumentRequirement::scopeOptions();
                    $changes[] = sprintf('Gruppo: da «%s» a «%s».', $labels[$r->scope] ?? $r->scope, $labels[$scope]);
                }

                return ['requirement' => $r, 'twin' => $twin, 'changes' => $changes, 'review' => $review];
            });

        return $all->filter(fn (array $c): bool => $c['changes'] !== [])->values();
    }

    /**
     * @param  Collection<int, array{phase: GrantPhase, number: int}>  $open
     * @return Collection<int, array{document: GrantApplicationDocument, move: bool, review: string|null}>
     */
    private function documentChanges(GrantApplication $application, Collection $open): Collection
    {
        return $application->documents()->with(['documentType', 'requirement.documentType'])->get()->toBase()
            ->map(fn (GrantApplicationDocument $d): array => [
                'document' => $d,
                'move' => $d->phase === GrantPhase::Evaluation,
                'review' => match (true) {
                    $d->migrated_from_checklist_id !== null => 'Viene da una vecchia checklist, che non aveva fasi.',
                    ! $open->contains('phase', $d->phase->current()) && ! $this->isEmpty($d) => 'Ha già un file o una nota, ma la sua fase non è ancora aperta.',
                    default => null,
                },
            ])
            ->filter(fn (array $c): bool => $c['move'] || $c['review'] !== null)
            ->values();
    }

    /** @return EloquentCollection<int, GrantProgram> */
    private function programs(string $tenantId): EloquentCollection
    {
        return GrantProgram::query()->withoutGlobalScope('tenant')->where('tenant_id', $tenantId)
            ->with('documentRequirements.documentType')->orderBy('name')->orderBy('id')->get();
    }

    /** @return EloquentCollection<int, GrantApplication> */
    private function applications(string $tenantId): EloquentCollection
    {
        return GrantApplication::query()->withoutGlobalScope('tenant')->where('tenant_id', $tenantId)
            ->whereDoesntHave('phases')
            ->with(['client:id,company_name', 'program'])->orderBy('id')->get();
    }
}
