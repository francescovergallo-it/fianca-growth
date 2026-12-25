<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\OnboardingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ClientArea\AlertResource;
use App\Http\Resources\ClientArea\ApplicationSummaryResource;
use App\Http\Resources\ClientArea\OpportunityResource;
use App\Models\Alert;
use App\Models\ClientDocument;
use App\Models\ClientOnboarding;
use App\Models\DocumentRequest;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantOpportunity;
use App\Models\Project;
use App\Services\ClientArea\ApplicationOutlook;
use App\Services\Documents\DocumentValidity;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home dell'Area Cliente.
 *
 * La pagina risponde a una domanda sola: **cosa serve da me adesso**. Le
 * pratiche, le scadenze e le opportunità vengono dopo, perché un cliente che
 * apre l'area e trova prima l'elenco delle pratiche non capisce se deve fare
 * qualcosa.
 *
 * Ogni query filtra su `client_id` dell'utente autenticato. Non c'è un id di
 * cliente negli URL dell'Area Cliente, di proposito: niente da manipolare.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly ApplicationOutlook $outlook,
        private readonly GrantApplicationService $applications,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        // Persona del cliente che ha fatto l'accesso ma che lo studio non ha
        // ancora collegato a un'azienda. Con l'identità dall'hub entra prima
        // che un admin le spunti l'azienda in Utenti: invece di un'area vuota
        // (o di un errore), un messaggio chiaro che dice di aspettare.
        if (blank($user->client_id)) {
            return Inertia::render('ClientArea/Home', [
                'notLinked' => true,
                'companyName' => null,
                'todo' => ['documents' => [], 'expiring_documents' => [], 'requests' => []],
            ]);
        }

        $clientId = (int) $user->client_id;

        $applications = GrantApplication::query()
            ->where('client_id', $clientId)
            ->with(['program:id,name,funding_entity,window_closes_at,window_closes_time,deadline_type'])
            ->orderByDesc('updated_at')
            ->get();

        $open = $applications->filter(fn (GrantApplication $a): bool => $a->status->isOpen());

        // Come nella pagina della pratica: un documento scaduto ieri non è più a posto.
        $open->each(fn (GrantApplication $application) => $this->applications->refreshDocumentStatuses($application));

        $documents = GrantApplicationDocument::query()
            ->whereIn('grant_application_id', $open->pluck('id'))
            ->inOpenPhases()
            ->with(['application:id,code', 'documentType', 'requirement.documentType', 'clientDocument'])
            ->get();

        return Inertia::render('ClientArea/Home', [
            'companyName' => $user->client->company_name ?? null,

            // Prima cosa: le azioni richieste.
            'todo' => [
                'documents' => $this->pendingDocuments($documents),
                'expiring_documents' => $this->expiringDocuments($clientId),
                'requests' => $this->documentRequests($clientId),
            ],

            // A che punto è il percorso di avvio. Fino al 29/11/2026 il cliente
            // non lo vedeva: dopo l'invito trovava una pagina che diceva
            // «non serve niente da voi» e nient'altro.
            'onboarding' => $this->onboarding($clientId),

            // «Cosa fare qui»: la guida della prima pagina. Serve sapere se
            // l'azienda ha già mandato qualcosa, per spuntare il primo passo
            // e per capire se è il primo accesso.
            'archive' => [
                'documents' => ClientDocument::query()->where('client_id', $clientId)->count(),
                'is_new' => ! ClientDocument::query()->where('client_id', $clientId)->exists()
                    && $applications->isEmpty(),
            ],

            'alerts' => AlertResource::collection(
                Alert::query()
                    ->visibleTo($user)
                    ->with('application:id,code')
                    ->orderByDesc('severity')
                    ->orderBy('due_date')
                    ->get()
            )->resolve(),

            'applications' => $applications->map(fn (GrantApplication $application): array => [
                ...(new ApplicationSummaryResource($application))->resolve(),
                ...$this->outlook->for($application, $documents->where('grant_application_id', $application->id)),
            ])->values()->all(),

            'opportunities' => OpportunityResource::collection(
                GrantOpportunity::query()
                    ->visibleTo($user)
                    ->with('program:id,name,funding_entity,official_url,window_closes_at,window_closes_time,deadline_type')
                    ->orderByDesc('sent_at')
                    ->get()
            )->resolve(),

            // Le commesse del Metodo 4A: esistevano già nella vecchia Area
            // Cliente e restano qui. Un cliente che le trovava e non le trova
            // più pensa che siano state cancellate.
            'projects' => $this->projects($clientId),
        ]);
    }

    /**
     * Le richieste di documenti fatte dallo studio dalla scheda azienda.
     *
     * Erano invisibili al cliente: arrivava solo l'email di sollecito, e chi
     * entrava nell'area non trovava cosa gli era stato chiesto.
     *
     * @return array<int, array<string, mixed>>
     */
    private function documentRequests(int $clientId): array
    {
        return DocumentRequest::query()
            ->where('client_id', $clientId)
            ->pending()
            ->orderByRaw('due_at is null')
            ->orderBy('due_at')
            ->get(['id', 'title', 'instructions', 'due_at'])
            ->map(fn (DocumentRequest $request): array => [
                'id' => $request->id,
                'title' => $request->title,
                'instructions' => $request->instructions,
                'due_at' => $request->due_at?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Il percorso di avvio, in parole per il cliente.
     *
     * @return array{label: string, description: string, step: int, total_steps: int, appointment_at: ?string}|null
     */
    private function onboarding(int $clientId): ?array
    {
        $onboarding = ClientOnboarding::query()
            ->where('client_id', $clientId)
            ->latest('id')
            ->first();

        if ($onboarding === null) {
            return null;
        }

        return [
            'label' => $onboarding->status->clientLabel(),
            'description' => $onboarding->status->clientDescription(),
            'step' => $onboarding->status->step(),
            'total_steps' => OnboardingStatus::totalSteps(),
            // Solo la data confermata: una proposta non è un appuntamento.
            'appointment_at' => $onboarding->status === OnboardingStatus::AppuntamentoFissato
                ? $onboarding->appointment_at?->toDateTimeString()
                : null,
        ];
    }

    /**
     * Le commesse Metodo 4A dell'azienda.
     *
     * Allowlist come il resto: `status` e `current_phase` sono i due campi che
     * il cliente vedeva prima, e restano quelli.
     *
     * @return array<int, array<string, mixed>>
     */
    private function projects(int $clientId): array
    {
        return Project::query()
            ->where('client_id', $clientId)
            ->with('grantReference:id,name')
            ->latest('id')
            ->get()
            ->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'current_phase' => $project->current_phase,
                'grant_reference_name' => $project->grantReference?->name,
                'start_date' => $project->start_date?->format('Y-m-d'),
            ])
            ->values()
            ->all();
    }

    /**
     * Documenti che il cliente deve procurare, su tutte le pratiche aperte.
     *
     * Aggregati qui e non per pratica: il cliente non pensa «quali documenti
     * mancano alla pratica 3», pensa «cosa devo mandare».
     *
     * @param  Collection<int, GrantApplicationDocument>  $documents  delle pratiche aperte
     * @return array<int, array<string, mixed>>
     */
    private function pendingDocuments(Collection $documents): array
    {
        return $documents
            // Quello che ha già mandato lo sta controllando lo studio: non
            // è una cosa da fare per lui.
            ->filter(fn (GrantApplicationDocument $document): bool => $document->is_mandatory && $document->needsUpload())
            ->map(fn (GrantApplicationDocument $document): array => [
                'id' => $document->id,
                'application_id' => $document->grant_application_id,
                'application_code' => $document->application->code ?? null,
                'title' => $document->displayTitle(),
                'status_label' => $document->clientStatusLabel(),
                'instructions' => $document->instructionsForClient(),
                'rejection_reason' => $document->replacementReason(),
                'due_date' => $document->due_date?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Documenti dell'archivio che stanno per scadere.
     *
     * @return array<int, array<string, mixed>>
     */
    private function expiringDocuments(int $clientId): array
    {
        $days = max([0, ...app(DocumentValidity::class)->reminderDays()]);

        return ClientDocument::query()
            ->where('client_id', $clientId)
            ->expiringWithin($days)
            ->with('documentType')
            ->orderBy('expires_at')
            ->get()
            ->map(fn (ClientDocument $document): array => [
                'id' => $document->id,
                'title' => $document->title,
                'expires_at' => $document->expires_at?->toDateString(),
                'days_to_expiry' => $document->daysToExpiry(),
            ])
            ->values()
            ->all();
    }
}
