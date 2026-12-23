<?php

namespace App\Http\Controllers;

use App\Enums\ExpenseNature;
use App\Enums\ValidationState;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantExpenseCategory;
use App\Models\GrantExpenseCategoryMapping;
use App\Models\GrantProgram;
use App\Rules\InOwnCatalogue;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\MatchingService;
use App\Services\Grants\TaxonomySheet;
use App\Support\ItalianNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Il censimento delle spese: catalogo comune e ammissibilità per bando.
 *
 * Chi può scriverlo
 * -----------------
 * Lo **scrive l'amministrazione**, lo consulta tutto il personale. È la stessa
 * scelta già fatta per il catalogo dei bandi, e per lo stesso motivo: una
 * sottocategoria classificata male, o un'ammissibilità sbagliata, non si vede
 * subito — si vede in rendicontazione, su tutte le pratiche collegate
 * insieme. Allargare il permesso dopo è una riga; riparare un catalogo
 * corrotto no.
 *
 * [CHIEDERE] Il brief prevede un permesso dedicato «gestione catalogo» per
 * chi non è amministratore. Serve una decisione su chi lo riceve: oggi i ruoli
 * sono admin / supervisor / editor / viewer, e inventare l'assegnazione
 * significherebbe dare a qualcuno la scrittura su un catalogo che regge la
 * rendicontazione di tutte le pratiche.
 */
class ExpenseTaxonomyController extends Controller
{
    public function __construct(
        private readonly ExpenseTaxonomyService $taxonomy,
        private readonly TaxonomySheet $sheet,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $puoGestire = (bool) $request->user()?->canAdminister();

        return Inertia::render('Taxonomy/Index', [
            'tree' => $this->taxonomy->tree(),
            'natures' => ExpenseNature::options(),

            /*
             * I bandi con i loro capitoli: senza, la pagina
             * dell'ammissibilità sarebbe una lista di nomi da indovinare.
             */
            'programs' => GrantProgram::query()
                ->with(['expenseCategories' => fn ($q) => $q->orderBy('sort_order')])
                ->orderBy('name')
                ->get()
                ->map(fn (GrantProgram $programma): array => [
                    'id' => $programma->id,
                    'name' => $programma->name,
                    'categories' => $programma->expenseCategories->map(
                        fn (GrantExpenseCategory $capitolo): array => [
                            'id' => $capitolo->id,
                            'name' => $capitolo->name,
                            'code' => $capitolo->code,
                        ]
                    )->values()->all(),
                ])->values()->all(),

            'mappings' => $this->mappature(),

            'can' => [
                'manage' => $puoGestire,
            ],

            /*
             * Il conteggio di quello che resta da validare, in testa.
             *
             * Un catalogo con metà delle voci «da validare» usato come se
             * fosse completo è il modo in cui una classificazione sbagliata
             * entra in rendicontazione: il numero sta in pagina perché non
             * si possa non vederlo.
             */
            'pending_validation' => [
                'categories' => ExpenseTaxonomyCategory::query()
                    ->where('validation_state', ValidationState::DaValidare->value)->count(),
                'subcategories' => ExpenseTaxonomySubcategory::query()
                    ->where('validation_state', ValidationState::DaValidare->value)->count(),
                'mappings' => GrantExpenseCategoryMapping::query()->whereHas('grantCategory.program')
                    ->where('validation_state', ValidationState::DaValidare->value)->count(),
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mappature(): array
    {
        // `whereHas` applica il filtro per studio: solo i capitoli del proprio catalogo.
        return GrantExpenseCategoryMapping::query()
            ->whereHas('grantCategory.program')
            ->with(['grantCategory.program', 'taxonomyCategory', 'taxonomySubcategory'])
            ->get()
            ->map(fn (GrantExpenseCategoryMapping $m): array => [
                'id' => $m->id,
                'program' => $m->grantCategory?->program?->name,
                'program_id' => $m->grantCategory?->grant_program_id,
                'grant_category' => $m->grantCategory?->label(),
                'taxonomy_category' => $m->taxonomyCategory?->name,
                'taxonomy_subcategory' => $m->taxonomySubcategory?->name,
                'is_specific' => $m->isSpecific(),
                'is_eligible' => $m->is_eligible,
                'note' => $m->eligibility_note,
                'source_reference' => $m->source_reference,
                'validation_state' => $m->validation_state?->value,
            ])
            ->values()
            ->all();
    }

    /**
     * Quanto funziona la classificazione assistita (§5.3).
     *
     * Serve a decidere DOPO la prova se tenere la classificazione da parte
     * dell'impresa: senza numeri, la decisione si prenderebbe sull'impressione
     * dell'ultimo caso andato male.
     */
    public function matchingStatistics(MatchingService $matching): Response
    {
        Gate::authorize('viewAny', GrantProgram::class);

        return Inertia::render('Taxonomy/MatchingStats', [
            'stats' => $matching->statistics(),
            'clientClassificationEnabled' => (bool) config('fianca.classification.client_classification_enabled', false),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        Gate::authorize('create', GrantProgram::class);

        $validati = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [], ['name' => 'nome della categoria']);

        try {
            $this->taxonomy->upsertCategory($validati, $request->user());
        } catch (RuntimeException $errore) {
            return back()->with('error', $errore->getMessage());
        }

        return back()->with('success', 'Categoria registrata.');
    }

    public function storeSubcategory(
        Request $request,
        ExpenseTaxonomyCategory $category,
    ): RedirectResponse {
        Gate::authorize('create', GrantProgram::class);

        // La soglia in euro si scrive all'italiana, come gli altri importi.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['default_tolerance_amount']));

        $validati = $request->validate([
            'code' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'nature' => ['required', Rule::in(array_keys(ExpenseNature::options()))],
            'potential_technical_requirements' => ['nullable', 'string', 'max:1000'],

            /*
             * Le tolleranze sono facoltative, e il vuoto significa qualcosa.
             *
             * Vuoto = nessuna soglia decisa = ogni scostamento è rilevante.
             * Un valore predefinito farebbe passare in silenzio differenze
             * che nessuno ha accettato.
             */
            'default_tolerance_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'default_tolerance_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],

            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'name' => 'nome della sottocategoria',
            'nature' => 'natura',
        ]);

        try {
            $this->taxonomy->upsertSubcategory($category, $validati, $request->user());
        } catch (RuntimeException $errore) {
            return back()->with('error', $errore->getMessage());
        }

        return back()->with('success', 'Sottocategoria registrata.');
    }

    public function destroySubcategory(ExpenseTaxonomySubcategory $subcategory): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $esito = $this->taxonomy->removeSubcategory($subcategory);

        return back()->with(
            'success',
            $esito === 'deactivated'
                ? 'Sottocategoria disattivata: era già in uso, quindi non si elimina. '
                    .'Resta leggibile dove è citata e non si propone più.'
                : 'Sottocategoria eliminata: non era usata da nessuna parte.'
        );
    }

    public function merge(Request $request): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $validati = $request->validate([
            'survivor_id' => ['required', 'integer', 'exists:expense_taxonomy_subcategories,id'],
            'absorbed_id' => [
                'required',
                'integer',
                'different:survivor_id',
                'exists:expense_taxonomy_subcategories,id',
            ],
        ], [], [
            'survivor_id' => 'sottocategoria da tenere',
            'absorbed_id' => 'sottocategoria da unire',
        ]);

        /** @var ExpenseTaxonomySubcategory $superstite */
        $superstite = ExpenseTaxonomySubcategory::query()->findOrFail($validati['survivor_id']);
        /** @var ExpenseTaxonomySubcategory $assorbita */
        $assorbita = ExpenseTaxonomySubcategory::query()->findOrFail($validati['absorbed_id']);

        try {
            $esito = $this->taxonomy->mergeSubcategories($superstite, $assorbita);
        } catch (RuntimeException $errore) {
            return back()->with('error', $errore->getMessage());
        }

        return back()->with('success', sprintf(
            'Unite: %d voci e %d mappature spostate%s.',
            $esito['items_moved'],
            $esito['mappings_moved'],
            $esito['mappings_skipped'] > 0
                ? sprintf(
                    ', %d mappature in conflitto NON spostate (sullo stesso capitolo '
                    .'c\'era già una risposta diversa: va guardata a mano)',
                    $esito['mappings_skipped']
                )
                : ''
        ));
    }

    public function setEligibility(Request $request): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $validati = $request->validate([
            'grant_expense_category_id' => ['required', 'integer', 'exists:grant_expense_categories,id'],
            'expense_taxonomy_category_id' => ['required', 'integer', 'exists:expense_taxonomy_categories,id'],
            'expense_taxonomy_subcategory_id' => [
                'nullable',
                'integer',
                'exists:expense_taxonomy_subcategories,id',
            ],

            // Obbligatoria di proposito: senza risposta la riga non entra.
            // «Vuoto» non deve poter diventare «ammissibile».
            'is_eligible' => ['required', 'boolean'],

            'eligibility_note' => ['nullable', 'string', 'max:2000'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ], [], [
            'is_eligible' => 'ammissibilità',
            'source_reference' => 'fonte',
        ]);

        /** @var GrantExpenseCategory $capitolo */
        $capitolo = GrantExpenseCategory::query()->whereHas('program')->findOrFail($validati['grant_expense_category_id']);
        /** @var ExpenseTaxonomyCategory $categoria */
        $categoria = ExpenseTaxonomyCategory::query()->findOrFail($validati['expense_taxonomy_category_id']);

        $sotto = $validati['expense_taxonomy_subcategory_id'] ?? null;

        try {
            $this->taxonomy->setEligibility(
                $capitolo,
                $categoria,
                $sotto === null
                    ? null
                    : ExpenseTaxonomySubcategory::query()->findOrFail($sotto),
                $validati
            );
        } catch (RuntimeException $errore) {
            return back()->with('error', $errore->getMessage());
        }

        return back()->with('success', 'Ammissibilità registrata. Resta «da validare» finché non la confermi su fonte.');
    }

    /**
     * Dichiara verificata su fonte una voce del catalogo.
     *
     * È un atto separato dalla scrittura, con un nome e una data: scrivere una
     * voce non vuol dire averla verificata, e il seeder o l'import non possono
     * compierlo al posto di una persona.
     */
    public function validateRow(Request $request): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $validati = $request->validate([
            'type' => ['required', Rule::in(['category', 'subcategory', 'mapping'])],
            'id' => ['required', 'integer'],
        ]);

        $modello = match ($validati['type']) {
            'category' => ExpenseTaxonomyCategory::query()->find($validati['id']),
            'subcategory' => ExpenseTaxonomySubcategory::query()->find($validati['id']),
            default => GrantExpenseCategoryMapping::query()->whereHas('grantCategory.program')->find($validati['id']),
        };

        if ($modello === null) {
            return back()->with('error', 'Voce non trovata.');
        }

        $modello->update([
            'validation_state' => ValidationState::Validata,
            'validated_by' => $request->user()?->id,
            'validated_at' => Carbon::now(),
        ]);

        return back()->with('success', 'Voce dichiarata verificata su fonte.');
    }

    /**
     * Scarica il foglio del censimento.
     */
    public function exportSheet(Request $request): BinaryFileResponse
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $programma = $request->query('program');

        $percorso = Storage::disk('local')->path(
            'exports/censimento-spese-'.Carbon::now()->format('Ymd-His').'.xlsx'
        );

        $this->sheet->export($percorso, $programma === null ? null : (int) $programma);

        return response()->download($percorso)->deleteFileAfterSend();
    }

    /**
     * Carica un foglio compilato.
     *
     * `check` prima di `import`: la prova a vuoto conta che cosa entrerebbe
     * senza scrivere niente, e su un foglio di centinaia di righe è la
     * differenza fra correggere il foglio e correggere il database.
     */
    public function importSheet(Request $request): RedirectResponse
    {
        Gate::authorize('create', GrantProgram::class);

        $validati = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'dry_run' => ['nullable', 'boolean'],
        ], [], ['file' => 'foglio del censimento']);

        $prova = (bool) ($validati['dry_run'] ?? false);

        try {
            $esito = $this->sheet->import(
                $request->file('file')->getRealPath(),
                $request->user(),
                $prova
            );
        } catch (RuntimeException $errore) {
            return back()->with('error', $errore->getMessage());
        }

        $problemi = array_merge(
            $esito['taxonomy']['problems'],
            $esito['eligibility']['problems']
        );

        $messaggio = sprintf(
            '%s Tassonomia: %d create, %d aggiornate, %d scartate. Ammissibilità: %d create, '
            .'%d aggiornate, %d scartate.',
            $prova ? 'PROVA A VUOTO (non è stato scritto niente).' : 'Foglio importato.',
            $esito['taxonomy']['created'],
            $esito['taxonomy']['updated'],
            $esito['taxonomy']['skipped'],
            $esito['eligibility']['created'],
            $esito['eligibility']['updated'],
            $esito['eligibility']['skipped'],
        );

        return back()
            ->with($problemi === [] ? 'success' : 'warning', $messaggio)
            /*
             * I problemi tornano in pagina tutti, non i primi tre: sono le
             * righe su cui c'era qualcosa da guardare, e troncarle nasconde
             * esattamente quello che serve per correggere il foglio.
             */
            ->with('import_problems', $problemi);
    }

    /**
     * Ricerca nella tassonomia, per la classificazione assistita.
     */
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $validati = $request->validate([
            'q' => ['required', 'string', 'max:120'],
            'program' => ['nullable', 'integer', new InOwnCatalogue],
        ]);

        $risultati = $this->taxonomy->search($validati['q']);

        /*
         * Con un bando indicato, ogni risultato porta la sua ammissibilità.
         *
         * Senza, la ricerca risponderebbe «esiste questa sottocategoria» e
         * chi classifica la userebbe credendo che sia anche ammissibile.
         */
        if (isset($validati['program'])) {
            foreach ($risultati as &$riga) {
                $sotto = ExpenseTaxonomySubcategory::query()->find($riga['subcategory_id']);

                $riga['eligibility'] = $sotto === null
                    ? null
                    : $this->taxonomy->eligibility((int) $validati['program'], $sotto);
            }
        }

        return response()->json(['results' => $risultati]);
    }
}
