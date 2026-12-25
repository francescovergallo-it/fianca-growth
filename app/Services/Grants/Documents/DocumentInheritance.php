<?php

namespace App\Services\Grants\Documents;

use App\Enums\ClientNotice;
use App\Enums\GrantPhase;
use App\Exceptions\DocumentChangesNeedConfirmation;
use App\Jobs\NotifyDocumentChanges;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentChange;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantPhaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Porta sulle pratiche i cambiamenti dei documenti chiesti dal bando.
 *
 * Documenti di una pratica = quelli del bando, meno quelli segnati «Non
 * richiesto per questo cliente», più quelli aggiunti lì. L'eccezione della
 * pratica vince sempre. Le fasi già presentate e le pratiche concluse tengono
 * l'elenco che avevano. Nessuna strada qui dentro cancella righe o file.
 */
class DocumentInheritance
{
    public function __construct(
        private readonly GrantApplicationService $applications,
        private readonly GrantPhaseService $phases,
        private readonly DocumentRequestService $requests,
    ) {}

    /**
     * Quello che il bando chiede adesso, da confrontare dopo il salvataggio.
     *
     * @return array<string, bool> obbligatorio o no, per tipo e fase
     */
    public function snapshot(GrantProgram $program): array
    {
        return $this->requirements($program)->map(fn (GrantDocumentRequirement $r): bool => $r->is_mandatory)->all();
    }

    /**
     * Allinea le pratiche, se chi salva ne ha confermato l'anteprima.
     *
     * Va chiamato dentro la transazione che ha appena cambiato il bando.
     *
     * @param  array<string, bool>  $before
     *
     * @throws DocumentChangesNeedConfirmation
     */
    public function propagate(GrantProgram $program, array $before, User $actor, ?DocumentChangeApproval $approval): DocumentChangePlan
    {
        $plan = $this->plan($program, $before);

        if ($plan->needsConfirmation() && ($approval === null || ! hash_equals($plan->token, $approval->token))) {
            throw new DocumentChangesNeedConfirmation($plan, $approval !== null);
        }

        $batch = (string) Str::uuid();

        foreach ($plan->steps as $step) {
            $this->apply($step, $batch, $actor);
        }

        if ($plan->involved() > 0 && $approval !== null && $approval->notice !== ClientNotice::None) {
            // Solo a cose fatte: se il salvataggio si annulla non parte niente.
            NotifyDocumentChanges::dispatch($batch, $approval->notice === ClientNotice::PlatformAndEmail)->afterCommit();
        }

        return $plan;
    }

    /**
     * @param  array<string, bool>  $before
     */
    private function plan(GrantProgram $program, array $before): DocumentChangePlan
    {
        $requirements = $this->requirements($program);
        $now = $requirements->map(fn (GrantDocumentRequirement $r): bool => $r->is_mandatory)->all();

        // Le voci toccate da questo salvataggio: solo di queste si spiega chi resta fuori.
        $touched = array_keys(array_filter(
            $now + $before,
            fn (string $key): bool => ($before[$key] ?? null) !== ($now[$key] ?? null),
            ARRAY_FILTER_USE_KEY
        ));

        $listed = [];
        $steps = [];

        $all = GrantApplication::query()
            ->where('grant_program_id', $program->id)
            ->with(['client:id,company_name', 'documents.requirement', 'documents.documentType'])
            ->orderBy('id')
            // Una pratica non deve cambiare stato mentre si decide se tocca a lei.
            ->lockForUpdate()
            ->get();

        foreach ($all as $application) {
            $application->setRelation('program', $program);
            [$changes, $skipped, $own] = $this->planFor($application, $program, $requirements, $touched);
            array_push($steps, ...$own);

            if ($changes !== [] || $skipped !== []) {
                $listed[] = [
                    'id' => $application->id,
                    'code' => $application->code ?? 'Pratica #'.$application->id,
                    'client' => $application->client?->company_name,
                    'changes' => $changes,
                    'skipped' => array_values(array_unique($skipped)),
                ];
            }
        }

        return new DocumentChangePlan($program->id, $listed, $steps);
    }

    /**
     * @param  Collection<string, GrantDocumentRequirement>  $requirements
     * @param  array<int, string>  $touched
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, array{application: GrantApplication, action: string|null, row: GrantApplicationDocument|null, requirement: GrantDocumentRequirement|null, number: int}>}
     */
    private function planFor(GrantApplication $application, GrantProgram $program, Collection $requirements, array $touched): array
    {
        if (! $application->status->isOpen()) {
            $reason = $this->phases->frozenReason($application, $application->status->documentPhase() ?? GrantPhase::Application);

            return [[], $touched === [] ? [] : [Str::ucfirst((string) $reason)], []];
        }

        $rows = $application->documents->toBase();
        $open = $this->phases->open($application);
        $investment = $this->applications->plannedInvestment($application);
        $changes = [];
        $skipped = [];
        $steps = [];
        $matched = [];

        foreach ($requirements as $key => $requirement) {
            $phase = $requirement->phase->current();
            $name = '«'.($requirement->documentType->name ?? 'Documento').'»';
            $isTouched = in_array($key, $touched, true);
            $numbers = $open->filter(fn (array $p): bool => $p['phase'] === $phase)->pluck('number');

            if ($numbers->isEmpty() && $isTouched) {
                $skipped[] = "{$name}: la fase «{$phase->label()}» non è ancora aperta, arriverà quando si apre.";
            }

            // Anche una riga di una fase chiusa è del bando: non va scambiata per tolta.
            foreach ($rows as $row) {
                if ($row->grant_document_requirement_id === $requirement->id || $this->key($row) === $key) {
                    $matched[] = $row->id;
                }
            }

            foreach ($numbers as $number) {
                $where = $this->where($name, $phase, $number);
                $row = $this->applications->rowFor($rows, $requirement, $number);
                $frozen = $this->phases->frozenReason($application, $phase, $number);
                $step = ['application' => $application, 'action' => null, 'row' => $row, 'requirement' => $requirement, 'number' => $number];

                if ($frozen !== null) {
                    if ($isTouched) {
                        $skipped[] = "{$where}: {$frozen}";
                    }
                } elseif ($row === null || $row->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM) {
                    if ($this->applications->isBelowThreshold($requirement, $investment)) {
                        if ($isTouched) {
                            $skipped[] = "{$where}: l'investimento previsto è sotto la soglia indicata.";
                        }

                        continue;
                    }

                    $changes[] = "{$where}: si aggiunge.";
                    $steps[] = ['action' => GrantDocumentChange::ADDED] + $step;
                } elseif ($row->origin === GrantApplicationDocument::ORIGIN_APPLICATION) {
                    if ($isTouched) {
                        $skipped[] = "{$where}: c'è già, aggiunto su questa pratica.";
                    }
                } elseif ($row->not_required_at !== null) {
                    if ($isTouched) {
                        $skipped[] = "{$where}: qui è segnato «Non richiesto per questo cliente».";
                    }

                    // Resta non richiesto, ma se si riattiva deve valere il bando di oggi.
                    $steps[] = $step;
                } elseif ($row->is_mandatory !== $requirement->is_mandatory) {
                    $changes[] = $where.($requirement->is_mandatory ? ': diventa obbligatorio.' : ': diventa facoltativo.');
                    $steps[] = ['action' => $requirement->is_mandatory ? GrantDocumentChange::MANDATORY : GrantDocumentChange::OPTIONAL] + $step;
                } elseif ($row->grant_document_requirement_id !== $requirement->id || $row->sort_order !== $requirement->sort_order) {
                    $steps[] = $step;
                }
            }
        }

        foreach ($rows as $row) {
            if (! $this->isGone($row, $program) || in_array($row->id, $matched, true)) {
                continue;
            }

            $where = $this->where('«'.$row->displayTitle().'»', $row->phase->current(), $row->phase_number);
            $frozen = $this->phases->frozenReason($application, $row->phase, $row->phase_number);

            if ($frozen !== null) {
                if (in_array($this->key($row), $touched, true)) {
                    $skipped[] = "{$where}: {$frozen}";
                }

                continue;
            }

            $changes[] = "{$where}: non serve più.".($row->hasFile() ? ' Il file già caricato resta in archivio e collegato.' : '');
            $steps[] = ['application' => $application, 'action' => GrantDocumentChange::REMOVED, 'row' => $row, 'requirement' => null, 'number' => $row->phase_number];
        }

        return [$changes, $skipped, $steps];
    }

    /**
     * Una riga ereditata da questo bando, ancora richiesta.
     *
     * Dopo un cambio di bando le righe con un file possono puntare ancora al
     * bando di prima: quelle non le tocca il bando di adesso.
     */
    private function isGone(GrantApplicationDocument $row, GrantProgram $program): bool
    {
        return $row->origin === GrantApplicationDocument::ORIGIN_PROGRAM
            && $row->not_required_at === null
            && $row->document_type_id !== null
            && ($row->requirement === null || $row->requirement->grant_program_id === $program->id);
    }

    /**
     * @param  array{application: GrantApplication, action: string|null, row: GrantApplicationDocument|null, requirement: GrantDocumentRequirement|null, number: int}  $step
     */
    private function apply(array $step, string $batch, User $actor): void
    {
        ['application' => $application, 'action' => $action, 'row' => $row, 'requirement' => $requirement] = $step;

        if ($action === GrantDocumentChange::REMOVED) {
            $row?->update([
                'not_required_at' => Carbon::now(),
                'not_required_cause' => GrantApplicationDocument::CAUSE_PROGRAM,
                'not_required_by' => $actor->id,
            ]);
        } elseif ($requirement !== null && $action === GrantDocumentChange::ADDED) {
            $row = $this->applications->inherit($application, $requirement, $step['number'], $actor, $row);
        } elseif ($requirement !== null) {
            $row?->update([
                'grant_document_requirement_id' => $requirement->id,
                'client_instructions' => null,
                'is_mandatory' => $requirement->is_mandatory,
                'sort_order' => $requirement->sort_order,
            ]);
        }

        if ($action === null || $row === null) {
            return;
        }

        $this->record($row, GrantDocumentChange::SCOPE_PROGRAM, $action, $actor, batch: $batch);

        if ($action === GrantDocumentChange::REMOVED) {
            $this->requests->waiveForApplication($row, $actor, 'Il bando non chiede più questo documento.');
        }
    }

    public function record(
        GrantApplicationDocument $row,
        string $scope,
        string $action,
        User $actor,
        ?string $reason = null,
        ?string $batch = null,
    ): void {
        GrantDocumentChange::query()->create([
            'batch' => $batch ?? (string) Str::uuid(),
            'grant_application_id' => $row->grant_application_id,
            'grant_application_document_id' => $row->id,
            'scope' => $scope,
            'action' => $action,
            'title' => $row->displayTitle(),
            'phase' => $row->phase->current(),
            'phase_number' => $row->phase_number,
            'reason' => $reason,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * Una riga per tipo e fase: se c'è ancora la vecchia «Valutazione» vale «Domanda».
     *
     * @return Collection<string, GrantDocumentRequirement>
     */
    private function requirements(GrantProgram $program): Collection
    {
        return $program->documentRequirements()->where('is_active', true)->with('documentType')->get()->toBase()
            ->sortBy(fn (GrantDocumentRequirement $r): int => $r->phase === $r->phase->current() ? 1 : 0)
            ->keyBy(fn (GrantDocumentRequirement $r): string => $this->key($r))
            ->sortBy(fn (GrantDocumentRequirement $r): int => $r->phase->order() * 10000 + $r->sort_order);
    }

    private function key(GrantDocumentRequirement|GrantApplicationDocument $row): string
    {
        return $row->document_type_id.'|'.$row->phase->current()->value;
    }

    private function where(string $name, GrantPhase $phase, int $number): string
    {
        return "{$name} ({$phase->label($number)})";
    }
}
