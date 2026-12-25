<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Enums\NeedCategory;
use App\Enums\OpportunityStatus;
use App\Http\Resources\ClientArea\ClientAreaResource;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantExpenseCategory;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\SignatureAsset;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\OpportunityService;
use App\Services\Grants\ProcurementService;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Area Cliente: isolamento e campi esposti.
 *
 * Questi sono i test che il committente ha chiesto esplicitamente, e sono
 * quelli che difendono la proprietà più importante di tutta la fase 4: **il
 * cliente vede i propri dati e solo i campi che qualcuno ha deciso di
 * mostrargli**.
 *
 * Il meccanismo è strutturale, non una lista di controllo: ogni risposta passa
 * da una API Resource con allowlist, e qui si attraversa ricorsivamente tutto
 * il payload Inertia per verificare che nessuna chiave vietata compaia a
 * nessun livello di annidamento, e che nessun valore riservato — piantato in
 * chiaro nel database con una sentinella riconoscibile — esca in nessuna
 * forma.
 *
 * La differenza fra i due controlli conta: il primo prende i campi esposti con
 * il nome originale, il secondo prende quelli rinominati. `internal_notes`
 * esposta come `notes_for_client` passerebbe il primo controllo e cadrebbe sul
 * secondo.
 */
class ClientAreaIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Valori riservati piantati nel database.
     *
     * Se una di queste stringhe compare in una risposta dell'Area Cliente, un
     * dato interno è uscito — con qualunque nome lo si sia chiamato.
     */
    private const SENTINELS = [
        'SENTINELLA-NOTE-INTERNE',
        'SENTINELLA-MESSAGGIO-STAFF',
        'SENTINELLA-MOTIVO-SCARTO',
        'SENTINELLA-MOTIVO-MATCHER',
        'SENTINELLA-NOTA-VERIFICA-NON-MIA',
        'SENTINELLA-ALTRO-CLIENTE',
    ];

    private User $admin;

    private Client $mine;

    private Client $other;

    private User $clientUser;

    private User $otherClientUser;

    private GrantProgram $program;

    private GrantApplication $application;

    private GrantApplication $otherApplication;

    private GrantExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->mine = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Mia',
            'company_size' => 'micro',
            'province' => 'TA',
        ]);

        $this->other = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'SENTINELLA-ALTRO-CLIENTE',
            'company_size' => 'piccola',
            'province' => 'BA',
        ]);

        $this->clientUser = User::factory()->clientUser($this->mine->id)->create([
            'must_change_password' => false,
        ]);

        /*
         * Un utente anche per l'altra azienda.
         *
         * Non e' un dettaglio di allestimento: le notifiche nascono solo se
         * l'azienda ha almeno un utente abilitato, e senza questo utente
         * mezzo test sull'isolamento delle notifiche girerebbe a vuoto.
         */
        $this->otherClientUser = User::factory()->clientUser($this->other->id)->create([
            'must_change_password' => false,
            'name' => 'SENTINELLA-ALTRO-CLIENTE',
        ]);

        $this->program = GrantProgram::factory()->create([
            'name' => 'Bando di prova',
            'funding_entity' => 'Regione Puglia',
            'need_categories' => [NeedCategory::Macchinari->value],
        ]);

        $this->category = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Investimento produttivo',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->application = $this->makeApplication($this->mine, 'PRA-MIA');
        $this->otherApplication = $this->makeApplication($this->other, 'PRA-ALTRA');
    }

    // ------------------------------------------------------------------
    // Allestimento
    // ------------------------------------------------------------------

    private function makeApplication(Client $client, string $code): GrantApplication
    {
        $application = app(GrantApplicationService::class)->create([
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
            'planned_investment_amount' => 100000,
            // Il dato interno, in chiaro: deve restare dentro.
            'internal_notes' => 'SENTINELLA-NOTE-INTERNE',
        ], $this->admin);

        return $application->refresh();
    }

    /**
     * Porta la pratica fino ad ammessa, dove il cliente carica le fatture.
     */
    private function grant(GrantApplication $application): GrantApplication
    {
        $service = app(GrantApplicationService::class);

        $service->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $service->transition($application->refresh(), Status::InPreparazione, $this->admin);

        // I documenti obbligatori si dichiarano verificati: qui interessa lo
        // stato della pratica, non il percorso documentale.
        $application->documents()->update(['status' => GrantApplicationDocument::STATUS_VERIFIED]);

        $application = $service->transition($application->fresh(), Status::Presentata, $this->admin);
        $application = $service->transition($application->refresh(), Status::InIstruttoria, $this->admin);

        $application->update(['granted_aid_amount' => 40000, 'granted_at' => now()->toDateString()]);

        return $service->transition($application->refresh(), Status::Ammessa, $this->admin)->refresh();
    }

    private function requireDocument(string $code, bool $mandatory = true): GrantDocumentRequirement
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => ucfirst(str_replace('_', ' ', $code))]
        );

        return $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => $mandatory,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'client_instructions' => 'Chiedete il preventivo al fornitore.',
            'is_active' => true,
        ]);
    }

    private function makePlan(GrantApplication $application): InvestmentPlanVersion
    {
        return app(InvestmentPlanService::class)->createVersion(
            application: $application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->category->id,
                'description' => 'Tornio',
                'planned_amount' => 100000,
            ]],
            actor: $this->admin,
        );
    }

    private function makeExpense(
        GrantApplication $application,
        ExpenseStatus $status = ExpenseStatus::Confermata,
    ): Expense {
        $expense = app(ExpenseService::class)->create(
            application: $application,
            data: [
                'grant_expense_category_id' => $this->category->id,
                'invoice_number' => 'F100',
                'invoice_date' => now()->subDays(10)->toDateString(),
                'taxable_amount' => 50000,
                'vat_amount' => 11000,
                'total_amount' => 61000,
                'notes' => 'SENTINELLA-NOTE-INTERNE',
            ],
            actor: $this->admin,
        );

        $expense->forceFill([
            'status' => $status->value,
            'discard_reason' => 'SENTINELLA-MOTIVO-SCARTO',
        ])->save();

        return $expense->refresh();
    }

    private function makeDocument(Client $client, string $code = 'visura_camerale'): ClientDocument
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => ucfirst(str_replace('_', ' ', $code))]
        );

        return app(ClientDocumentService::class)->store(
            client: $client,
            type: $type,
            file: UploadedFile::fake()->create('visura.pdf', 10, 'application/pdf'),
            data: ['title' => 'Visura '.$client->id],
            actor: $this->admin,
        );
    }

    private function sendOpportunity(Client $client): GrantOpportunity
    {
        $opportunity = GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'status' => OpportunityStatus::PropostaSistema->value,
            'score' => 8.5,
            'reasons' => ['SENTINELLA-MOTIVO-MATCHER'],
        ]);

        $service = app(OpportunityService::class);
        $service->approve($opportunity, $this->admin);

        return $service->sendToClient(
            $opportunity->refresh(),
            $this->admin,
            'Questo bando finanzia il tornio di cui avevamo parlato.'
        );
    }

    private function raiseAlert(Client $client, ?string $clientMessage): Alert
    {
        return app(AlertEngine::class)->raise(
            type: AlertType::MissingMandatoryDocuments,
            dedupeKey: 'test:'.$client->id.':'.($clientMessage === null ? 'interno' : 'cliente'),
            clientId: $client->id,
            staffMessage: 'SENTINELLA-MESSAGGIO-STAFF',
            attributes: [
                'client_message' => $clientMessage,
                'due_date' => now()->addDays(10)->toDateString(),
            ],
        );
    }

    // ------------------------------------------------------------------
    // Il controllo ricorsivo
    // ------------------------------------------------------------------

    /**
     * Estrae le props Inertia dalla risposta.
     *
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        $page = $response->viewData('page');

        $this->assertIsArray($page, 'La risposta non è una pagina Inertia.');

        return $page['props'] ?? [];
    }

    /**
     * Attraversa ricorsivamente il payload e verifica che non contenga nulla
     * di riservato.
     *
     * @param  mixed  $payload
     */
    private function assertNothingReservedLeaks($payload, string $where): void
    {
        $forbidden = ClientAreaResource::forbiddenKeys();

        /*
         * `auth.user` e le props condivise sono fuori dal perimetro: la
         * allowlist dell'utente autenticato è già verificata dai test di
         * HandleInertiaRequests, e contengono legittimamente `client_id`.
         */
        $skip = ['auth', 'flash', 'product', 'softwareOwner', 'ownerCompany', 'errors', 'ziggy'];

        $walk = function ($node, array $path) use (&$walk, $forbidden, $where, $skip): void {
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    if ($path === [] && is_string($key) && in_array($key, $skip, true)) {
                        continue;
                    }

                    if (is_string($key)) {
                        $this->assertNotContains(
                            $key,
                            $forbidden,
                            sprintf(
                                '%s espone il campo riservato «%s» in %s.',
                                $where,
                                $key,
                                implode('.', [...$path, $key]) ?: 'radice'
                            )
                        );
                    }

                    $walk($value, [...$path, (string) $key]);
                }

                return;
            }

            if (is_string($node)) {
                foreach (self::SENTINELS as $sentinel) {
                    $this->assertStringNotContainsString(
                        $sentinel,
                        $node,
                        sprintf(
                            '%s fa uscire un valore riservato (%s) in %s.',
                            $where,
                            $sentinel,
                            implode('.', $path) ?: 'radice'
                        )
                    );
                }
            }
        };

        $walk($payload, []);
    }

    // ------------------------------------------------------------------
    // Il test richiesto dal committente
    // ------------------------------------------------------------------

    /**
     * Il test automatico di isolamento, su uno scenario pieno.
     *
     * Lo scenario è volutamente carico: pratica ammessa con piano, spese
     * confermate e scartate, documenti richiesti e in archivio, avvisi con e
     * senza messaggio cliente, opportunità inviata. Un payload vuoto passerebbe
     * qualunque controllo.
     */
    public function test_nessuna_pagina_dell_area_cliente_espone_dati_riservati(): void
    {
        $this->requireDocument('preventivo');

        $application = $this->grant($this->application);
        $this->makePlan($application);
        $this->makeExpense($application, ExpenseStatus::Confermata);
        $this->makeExpense($application, ExpenseStatus::Scartata);

        $document = $this->makeDocument($this->mine);
        $document->forceFill(['verification_note' => 'SENTINELLA-NOTE-INTERNE'])->save();

        $this->sendOpportunity($this->mine);
        $this->raiseAlert($this->mine, 'Ci serve il preventivo del fornitore.');
        $this->raiseAlert($this->mine, null);

        // Lo stesso scenario sull'altro cliente: se un filtro manca, i suoi
        // dati compaiono e la sentinella li fa trovare.
        $otherGranted = $this->grant($this->otherApplication);
        $this->makePlan($otherGranted);
        $this->makeExpense($otherGranted);
        $this->makeDocument($this->other, 'bilancio');
        $this->sendOpportunity($this->other);
        $this->raiseAlert($this->other, 'SENTINELLA-ALTRO-CLIENTE');

        $pages = [
            'home' => route('client-area.index'),
            'pratica' => route('client-area.applications.show', $application->id),
            'documenti' => route('client-area.documents.index'),
            'notifiche' => route('client-area.notifications.index'),
            'guida' => route('client-area.guide.index'),
            'privacy' => route('client-area.privacy.show'),
        ];

        foreach ($pages as $name => $url) {
            $response = $this->actingAs($this->clientUser)->get($url);

            $response->assertOk();

            $this->assertNothingReservedLeaks($this->props($response), 'La pagina '.$name);
        }
    }

    /**
     * La seconda rete: la resource si rifiuta di serializzare una chiave
     * vietata anche se qualcuno la aggiunge all'allowlist.
     *
     * Questo test non verifica il prodotto, verifica il meccanismo: se un
     * giorno il controllo venisse rimosso dalla classe base, qui si vede.
     */
    public function test_una_resource_che_esponesse_un_campo_vietato_solleva_un_errore(): void
    {
        $resource = new class($this->application) extends ClientAreaResource
        {
            protected function allowed(): array
            {
                return ['id' => 1, 'internal_notes' => 'uscita per distrazione'];
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/internal_notes/');

        $resource->toArray(request());
    }

    // ------------------------------------------------------------------
    // Isolamento fra clienti
    // ------------------------------------------------------------------

    /**
     * Il guardiano: **ogni** rotta dell'Area Cliente con un parametro, su una
     * risorsa di un'altra azienda, risponde 404.
     *
     * Enumera le rotte dal router invece di elencarle: una rotta nuova entra
     * automaticamente nel test, e se il suo parametro non è fra quelli
     * mappati il test fallisce chiedendo di aggiungerlo. È lo stesso
     * meccanismo di `Security/RouteCoverageTest`, che però copre solo
     * `{project}`, `{client}` e `{grantApplication}`: l'Area Cliente non usa
     * route binding di proposito, quindi serve un guardiano suo.
     */
    public function test_ogni_rotta_dell_area_cliente_su_una_risorsa_altrui_risponde_404(): void
    {
        $otherGranted = $this->grant($this->otherApplication);
        $otherDocument = $this->makeDocument($this->other);
        $otherOpportunity = $this->sendOpportunity($this->other);

        // Le notifiche dell'altra azienda nascono dall'invio dell'opportunita'
        // appena fatto: le crea il ClientNotifier.
        $otherNotification = ClientNotification::query()
            ->where('client_id', $this->other->id)
            ->firstOrFail();

        /*
         * Un filo di conversazione dell'altra azienda.
         *
         * Le rotte dei thread sono arrivate dopo questo test, e la mappa non
         * le conosceva: il test è fallito dicendo esattamente quale parametro
         * non sapeva allestire, che è il motivo per cui l'assertArrayHasKey
         * sta lì invece di un `continue` silenzioso. Con un `continue` quelle
         * rotte sarebbero rimaste senza guardiano e il test avrebbe continuato
         * a passare.
         */
        $otherThread = app(MessageThreadService::class)->openByClient(
            $this->otherClientUser,
            'SENTINELLA-ALTRO-FILO',
            'Messaggio dell\'altra azienda.'
        );

        /*
         * Un acquisto della pratica dell'altra azienda.
         *
         * Arrivato con «Posso cambiare questo acquisto?» (27/11/2026): il test
         * è fallito chiedendo il parametro, come deve.
         */
        $otherProcurement = app(ProcurementService::class)->create($otherGranted, [
            'description' => 'SENTINELLA-ACQUISTO-ALTRUI',
        ], $this->admin);

        config(['fianca.signature_module_enabled' => true]);

        // Parametro della rotta => id di una risorsa dell'ALTRA azienda.
        $altrui = [
            'application' => $otherGranted->id,
            'document' => $otherDocument->id,
            'opportunity' => $otherOpportunity->id,
            'notification' => $otherNotification->id,
            'thread' => $otherThread->id,
            'procurement' => $otherProcurement->id,

            /*
             * Un timbro dell'altra azienda (§10). Il modulo si accende qui
             * sotto: a modulo spento il 404 arriverebbe comunque, e il
             * guardiano non verificherebbe il filtro per azienda.
             */
            'asset' => SignatureAsset::query()->create([
                'tenant_id' => 'default',
                'client_id' => $this->other->id,
                'kind' => 'timbro',
                'disk' => 'local',
                'path' => 'private/signatures/altro.enc',
                'mime_type' => 'image/png',
                'size_bytes' => 10,
                'plain_sha256' => str_repeat('0', 64),
                'uploaded_via' => 'cliente',
            ])->id,

            // «Questa spesa è ammissibile?» sulla fattura di un'altra azienda.
            'expense' => $this->makeExpense($otherGranted)->id,

            // Una riga di fattura dell'altra azienda: «a quale voce corrisponde?» (§5.3).
            'line' => ExpenseLine::query()->create([
                'expense_id' => Expense::query()->create([
                    'tenant_id' => 'default',
                    'grant_application_id' => $otherGranted->id,
                    'invoice_number' => 'SENTINELLA-FATTURA-ALTRUI',
                    'invoice_date' => '2026-03-15',
                    'taxable_amount' => 100,
                    'vat_amount' => 22,
                    'total_amount' => 122,
                    'status' => ExpenseStatus::Caricata,
                    'source' => 'manual',
                ])->id,
                'description' => 'Riga altrui',
                'quantity' => 1,
                'unit_price' => 100,
                'total' => 100,
                'vat_rate' => 22,
            ])->id,
        ];

        $verificate = 0;

        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();

            if ($name === null || ! str_starts_with($name, 'client-area.')) {
                continue;
            }

            $parametri = $route->parameterNames();

            if ($parametri === []) {
                continue;
            }

            $sostituzioni = [];

            foreach ($parametri as $parametro) {
                $this->assertArrayHasKey(
                    $parametro,
                    $altrui,
                    sprintf(
                        'La rotta %s usa il parametro «%s», che questo test non sa allestire. '
                        .'Aggiungilo alla mappa con una risorsa di un altra azienda, '
                        .'altrimenti la rotta resta senza guardiano.',
                        $name,
                        $parametro
                    )
                );

                $sostituzioni[$parametro] = $altrui[$parametro];
            }

            $metodo = in_array('GET', $route->methods(), true) ? 'get' : 'post';
            $url = route($name, $sostituzioni);

            $status = $this->actingAs($this->clientUser)->{$metodo}($url)->status();

            $this->assertSame(
                404,
                $status,
                sprintf('%s (%s) ha risposto %d su una risorsa altrui.', $name, $url, $status)
            );

            $verificate++;
        }

        // Guardia contro un filtro che non seleziona nulla.
        $this->assertGreaterThanOrEqual(4, $verificate);
    }

    /**
     * La pratica di un altro cliente non è vietata: non esiste.
     *
     * 404 e non 403 è una scelta: un 403 confermerebbe che quell'id esiste.
     */
    public function test_la_pratica_di_un_altro_cliente_non_esiste(): void
    {
        $this->actingAs($this->clientUser)
            ->get(route('client-area.applications.show', $this->otherApplication->id))
            ->assertNotFound();
    }

    public function test_il_documento_di_un_altro_cliente_non_si_scarica(): void
    {
        $document = $this->makeDocument($this->other);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.documents.download', $document->id))
            ->assertNotFound();

        // Il proprio invece sì.
        $mine = $this->makeDocument($this->mine);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.documents.download', $mine->id))
            ->assertOk();
    }

    public function test_non_si_risponde_all_opportunita_di_un_altro_cliente(): void
    {
        $opportunity = $this->sendOpportunity($this->other);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.opportunities.decide', $opportunity->id), [
                'decision' => 'accettata',
            ])
            ->assertNotFound();

        $this->assertSame(
            OpportunityStatus::InviataCliente,
            $opportunity->refresh()->status
        );
    }

    /**
     * Il requisito di una pratica altrui non si collega al proprio documento.
     *
     * È l'attacco meno ovvio: il documento è mio, la pratica no, e il
     * collegamento scriverebbe su una pratica di un'altra azienda.
     */
    public function test_non_si_collega_un_documento_al_requisito_di_un_altra_pratica(): void
    {
        $this->requireDocument('preventivo');

        // La pratica si crea DOPO il requisito, altrimenti non lo porta.
        $otherApplication = $this->makeApplication($this->other, 'PRA-ALTRA-2');

        $otherRequirement = GrantApplicationDocument::query()
            ->where('grant_application_id', $otherApplication->id)
            ->firstOrFail();

        $type = DocumentType::query()->firstOrCreate(
            ['code' => 'preventivo'],
            ['name' => 'Preventivo']
        );

        $this->actingAs($this->clientUser)
            ->post(route('client-area.documents.store'), [
                'document_type_id' => $type->id,
                'file' => UploadedFile::fake()->create('preventivo.pdf', 10, 'application/pdf'),
                'requirement_id' => $otherRequirement->id,
            ])
            ->assertSessionHasErrors('file');

        // Rifiutato prima di salvare: non resta un file senza il suo posto, e
        // il requisito dell'altra pratica è intonso.
        $this->assertDatabaseMissing('client_documents', ['client_id' => $this->mine->id]);
        $this->assertNull($otherRequirement->refresh()->client_document_id);
    }

    public function test_non_si_caricano_fatture_sulla_pratica_di_un_altro_cliente(): void
    {
        $granted = $this->grant($this->otherApplication);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.applications.expenses.store', $granted->id), [
                'files' => [UploadedFile::fake()->create('fattura.pdf', 10, 'application/pdf')],
            ])
            ->assertNotFound();

        $this->assertSame(0, $granted->expenses()->count());
    }

    // ------------------------------------------------------------------
    // Cosa il cliente NON deve vedere, anche fra i propri dati
    // ------------------------------------------------------------------

    /**
     * Un avviso senza messaggio per il cliente non gli arriva.
     *
     * «Pratica ferma da 50 giorni» è un avviso per lo studio: al cliente
     * produce ansia senza dargli niente da fare, e spesso la causa è l'ente.
     */
    public function test_un_avviso_senza_messaggio_cliente_non_compare(): void
    {
        $this->raiseAlert($this->mine, null);
        $visibile = $this->raiseAlert($this->mine, 'Ci serve la visura aggiornata.');

        $response = $this->actingAs($this->clientUser)->get(route('client-area.index'));

        $alerts = $this->props($response)['alerts'];

        $this->assertCount(1, $alerts);
        $this->assertSame($visibile->id, $alerts[0]['id']);
        $this->assertSame('Ci serve la visura aggiornata.', $alerts[0]['message']);
    }

    /**
     * Un'opportunità non ancora approvata e inviata non si vede.
     *
     * È la proprietà che protegge la credibilità dello studio: il cliente non
     * vede nulla che una persona non abbia letto e scritto per lui.
     */
    public function test_un_opportunita_non_inviata_non_compare(): void
    {
        GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->mine->id,
            'grant_program_id' => $this->program->id,
            'status' => OpportunityStatus::PropostaSistema->value,
            'score' => 9.9,
            'reasons' => ['SENTINELLA-MOTIVO-MATCHER'],
        ]);

        $response = $this->actingAs($this->clientUser)->get(route('client-area.index'));

        $this->assertSame([], $this->props($response)['opportunities']);
    }

    /**
     * Il punteggio del matcher non esce nemmeno sull'opportunità inviata.
     */
    public function test_il_punteggio_del_matcher_non_arriva_al_cliente(): void
    {
        $this->sendOpportunity($this->mine);

        $response = $this->actingAs($this->clientUser)->get(route('client-area.index'));

        $opportunity = $this->props($response)['opportunities'][0];

        $this->assertArrayNotHasKey('score', $opportunity);
        $this->assertArrayNotHasKey('reasons', $opportunity);
        $this->assertSame(
            'Questo bando finanzia il tornio di cui avevamo parlato.',
            $opportunity['message']
        );
    }

    /**
     * Il percorso del file su disco non esce: è l'informazione che serve a
     * provare un accesso diretto allo storage.
     */
    public function test_i_percorsi_su_disco_non_escono(): void
    {
        $this->makeDocument($this->mine);

        $response = $this->actingAs($this->clientUser)->get(route('client-area.documents.index'));

        $document = $this->props($response)['documents'][0];

        $this->assertArrayNotHasKey('path', $document);
        $this->assertArrayNotHasKey('disk', $document);
        $this->assertArrayNotHasKey('file_hash', $document);
    }

    // ------------------------------------------------------------------
    // Il cliente non entra nelle pagine interne
    // ------------------------------------------------------------------

    public function test_il_cliente_non_apre_le_pagine_interne(): void
    {
        $interne = [
            route('clients.index'),
            route('clients.show', $this->mine->id),
            route('grant-applications.index'),
            route('grant-applications.show', $this->application->id),
            route('alerts.index'),
            route('users.index'),
            route('dashboard'),
        ];

        foreach ($interne as $url) {
            $status = $this->actingAs($this->clientUser)->get($url)->status();

            $this->assertSame(403, $status, $url.' ha risposto '.$status.' invece di 403.');
        }
    }

    public function test_un_operatore_non_entra_nell_area_cliente(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('client-area.index'))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Quello che il cliente deve poter fare
    // ------------------------------------------------------------------

    /**
     * Il documento caricato dal cliente soddisfa il requisito ma NON risulta
     * verificato: la verifica è l'atto con cui lo studio si assume la
     * responsabilità, e non può essere un'autocertificazione.
     */
    public function test_il_documento_caricato_dal_cliente_resta_da_verificare(): void
    {
        $requirement = $this->requireDocument('preventivo');

        // La pratica si ricrea per avere il requisito fra i suoi documenti.
        $application = $this->makeApplication($this->mine, 'PRA-NUOVA');

        $row = $application->documents()
            ->where('grant_document_requirement_id', $requirement->id)
            ->firstOrFail();

        $type = DocumentType::query()->where('code', 'preventivo')->firstOrFail();

        $this->actingAs($this->clientUser)
            ->post(route('client-area.documents.store'), [
                'document_type_id' => $type->id,
                'file' => UploadedFile::fake()->create('preventivo.pdf', 10, 'application/pdf'),
                'requirement_id' => $row->id,
            ])
            ->assertRedirect();

        $row->refresh();

        $this->assertNotNull($row->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_PROVIDED, $row->status);
        $this->assertNotSame(GrantApplicationDocument::STATUS_VERIFIED, $row->status);

        $this->assertSame(
            ClientDocument::SOURCE_CLIENT,
            ClientDocument::query()->findOrFail($row->client_document_id)->source
        );
    }

    /**
     * Un PDF che non è una fattura elettronica non viene scartato: si registra
     * una spesa senza importi e la completa l'operatore.
     *
     * Dire «formato non valido» a un cliente il cui fornitore gli ha mandato
     * un PDF lo lascerebbe senza niente da fare.
     */
    public function test_una_fattura_non_leggibile_diventa_una_spesa_da_completare(): void
    {
        $application = $this->grant($this->application);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.applications.expenses.store', $application->id), [
                'files' => [UploadedFile::fake()->create('fattura.pdf', 20, 'application/pdf')],
            ])
            ->assertRedirect();

        $expense = $application->expenses()->firstOrFail();

        $this->assertSame(Expense::SOURCE_CLIENT, $expense->source);
        $this->assertSame(ExpenseStatus::Caricata, $expense->status);

        /*
         * Nessun importo e nessun capitolo.
         *
         * La colonna ha default 0 e non null, quindi si verifica lo zero: una
         * spesa senza dati non deve spostare la bussola, e senza capitolo non
         * entra in nessun totale per capitolo.
         */
        $this->assertSame(0.0, (float) $expense->taxable_amount);
        $this->assertNull($expense->grant_expense_category_id);
        $this->assertNotNull($expense->path);
    }

    /**
     * La home dice cosa serve, e quando non serve niente lo dice.
     */
    public function test_la_home_elenca_i_documenti_che_mancano(): void
    {
        $this->requireDocument('preventivo');
        $application = $this->makeApplication($this->mine, 'PRA-TODO');

        $response = $this->actingAs($this->clientUser)->get(route('client-area.index'));

        $todo = $this->props($response)['todo']['documents'];

        $this->assertNotEmpty($todo);
        $this->assertSame($application->code, $todo[0]['application_code']);
        $this->assertSame('Chiedete il preventivo al fornitore.', $todo[0]['instructions']);
    }

    /**
     * La bussola del cliente unisce confermato e in verifica in un numero.
     *
     * La distinzione è lavoro dello studio: mostrarla porterebbe il cliente a
     * chiedere perché le sue fatture non sono ancora confermate, che è una
     * domanda sul nostro processo e non sul suo progetto.
     */
    public function test_la_bussola_del_cliente_non_distingue_confermato_e_in_verifica(): void
    {
        $application = $this->grant($this->application);
        $this->makePlan($application);
        $this->makeExpense($application, ExpenseStatus::Confermata);
        $this->makeExpense($application, ExpenseStatus::DaVerificare);

        $response = $this->actingAs($this->clientUser)
            ->get(route('client-area.applications.show', $application->id));

        $compass = $this->props($response)['compass'];

        $this->assertSame(100000.0, $compass['spent']);
        $this->assertArrayNotHasKey('confirmed', $compass);
        $this->assertArrayNotHasKey('pending', $compass);
    }

    // ------------------------------------------------------------------
    // Un documento che scade non entra senza la sua data
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $dati
     */
    private function caricaTipo(DocumentType $tipo, array $dati = []): TestResponse
    {
        return $this->actingAs($this->clientUser)->post(route('client-area.documents.store'), [
            'document_type_id' => $tipo->id,
            'file' => UploadedFile::fake()->create('documento.pdf', 10, 'application/pdf'),
        ] + $dati);
    }

    public function test_il_cliente_indica_la_data_dei_documenti_che_scadono_a_giorni(): void
    {
        $visura = DocumentType::factory()->create([
            'name' => 'Visura di prova',
            'default_validity_days' => 180,
            'expiry_source' => DocumentType::EXPIRY_FIXED_DAYS,
        ]);

        $this->caricaTipo($visura)->assertSessionHasErrors('document_date');
        $this->caricaTipo($visura, ['document_date' => '20260-01-10'])->assertSessionHasErrors('document_date');
        $this->caricaTipo($visura, ['document_date' => now()->addDays(3)->toDateString()])->assertSessionHasErrors('document_date');
        $this->assertSame(0, ClientDocument::query()->where('document_type_id', $visura->id)->count());

        $this->caricaTipo($visura, ['document_date' => now()->subDays(10)->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame(
            now()->addDays(170)->toDateString(),
            ClientDocument::query()->where('document_type_id', $visura->id)->sole()->expires_at?->toDateString()
        );
    }

    public function test_il_cliente_trascrive_la_scadenza_scritta_sul_documento(): void
    {
        $identita = DocumentType::factory()->create([
            'name' => 'Documento di prova',
            'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
        ]);

        $this->caricaTipo($identita)->assertSessionHasErrors('expires_at');

        $scadenza = now()->addYear()->toDateString();
        $this->caricaTipo($identita, ['expires_at' => $scadenza])->assertSessionHasNoErrors();
        $this->assertSame(
            $scadenza,
            ClientDocument::query()->where('document_type_id', $identita->id)->sole()->expires_at?->toDateString()
        );

        $this->caricaTipo($identita, ['has_no_expiry' => true])->assertSessionHasNoErrors();
    }
}
