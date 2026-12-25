<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantApplicationPhase;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Quali fasi ha un bando e quali sono aperte su una pratica.
 *
 * La pratica nasce con la sola «Domanda» aperta. La concessione apre la fase
 * successiva; i SAL dopo il primo e la rendicontazione finale li apre un
 * operatore. L'apertura riguarda sempre una pratica sola.
 */
class GrantPhaseService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Le fasi del bando, con lo stato della configurazione.
     *
     * @return array<int, array{key: string, label: string, configured: bool, without_documents: bool}>
     */
    public function forProgram(GrantProgram $program): array
    {
        return array_map(fn (GrantPhase $phase): array => [
            'key' => $phase->value,
            'label' => $phase->label(),
            'configured' => $program->isPhaseConfigured($phase),
            'without_documents' => in_array($phase->value, $program->phases_without_documents ?? [], true),
        ], $program->documentPhases());
    }

    /**
     * Le fasi aperte, in ordine.
     *
     * Una pratica nata prima delle fasi non ha righe: finché non si converte
     * vale quello che il cliente vedeva, cioè tutto se l'ente ha già concesso.
     *
     * @return Collection<int, array{phase: GrantPhase, number: int, opened_at: Carbon|null, opened_by: string|null}>
     */
    public function open(GrantApplication $application): Collection
    {
        $rows = $application->phases()->with('openedBy:id,name')->get();

        $open = $rows->isNotEmpty()
            ? $rows->toBase()->map(fn (GrantApplicationPhase $row): array => [
                'phase' => $row->phase,
                'number' => $row->number,
                'opened_at' => $row->opened_at,
                'opened_by' => $row->openedBy?->name,
            ])
            : $this->beforePhases($application)->map(fn (array $p): array => $p + ['opened_at' => null, 'opened_by' => null]);

        return $open->sortBy(fn (array $p): int => $p['phase']->order() * 1000 + $p['number'])->values();
    }

    public function isOpen(GrantApplication $application, GrantPhase $phase, int $number = 1): bool
    {
        return $this->open($application)->contains(
            fn (array $p): bool => $p['phase'] === $phase->current() && $p['number'] === $number
        );
    }

    /**
     * Perché l'elenco di questa fase non segue più il bando, o null se lo segue.
     *
     * Vale lo stato della pratica: la domanda è presentata da «Presentata» in
     * poi, l'ennesimo SAL quando si esce per l'ennesima volta da «SAL in corso»,
     * la rendicontazione finale con l'erogazione.
     */
    public function frozenReason(GrantApplication $application, GrantPhase $phase, int $number = 1): ?string
    {
        if (! $application->status->isOpen()) {
            return "la pratica è «{$application->status->label()}» e tiene i documenti che aveva.";
        }

        return match ($phase->current()) {
            GrantPhase::Application => $application->status->documentPhase() === GrantPhase::Application
                ? null
                : 'la domanda è già presentata.',
            GrantPhase::InterimReport => $application->statusHistory()
                ->where('from_status', GrantApplicationStatus::SalInCorso->value)->count() >= $number
                    ? "il SAL {$number} è già presentato."
                    : null,
            default => null,
        };
    }

    /**
     * Le fasi che erano di fatto aperte su una pratica nata prima delle fasi.
     *
     * @return Collection<int, array{phase: GrantPhase, number: int}>
     */
    public function beforePhases(GrantApplication $application): Collection
    {
        $phases = collect([['phase' => GrantPhase::Application, 'number' => 1]]);

        if (! $application->status->isGranted()) {
            return $phases;
        }

        $application->documents()->get()
            ->map(fn (GrantApplicationDocument $d): GrantPhase => $d->phase->current())
            ->unique()
            ->reject(fn (GrantPhase $p): bool => $p === GrantPhase::Application)
            ->each(fn (GrantPhase $p) => $phases->push(['phase' => $p, 'number' => 1]));

        $next = $application->program?->phaseAfterGrant() ?? GrantPhase::FinalReport;

        if ($phases->count() === 1) {
            $phases->push(['phase' => $next, 'number' => 1]);
        }

        return $phases;
    }

    /**
     * Scrive le fasi già aperte su una pratica che non le ha ancora.
     */
    public function materialize(GrantApplication $application): void
    {
        if ($application->phases()->exists()) {
            return;
        }

        foreach ($this->beforePhases($application) as $p) {
            $application->phases()->create(['phase' => $p['phase'], 'number' => $p['number']]);
        }
    }

    /**
     * La fase che la concessione apre, su questa pratica soltanto.
     */
    public function openAfterGrant(GrantApplication $application, User $actor): void
    {
        $this->materialize($application);

        if ($application->phases()->where('phase', '!=', GrantPhase::Application->value)->exists()) {
            return;
        }

        $this->create($application, $application->program?->phaseAfterGrant() ?? GrantPhase::FinalReport, 1, $actor);
    }

    /**
     * Il SAL che si sta per preparare: il primo è già aperto dalla concessione.
     */
    public function openForInterimReport(GrantApplication $application, User $actor): void
    {
        if ($application->program?->has_interim_reports !== true) {
            return;
        }

        $this->materialize($application);

        $times = $application->statusHistory()->where('to_status', 'sal_in_corso')->count();
        $number = $this->lastInterimNumber($application);

        if ($number < $times || $number === 0) {
            $this->create($application, GrantPhase::InterimReport, $number + 1, $actor);
        }
    }

    /**
     * Le fasi che un operatore può aprire adesso.
     *
     * @return array<int, array{phase: string, label: string}>
     */
    public function openable(GrantApplication $application): array
    {
        if (! $application->status->isGranted() || $application->status->isTerminal()) {
            return [];
        }

        $openable = [];

        if ($application->program?->has_interim_reports === true) {
            $openable[] = [
                'phase' => GrantPhase::InterimReport->value,
                'label' => GrantPhase::InterimReport->label($this->lastInterimNumber($application) + 1),
            ];
        }

        if (! $this->isOpen($application, GrantPhase::FinalReport)) {
            $openable[] = ['phase' => GrantPhase::FinalReport->value, 'label' => GrantPhase::FinalReport->label()];
        }

        return $openable;
    }

    /**
     * @throws RuntimeException se quella fase non si può aprire adesso
     */
    public function openByOperator(GrantApplication $application, GrantPhase $phase, User $actor): GrantApplicationPhase
    {
        if (! in_array($phase->value, array_column($this->openable($application), 'phase'), true)) {
            throw new RuntimeException('Questa fase non si può aprire adesso: serve la concessione, oppure è già aperta.');
        }

        $this->materialize($application);

        $number = $phase === GrantPhase::InterimReport ? $this->lastInterimNumber($application) + 1 : 1;

        return $this->create($application, $phase, $number, $actor);
    }

    /**
     * L'avanzamento per fase: aperte, poi quelle che il bando prevede ancora.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overview(GrantApplication $application): array
    {
        $program = $application->program;
        $documents = $application->documents()->required()->get()->groupBy(fn (GrantApplicationDocument $d): string => $d->phaseKey());

        $describe = function (GrantPhase $phase, int $number, bool $open, ?Carbon $at, ?string $by) use ($program, $documents): array {
            $key = $phase->key($number);
            $rows = $documents->get($key) ?? collect();
            $mandatory = $rows->where('is_mandatory', true);

            return [
                'key' => $key,
                'phase' => $phase->value,
                'label' => $phase->label($number),
                'client_description' => $phase->clientDescription(),
                'open' => $open,
                'opened_at' => $at?->toDateString(),
                'opened_by' => $by,
                'configured' => $program === null || $program->isPhaseConfigured($phase) || $rows->isNotEmpty(),
                'without_documents' => $rows->isEmpty() && $program !== null && $program->isPhaseConfigured($phase),
                'total' => $rows->count(),
                'mandatory' => $mandatory->count(),
                'mandatory_satisfied' => $mandatory->filter(fn (GrantApplicationDocument $d): bool => $d->isSatisfied())->count(),
            ];
        };

        $overview = $this->open($application)
            ->map(fn (array $p): array => $describe($p['phase'], $p['number'], true, $p['opened_at'], $p['opened_by']))
            ->all();

        // Previste dal bando, o con documenti già presenti: allo studio si mostrano, chiuse.
        $keys = array_column($overview, 'key');
        $future = collect($program?->documentPhases() ?? [])->map(fn (GrantPhase $p): string => $p->key())
            ->merge($documents->keys())->unique()->diff($keys);

        foreach ($future as $key) {
            [$value, $number] = array_pad(explode(':', $key), 2, 1);
            $overview[] = $describe(GrantPhase::from($value), (int) $number, false, null, null);
        }

        return $overview;
    }

    private function lastInterimNumber(GrantApplication $application): int
    {
        return (int) $this->open($application)
            ->filter(fn (array $p): bool => $p['phase'] === GrantPhase::InterimReport)
            ->max('number');
    }

    private function create(GrantApplication $application, GrantPhase $phase, int $number, User $actor): GrantApplicationPhase
    {
        $row = $application->phases()->firstOrCreate(
            ['phase' => $phase->value, 'number' => $number],
            ['opened_by' => $actor->id, 'opened_at' => Carbon::now()]
        );

        if ($row->wasRecentlyCreated) {
            $this->audit->log(
                action: AuditAction::GrantApplicationPhaseOpened,
                subject: $application,
                meta: ['code' => $application->code, 'phase' => $phase->label($number)],
                actor: $actor,
                clientId: $application->client_id,
            );
        }

        return $row;
    }
}
