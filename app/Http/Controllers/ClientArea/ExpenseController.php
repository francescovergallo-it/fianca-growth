<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\FatturaPaExpenseImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Caricamento delle fatture dall'Area Cliente.
 *
 * Il cliente carica, il sistema legge quello che può leggere, e la spesa resta
 * **sempre da verificare**: la classificazione nel capitolo di spesa e la
 * conferma sono atti dello studio, perché una spesa classificata male non si
 * nota fino alla rendicontazione.
 *
 * Le fatture elettroniche (XML, P7M) si leggono da sole: fornitore, numero,
 * data e importi arrivano dal file. Un PDF invece non si legge senza AI, e
 * l'estrazione richiede il consenso del cliente: in quel caso la spesa si
 * registra con i soli dati che il cliente inserisce, e l'operatore completa.
 */
class ExpenseController extends Controller
{
    public function __construct(
        private readonly FatturaPaExpenseImporter $importer,
        private readonly ExpenseService $expenses,
    ) {}

    public function store(Request $request, int $application): RedirectResponse
    {
        $user = $request->user();
        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        // Filtro nella query: la pratica di un altro cliente non esiste.
        $model = GrantApplication::query()
            ->where('client_id', $user->client_id)
            ->whereKey($application)
            ->firstOrFail();

        $validated = $request->validate([
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['required', 'file', 'max:'.$maxKb],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'files.max' => 'Si possono caricare al massimo 20 fatture per volta.',
        ]);

        $imported = 0;
        $manual = 0;
        $errors = [];

        foreach ($request->file('files') as $file) {
            try {
                $this->importer->import($model, $file, $user);
                $imported++;
            } catch (RuntimeException $exception) {
                /*
                 * Il file non è una fattura elettronica leggibile: molto
                 * probabilmente è un PDF.
                 *
                 * NON si scarta. Si registra una spesa senza importi, con il
                 * file allegato, e l'operatore la completa: dire al cliente
                 * «formato non valido» quando il suo fornitore gli ha mandato
                 * un PDF lo lascerebbe senza niente da fare.
                 */
                try {
                    $this->storeAsPendingExpense($model, $file, $user, $validated['note'] ?? null);
                    $manual++;
                } catch (RuntimeException $inner) {
                    $errors[] = $file->getClientOriginalName().': '.$inner->getMessage();
                }
            }
        }

        $messages = [];

        if ($imported > 0) {
            $messages[] = sprintf(
                '%d fatture elettroniche lette: fornitore, numero e importi sono già a posto.',
                $imported
            );
        }

        if ($manual > 0) {
            $messages[] = sprintf(
                '%d file ricevuti ma non in formato elettronico: li completiamo noi a mano.',
                $manual
            );
        }

        if ($errors !== []) {
            return back()
                ->with('success', implode(' ', $messages))
                ->with('error', 'Alcuni file non sono stati accettati: '.implode(' · ', $errors));
        }

        return back()->with(
            'success',
            implode(' ', $messages).' Le controlliamo noi: non serve fare altro.'
        );
    }

    /**
     * Registra un file non leggibile come spesa da completare.
     *
     * Lo stato resta `caricata`: nessun importo, nessun capitolo, nulla che
     * possa entrare nei totali per sbaglio.
     */
    private function storeAsPendingExpense(
        GrantApplication $application,
        UploadedFile $file,
        User $user,
        ?string $note,
    ): void {
        $disk = (string) config('finanza.documents.disk', 'local');
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/');

        $directory = sprintf(
            '%s/%d/fatture/%d',
            $prefix,
            $application->client_id,
            $application->id
        );

        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: 'bin'));
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'bin';

        $path = $file->storeAs($directory, Str::ulid().'.'.$extension, $disk);

        if ($path === false) {
            throw new RuntimeException('Il file non è stato salvato.');
        }

        $this->expenses->create(
            application: $application,
            data: [
                'disk' => $disk,
                'path' => $path,
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'notes' => $note,
            ],
            actor: $user,
            source: Expense::SOURCE_CLIENT,
        );
    }

    /**
     * Le spese di una pratica, come le vede il cliente.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function payloadFor(GrantApplication $application): array
    {
        return $application->expenses()
            ->with('supplier:id,name')
            ->orderByDesc('invoice_date')
            ->get()
            ->map(fn (Expense $expense): array => [
                'id' => $expense->id,
                'supplier_name' => $expense->supplier->name ?? null,
                'invoice_number' => $expense->invoice_number,
                'invoice_date' => $expense->invoice_date?->toDateString(),
                'taxable_amount' => $expense->taxable_amount,
                'total_amount' => $expense->total_amount,
                // Lo stato in linguaggio semplice. «scartata» diventa «non
                // utilizzabile»: il motivo lo spiega l'operatore, perché
                // `discard_reason` è una nota interna.
                'status_label' => $expense->status->clientLabel(),
                'is_discarded' => $expense->status === ExpenseStatus::Scartata,
                'is_fully_paid' => $expense->isFullyPaid(),
                'original_filename' => $expense->original_filename,
            ])
            ->values()
            ->all();
    }
}
