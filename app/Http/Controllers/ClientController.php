<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Jobs\ProvisionDriveFolders;
use App\Models\Client;
use App\Models\ClientAtecoCode;
use App\Models\ClientDocument;
use App\Models\ClientNote;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Ateco\AtecoCatalogue;
use App\Services\Clients\ProfileProposalService;
use App\Services\Clients\VisuraStructure;
use App\Services\Documents\ClientDocumentService;
use App\Services\Drive\DriveCopyRemover;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Gemini\GeminiVisuraExtractor;
use App\Services\Grants\Fit\OwnershipMatch;
use App\Services\Grants\Fit\SizeDoubt;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ClientController extends Controller
{
    public function index(Request $request, DriveCopyRemover $removals): Response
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
            // Qui e non solo nella scheda: l'azienda eliminata non ha più una scheda.
            'driveRemovals' => $request->user()->canWrite()
                ? $removals->problems(fn (Client $client): bool => $request->user()->can('view', $client))
                : [],
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Client::class);

        return Inertia::render('Clients/Form', [
            'client' => null,
            'sizeLimits' => SizeDoubt::limits(),
            'aiConsent' => ['granted' => false, 'at' => null, 'by' => null],
            'mode' => 'create',
        ]);
    }

    public function store(
        StoreClientRequest $request,
        GoogleDriveVisuraFetcher $visuraFetcher,
        GeminiVisuraExtractor $visuraExtractor
    ) {
        $payload = $request->validated();
        $consent = (bool) ($payload['ai_processing_consent'] ?? false);
        unset($payload['ai_processing_consent'], $payload['visura'], $payload['secondary_ateco'], $payload['owners'],
            $payload['employees_count'], $payload['employees_counted_on'], $payload['employees_source']);

        // Il cliente nasce prima dell'estrazione AI: la visura è un documento
        // intero e non mascherabile, quindi il gateway pretende un cliente
        // con consenso registrato a cui attribuire l'elaborazione.
        $client = Client::create([
            ...$payload,
            ...$request->headcount(),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        // L'archivio su Drive si predispone in coda: quindici cartelle sono
        // quindici chiamate a Google, e l'operatore non deve aspettarle per
        // vedere la scheda salvata.
        ProvisionDriveFolders::queueFor(ProvisionDriveFolders::TARGET_CLIENT, $client->id);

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

        if ($consent) {
            $client->grantAiConsent($request->user(), 'Consenso raccolto alla creazione della scheda.');
        }

        $enriched = $this->enrichClientFromVisura($client, $visuraFetcher, $visuraExtractor);

        $message = 'Cliente creato con successo.';

        if ($enriched === false && filled($client->google_drive_folder_id) && ! $consent) {
            $message .= ' Estrazione automatica della visura non eseguita: '
                .'manca il consenso al trattamento tramite AI.';
        }

        $message .= $this->archiveVisura($request, $client).$this->saveStructure($request, $client);

        return redirect()
            ->route('clients.show', $client)
            ->with('success', $message);
    }

    public function show(Request $request, Client $client): Response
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
                'activity_summary',
                'company_size',
                'fiscal_year_end_month',
                'fiscal_year_end_day',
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
            'structure' => $this->structure($client),
            'headcount' => $this->headcount($client),
            'size_doubt' => app(SizeDoubt::class)->for($client),
            'profile_proposal' => app(ProfileProposalService::class)->reviewPayload($client),
            'can_review_profile' => (bool) $request->user()?->can('update', $client),

            'projects_count' => $client->projects()->count(),
            'associated_projects' => $associatedProjects,

            /*
             * La scheda come centro di tutto il lavoro sull'azienda.
             *
             * Fino al 29/11/2026 da qui si raggiungevano solo i progetti 4A:
             * avvio, mandati, scheda azienda e opportunità esistevano ma non
             * avevano un collegamento da nessuna parte, e l'invito nell'area
             * cliente stava nella pagina Utenti. Qui i numeri dicono dove c'è
             * qualcosa da fare.
             */
            'hub' => [
                'onboarding' => ($onboarding = $client->onboardings()->latest('id')->first()) === null
                    ? null
                    : ['status' => $onboarding->status->value, 'label' => $onboarding->status->label()],
                'applications_open' => $client->grantApplications()->open()->count(),
                'applications_total' => $client->grantApplications()->count(),
                'needs_open' => $client->needs()->open()->count(),
                'opportunities_to_review' => $client->opportunities()->awaitingStaff()->count(),
                'documents' => $client->clientDocuments()->count(),
                'document_requests_pending' => $client->documentRequests()->pending()->count(),
                'mandates' => $client->mandates()->count(),
                'client_users' => User::query()
                    ->whereHas('companies', fn ($query) => $query->whereKey($client->id))
                    ->where('role', UserRole::Client->value)
                    ->count(),
                'invitations_pending' => UserInvitation::query()
                    ->where('client_id', $client->id)
                    ->whereNull('accepted_at')
                    ->whereNull('revoked_at')
                    ->count(),
                'can_invite' => (bool) $request->user()?->canAdminister(),
            ],

            /*
             * Note interne, incluse quelle importate da Notion.
             *
             * Si fermano a venti: una scheda con tre anni di verbali
             * trasformerebbe questa pagina in un download, e le note vecchie
             * non sono quelle che si cercano aprendo la scheda.
             */
            'internal_notes' => $client->internalNotes()
                ->orderByDesc('occurred_on')
                ->orderByDesc('id')
                ->limit(20)
                ->get()
                ->map(fn (ClientNote $note): array => [
                    'id' => $note->id,
                    'title' => $note->title,
                    'body' => $note->body,
                    'source' => $note->source,
                    'source_label' => $note->sourceLabel(),
                    'external_url' => $note->external_url,
                    'author_name' => $note->author_name,
                    'occurred_on' => $note->occurred_on?->toDateString(),
                ])
                ->values()
                ->all(),

            'notion' => [
                'available' => (bool) config('notion.enabled', false),
                'sync_enabled' => (bool) $client->notion_sync_enabled,
                'can_toggle' => (bool) $request->user()?->can('update', $client),
            ],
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
                'fiscal_year_end_month',
                'fiscal_year_end_day',
                'rea_number',
                'ateco_code',
                'ateco_description',
                'activity_summary',
                'share_capital',
                'registered_office_address',
                'registered_office_city',
                'registered_office_province',
                'pec',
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
                'ai_processing_consent',
            ]),
            'headcount' => $this->headcount($client),
            'sizeLimits' => SizeDoubt::limits(),
            'secondaryAteco' => $this->structure($client)['secondary_ateco'],
            'aiConsent' => [
                'granted' => (bool) $client->ai_processing_consent,
                'at' => optional($client->ai_processing_consent_at)->format('d/m/Y H:i'),
                'by' => $client->ai_processing_consent_by === null
                    ? null
                    : User::query()->whereKey($client->ai_processing_consent_by)->value('name'),
            ],
            'mode' => 'edit',
        ]);
    }

    public function update(UpdateClientRequest $request, Client $client)
    {
        $payload = $request->validated();

        // Il consenso non si aggiorna come un campo qualunque: passa dai
        // metodi del modello, che registrano data e autore.
        // Una casella non spuntata non viene spedita dal browser: l'assenza
        // del campo vale come consenso negato, non come "non toccare".
        $consent = $request->boolean('ai_processing_consent');
        $previousConsent = (bool) $client->ai_processing_consent;
        unset($payload['ai_processing_consent'], $payload['visura'], $payload['secondary_ateco'], $payload['owners'],
            $payload['employees_count'], $payload['employees_counted_on'], $payload['employees_source']);

        $client->update([
            ...$payload,
            ...$request->headcount($client),
            'updated_by' => $request->user()->id,
        ]);

        if ($consent !== $previousConsent) {
            $consent
                ? $client->grantAiConsent($request->user(), 'Consenso aggiornato dalla scheda cliente.')
                : $client->revokeAiConsent($request->user(), 'Consenso revocato dalla scheda cliente.');
        }

        return redirect()
            ->route('clients.show', $client)
            ->with('success', 'Cliente aggiornato con successo.'.$this->archiveVisura($request, $client).$this->saveStructure($request, $client));
    }

    public function destroy(Client $client)
    {
        $this->authorize('delete', $client);

        $client->delete();

        return redirect()
            ->route('clients.index')
            ->with('success', 'Cliente eliminato con successo.');
    }

    /**
     * Mette fra i documenti la visura da cui si sono letti i dati.
     *
     * Un file che non si salva non deve far perdere la scheda: si dice.
     */
    private ?ClientDocument $archived = null;

    private function archiveVisura(Request $request, Client $client): string
    {
        $file = $request->file('visura');
        $type = $file === null ? null : DocumentType::query()->where('code', 'visura_camerale')->first();

        if ($file === null || $type === null) {
            return '';
        }

        try {
            $this->archived = app(ClientDocumentService::class)->store(
                client: $client,
                type: $type,
                file: $file,
                data: [],
                actor: $request->user(),
            );
        } catch (RuntimeException $exception) {
            return ' La visura però non è stata archiviata: '.$exception->getMessage();
        }

        return ' La visura è fra i documenti, da verificare.';
    }

    /**
     * I codici secondari, i soci e gli amministratori rimasti nel modulo.
     * Un campo che non arriva non si tocca: vuoto invece vuol dire «nessuno».
     */
    private function saveStructure(StoreClientRequest|UpdateClientRequest $request, Client $client): string
    {
        $structure = app(VisuraStructure::class);

        if ($request->has('secondary_ateco')) {
            $structure->saveCodes($client, $structure->codesIn($request->validated('secondary_ateco')),
                source: $this->archived === null ? ClientAtecoCode::SOURCE_DECLARED : ClientAtecoCode::SOURCE_VISURA);
        }

        $saved = $structure->saveOwners($client, $request->validated('owners') ?? [], $request->user(), $this->archived?->id);

        return match ($saved) {
            0 => '',
            1 => ' Un socio o amministratore è nella scheda.',
            default => " {$saved} fra soci e amministratori sono nella scheda.",
        };
    }

    /** @return array{count: int|null, on: string|null, source: string|null} */
    private function headcount(Client $client): array
    {
        return ['count' => $client->employees_count, 'on' => $client->employees_counted_on?->toDateString(), 'source' => $client->employees_source];
    }

    /** @return array<string, mixed> i codici con il nome Istat, e chi amministra e possiede */
    private function structure(Client $client): array
    {
        $ateco = app(AtecoCatalogue::class);

        return [
            'ateco' => $ateco->names(array_values(array_filter([$client->ateco_code]))),
            'secondary_ateco' => $ateco->names($client->atecoCodes()->whereNull('client_site_id')->orderBy('code')->pluck('code')->all()),
            'sector' => $client->sector ?: app(VisuraStructure::class)->sector($client->ateco_code),
            'ownership' => app(OwnershipMatch::class)->describe($client),
            'people' => $client->people()->orderByDesc('is_administrator')->orderByDesc('ownership_percent')->get()
                ->map(fn (ClientPerson $person): array => [
                    'name' => $person->full_name, 'roles' => $person->role_title ?: $person->rolesLabel(),
                    'percent' => $person->ownership_percent, 'shareholder' => $person->is_shareholder,
                ])
                ->concat($client->participations()->where('direction', ClientParticipation::DIRECTION_IN)->orderByDesc('ownership_percent')->get()
                    ->map(fn (ClientParticipation $company): array => [
                        'name' => $company->participated_name, 'roles' => 'Società socia', 'percent' => $company->ownership_percent, 'shareholder' => true,
                    ]))
                ->values()->all(),
        ];
    }

    /**
     * Compila i campi ancora vuoti della scheda leggendo la visura su Drive.
     *
     * Ritorna false quando l'estrazione non è stata eseguita: cartella non
     * indicata, visura non trovata oppure consenso AI mancante (la visura è
     * un documento intero, non mascherabile).
     */
    private function enrichClientFromVisura(
        Client $client,
        GoogleDriveVisuraFetcher $visuraFetcher,
        GeminiVisuraExtractor $visuraExtractor
    ): bool {
        $folderId = trim((string) $client->google_drive_folder_id);
        $companyName = trim((string) $client->company_name);

        if ($folderId === '' || $companyName === '' || ! $client->ai_processing_consent) {
            return false;
        }

        $document = $visuraFetcher->fetchLatestVisuraDocument($folderId, $companyName);

        if (! is_array($document)) {
            return false;
        }

        $census = $visuraExtractor->extractCompanyCensusData($document, client: $client);

        if (! is_array($census)) {
            return false;
        }

        $payload = $client->only([
            'company_name', 'vat_number', 'fiscal_code', 'rea_number', 'legal_form',
            'ateco_code', 'ateco_description', 'registered_office_address',
            'registered_office_city', 'registered_office_province', 'city',
            'province', 'pec', 'notification_email', 'contact_email', 'address',
        ]);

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

        $client->update($payload);
        app(VisuraStructure::class)->fillEmpty($client, $census, request()->user());

        return true;
    }
}
