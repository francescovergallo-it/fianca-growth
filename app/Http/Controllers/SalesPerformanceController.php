<?php

namespace App\Http\Controllers;

use App\Models\BillableItem;
use App\Models\SalesTarget;
use App\Models\User;
use App\Services\Mandates\CollectionService;
use App\Services\Sales\AttributionService;
use App\Services\Sales\SalesPerformanceService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Performance commerciali e obiettivi.
 *
 * Riservato a chi vede l'intero portafoglio. Non è prudenza: è una pagina che
 * confronta le persone fra loro, e mostrarla a tutti cambia il significato
 * dello strumento — da «dove siamo rispetto agli obiettivi» a «chi vende meno
 * di chi».
 *
 * Il conto economico sta accanto alle performance perché le due cose si
 * leggono insieme: un fatturato in crescita con gli incassi fermi è un
 * problema che non si vede guardando un numero alla volta.
 */
class SalesPerformanceController extends Controller
{
    public function __construct(
        private readonly SalesPerformanceService $performance,
        private readonly AttributionService $attribution,
        private readonly CollectionService $collections,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeSupervision($request);

        $anno = (int) $request->query('anno', (string) Carbon::today()->year);

        if ($anno < 2000 || $anno > 2100) {
            $anno = (int) Carbon::today()->year;
        }

        return Inertia::render('Sales/Performance', [
            'board' => $this->performance->overview($anno),

            /*
             * Il quadro degli incassi, accanto alle performance.
             *
             * Sono i numeri che già esistono (maturato, incassato, atteso,
             * scaduto, mai pianificato): ripeterli qui non duplica niente,
             * perché arrivano dallo stesso servizio. Separarli avrebbe
             * costretto a tenere due pagine aperte per rispondere a una
             * domanda sola.
             */
            'accounting' => $this->collections->accounting(),

            'year' => $anno,
            'years' => $this->availableYears(),
            'attributable' => $this->attribution->attributable(),
            'measures' => SalesTarget::MEASURE_LABELS,
        ]);
    }

    /**
     * Fissa o aggiorna un obiettivo.
     */
    public function storeTarget(Request $request): RedirectResponse
    {
        $this->authorizeSupervision($request);

        // Gli obiettivi si scrivono all'italiana, come gli altri importi.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), [
            'amount',
            'q1_amount',
            'q2_amount',
            'q3_amount',
            'q4_amount',
        ]));

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'measure' => ['required', Rule::in(array_keys(SalesTarget::MEASURE_LABELS))],
            'amount' => ['required', 'numeric', 'min:1'],

            // Le tappe sono facoltative: senza, la pagina non dice «dove
            // dovrei essere oggi» invece di inventarlo.
            'q1_amount' => ['nullable', 'numeric', 'min:0'],
            'q2_amount' => ['nullable', 'numeric', 'min:0'],
            'q3_amount' => ['nullable', 'numeric', 'min:0'],
            'q4_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['amount' => 'obiettivo']);

        $persona = filled($validated['user_id'] ?? null)
            ? User::query()->find($validated['user_id'])
            : null;

        try {
            $this->performance->setTarget($validated, $request->user(), $persona);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $persona === null
            ? 'Obiettivo dello studio aggiornato.'
            : sprintf('Obiettivo di %s aggiornato.', $persona->name));
    }

    /**
     * Corregge l'attribuzione di una voce già emessa.
     */
    public function attribute(Request $request, BillableItem $billableItem): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $validated = $request->validate([
            'sold_by' => ['nullable', 'integer', 'exists:users,id'],
            'credited_to' => ['nullable', 'integer', 'exists:users,id'],
        ], [], ['sold_by' => 'chi ha venduto', 'credited_to' => 'a chi conta']);

        $venditore = filled($validated['sold_by'] ?? null)
            ? User::query()->find($validated['sold_by'])
            : null;

        $produttivita = filled($validated['credited_to'] ?? null)
            ? User::query()->find($validated['credited_to'])
            : null;

        try {
            $this->attribution->reassign($billableItem, $venditore, $produttivita, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Attribuzione aggiornata. Vale per questa voce: '
            .'le altre dello stesso mandato non si toccano.');
    }

    /**
     * Gli anni su cui ha senso guardare.
     *
     * Si ricavano dai dati e non da un intervallo fisso: un elenco che
     * comincia dal 2020 su un archivio che parte dal 2026 fa cercare dati che
     * non ci sono.
     *
     * @return array<int, int>
     */
    private function availableYears(): array
    {
        /*
         * Dal primo all'ultimo anno in cui c'e' qualcosa, senza SQL specifico
         * di un database.
         *
         * `YEAR()` esiste in MySQL e non in SQLite: scritto cosi' il codice
         * funzionava in produzione e si rompeva nei test - ed e' la stessa
         * divergenza che altrove ha morso nel verso opposto. Due query sugli
         * estremi rispondono alla stessa domanda e funzionano su entrambi.
         */
        $primo = BillableItem::query()->min('created_at');
        $ultimo = BillableItem::query()->max('created_at');

        $corrente = (int) Carbon::today()->year;

        $da = $primo === null ? $corrente : (int) Carbon::parse($primo)->year;
        $a = $ultimo === null ? $corrente : (int) Carbon::parse($ultimo)->year;

        $a = max($a, $corrente);

        $anni = range($da, $a);

        // `rsort` rinumera da sé: arriva al frontend come elenco.
        rsort($anni);

        return $anni;
    }

    private function authorizeSupervision(Request $request): void
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->role?->seesFullPortfolio() ?? false), 403);
    }
}
