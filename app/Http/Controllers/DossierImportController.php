<?php

namespace App\Http\Controllers;

use App\Jobs\ImportDriveFolder;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Services\Documents\ImportBatchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
    public function __construct(private readonly ImportBatchService $imports) {}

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
