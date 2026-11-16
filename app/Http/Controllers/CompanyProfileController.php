<?php

namespace App\Http\Controllers;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientStateAid;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\CompanyProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Scheda azienda: bilanci, dimensione d'impresa, registro aiuti, plafond.
 *
 * I due calcoli di questa pagina — dimensione d'impresa e plafond de minimis —
 * non sono decisioni: sono avvisi con un numero. La pagina lo dice
 * esplicitamente, perché un numero presentato come definitivo verrebbe usato
 * come tale.
 */
class CompanyProfileController extends Controller
{
    public function __construct(
        private readonly CompanyProfileService $profile,
        private readonly ClientDocumentService $documents,
    ) {}

    public function show(Request $request, Client $client): Response
    {
        Gate::authorize('view', $client);

        $client->load([
            'financials.sourceDocument',
            'stateAids.application:id,code',
            'grantApplications:id,client_id,code,status,granted_aid_amount',
        ]);

        return Inertia::render('Clients/Profile/Show', [
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
                'vat_number' => $client->vat_number,
                'ateco_code' => $client->ateco_code,
                'ateco_description' => $client->ateco_description,

                // Il valore DICHIARATO in anagrafica, distinto da quello
                // calcolato: ammette anche «startup», che non è una
                // dimensione ma una situazione d'impresa.
                'company_size_declared' => $client->company_size,

                'company_size_computed' => $client->company_size_computed,
                'company_size_computed_label' => $client->company_size_computed === null
                    ? null
                    : (CompanySizeClass::tryFrom($client->company_size_computed)?->label()),
                'company_size_computed_year' => $client->company_size_computed_year,
                'company_size_verified' => $client->company_size_verified_by_operator,
                'company_size_verified_at' => $client->company_size_verified_at?->toDateTimeString(),
                'company_size_note' => $client->company_size_note,
                'external_ref' => $client->external_ref,
            ],

            'financials' => $client->financials->map(fn (ClientFinancial $row): array => [
                'id' => $row->id,
                'year' => $row->year,
                'revenue' => $row->revenue,
                'balance_sheet_total' => $row->balance_sheet_total,
                'employees_ula' => $row->employees_ula,
                'net_profit' => $row->net_profit,
                'source' => $row->source,
                'needs_confirmation' => $row->needsConfirmation(),
                'usable_for_sizing' => $row->isUsableForSizing(),
                'source_document_title' => $row->sourceDocument?->title,
                'notes' => $row->notes,
            ])->values()->all(),

            'sizeComputation' => $this->profile->computeCompanySize($client),

            'deMinimis' => $this->profile->deMinimisStatus($client),

            'stateAids' => $client->stateAids->map(fn (ClientStateAid $aid): array => [
                'id' => $aid->id,
                'authority' => $aid->authority,
                'measure_name' => $aid->measure_name,
                'aid_scheme' => $aid->aid_scheme->value,
                'aid_scheme_label' => $aid->aid_scheme->label(),
                'sector_label' => $aid->sectorLabel(),
                'granted_at' => $aid->granted_at->toDateString(),
                'amount' => $aid->amount,
                'source' => $aid->source,
                'rna_reference' => $aid->rna_reference,
                'application_code' => $aid->application?->code,
                'notes' => $aid->notes,
            ])->values()->all(),

            'applications' => $client->grantApplications->map(fn ($application): array => [
                'id' => $application->id,
                'code' => $application->code,
                'status_label' => $application->status->label(),
                'granted_aid_amount' => $application->granted_aid_amount,
            ])->values()->all(),

            'expiringDocuments' => $this->documents->expiringDocuments($client)
                ->map(fn ($document): array => [
                    'id' => $document->id,
                    'title' => $document->title,
                    'expires_at' => $document->expires_at?->toDateString(),
                    'days_to_expiry' => $document->daysToExpiry(),
                ])->values()->all(),

            'options' => [
                'aid_schemes' => AidScheme::options(),
                'sectors' => ClientStateAid::sectorOptions(),
                'sources' => [
                    ClientStateAid::SOURCE_MANUAL => 'Dichiarato',
                    ClientStateAid::SOURCE_RNA => 'Registro Nazionale Aiuti',
                ],
            ],

            'can' => [
                'manage' => Gate::allows('update', $client),
            ],
        ]);
    }

    public function storeFinancial(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:1900', 'max:2100'],
            'revenue' => ['nullable', 'numeric', 'min:0'],
            'balance_sheet_total' => ['nullable', 'numeric', 'min:0'],
            // Decimale: i part-time contano in frazione, e arrotondare a
            // intero spingerebbe un'azienda nella classe sbagliata.
            'employees_ula' => ['nullable', 'numeric', 'min:0'],
            'net_profit' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->profile->upsertFinancial(
            $client,
            (int) $validated['year'],
            $validated,
            $request->user()
        );

        return back()->with('success', 'Dati di bilancio salvati. La dimensione è stata ricalcolata.');
    }

    public function confirmFinancial(
        Request $request,
        Client $client,
        ClientFinancial $financial
    ): RedirectResponse {
        Gate::authorize('update', $client);

        abort_unless((int) $financial->client_id === (int) $client->id, 404);

        $this->profile->confirmFinancial($financial, $request->user());

        return back()->with('success', 'Dato confermato.');
    }

    public function confirmCompanySize(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->profile->confirmCompanySize($client, $request->user(), $validated['note'] ?? null);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Dimensione d\'impresa verificata.');
    }

    public function storeStateAid(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'authority' => ['required', 'string', 'max:255'],
            'measure_name' => ['required', 'string', 'max:255'],
            'aid_scheme' => ['required', Rule::enum(AidScheme::class)],
            'de_minimis_sector' => ['required', Rule::in(array_keys(ClientStateAid::sectorOptions()))],
            'granted_at' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0'],
            'source' => ['required', Rule::in([ClientStateAid::SOURCE_MANUAL, ClientStateAid::SOURCE_RNA])],
            'rna_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // La pratica collegata deve essere di QUESTO cliente: un aiuto
            // attribuito alla pratica di un'altra azienda falserebbe due
            // plafond insieme.
            'grant_application_id' => [
                'nullable',
                'integer',
                Rule::exists('grant_applications', 'id')->where('client_id', $client->id),
            ],
        ], [
            'grant_application_id.exists' => "La pratica indicata non appartiene a quest'azienda.",
        ]);

        $this->profile->recordStateAid($client, $validated, $request->user());

        return back()->with('success', 'Aiuto registrato.');
    }

    public function destroyStateAid(Client $client, ClientStateAid $stateAid): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $stateAid->client_id === (int) $client->id, 404);

        $stateAid->delete();

        return back()->with('success', 'Aiuto rimosso dal registro.');
    }
}
