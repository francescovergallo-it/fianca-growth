<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClientArea\AlertResource;
use App\Http\Resources\ClientArea\ApplicationSummaryResource;
use App\Http\Resources\ClientArea\OpportunityResource;
use App\Models\Alert;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantOpportunity;
use App\Models\Project;
use Illuminate\Http\Request;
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
    public function index(Request $request): Response
    {
        $user = $request->user();
        $clientId = (int) $user->client_id;

        $applications = GrantApplication::query()
            ->where('client_id', $clientId)
            ->with(['program:id,name,funding_entity'])
            ->orderByDesc('updated_at')
            ->get();

        return Inertia::render('ClientArea/Home', [
            'companyName' => $user->client->company_name ?? null,

            // Prima cosa: le azioni richieste.
            'todo' => [
                'documents' => $this->pendingDocuments($clientId),
                'expiring_documents' => $this->expiringDocuments($clientId),
            ],

            'alerts' => AlertResource::collection(
                Alert::query()
                    ->visibleTo($user)
                    ->with('application:id,code')
                    ->orderByDesc('severity')
                    ->orderBy('due_date')
                    ->get()
            )->resolve(),

            'applications' => ApplicationSummaryResource::collection($applications)->resolve(),

            'opportunities' => OpportunityResource::collection(
                GrantOpportunity::query()
                    ->visibleTo($user)
                    ->with('program:id,name,funding_entity,official_url,window_closes_at')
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
     * @return array<int, array<string, mixed>>
     */
    private function pendingDocuments(int $clientId): array
    {
        return GrantApplicationDocument::query()
            ->whereHas(
                'application',
                fn ($query) => $query->where('client_id', $clientId)
            )
            ->mandatory()
            ->outstanding()
            ->with(['application:id,code', 'documentType', 'requirement'])
            ->get()
            ->map(fn (GrantApplicationDocument $document): array => [
                'id' => $document->id,
                'application_id' => $document->grant_application_id,
                'application_code' => $document->application->code ?? null,
                'title' => $document->displayTitle(),
                'status_label' => $document->clientStatusLabel(),
                'instructions' => $document->requirement->client_instructions ?? null,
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
        $days = (int) config('finanza.alerts.lead_days.document_expiry', 30);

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
