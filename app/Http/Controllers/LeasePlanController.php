<?php

namespace App\Http\Controllers;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\LeaseInstalment;
use App\Models\Procurement;
use App\Rules\FourDigitYear;
use App\Services\Grants\PaymentProofService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Il piano canoni di un acquisto in leasing, dalla scheda dell'acquisto.
 *
 * Due atti distinti, e il secondo non si fa da solo:
 *
 * - **registrare il piano**, dal contratto: numero, scadenza, importo di ogni
 *   canone. Il contratto si indica come fonte; senza, il piano si registra ma
 *   lo dichiara;
 * - **decidere l'ammissibilità** canone per canone. Non si assume: interessi,
 *   maxicanone e riscatto spesso non sono ammissibili, e quali lo siano lo
 *   dice il bando. Un «no» porta il motivo.
 */
class LeasePlanController extends Controller
{
    public function __construct(private readonly PaymentProofService $payments) {}

    public function store(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);
        abort_unless((int) $procurement->grant_application_id === (int) $grantApplication->id, 404);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['rows.*.amount']));

        $dati = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:240'],
            'rows.*.number' => ['required', 'integer', 'min:1', 'distinct'],
            'rows.*.due_date' => ['required', 'date', new FourDigitYear],
            'rows.*.amount' => ['required', 'numeric', 'gt:0'],
            'source_document_id' => ['nullable', 'integer'],
        ], [
            'rows.required' => 'Il piano non ha nessun canone.',
            'rows.*.number.distinct' => 'Due canoni hanno lo stesso numero.',
            'rows.*.amount.gt' => 'Ogni canone ha un importo maggiore di zero.',
        ]);

        $fonte = null;

        if (filled($dati['source_document_id'] ?? null)) {
            // Il contratto deve essere dell'azienda della pratica.
            $fonte = ClientDocument::query()
                ->where('client_id', $grantApplication->client_id)
                ->whereKey($dati['source_document_id'])
                ->value('id');

            if ($fonte === null) {
                return back()->with('error', 'Il contratto indicato non è fra i documenti dell\'azienda.');
            }
        }

        try {
            $this->payments->storeLeasePlan($procurement, $dati['rows'], $fonte === null ? null : (int) $fonte);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $fonte === null
            ? 'Piano canoni registrato SENZA il contratto come fonte: va collegato appena possibile.'
            : 'Piano canoni registrato dal contratto.');
    }

    public function eligibility(
        Request $request,
        GrantApplication $grantApplication,
        LeaseInstalment $leaseInstalment,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $acquisto = Procurement::query()->find($leaseInstalment->procurement_id);
        abort_unless($acquisto !== null && (int) $acquisto->grant_application_id === (int) $grantApplication->id, 404);

        $dati = $request->validate([
            'is_eligible' => ['present', 'nullable', 'boolean'],
            'eligibility_note' => ['nullable', 'string', 'max:1000', 'required_if:is_eligible,0,false'],
        ], [
            'eligibility_note.required_if' => 'Un canone non ammissibile porta il motivo: fra un anno «no» senza spiegazione non si ricostruisce.',
        ]);

        $leaseInstalment->update([
            'is_eligible' => $dati['is_eligible'],
            'eligibility_note' => $dati['eligibility_note'] ?? null,
        ]);

        return back()->with('success', 'Ammissibilità del canone aggiornata.');
    }
}
