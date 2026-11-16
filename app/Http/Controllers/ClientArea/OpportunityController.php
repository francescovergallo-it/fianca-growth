<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\OpportunityStatus;
use App\Http\Controllers\Controller;
use App\Models\GrantOpportunity;
use App\Services\Grants\OpportunityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * La risposta del cliente a un'opportunità.
 *
 * «Mi interessa» non apre una pratica: segnala allo studio che si può
 * procedere. La pratica la apre un operatore, perché aprirla richiede di
 * scegliere il bando giusto fra quelli simili, controllare le scadenze e
 * decidere da dove partire — decisioni che il cliente non ha gli elementi per
 * prendere.
 */
class OpportunityController extends Controller
{
    public function __construct(private readonly OpportunityService $opportunities) {}

    public function decide(Request $request, int $opportunity): RedirectResponse
    {
        $user = $request->user();

        /*
         * La ricerca PRIMA della validazione, non dopo.
         *
         * Validando per primo, un'opportunità di un'altra azienda
         * risponderebbe 422 su un payload incompleto invece di 404: la
         * risposta diversa confermerebbe che quell'id esiste. E un
         * controller che risponde allo stesso modo qualunque sia il payload
         * si verifica con un test unico su tutte le rotte.
         *
         * Il vincolo di stato è nella query: si risponde solo a
         * un'opportunità che è stata effettivamente inviata.
         */
        $model = GrantOpportunity::query()
            ->where('client_id', $user->client_id)
            ->where('status', OpportunityStatus::InviataCliente->value)
            ->whereKey($opportunity)
            ->firstOrFail();

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['accettata', 'rifiutata'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            if ($validated['decision'] === 'accettata') {
                $this->opportunities->accept($model, $user, $validated['note'] ?? null);

                $message = 'Grazie: lo studio apre la pratica e vi contatta per i prossimi passi.';
            } else {
                $this->opportunities->reject($model, $user, $validated['note'] ?? null);

                $message = 'Registrato. Se cambiate idea o cambiano le esigenze, fatecelo sapere.';
            }
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $message);
    }
}
