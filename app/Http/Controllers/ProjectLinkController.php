<?php

namespace App\Http\Controllers;

use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Rules\InOwnCatalogue;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pratiche da collegare a un bando: le commesse senza bando e senza pratica.
 *
 * Una pratica senza bando non può esistere; queste sono le commesse nate prima
 * del catalogo. Nessuna associazione automatica: sceglie una persona.
 */
class ProjectLinkController extends Controller
{
    public function __construct(
        private readonly GrantApplicationService $applications,
        private readonly GrantCatalogueService $catalogue,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('create', GrantApplication::class);

        return Inertia::render('Grants/Applications/ToLink', [
            'projects' => $this->unlinked($request)
                ->with('client:id,company_name')
                ->orderByDesc('created_at')
                ->paginate(50)
                ->through(fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'client_name' => $project->client?->company_name,
                    'status' => $project->status,
                    'start_date' => $project->start_date?->toDateString(),
                    'total_investment_amount' => $project->total_investment_amount,
                ]),
            'programs' => $this->catalogue->selectable(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', GrantApplication::class);

        $data = $request->validate([
            'grant_program_id' => ['required', 'integer', new InOwnCatalogue],
            'project_ids' => ['required', 'array', 'min:1', 'max:50'],
            'project_ids.*' => ['integer', 'distinct'],
        ], [
            'project_ids.required' => 'Scegli almeno una commessa.',
        ], ['grant_program_id' => 'bando']);

        $program = GrantProgram::query()->findOrFail((int) $data['grant_program_id']);
        $projects = $this->unlinked($request)->with('client')->whereIn('id', $data['project_ids'])->get();

        $done = 0;
        $skipped = [];

        foreach ($projects as $project) {
            Gate::authorize('update', $project);

            if ($project->tenant_id !== $program->tenant_id) {
                $skipped[] = "«{$project->name}»: è di un altro studio";

                continue;
            }

            // Due pratiche uguali per la stessa azienda non si creano in blocco:
            // se servono davvero, si fanno dalla pagina «Nuova pratica».
            $existing = GrantApplication::query()
                ->where('client_id', $project->client_id)
                ->where('grant_program_id', $program->id)
                ->first();

            if ($existing !== null) {
                $skipped[] = "«{$project->name}»: l'azienda ha già la pratica ".($existing->code ?: '#'.$existing->id).' su questo bando';

                continue;
            }

            DB::transaction(function () use ($project, $program, $request): void {
                $this->applications->create([
                    'client_id' => $project->client_id,
                    'grant_program_id' => $program->id,
                    'project_id' => $project->id,
                    'code' => $project->name,
                    'cig' => $project->cig_code,
                    'requested_at' => $project->start_date?->toDateString(),
                    'final_reporting_due_date' => $project->final_reporting_due_date?->toDateString(),
                    'planned_investment_amount' => $project->total_investment_amount,
                    'internal_notes' => "Pratica creata collegando la commessa #{$project->id}. Verificare importi, date e stato.",
                ], $request->user());

                $project->update(['grant_reference_id' => $program->id, 'updated_by' => $request->user()->id]);
            });

            $done++;
        }

        return back()
            ->with('success', $done === 0 ? null : ($done === 1 ? '1 commessa collegata: la pratica è stata creata.' : "{$done} commesse collegate: le pratiche sono state create."))
            ->with('error', $skipped === [] ? null : 'Non collegate: '.implode('; ', $skipped).'.');
    }

    /**
     * @return Builder<Project>
     */
    private function unlinked(Request $request): Builder
    {
        return Project::query()
            ->visibleTo($request->user())
            ->whereNull('grant_reference_id')
            ->whereHas('client')
            ->whereNotIn('id', GrantApplication::query()->whereNotNull('project_id')->select('project_id'));
    }
}
