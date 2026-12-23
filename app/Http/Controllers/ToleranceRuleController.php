<?php

namespace App\Http\Controllers;

use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantProgram;
use App\Models\ToleranceRule;
use App\Rules\InOwnCatalogue;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Le tolleranze sugli scostamenti: quanto può discostarsi un importo prima di
 * essere «rilevante».
 *
 * **Nessun valore di partenza.** Senza righe, ogni scostamento è rilevante: è
 * il verso prudente, e produce avvisi anche su differenze che lo studio
 * considera irrilevanti — che è esattamente il modo di far decidere le soglie
 * su casi veri invece di inventarle prima. Ogni riga nasce DA VALIDARE.
 *
 * Le scrive l'amministrazione, come il censimento e il catalogo dei bandi: una
 * soglia sbagliata non si vede, perché fa sparire gli avvisi.
 */
class ToleranceRuleController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $righe = ToleranceRule::query()
            ->where(fn ($q) => $q->whereNull('grant_program_id')->orWhereHas('program'))
            ->with(['taxonomyCategory:id,name', 'taxonomySubcategory:id,name', 'program:id,name'])
            ->get()
            ->sortByDesc(fn (ToleranceRule $r): int => $r->specificity())
            ->map(fn (ToleranceRule $r): array => [
                'id' => $r->id,
                'scope' => $this->ambito($r),
                'specificity' => $r->specificity(),
                'describe' => $r->describe(),
                'severity' => $r->severity->value,
                'note' => $r->note,
                'is_active' => $r->is_active,
                'validated' => $r->validation_state === ValidationState::Validata,
            ])
            ->values()
            ->all();

        return Inertia::render('Taxonomy/Tolerances', [
            'rules' => $righe,
            'programs' => GrantProgram::query()->orderBy('name')->get(['id', 'name']),
            'categories' => ExpenseTaxonomyCategory::query()->orderBy('name')->get(['id', 'name']),
            'subcategories' => ExpenseTaxonomySubcategory::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'comparisons' => ToleranceRule::COMPARISONS,
            'can' => ['update' => Gate::allows('manageCatalog', GrantProgram::class)],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', GrantProgram::class);

        // La soglia in euro si scrive all'italiana, come gli altri importi.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount_threshold']));

        $dati = $request->validate([
            'grant_program_id' => ['nullable', 'integer', new InOwnCatalogue],
            'expense_taxonomy_category_id' => ['nullable', 'integer', Rule::exists('expense_taxonomy_categories', 'id')],
            'expense_taxonomy_subcategory_id' => ['nullable', 'integer', Rule::exists('expense_taxonomy_subcategories', 'id')],
            'comparison' => ['required', Rule::in(array_keys(ToleranceRule::COMPARISONS))],
            'amount_threshold' => ['nullable', 'numeric', 'min:0', 'required_if:comparison,'.ToleranceRule::COMPARISON_AMOUNT],
            'percent_threshold' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_if:comparison,'.ToleranceRule::COMPARISON_PERCENT],
            'severity' => ['required', Rule::enum(RuleSeverity::class)],
            'note' => ['required', 'string', 'max:1000'],
        ], [
            'note.required' => 'Scrivi da dove viene la soglia (l\'articolo dell\'Avviso, la decisione dello studio): una soglia senza fonte non si rivede.',
            'amount_threshold.required_if' => 'Serve la soglia in euro.',
            'percent_threshold.required_if' => 'Serve la soglia in percentuale.',
        ]);

        if ($dati['comparison'] === ToleranceRule::COMPARISON_BOTH
            && blank($dati['amount_threshold'] ?? null) && blank($dati['percent_threshold'] ?? null)) {
            return back()->withErrors(['amount_threshold' => 'Con «una delle due» servono le due soglie, o almeno una.']);
        }

        /*
         * Una sottocategoria va con la sua categoria.
         *
         * Una riga con la sottocategoria di una categoria e la categoria di
         * un'altra non si applicherebbe mai, e nessuno capirebbe perché.
         */
        if (filled($dati['expense_taxonomy_subcategory_id'] ?? null)) {
            $sotto = ExpenseTaxonomySubcategory::query()->find($dati['expense_taxonomy_subcategory_id']);
            $dati['expense_taxonomy_category_id'] = $sotto?->expense_taxonomy_category_id;
        }

        ToleranceRule::query()->create($dati + [
            'is_active' => true,
            'validation_state' => ValidationState::DaValidare,
        ]);

        return back()->with('success', 'Tolleranza registrata, DA VALIDARE.');
    }

    public function toggle(ToleranceRule $toleranceRule): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $this->assertInCatalogue($toleranceRule);

        $toleranceRule->update(['is_active' => ! $toleranceRule->is_active]);

        return back()->with('success', $toleranceRule->is_active ? 'Tolleranza riattivata.' : 'Tolleranza disattivata: resta in elenco.');
    }

    public function validateRule(Request $request, ToleranceRule $toleranceRule): RedirectResponse
    {
        Gate::authorize('manageCatalog', GrantProgram::class);

        $this->assertInCatalogue($toleranceRule);

        $toleranceRule->update([
            'validation_state' => ValidationState::Validata,
            'validated_by' => $request->user()?->id,
            'validated_at' => Carbon::now(),
        ]);

        return back()->with('success', 'Tolleranza dichiarata verificata.');
    }

    /** Una soglia legata al bando di un altro studio non esiste, da qui. */
    private function assertInCatalogue(ToleranceRule $rule): void
    {
        abort_if($rule->grant_program_id !== null && $rule->program === null, 404);
    }

    private function ambito(ToleranceRule $r): string
    {
        $pezzi = array_filter([
            $r->program?->name ? 'bando «'.$r->program->name.'»' : null,
            $r->taxonomySubcategory?->name ? 'sottocategoria «'.$r->taxonomySubcategory->name.'»' : null,
            $r->taxonomySubcategory === null && $r->taxonomyCategory?->name ? 'categoria «'.$r->taxonomyCategory->name.'»' : null,
        ]);

        return $pezzi === [] ? 'Tutte le spese, tutti i bandi' : implode(', ', $pezzi);
    }
}
