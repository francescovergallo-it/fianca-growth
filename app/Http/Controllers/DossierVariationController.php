<?php

namespace App\Http\Controllers;

use App\Enums\VariationRequestStatus;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\InvestmentPlanItem;
use App\Models\VariationRequest;
use App\Services\Grants\AidEstimator;
use App\Services\Grants\SpendingLimitCheck;
use App\Services\Grants\SpendingSummary;
use App\Services\Grants\VariationRequestService;
use App\Services\Grants\VariationSimulator;
use App\Support\ItalianNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Variazioni: il simulatore e le richieste, dal dossier della pratica.
 *
 * Il simulatore **non salva niente** e lo si chiama in lettura (basta poter
 * vedere la pratica): è una domanda, non una decisione. Le richieste invece
 * si scrivono, e passano dagli stati del servizio — fra cui l'unico che
 * cambia il piano, «approvata», che si raggiunge solo dopo «inviata».
 */
class DossierVariationController extends Controller
{
    public function __construct(
        private readonly VariationSimulator $simulator,
        private readonly VariationRequestService $requests,
        private readonly SpendingLimitCheck $limits,
        private readonly SpendingSummary $spending,
        private readonly AidEstimator $aid,
    ) {}

    /**
     * «E se comprassi questo?»: effetto sui limiti, senza salvare niente.
     */
    public function simulatePurchase(Request $request, GrantApplication $grantApplication): JsonResponse
    {
        Gate::authorize('view', $grantApplication);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'investment_plan_item_id' => ['nullable', 'integer'],
            'grant_expense_category_id' => ['nullable', 'required_without:investment_plan_item_id', 'integer'],
        ], ['grant_expense_category_id.required_without' => 'Scegli una voce del piano o un capitolo.'], ['amount' => 'importo']);

        $plan = $this->spending->currentPlan($grantApplication);
        $item = filled($data['investment_plan_item_id'] ?? null) ? $plan?->items->firstWhere('id', (int) $data['investment_plan_item_id']) : null;
        $category = GrantExpenseCategory::query()
            ->where('grant_program_id', $grantApplication->grant_program_id)
            ->find($item->grant_expense_category_id ?? $data['grant_expense_category_id'] ?? null);

        if ($category === null || (filled($data['investment_plan_item_id'] ?? null) && $item === null)) {
            return response()->json(['message' => 'La voce o il capitolo non appartengono a questa pratica.'], 422);
        }

        $result = $this->limits->purchase($grantApplication, (float) $data['amount'], (int) $category->id, $item?->id);
        $before = $result['amounts'];
        $before[$category->id] -= (float) $data['amount'];

        return response()->json([
            'amount' => (float) $data['amount'],
            'item' => $item?->description,
            'category_id' => $category->id,
            'category' => $category->name,
            'has_plan' => $plan !== null,
            'rows' => $result['rows'],
            'notices' => $result['notices'],
            'aid' => ['before' => $this->aid->estimate($grantApplication, $before), 'after' => $this->aid->estimate($grantApplication, $result['amounts'])],
        ]);
    }

    public function simulate(Request $request, GrantApplication $grantApplication): JsonResponse
    {
        Gate::authorize('view', $grantApplication);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $dati = $request->validate([
            'from_investment_plan_item_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'to_grant_expense_category_id' => ['nullable', 'integer'],
            'to_expense_taxonomy_subcategory_id' => ['nullable', 'integer'],
        ]);

        $voce = $this->voceDellaPratica($grantApplication, (int) $dati['from_investment_plan_item_id']);

        if ($voce === null) {
            return response()->json(['ok' => false, 'message' => 'La voce non appartiene al piano di questa pratica.'], 422);
        }

        $capitolo = filled($dati['to_grant_expense_category_id'] ?? null)
            ? GrantExpenseCategory::query()
                ->where('grant_program_id', $grantApplication->grant_program_id)
                ->find($dati['to_grant_expense_category_id'])
            : null;

        $sotto = filled($dati['to_expense_taxonomy_subcategory_id'] ?? null)
            ? ExpenseTaxonomySubcategory::query()->find($dati['to_expense_taxonomy_subcategory_id'])
            : null;

        return response()->json($this->simulator->simulate(
            $grantApplication,
            $voce,
            (float) $dati['amount'],
            $capitolo,
            $sotto,
        ));
    }

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $dati = $request->validate([
            'type' => ['required', Rule::in(array_keys(VariationRequest::TYPES))],
            'description' => ['required', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'from_investment_plan_item_id' => ['nullable', 'integer'],
            'to_grant_expense_category_id' => [
                'nullable', 'integer',
                Rule::exists('grant_expense_categories', 'id')->where('grant_program_id', $grantApplication->grant_program_id),
            ],
            'to_expense_taxonomy_subcategory_id' => ['nullable', 'integer', Rule::exists('expense_taxonomy_subcategories', 'id')],
            'amount' => ['nullable', 'numeric', 'gt:0'],
        ]);

        try {
            $this->requests->create($grantApplication, $dati, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Richiesta di variazione registrata in bozza.');
    }

    public function transition(
        Request $request,
        GrantApplication $grantApplication,
        VariationRequest $variation,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $variation->grant_application_id === (int) $grantApplication->id, 404);

        $dati = $request->validate([
            'status' => ['required', Rule::enum(VariationRequestStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->requests->transition(
                $variation,
                VariationRequestStatus::from($dati['status']),
                $request->user(),
                $dati['note'] ?? null,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $dati['status'] === VariationRequestStatus::Approvata->value
            ? 'Variazione approvata: il piano ha una versione nuova.'
            : 'Stato della variazione aggiornato.');
    }

    private function voceDellaPratica(GrantApplication $pratica, int $id): ?InvestmentPlanItem
    {
        $voce = InvestmentPlanItem::query()->with('version')->find($id);

        if ($voce === null || (int) $voce->version?->grant_application_id !== (int) $pratica->id) {
            return null;
        }

        return $voce;
    }
}
