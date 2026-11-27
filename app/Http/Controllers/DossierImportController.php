<?php

namespace App\Http\Controllers;

use App\Jobs\ImportDriveFolder;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Services\Documents\Import\PracticeImportProgress;
use App\Services\Documents\ImportBatchService;
use App\Services\Grants\ApplicationReadingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Gli import di documenti, dal dossier della pratica.
 *
 * Dal Drive condiviso si avvia da qui; dalla cartella locale resta il comando
 * (`fianca:import-folder`), perché la cartella sta sulla macchina del
 * personale e non sul server. Conferma e annullamento valgono per entrambi.
 */
class DossierImportController extends Controller
{
    public function __construct(
        private readonly ImportBatchService $imports,
        private readonly PracticeImportProgress $progress,
    ) {}

    /**
     * L'avanzamento dell'import, pratica per pratica (§11.4).
     *
     * Solo le pratiche che l'utente vede. I passi si calcolano dai dati: la
     * pagina non ha caselle da spuntare.
     */
    public function overview(Request $request): Response
    {
        Gate::authorize('viewAny', GrantApplication::class);

        $pratiche = GrantApplication::query()
            ->visibleTo($request->user())
            ->with(['client:id,company_name', 'program:id,name'])
            ->orderByRaw('import_completed_at is not null')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(function (GrantApplication $p): array {
                $stato = $this->progress->for($p);

                return [
                    'id' => $p->id,
                    'code' => $p->code,
                    'client_name' => $p->client?->company_name,
                    'program_name' => $p->program?->name,
                    'completed_steps' => $stato['completed_steps'],
                    'steps' => array_map(fn (array $s): array => ['label' => $s['label'], 'done' => $s['done']], $stato['steps']),
                    'pending_batches' => $stato['pending_batches'],
                    'completed_at' => $stato['completed_at'],
                ];
            })
            ->values()
            ->all();

        return Inertia::render('Grants/Imports/Index', ['applications' => $pratiche]);
    }

    public function complete(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        try {
            $confermati = $this->progress->complete($grantApplication, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $confermati > 0
            ? sprintf('Import della pratica chiuso, e %d import confermati insieme: da qui non si annullano più.', $confermati)
            : 'Import della pratica chiuso.');
    }

    /**
     * Legge la domanda con l'AI e ne fa una bozza del piano (§11.1).
     *
     * La conferma di chi lancia è obbligatoria, e il gateway pretende anche il
     * consenso AI dell'impresa: senza uno dei due la lettura non parte.
     */
    public function readApplication(
        Request $request,
        GrantApplication $grantApplication,
        ApplicationReadingService $reader,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $request->validate(['consent' => ['accepted']], [
            'consent.accepted' => 'Conferma di sapere che la domanda viene letta da un modello AI.',
        ]);

        $tipo = DocumentType::query()->where('code', 'domanda_presentata')->value('id');
        $domanda = $tipo === null ? null : ClientDocument::query()
            ->where('client_id', $grantApplication->client_id)
            ->where('document_type_id', $tipo)
            ->latest('id')
            ->first();

        if ($domanda === null) {
            return back()->with('error', "In archivio non c'è la domanda presentata: caricala prima.");
        }

        try {
            $esito = $reader->read($grantApplication, $domanda, $request->user(), true);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $parti = [sprintf('%d voci nella bozza del piano', $esito['items'])];

        if ($esito['skipped'] !== []) {
            $parti[] = sprintf('%d voci da aggiungere a mano (capitolo o importo non leggibili: il motivo è nella bozza)', count($esito['skipped']));
        }

        if ($esito['titles'] > 0) {
            $parti[] = sprintf('%d titoli tecnici suggeriti', $esito['titles']);
        }

        return back()->with('success', 'Domanda letta: '.implode(', ', $parti).'. La bozza non vale finché non la confermi dalla pagina del piano.');
    }

    public function fromDrive(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $dati = $request->validate([
            'folder' => ['required', 'string', 'max:500'],
        ], [
            'folder.required' => 'Incolla il link della cartella del Drive, o il suo id.',
        ]);

        $id = $this->idCartella($dati['folder']);

        if ($id === null) {
            return back()->with('error', 'Non riconosco l\'id della cartella: incolla il link «Condividi» della cartella del Drive.');
        }

        ImportDriveFolder::dispatch($grantApplication->id, $id, (int) $request->user()->id);

        return back()->with(
            'success',
            'Import avviato: lo trovi qui sotto appena parte. Al termine controlla il resoconto, poi conferma o annulla.'
        );
    }

    public function confirm(Request $request, GrantApplication $grantApplication, ImportBatch $importBatch): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $importBatch->grant_application_id === (int) $grantApplication->id, 404);

        try {
            $this->imports->confirm($importBatch, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Import confermato.');
    }

    public function cancel(Request $request, GrantApplication $grantApplication, ImportBatch $importBatch): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $importBatch->grant_application_id === (int) $grantApplication->id, 404);

        $dati = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        try {
            $eliminati = $this->imports->cancel($importBatch, $request->user(), $dati['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', sprintf('Import annullato: %d documenti tolti dall\'archivio (recuperabili dal cestino).', $eliminati));
    }

    /**
     * L'id della cartella, da un link del Drive o dall'id stesso.
     */
    private function idCartella(string $valore): ?string
    {
        $valore = trim($valore);

        if (preg_match('~/folders/([A-Za-z0-9_-]{10,})~', $valore, $m) === 1) {
            return $m[1];
        }

        if (preg_match('~[?&]id=([A-Za-z0-9_-]{10,})~', $valore, $m) === 1) {
            return $m[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{10,}$~', $valore) === 1 ? $valore : null;
    }
}
