<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientProfileProposal;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Clients\ProfileProposalService;
use App\Services\Clients\VisuraReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * I dati aziendali che arrivano da fuori: la visura letta dall'AI e le
 * proposte del cliente. In entrambi i casi decide una persona dello studio.
 */
class ClientVisuraController extends Controller
{
    /** Legge la visura e restituisce i campi: non salva niente. */
    public function read(Request $request, VisuraReader $reader): JsonResponse
    {
        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.$maxKb],
            'client_id' => ['nullable', 'integer'],
            'ai_processing_consent' => ['exclude_with:client_id', 'accepted'],
        ], [
            'file.mimes' => 'Serve un PDF o una foto (JPG o PNG).',
            'ai_processing_consent.accepted' => 'Prima serve il consenso dell\'azienda: spunta la casella.',
        ]);

        if (filled($validated['client_id'] ?? null)) {
            $client = Client::query()->findOrFail($validated['client_id']);
            Gate::authorize('update', $client);
        } else {
            Gate::authorize('create', Client::class);

            // La scheda non esiste ancora: il consenso è quello dichiarato nel
            // modulo da chi sta leggendo, e si registra al salvataggio.
            $client = new Client(['company_name' => 'nuovo cliente', 'ai_processing_consent' => true]);
        }

        try {
            return response()->json($reader->read($request->file('file'), $client));
        } catch (AiGatewayException $exception) {
            return response()->json(['message' => $exception->userMessage()], 422);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /** Conferma, tutti o in parte, i dati proposti dal cliente. */
    public function decide(
        Request $request,
        Client $client,
        ClientProfileProposal $profileProposal,
        ProfileProposalService $proposals,
    ): RedirectResponse {
        Gate::authorize('update', $client);
        abort_unless((int) $profileProposal->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'accepted' => ['present', 'array'],
            'accepted.*' => ['string'],
            'revision' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $proposals->decide(
                $profileProposal,
                $request->user(),
                $validated['accepted'],
                (int) $validated['revision'],
                $validated['note'] ?? null
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Fatto: la scheda è aggiornata e il cliente è stato avvisato.');
    }
}
