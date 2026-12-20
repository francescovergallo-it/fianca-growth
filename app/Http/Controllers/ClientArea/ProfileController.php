<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\ClientAreaTextKind;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientProfileProposal;
use App\Models\DocumentType;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\ClientArea\ClientAreaTextService;
use App\Services\Clients\CompanyProfileFields;
use App\Services\Clients\ProfileProposalService;
use App\Services\Clients\VisuraReader;
use App\Services\Documents\ClientDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * «La mia azienda»: il cliente controlla e completa i dati della sua azienda.
 *
 * Quello che scrive è una proposta: sulla scheda arriva quando lo studio la
 * conferma. Nessun id di azienda nell'URL, come nel resto dell'area.
 */
class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileProposalService $proposals,
        private readonly ClientAreaTextService $texts,
    ) {}

    public function show(Request $request): Response
    {
        $client = $this->company($request);
        $pending = $this->proposals->pendingFor($client);
        $current = $this->proposals->currentValues($client);

        // L'esito dell'ultima proposta, finché non ne parte un'altra.
        $last = $pending !== null ? null : $client->profileProposals()
            ->where('status', ClientProfileProposal::STATUS_REVIEWED)
            ->latest('id')
            ->first();

        return Inertia::render('ClientArea/Company', [
            'companyName' => $client->company_name,
            'labels' => CompanyProfileFields::LABELS,
            'current' => $current,
            'values' => [...$current, ...($pending->proposed_changes ?? [])],
            'pending' => $pending === null ? null : [
                'fields' => array_keys($pending->proposed_changes),
                'submitted_at' => $pending->submitted_at?->toDateString(),
            ],
            'lastReview' => $last === null ? null : [
                'refused' => array_values(array_diff(array_keys($last->proposed_changes), $last->accepted_fields ?? [])),
                'note' => $last->review_note,
                'reviewed_at' => $last->reviewed_at?->toDateString(),
            ],
            'reading' => [
                'enabled' => (bool) config('fianca.client_visura.enabled'),
                'consent' => (bool) $client->ai_processing_consent,
                // Senza un testo pubblicato non c'è niente a cui acconsentire.
                'can_consent' => $this->texts->currentVersion(ClientAreaTextKind::ConsensoAi) !== null,
            ],
        ]);
    }

    /**
     * La visura: si archivia sempre, si legge solo con il consenso.
     */
    public function readVisura(Request $request, ClientDocumentService $documents, VisuraReader $reader): JsonResponse
    {
        $client = $this->company($request);
        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.$maxKb],
        ], ['file.mimes' => 'Serve un PDF o una foto (JPG o PNG).']);

        $file = $request->file('file');
        $type = DocumentType::query()->where('code', 'visura_camerale')->firstOrFail();

        // Lo stesso file, ricaricato per rileggerlo, non è una versione nuova.
        $document = ClientDocument::query()
            ->where('client_id', $client->id)
            ->where('document_type_id', $type->id)
            ->where('is_current', true)
            ->where('file_hash', hash('sha256', (string) $file->get()))
            ->first();

        try {
            $document ??= $documents->store(
                client: $client,
                type: $type,
                file: $file,
                data: [],
                actor: $request->user(),
                source: ClientDocument::SOURCE_CLIENT,
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if ($document->scan_status === ClientDocument::SCAN_INFECTED) {
            return response()->json(['message' => 'Il file risulta infetto: caricatene un altro.'], 422);
        }

        $received = 'La visura l\'abbiamo ricevuta: la trovate tra i vostri documenti. ';

        if (! config('fianca.client_visura.enabled') || ! $client->ai_processing_consent) {
            return response()->json(['message' => $received.'Compilate i dati qui sotto.', 'fields' => [], 'missing' => []]);
        }

        // La lettura la paga lo studio: un tetto al giorno per azienda.
        $key = 'visura-cliente:'.$client->id;

        if (RateLimiter::tooManyAttempts($key, (int) config('fianca.client_visura.max_per_day'))) {
            return response()->json([
                'message' => $received.'Per oggi le letture automatiche sono finite: compilate a mano o riprovate domani.',
            ], 429);
        }

        RateLimiter::hit($key, 86400);

        try {
            $result = $reader->read($file, $client, byTheClient: true);
        } catch (AiGatewayException $exception) {
            // Il motivo (credito, licenza) riguarda lo studio, non il cliente.
            Log::warning('[Area Cliente] Visura non letta.', [
                'client_id' => $client->id,
                'reason' => $exception->reason(),
            ]);

            return response()->json([
                'message' => $received.'La lettura automatica ora non è disponibile: compilate i dati a mano.',
            ], 422);
        } catch (RuntimeException) {
            return response()->json([
                'message' => $received.'Non siamo riusciti a leggerne i dati: compilateli a mano.',
            ], 422);
        }

        return response()->json([...$result, 'message' => $received.'Controllate i dati letti, poi inviateli.']);
    }

    public function update(Request $request): RedirectResponse
    {
        $client = $this->company($request);

        $values = CompanyProfileFields::normalize($request->only(array_keys(CompanyProfileFields::LABELS)));

        // Un dato già in scheda in un formato vecchio non deve impedire di
        // correggere gli altri: si controlla solo quello che cambia.
        $changes = $this->proposals->differences($client, $values);

        Validator::make(
            $changes,
            array_intersect_key(CompanyProfileFields::rules(), $changes),
            CompanyProfileFields::messages()
        )->validate();

        $proposal = $this->proposals->submit($client, $request->user(), $values);

        return back()->with('success', $proposal === null
            ? 'I dati coincidono con quelli che abbiamo: non c\'è niente da inviare.'
            : 'Dati inviati. Li controlliamo e vi avvisiamo: fino ad allora restano validi quelli di prima.');
    }

    private function company(Request $request): Client
    {
        $client = $request->user()->client;

        abort_if($client === null, 403);

        return $client;
    }
}
