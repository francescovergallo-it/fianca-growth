<?php

namespace App\Http\Controllers;

use App\Jobs\ReadBankStatement;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BillableItem;
use App\Rules\FourDigitYear;
use App\Services\Sales\StatementReconciliationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Estratti conto e riconciliazione degli incassi.
 *
 * Riservato a chi vede l'intero portafoglio, come gli incassi: qui si decide
 * che un cliente ha pagato, ed è la stessa decisione della pagina contabilità
 * — presa da un documento invece che a mano.
 *
 * Il file resta in archivio privato: una riga contestata si verifica sul
 * documento, non sulla trascrizione.
 */
class BankStatementController extends Controller
{
    public function __construct(private readonly StatementReconciliationService $reconciliation) {}

    public function index(Request $request): Response
    {
        $this->authorizeSupervision($request);

        return Inertia::render('Sales/Statements', [
            'statements' => BankStatement::query()
                ->with('uploader:id,name')
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(fn (BankStatement $statement): array => [
                    'id' => $statement->id,
                    'filename' => $statement->original_filename,
                    'period' => $statement->periodLabel(),
                    'status' => $statement->status,
                    'status_label' => $statement->statusLabel(),
                    'lines_count' => $statement->lines_count,
                    'uploaded_by' => $statement->uploader->name ?? null,
                    'created_at' => $statement->created_at?->toDateString(),

                    'to_decide' => $statement->lines()->open()->count(),
                ])
                ->values()
                ->all(),

            'aiEnabled' => (bool) config('fianca.statement_reading.ai_enabled', true),
            'vatRate' => (float) config('fianca.invoicing.vat_rate', 22),
        ]);
    }

    public function show(Request $request, BankStatement $bankStatement): Response
    {
        $this->authorizeSupervision($request);

        return Inertia::render('Sales/Statement', [
            'board' => $this->reconciliation->board($bankStatement),

            /*
             * Le voci su cui si può confermare a mano.
             *
             * Servono per correggere un suggerimento sbagliato: se correggere
             * costasse più che inserire l'incasso da un'altra pagina, si
             * farebbe a mano e la riga resterebbe lì a sembrare da fare.
             */
            'openItems' => BillableItem::query()
                ->whereIn('status', [BillableItem::STATUS_PENDING, BillableItem::STATUS_INVOICED])
                ->with('client:id,company_name')
                ->orderBy('due_at')
                ->limit(200)
                ->get()
                ->map(fn (BillableItem $item): array => [
                    'value' => $item->id,
                    'label' => sprintf(
                        '%s — %s (%s netti)',
                        $item->client->company_name ?? '—',
                        $item->description,
                        number_format((float) $item->amount, 2, ',', '.')
                    ),
                ])
                ->all(),
        ]);
    }

    /**
     * Carica un estratto conto e ne avvia la lettura.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf', 'max:20480'],
            'period_from' => ['nullable', 'date', new FourDigitYear],
            'period_to' => ['nullable', 'date', new FourDigitYear, 'after_or_equal:period_from'],
        ], [], ['file' => 'estratto conto']);

        $file = $request->file('file');

        /*
         * L'hash prima di salvare.
         *
         * È la difesa contro il doppio caricamento, che è l'errore che costa:
         * due serie di righe identiche, due suggerimenti per lo stesso
         * bonifico, e confermati entrambi l'incasso risulta doppio.
         */
        $hash = hash_file('sha256', $file->getRealPath());

        $esistente = BankStatement::query()->where('file_hash', $hash)->first();

        if ($esistente !== null) {
            return redirect()
                ->route('statements.show', $esistente)
                ->with('error', sprintf(
                    'Questo file era già stato caricato il %s: ecco le sue righe.',
                    $esistente->created_at?->format('d/m/Y') ?? ''
                ));
        }

        $path = $file->store('statements', 'local');

        $statement = BankStatement::query()->create([
            'disk' => 'local',
            'path' => $path,
            'original_filename' => $file->getClientOriginalName(),
            'file_hash' => $hash,
            'period_from' => $validated['period_from'] ?? null,
            'period_to' => $validated['period_to'] ?? null,
            'status' => BankStatement::STATUS_PENDING,
            'uploaded_by' => $request->user()->id,
        ]);

        // In coda: la lettura di un PDF costa decine di secondi, e chi carica
        // non deve restare a guardare una pagina che gira.
        dispatch((new ReadBankStatement($statement->id))->conAiDiChiLoChiede());

        return redirect()
            ->route('statements.show', $statement)
            ->with('success', 'Estratto conto caricato: sto leggendo i movimenti.');
    }

    public function confirm(Request $request, BankStatementLine $bankStatementLine): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $validated = $request->validate([
            'billable_item_id' => ['nullable', 'integer', 'exists:billable_items,id'],
        ]);

        $voce = filled($validated['billable_item_id'] ?? null)
            ? BillableItem::query()->find($validated['billable_item_id'])
            : null;

        try {
            $this->reconciliation->confirm($bankStatementLine, $request->user(), $voce);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Incasso registrato.');
    }

    public function ignore(Request $request, BankStatementLine $bankStatementLine): RedirectResponse
    {
        $this->authorizeSupervision($request);

        try {
            $this->reconciliation->ignore($bankStatementLine, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Riga messa da parte.');
    }

    /**
     * Ricalcola i suggerimenti di un estratto conto.
     *
     * Serve perché il quadro cambia: una voce emessa dopo il caricamento
     * renderebbe abbinabile una riga che era rimasta senza corrispondenza, e
     * senza un modo di rifare il giro quella riga resterebbe «senza
     * abbinamento» per sempre.
     */
    public function rematch(Request $request, BankStatement $bankStatement): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $rifatte = 0;

        foreach ($bankStatement->lines()->open()->get() as $riga) {
            $this->reconciliation->refreshSuggestion($riga);
            $rifatte++;
        }

        return back()->with('success', sprintf('%d righe ricontrollate.', $rifatte));
    }

    /**
     * Scarica il file originale.
     */
    public function download(Request $request, BankStatement $bankStatement)
    {
        $this->authorizeSupervision($request);

        abort_unless(Storage::disk($bankStatement->disk)->exists($bankStatement->path), 404);

        return Storage::disk($bankStatement->disk)
            ->download($bankStatement->path, $bankStatement->original_filename);
    }

    private function authorizeSupervision(Request $request): void
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->role?->seesFullPortfolio() ?? false), 403);
    }
}
