<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\InvestmentPlanItem;
use App\Models\User;
use App\Services\ClientArea\ClientClassificationService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\FatturaPaExpenseImporter;
use App\Services\Grants\InvoiceImporter;
use Illuminate\Http\JsonResponse;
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
        private readonly InvoiceImporter $invoices,
        private readonly ClientClassificationService $classification,
    ) {}

    /**
     * La risposta dell'impresa: a quale voce del piano corrisponde una riga.
     */
    public function answerLine(Request $request, int $application, int $line): RedirectResponse
    {
        $user = $request->user();

        $model = GrantApplication::query()
            ->where('client_id', $user->client_id)
            ->whereKey($application)
            ->firstOrFail();

        // Solo righe delle fatture di questa pratica: una riga altrui non esiste.
        $riga = ExpenseLine::query()
            ->whereKey($line)
            ->whereHas('expense', fn ($q) => $q->where('grant_application_id', $model->id))
            ->firstOrFail();

        $dati = $request->validate([
            'investment_plan_item_id' => ['required', 'integer'],
        ], [
            'investment_plan_item_id.required' => 'Scegliete la voce del piano a cui corrisponde.',
        ]);

        $voce = InvestmentPlanItem::query()->with('version')->find($dati['investment_plan_item_id']);

        if ($voce === null) {
            return back()->with('error', 'Voce del piano non trovata.');
        }

        try {
            $this->classification->answer($riga, $voce, $user);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Grazie: lo studio controlla e conferma.');
    }

    /**
     * La ricerca nella tassonomia, per chi carica.
     *
     * Solo nome e categoria: le note di ammissibilità e lo stato di
     * validazione sono lavoro dello studio, e mostrarli all'impresa la farebbe
     * decidere da sé che cosa è ammissibile.
     */
    public function searchTaxonomy(Request $request, ExpenseTaxonomyService $taxonomy): JsonResponse
    {
        abort_unless($this->classification->enabled(), 404);

        $testo = (string) $request->query('q', '');

        return response()->json(array_map(fn (array $r): array => [
            'id' => $r['subcategory_id'],
            'name' => $r['name'],
            'category' => $r['category'],
        ], $taxonomy->search($testo, 10)));
    }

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
            // Solo fatture: PDF o elettronica (XML/P7M). Senza allowlist un
            // .exe/.hta/.html rifiutato dal lettore veniva comunque salvato,
            // scaricato dallo staff e messo nello ZIP per l'ente col nome del
            // cliente. La verifica tipo+antivirus condivisa non passa di qui.
            'files.*' => ['required', 'file', 'max:'.$maxKb, function (string $attr, mixed $value, callable $fail): void {
                $ext = strtolower((string) $value->getClientOriginalExtension());
                if (! in_array($ext, ['pdf', 'xml', 'p7m', 'p7s'], true)) {
                    $fail('Si caricano solo fatture in PDF o fatture elettroniche (XML, P7M).');
                }
            }],
            'note' => ['nullable', 'string', 'max:1000'],

            // La classificazione dell'impresa (§5.3): facoltativa, e solo a interruttore acceso.
            'investment_plan_item_id' => ['nullable', 'integer'],
            'expense_taxonomy_subcategory_id' => ['nullable', 'integer'],
        ], [
            'files.max' => 'Si possono caricare al massimo 20 fatture per volta.',
        ]);

        $classifica = $this->classification->enabled();

        $voce = $classifica && filled($validated['investment_plan_item_id'] ?? null)
            ? InvestmentPlanItem::query()->with('version')->find($validated['investment_plan_item_id'])
            : null;

        // Una voce di un'altra pratica non si accetta: «non esiste».
        if ($voce !== null && (int) $voce->version?->grant_application_id !== (int) $model->id) {
            $voce = null;
        }

        $sotto = $classifica && filled($validated['expense_taxonomy_subcategory_id'] ?? null)
            ? ExpenseTaxonomySubcategory::query()->where('is_active', true)->find($validated['expense_taxonomy_subcategory_id'])
            : null;

        $imported = 0;
        $manual = 0;
        $errors = [];

        foreach ($request->file('files') as $file) {
            try {
                /*
                 * A interruttore acceso anche i PDF si leggono, con la lettura
                 * AI già in uso — che rifiuta senza il consenso AI
                 * dell'impresa, e allora il file resta allo studio come prima.
                 * Spento, solo le fatture elettroniche si leggono da sé.
                 */
                $esito = $classifica
                    ? $this->invoices->import($model, $file, $user)
                    : $this->importer->import($model, $file, $user);

                if ($classifica) {
                    $this->classification->afterUpload($esito['expense'], $voce, $sotto, $user);
                }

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
                'has_payment_awaiting_verification' => $expense->awaitingVerificationPaid() > 0.009,
                'original_filename' => $expense->original_filename,
            ])
            ->values()
            ->all();
    }
}
