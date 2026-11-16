<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTimeEntryRequest;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Services\Projects\TimeEntryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Ore lavorate su una commessa.
 *
 * La tabella `time_entries` esisteva da sempre e veniva solo letta, per il
 * totale ore in dashboard: non c'era modo di registrarle. Questo controller
 * chiude il giro, e serve a rendere confrontabile `action_plans.planned_days`
 * con il consuntivo — senza ore registrate, «quante giornate avevamo
 * pianificato e quante ne abbiamo consumate» risponderebbe sempre zero, che è
 * peggio di non rispondere.
 *
 * Controller sottile: il controllo che l'azione appartenga alla commessa sta
 * in `TimeEntryService`, unico punto di scrittura.
 */
class TimeEntryController extends Controller
{
    public function __construct(private readonly TimeEntryService $entries) {}

    public function store(StoreTimeEntryRequest $request, Project $project): RedirectResponse
    {
        try {
            $this->entries->create($project, $request->validated(), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Ore registrate.');
    }

    public function update(StoreTimeEntryRequest $request, Project $project, TimeEntry $timeEntry): RedirectResponse
    {
        // `scopeBindings()` garantisce che la registrazione appartenga alla
        // commessa dell'URL; il controllo qui è la seconda barriera.
        abort_unless($timeEntry->project_id === $project->id, 404);

        try {
            $this->entries->update($timeEntry, $request->validated(), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Registrazione aggiornata.');
    }

    public function destroy(Request $request, Project $project, TimeEntry $timeEntry): RedirectResponse
    {
        Gate::authorize('update', $project);

        abort_unless($timeEntry->project_id === $project->id, 404);

        $this->entries->delete($timeEntry, $request->user());

        return back()->with('success', 'Registrazione eliminata.');
    }
}
