<?php

namespace App\Http\Controllers;

use App\Enums\GrantPhase;
use App\Models\DocumentIntake;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Services\Documents\Import\PracticeImportProgress;
use App\Services\Documents\ImportBatchService;
use App\Services\Documents\Intake\DocumentIntakeService;
use App\Services\Documents\Intake\DriveFolderLister;
use App\Services\Documents\PracticeDocuments;
use App\Services\Grants\ApplicationReadingService;
use App\Services\Grants\ArchivedInvoiceService;
use App\Services\Grants\PracticeFactsService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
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
            ->get();
        // Cominciata: ha già portato dentro qualcosa, anche se ancora da confermare.
        $ids = $pratiche->pluck('id');
        $started = ImportBatch::query()->whereIn('grant_application_id', $ids)->pluck('grant_application_id')
            ->merge(DocumentIntake::query()->whereIn('grant_application_id', $ids)->has('files')->pluck('grant_application_id'))
            ->flip();

        $pratiche = $pratiche
            ->map(function (GrantApplication $p) use ($started): array {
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
                    'status_label' => $p->status->label(),
                    'missing' => $this->missing($p),
                    'started' => $started->has($p->id),
                    'can_update' => Gate::allows('update', $p),
                ];
            })
            ->values()
            ->all();

        return Inertia::render('Grants/Imports/Index', [
            'applications' => $pratiche,
            'can_create' => Gate::allows('create', GrantApplication::class),
        ]);
    }

    /**
     * I dati senza i quali scadenze e rendiconto non si calcolano.
     *
     * @return list<string>
     */
    private function missing(GrantApplication $application): array
    {
        $needed = $application->status->isOpen() && $application->status->documentPhase() !== GrantPhase::Application
            ? ['submitted_at' => 'data di presentazione'] : [];

        if ($application->status->isGranted()) {
            $needed += ['granted_at' => 'data di concessione', 'granted_aid_amount' => 'agevolazione concessa', 'cup' => 'CUP'];
        }

        return array_values(array_filter($needed, fn (string $label, string $field): bool => blank($application->{$field}), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Legge con l'AI una domanda o una concessione: conserva delle proposte,
     * la pratica non cambia.
     */
    public function readFacts(Request $request, GrantApplication $grantApplication, PracticeFactsService $facts): JsonResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate(['document_id' => ['required', 'integer'], 'consent' => ['accepted']], [
            'consent.accepted' => 'Conferma di sapere che il documento viene letto da un modello AI.',
        ]);

        try {
            return response()->json(['found' => $facts->read($grantApplication, (int) $data['document_id'])]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /** Riporta sulla pratica i dati scelti fra quelli letti. */
    public function applyFacts(Request $request, GrantApplication $grantApplication, PracticeFactsService $facts): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate(['choices' => ['required', 'array'], 'choices.*' => ['integer']], [
            'choices.required' => 'Scegli almeno un dato da riportare.',
        ]);
        $count = $facts->apply($grantApplication, array_map(intval(...), $data['choices']), $request->user());

        return back()->with('success', $count === 1 ? 'Un dato riportato sulla pratica.' : "{$count} dati riportati sulla pratica.");
    }

    /** Una fattura dell'archivio diventa una spesa da controllare. */
    public function registerInvoice(
        Request $request,
        GrantApplication $grantApplication,
        int $document,
        ArchivedInvoiceService $invoices,
    ): JsonResponse {
        Gate::authorize('update', $grantApplication);

        try {
            return response()->json($invoices->register($grantApplication, $document, $request->boolean('consent'), $request->user()));
        } catch (RuntimeException|LockTimeoutException $exception) {
            return response()->json(['message' => $exception instanceof LockTimeoutException
                ? 'Qualcuno la sta già registrando: ricarica la pagina fra poco.'
                : $exception->getMessage()], 422);
        }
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
        PracticeDocuments $documents,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $request->validate(['consent' => ['accepted']], [
            'consent.accepted' => 'Conferma di sapere che la domanda viene letta da un modello AI.',
        ]);

        // Quella di questa pratica: con due bandi, «l'ultima caricata» può essere dell'altro.
        $domanda = $documents->pick($grantApplication, 'domanda_presentata');

        if ($domanda === null) {
            return back()->with('error', 'Non trovo la domanda presentata di questa pratica: caricala da qui sotto, dalla cartella della pratica.');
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

    /**
     * I file di una cartella del Drive, da confermare uno per uno o insieme:
     * in archivio non entra niente finché una persona non conferma.
     */
    public function fromDrive(Request $request, GrantApplication $grantApplication, DocumentIntakeService $intakes): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $dati = $request->validate([
            'folder' => ['required', 'string', 'max:500'],
        ], [
            'folder.required' => 'Incolla il link della cartella del Drive, o il suo id.',
        ]);

        $id = DriveFolderLister::folderId($dati['folder']);

        if ($id === null) {
            return back()->with('error', 'Non riconosco l\'id della cartella: incolla il link «Condividi» della cartella del Drive.');
        }

        try {
            $lotto = $intakes->openDrive($request->user(), $id, application: $grantApplication);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('document-intakes.show', $lotto);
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
}
