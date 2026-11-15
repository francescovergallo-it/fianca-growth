<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Models\Client;
use App\Models\ClientUserAssignment;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Gemini\GeminiVisuraExtractor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClientController extends Controller
{
    public function index(Request $request): Response
    {
        $clients = Client::query()
            ->visibleTo($request->user())
            ->latest('id')
            ->paginate(10)
            ->through(fn (Client $client): array => [
                'id' => $client->id,
                'company_name' => $client->company_name,
                'company_size' => $client->company_size,
                'sector' => $client->sector,
                'contact_name' => $client->contact_name,
                'contact_email' => $client->contact_email,
                'notification_email' => $client->notification_email,
            ]);

        return Inertia::render('Clients/Index', [
            'clients' => $clients,
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Client::class);

        return Inertia::render('Clients/Form', [
            'client' => null,
            'mode' => 'create',
        ]);
    }

    public function store(
        StoreClientRequest $request,
        GoogleDriveVisuraFetcher $visuraFetcher,
        GeminiVisuraExtractor $visuraExtractor
    ) {
        $payload = $request->validated();
        $payload = $this->enrichPayloadFromVisura($payload, $visuraFetcher, $visuraExtractor);

        $client = Client::create([
            ...$payload,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        // Un editor vede solo i clienti assegnati: senza questa assegnazione
        // perderebbe l'accesso al cliente appena creato.
        if ($request->user()->role?->isScopedToAssignments()) {
            ClientUserAssignment::query()->firstOrCreate([
                'user_id' => $request->user()->id,
                'client_id' => $client->id,
            ], [
                'assigned_by' => $request->user()->id,
            ]);
        }

        return redirect()
            ->route('clients.show', $client)
            ->with('success', 'Cliente creato con successo.');
    }

    public function show(Client $client): Response
    {
        $this->authorize('view', $client);

        $associatedProjects = $client->projects()
            ->latest('id')
            ->get(['id', 'name', 'status', 'current_phase'])
            ->map(fn ($project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'current_phase' => $project->current_phase,
            ])
            ->values();

        return Inertia::render('Clients/Show', [
            'client' => $client->only([
                'id',
                'company_name',
                'vat_number',
                'fiscal_code',
                'rea_number',
                'sector',
                'ateco_code',
                'ateco_description',
                'company_size',
                'legal_form',
                'share_capital',
                'address',
                'registered_office_address',
                'registered_office_city',
                'registered_office_province',
                'city',
                'province',
                'is_multi_site',
                'sites_count',
                'contact_name',
                'contact_email',
                'notification_email',
                'pec',
                'sdi_code',
                'contact_phone',
                'google_drive_folder_id',
                'notes',
            ]),
            'projects_count' => $client->projects()->count(),
            'associated_projects' => $associatedProjects,
        ]);
    }

    public function edit(Client $client): Response
    {
        $this->authorize('update', $client);

        return Inertia::render('Clients/Form', [
            'client' => $client->only([
                'id',
                'company_name',
                'vat_number',
                'fiscal_code',
                'sector',
                'company_size',
                'legal_form',
                'address',
                'city',
                'province',
                'is_multi_site',
                'sites_count',
                'contact_name',
                'contact_email',
                'notification_email',
                'sdi_code',
                'contact_phone',
                'google_drive_folder_id',
                'notes',
            ]),
            'mode' => 'edit',
        ]);
    }

    public function update(UpdateClientRequest $request, Client $client)
    {
        $client->update([
            ...$request->validated(),
            'updated_by' => $request->user()->id,
        ]);

        return redirect()
            ->route('clients.show', $client)
            ->with('success', 'Cliente aggiornato con successo.');
    }

    public function destroy(Client $client)
    {
        $this->authorize('delete', $client);

        $client->delete();

        return redirect()
            ->route('clients.index')
            ->with('success', 'Cliente eliminato con successo.');
    }

    private function enrichPayloadFromVisura(
        array $payload,
        GoogleDriveVisuraFetcher $visuraFetcher,
        GeminiVisuraExtractor $visuraExtractor
    ): array {
        $folderId = trim((string) ($payload['google_drive_folder_id'] ?? ''));
        $companyName = trim((string) ($payload['company_name'] ?? ''));
        if ($folderId === '' || $companyName === '') {
            return $payload;
        }

        $document = $visuraFetcher->fetchLatestVisuraDocument($folderId, $companyName);
        if (! is_array($document)) {
            return $payload;
        }

        $census = $visuraExtractor->extractCompanyCensusData($document, 0);
        if (! is_array($census)) {
            return $payload;
        }

        $map = [
            'company_name' => 'company_name',
            'vat_number' => 'vat_number',
            'fiscal_code' => 'fiscal_code',
            'rea_number' => 'rea_number',
            'legal_form' => 'legal_form',
            'ateco_code' => 'ateco_code',
            'ateco_description' => 'ateco_description',
            'registered_office_address' => 'registered_office_address',
            'registered_office_city' => 'registered_office_city',
            'registered_office_province' => 'registered_office_province',
            'city' => 'city',
            'province' => 'province',
            'pec' => 'pec',
        ];

        foreach ($map as $payloadKey => $censusKey) {
            $current = trim((string) ($payload[$payloadKey] ?? ''));
            $incoming = trim((string) ($census[$censusKey] ?? ''));
            if ($current === '' && $incoming !== '') {
                $payload[$payloadKey] = $incoming;
            }
        }

        if (($payload['notification_email'] ?? '') === '' && ($payload['contact_email'] ?? '') === '' && ($payload['pec'] ?? '') !== '') {
            $payload['notification_email'] = (string) $payload['pec'];
        }

        if (($payload['address'] ?? '') === '' && ($payload['registered_office_address'] ?? '') !== '') {
            $payload['address'] = (string) $payload['registered_office_address'];
        }

        return $payload;
    }
}
