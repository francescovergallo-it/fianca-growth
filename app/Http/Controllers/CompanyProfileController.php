<?php

namespace App\Http\Controllers;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientFinancial;
use App\Models\ClientStateAid;
use App\Models\DocumentType;
use App\Rules\FourDigitYear;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\BalanceSheetImporter;
use App\Services\Grants\CompanyProfileService;
use App\Services\Grants\CompanyStructureService;
use App\Services\Grants\Fit\SizeDoubt;
use App\Services\Grants\StateAidLedger;
use App\Support\ItalianNumber;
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
        private readonly BalanceSheetImporter $balanceSheets,
        private readonly StateAidLedger $aidLedger,
        private readonly CompanyStructureService $structure,
        private readonly DocumentRequestService $documentRequests,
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
            'size_doubt' => app(SizeDoubt::class)->for($client),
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

            /*
             * La capienza: quanto ogni misura pesa, e cosa resterebbe
             * concedendo anche le domande in corso.
             *
             * E' la domanda vera - «se chiedo anche questa, ci sta?» - e a
             * mano nessuno la rifa' ogni volta.
             */
            'capacity' => $this->aidLedger->capacity($client),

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

            /*
             * I bilanci in archivio, per leggerli con l'AI.
             *
             * Dai documenti gia' caricati e non da un file nuovo: il bilancio
             * serve anche ad altro, e caricarlo una seconda volta solo per
             * leggerlo creerebbe due copie di cui una scollegata
             * dall'archivio.
             */
            'balanceDocuments' => $client->clientDocuments()
                ->whereHas('documentType', fn ($q) => $q->where('code', 'bilancio'))
                ->orderByDesc('reference_year')
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'title', 'reference_year', 'original_filename'])
                ->map(fn (ClientDocument $document): array => [
                    'id' => $document->id,
                    'title' => $document->title ?: $document->original_filename,
                    'year' => $document->reference_year,
                ])
                ->values()
                ->all(),

            /*
             * Soggetti e partecipazioni.
             *
             * Stanno sulla scheda azienda e non in una pagina a parte perche'
             * rispondono alla stessa domanda delle altre sezioni - chi e'
             * questa impresa - e perche' la scadenza di un documento
             * d'identita' va vista accanto alla dimensione e al plafond: sono
             * i tre motivi per cui una domanda si blocca.
             */
            'structure' => $this->structure->summary($client),

            /*
             * Il registro delle richieste: cosa e' stato chiesto e quando.
             *
             * Sulla scheda e non in una pagina a parte perche' la domanda a
             * cui risponde - «perche' questa pratica e' ferma» - si fa
             * guardando l'azienda, non cercando un registro.
             */
            'documentRequests' => $this->documentRequests->summary($client),

            'documentTypes' => DocumentType::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(['id', 'name'])
                ->map(fn (DocumentType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                ])->values()->all(),

            /*
             * Le altre aziende in anagrafica, per collegare una partecipata.
             *
             * Senza il collegamento la partecipazione resta una riga di testo
             * che non alimenta nessun calcolo; l'elenco serve a non costringere
             * a ricopiare il nome.
             */
            'linkableClients' => Client::query()
                ->whereKeyNot($client->id)
                ->orderBy('company_name')
                ->limit(500)
                ->get(['id', 'company_name', 'vat_number'])
                ->map(fn (Client $other): array => [
                    'id' => $other->id,
                    'company_name' => $other->company_name,
                    'vat_number' => $other->vat_number,
                ])->values()->all(),

            /*
             * I documenti in archivio, per agganciare la carta d'identita' o
             * il documento da cui viene il dato.
             */
            'archiveDocuments' => $client->clientDocuments()
                ->current()
                ->orderByDesc('id')
                ->limit(100)
                ->get(['id', 'title', 'original_filename'])
                ->map(fn (ClientDocument $document): array => [
                    'id' => $document->id,
                    'title' => $document->title ?: $document->original_filename,
                ])->values()->all(),

            'aiConsent' => (bool) $client->ai_processing_consent,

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

        // Gli importi di bilancio si scrivono all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), [
            'revenue',
            'balance_sheet_total',
            'net_profit',
        ]));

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

    /**
     * Legge i dati di bilancio da un documento gia' caricato.
     *
     * Dal documento in archivio e non da un file nuovo: il bilancio e' un
     * documento dell'azienda che serve anche ad altro, e caricarlo una
     * seconda volta solo per leggerlo creerebbe due copie di cui una
     * scollegata dall'archivio.
     *
     * Un esercizio gia' CONFERMATO non viene sovrascritto: le differenze si
     * segnalano. Sostituire un numero verificato con uno letto da un modello
     * cambierebbe la classe dimensionale senza che nessuno l'abbia deciso.
     */
    public function extractFinancials(
        Request $request,
        Client $client,
        ClientDocument $clientDocument,
    ): RedirectResponse {
        Gate::authorize('update', $client);

        /*
         * Che il documento sia di QUESTA azienda lo garantisce
         * `scopeBindings()` sul gruppo di rotte: il parametro si chiama
         * `clientDocument` proprio perche' la relazione `clientDocuments()`
         * esista e il binding resti ristretto. Un documento di un'altra
         * azienda non arriva qui: risponde 404.
         */
        $document = $clientDocument;

        try {
            $esito = $this->balanceSheets->import($client, $document, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $scritti = [...$esito['created'], ...$esito['updated']];

        if ($scritti === [] && $esito['protected'] === []) {
            return back()->with(
                'error',
                'Nessun esercizio leggibile nel documento. Inserisci i dati a mano: '
                .'fatturato, totale attivo e ULA sono i tre valori che determinano la '
                .'classe dimensionale.'
            );
        }

        $messaggio = $scritti !== []
            ? sprintf(
                'Letti gli esercizi %s. DA CONFERMARE: finché non lo sono, non vengono '
                .'usati per la classe dimensionale.',
                implode(', ', $scritti)
            )
            : 'Nessun esercizio nuovo da scrivere.';

        foreach ($esito['protected'] as $protetto) {
            $messaggio .= sprintf(
                ' Esercizio %d già confermato e NON sovrascritto: nel documento %s.',
                $protetto['year'],
                implode('; ', $protetto['differences'])
            );
        }

        return back()->with(
            $esito['protected'] !== [] ? 'warning' : 'success',
            $messaggio
        );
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

        // L'importo dell'aiuto si scrive all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $validated = $request->validate([
            'authority' => ['required', 'string', 'max:255'],
            'measure_name' => ['required', 'string', 'max:255'],
            'aid_scheme' => ['required', Rule::enum(AidScheme::class)],
            'de_minimis_sector' => ['required', Rule::in(array_keys(ClientStateAid::sectorOptions()))],
            'granted_at' => ['required', 'date', new FourDigitYear],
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
