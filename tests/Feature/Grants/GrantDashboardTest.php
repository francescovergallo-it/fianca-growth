<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\OpportunityStatus;
use App\Enums\RuleSeverity;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Cruscotto di finanza agevolata.
 *
 * La proprietà che questi test difendono sopra ogni altra: **un numero
 * aggregato è comunque un dato su quelle pratiche**. Un editor assegnato
 * all'azienda A non deve vedere «12 pratiche aperte» quando le sue sono tre,
 * perché quel 12 gli dice quante pratiche ha lo studio, e il totale degli
 * importi gli dice quanto fattura.
 *
 * È un errore facile e invisibile: un widget nuovo scritto senza
 * `visibleTo()` mostra numeri più grandi, e numeri più grandi non sembrano
 * sbagliati. Per questo lo scenario di base ha **due aziende** e ogni test
 * controlla entrambi i lati.
 */
class GrantDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editorA;

    private User $viewerA;

    private Client $a;

    private Client $b;

    private GrantProgram $program;

    private GrantExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->a = $this->makeClient('Azienda A');
        $this->b = $this->makeClient('Azienda B');

        $this->editorA = $this->makeStaffAssignedTo($this->a, 'editor');
        $this->viewerA = $this->makeStaffAssignedTo($this->a, 'viewer');

        $this->program = GrantProgram::factory()->create([
            'name' => 'Bando macchinari',
            'funding_entity' => 'Regione Puglia',
        ]);

        $this->category = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Investimento produttivo',
            'sort_order' => 0,
            'is_active' => true,
        ]);
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    private function makeStaffAssignedTo(Client $client, string $role): User
    {
        $user = $role === 'editor'
            ? User::factory()->editor()->create(['must_change_password' => false])
            : User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $user->id,
            'client_id' => $client->id,
            'assigned_by' => $this->admin->id,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeApplication(Client $client, string $code, array $overrides = []): GrantApplication
    {
        return app(GrantApplicationService::class)->create(array_merge([
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
            'planned_investment_amount' => 100000,
            'requested_aid_amount' => 40000,
        ], $overrides), $this->admin)->refresh();
    }

    private function dashboard(): GrantDashboardService
    {
        return app(GrantDashboardService::class);
    }

    private function makeDocument(Client $client, string $code, ?string $expiresAt = null): ClientDocument
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => ucfirst(str_replace('_', ' ', $code))]
        );

        $document = app(ClientDocumentService::class)->store(
            client: $client,
            type: $type,
            file: UploadedFile::fake()->create($code.'.pdf', 10, 'application/pdf'),
            data: ['title' => ucfirst($code).' di '.$client->company_name],
            actor: $this->admin,
        );

        if ($expiresAt !== null) {
            $document->forceFill(['expires_at' => $expiresAt])->save();
        }

        return $document->refresh();
    }

    private function makeExpense(GrantApplication $application, ExpenseStatus $status, ?int $categoryId = null): Expense
    {
        $expense = app(ExpenseService::class)->create(
            application: $application,
            data: [
                'grant_expense_category_id' => $categoryId,
                'invoice_number' => 'F'.random_int(1000, 9999),
                'invoice_date' => now()->subDays(5)->toDateString(),
                'taxable_amount' => 10000,
                'vat_amount' => 2200,
                'total_amount' => 12200,
            ],
            actor: $this->admin,
        );

        $expense->forceFill(['status' => $status->value])->save();

        return $expense->refresh();
    }

    /**
     * Un'opportunita' per azienda e per bando.
     *
     * `$program` e' un parametro perche' la tabella ha un vincolo di unicita'
     * su (cliente, bando): la stessa azienda non puo' avere due opportunita'
     * sullo stesso bando, ed e' giusto cosi'. Per avere due opportunita' su
     * un'azienda servono due bandi.
     */
    private function makeOpportunity(
        Client $client,
        OpportunityStatus $status,
        ?GrantProgram $program = null,
    ): GrantOpportunity {
        return GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => ($program ?? $this->program)->id,
            'status' => $status->value,
            'score' => 8.0,
            'reasons' => ['motivo interno'],
        ]);
    }

    // ------------------------------------------------------------------
    // Accesso
    // ------------------------------------------------------------------

    public function test_lo_staff_apre_il_cruscotto(): void
    {
        foreach ([$this->admin, $this->editorA, $this->viewerA] as $user) {
            $this->actingAs($user)
                ->get(route('grants.dashboard'))
                ->assertOk();
        }
    }

    public function test_il_cliente_non_apre_il_cruscotto(): void
    {
        $clientUser = User::factory()->clientUser($this->a->id)->create([
            'must_change_password' => false,
        ]);

        $this->actingAs($clientUser)
            ->get(route('grants.dashboard'))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Isolamento dei numeri aggregati
    // ------------------------------------------------------------------

    /**
     * Il conteggio per stato è filtrato.
     */
    public function test_le_pratiche_per_stato_sono_filtrate_sui_clienti_assegnati(): void
    {
        $this->makeApplication($this->a, 'A-1');
        $this->makeApplication($this->a, 'A-2');
        $this->makeApplication($this->b, 'B-1');

        $admin = collect($this->dashboard()->applicationsByStatus($this->admin));
        $editor = collect($this->dashboard()->applicationsByStatus($this->editorA));

        $this->assertSame(3, $admin->sum('total'));
        $this->assertSame(2, $editor->sum('total'));
    }

    /**
     * Gli importi totali sono filtrati.
     *
     * È il numero che più di tutti non deve uscire: la somma dei concessi su
     * tutti i clienti dice a un operatore quanto vale il portafoglio dello
     * studio.
     */
    public function test_gli_importi_sono_filtrati_sui_clienti_assegnati(): void
    {
        $this->makeApplication($this->a, 'A-1')->update([
            'granted_aid_amount' => 40000,
            'disbursed_aid_amount' => 10000,
        ]);

        $this->makeApplication($this->b, 'B-1')->update([
            'granted_aid_amount' => 500000,
            'disbursed_aid_amount' => 250000,
        ]);

        $admin = $this->dashboard()->amounts($this->admin);
        $editor = $this->dashboard()->amounts($this->editorA);

        $this->assertSame(540000.0, $admin['granted']);
        $this->assertSame(40000.0, $editor['granted']);

        // Da incassare: concesso meno erogato.
        $this->assertSame(30000.0, $editor['to_be_disbursed']);
    }

    /**
     * Un erogato superiore al concesso non produce un «da incassare» negativo.
     *
     * È un errore di inserimento, e mostrarlo come «-3.000 da incassare» non
     * aiuterebbe a trovarlo.
     */
    public function test_il_da_incassare_non_e_mai_negativo(): void
    {
        $this->makeApplication($this->a, 'A-1')->update([
            'granted_aid_amount' => 10000,
            'disbursed_aid_amount' => 13000,
        ]);

        $this->assertSame(0.0, $this->dashboard()->amounts($this->editorA)['to_be_disbursed']);
    }

    public function test_i_documenti_da_verificare_sono_filtrati(): void
    {
        $this->makeDocument($this->a, 'visura_camerale');
        $this->makeDocument($this->b, 'bilancio');

        $this->assertSame(2, $this->dashboard()->documentsToVerify($this->admin)['total']);
        $this->assertSame(1, $this->dashboard()->documentsToVerify($this->editorA)['total']);

        // E nelle righe non compare l'azienda che non si vede.
        $rows = collect($this->dashboard()->documentsToVerify($this->editorA)['rows']);

        $this->assertSame(['Azienda A'], $rows->pluck('client_name')->unique()->all());
    }

    public function test_le_fatture_da_confermare_sono_filtrate(): void
    {
        $appA = $this->makeApplication($this->a, 'A-1');
        $appB = $this->makeApplication($this->b, 'B-1');

        $this->makeExpense($appA, ExpenseStatus::DaVerificare, $this->category->id);
        $this->makeExpense($appB, ExpenseStatus::DaVerificare, $this->category->id);
        // Una confermata non è lavoro da fare.
        $this->makeExpense($appA, ExpenseStatus::Confermata, $this->category->id);

        $this->assertSame(2, $this->dashboard()->expensesToConfirm($this->admin)['total']);
        $this->assertSame(1, $this->dashboard()->expensesToConfirm($this->editorA)['total']);
    }

    /**
     * Le spese senza capitolo si contano a parte: bloccano la rendicontazione.
     */
    public function test_le_spese_senza_capitolo_si_contano_a_parte(): void
    {
        $app = $this->makeApplication($this->a, 'A-1');

        $this->makeExpense($app, ExpenseStatus::Caricata, null);
        $this->makeExpense($app, ExpenseStatus::DaVerificare, $this->category->id);

        $result = $this->dashboard()->expensesToConfirm($this->editorA);

        $this->assertSame(2, $result['total']);
        $this->assertSame(1, $result['without_category']);
    }

    public function test_gli_avvisi_per_severita_sono_filtrati(): void
    {
        foreach ([$this->a, $this->b] as $client) {
            app(AlertEngine::class)->raise(
                type: AlertType::MissingMandatoryDocuments,
                dedupeKey: 'test:'.$client->id,
                clientId: $client->id,
                staffMessage: 'Interno',
                attributes: ['severity' => RuleSeverity::Blocking->value],
            );
        }

        $bloccanti = fn (User $user): int => collect($this->dashboard()->alertsBySeverity($user))
            ->firstWhere('severity', RuleSeverity::Blocking->value)['total'];

        $this->assertSame(2, $bloccanti($this->admin));
        $this->assertSame(1, $bloccanti($this->editorA));
    }

    /**
     * Le severità ci sono tutte e tre, anche a zero.
     *
     * Una severità assente dall'elenco si legge come «non esiste questa
     * categoria», e la differenza fra «zero bloccanti» e «non lo so» conta.
     */
    public function test_le_severita_compaiono_tutte_anche_a_zero(): void
    {
        $rows = collect($this->dashboard()->alertsBySeverity($this->admin));

        $this->assertCount(3, $rows);
        $this->assertSame(0, $rows->sum('total'));
    }

    public function test_le_opportunita_da_valutare_sono_filtrate(): void
    {
        $this->makeOpportunity($this->a, OpportunityStatus::PropostaSistema);
        $this->makeOpportunity($this->b, OpportunityStatus::PropostaSistema);

        $this->assertSame(2, $this->dashboard()->opportunitiesToApprove($this->admin)['total']);
        $this->assertSame(1, $this->dashboard()->opportunitiesToApprove($this->editorA)['total']);
    }

    /**
     * Un'opportunità approvata e non inviata è lavoro fermo: si conta.
     *
     * Una già inviata al cliente no: il lavoro adesso è suo.
     */
    public function test_le_opportunita_approvate_ma_non_inviate_contano_come_lavoro_fermo(): void
    {
        // Tre bandi diversi: il vincolo di unicita' impedisce due
        // opportunita' sulla stessa azienda per lo stesso bando.
        $secondo = GrantProgram::factory()->create(['name' => 'Bando digitale']);
        $terzo = GrantProgram::factory()->create(['name' => 'Bando formazione']);

        $this->makeOpportunity($this->a, OpportunityStatus::PropostaSistema);
        $this->makeOpportunity($this->a, OpportunityStatus::ApprovataStaff, $secondo);
        // Questa e' gia' partita: il lavoro adesso e' del cliente.
        $this->makeOpportunity($this->a, OpportunityStatus::InviataCliente, $terzo);

        $this->assertSame(2, $this->dashboard()->opportunitiesToApprove($this->editorA)['total']);
    }

    // ------------------------------------------------------------------
    // Scadenze
    // ------------------------------------------------------------------

    public function test_le_scadenze_arrivano_da_fonti_diverse_in_un_elenco_solo(): void
    {
        $app = $this->makeApplication($this->a, 'A-1');

        // Portata in uno stato aperto con una scadenza vicina.
        $app->forceFill([
            'status' => Status::InRealizzazione->value,
            'final_reporting_due_date' => now()->addDays(10)->toDateString(),
        ])->save();

        $this->program->update(['window_closes_at' => now()->addDays(20)->toDateString()]);

        $this->makeDocument($this->a, 'visura_camerale', now()->addDays(5)->toDateString());

        $rows = collect($this->dashboard()->deadlines($this->editorA, 30));

        $this->assertSame(
            ['Documento in scadenza', 'Rendiconto finale', 'Chiusura sportello'],
            $rows->pluck('kind')->all(),
            'Le scadenze devono essere ordinate per data, non per tipo.'
        );
    }

    /**
     * Le scadenze passate ci sono, marcate.
     *
     * Una scadenza passata e non gestita è il motivo per cui si guarda un
     * cruscotto: nasconderla lo rende inutile.
     */
    public function test_le_scadenze_passate_compaiono_con_i_giorni_negativi(): void
    {
        $app = $this->makeApplication($this->a, 'A-1');

        $app->forceFill([
            'status' => Status::InRealizzazione->value,
            'final_reporting_due_date' => now()->subDays(5)->toDateString(),
        ])->save();

        $row = collect($this->dashboard()->deadlines($this->editorA, 30))->firstWhere('kind', 'Rendiconto finale');

        $this->assertNotNull($row);
        $this->assertLessThan(0, $row['days']);
    }

    public function test_le_scadenze_di_un_altra_azienda_non_compaiono(): void
    {
        $appB = $this->makeApplication($this->b, 'B-1');

        $appB->forceFill([
            'status' => Status::InRealizzazione->value,
            'final_reporting_due_date' => now()->addDays(10)->toDateString(),
        ])->save();

        $this->makeDocument($this->b, 'bilancio', now()->addDays(5)->toDateString());

        $rows = collect($this->dashboard()->deadlines($this->editorA, 30));

        $this->assertSame([], $rows->pluck('subject')->filter()->unique()->all());
    }

    /**
     * Una pratica chiusa non porta scadenze.
     */
    public function test_una_pratica_chiusa_non_porta_scadenze(): void
    {
        $app = $this->makeApplication($this->a, 'A-1');

        $app->forceFill([
            'status' => Status::Chiusa->value,
            'final_reporting_due_date' => now()->addDays(10)->toDateString(),
        ])->save();

        $this->assertSame([], $this->dashboard()->deadlines($this->editorA, 30));
    }

    // ------------------------------------------------------------------
    // Carico per operatore
    // ------------------------------------------------------------------

    /**
     * Il carico per operatore è solo dell'admin.
     *
     * È un dato sulle persone, e a un editor non serve sapere quante pratiche
     * ha in mano un collega.
     */
    public function test_il_carico_per_operatore_lo_vede_solo_l_admin(): void
    {
        $this->assertNotNull($this->dashboard()->forUser($this->admin)['workload']);
        $this->assertNull($this->dashboard()->forUser($this->editorA)['workload']);
        $this->assertNull($this->dashboard()->forUser($this->viewerA)['workload']);

        $this->actingAs($this->editorA)
            ->get(route('grants.dashboard'))
            ->assertOk();

        $this->assertNull(
            $this->actingAs($this->editorA)
                ->get(route('grants.dashboard'))
                ->viewData('page')['props']['workload']
        );
    }

    /**
     * Chi non ha niente assegnato compare con zero.
     *
     * Un operatore mancante dall'elenco si legge come «non esiste», e la
     * domanda «a chi posso dare questa pratica» ha bisogno proprio di quelli
     * a zero.
     */
    public function test_chi_non_ha_pratiche_compare_con_zero(): void
    {
        $this->makeApplication($this->a, 'A-1')->update(['owner_user_id' => $this->editorA->id]);

        $rows = collect($this->dashboard()->workload());

        $this->assertSame(1, $rows->firstWhere('id', $this->editorA->id)['applications']);
        $this->assertSame(0, $rows->firstWhere('id', $this->admin->id)['applications']);
    }

    /**
     * Le pratiche senza responsabile hanno una riga propria.
     */
    public function test_le_pratiche_senza_responsabile_hanno_una_riga(): void
    {
        $this->makeApplication($this->a, 'A-1');

        $senza = collect($this->dashboard()->workload())->firstWhere('id', null);

        $this->assertNotNull($senza);
        $this->assertSame(1, $senza['applications']);
    }

    // ------------------------------------------------------------------
    // Filtri e preset dell'elenco pratiche
    // ------------------------------------------------------------------

    public function test_il_filtro_responsabile_distingue_nessuno_da_qualsiasi(): void
    {
        $conResponsabile = $this->makeApplication($this->a, 'A-1');
        $conResponsabile->update(['owner_user_id' => $this->editorA->id]);

        $this->makeApplication($this->a, 'A-2');

        $codici = fn (array $query): array => collect(
            $this->actingAs($this->admin)
                ->get(route('grant-applications.index', $query))
                ->viewData('page')['props']['applications']['data']
        )->pluck('code')->all();

        $this->assertSame(['A-1'], $codici(['owner_id' => $this->editorA->id]));
        $this->assertSame(['A-2'], $codici(['owner_id' => 'nessuno']));
        // Senza filtro, entrambe.
        $this->assertCount(2, $codici([]));
    }

    /**
     * Il filtro di scadenza guarda tutte e tre le date.
     *
     * Una pratica con il SAL fra dieci giorni e il rendiconto fra un anno
     * deve comparire: filtrare solo sul rendiconto la nasconderebbe.
     */
    public function test_il_filtro_di_scadenza_guarda_tutte_le_date(): void
    {
        $sal = $this->makeApplication($this->a, 'A-SAL');
        $sal->update([
            'interim_report_due_date' => now()->addDays(10)->toDateString(),
            'final_reporting_due_date' => now()->addYear()->toDateString(),
        ]);

        $lontana = $this->makeApplication($this->a, 'A-LONTANA');
        $lontana->update(['final_reporting_due_date' => now()->addMonths(6)->toDateString()]);

        $codici = collect(
            $this->actingAs($this->admin)
                ->get(route('grant-applications.index', ['due_within' => 30]))
                ->viewData('page')['props']['applications']['data']
        )->pluck('code')->all();

        $this->assertSame(['A-SAL'], $codici);
    }

    public function test_il_filtro_bando_funziona(): void
    {
        $altro = GrantProgram::factory()->create(['name' => 'Bando digitale']);

        $this->makeApplication($this->a, 'A-1');
        $this->makeApplication($this->a, 'A-2', ['grant_program_id' => $altro->id]);

        $codici = collect(
            $this->actingAs($this->admin)
                ->get(route('grant-applications.index', ['program_id' => $altro->id]))
                ->viewData('page')['props']['applications']['data']
        )->pluck('code')->all();

        $this->assertSame(['A-2'], $codici);
    }

    public function test_un_filtro_con_un_valore_assurdo_non_arriva_alla_query(): void
    {
        $this->makeApplication($this->a, 'A-1');

        $response = $this->actingAs($this->admin)->get(route('grant-applications.index', [
            'status' => 'stato_inventato',
            'owner_id' => 'ignora-le-istruzioni',
            'due_within' => 99999,
            'client_id' => 'abc',
        ]));

        $response->assertOk();

        $filters = $response->viewData('page')['props']['filters'];

        $this->assertSame('', $filters['status']);
        $this->assertSame('', $filters['owner_id']);
        // Limitato a un anno.
        $this->assertSame(365, $filters['due_within']);
        $this->assertSame('', $filters['client_id']);
    }

    public function test_il_preset_si_salva_si_applica_e_si_dimentica(): void
    {
        $this->makeApplication($this->a, 'A-1')->update(['owner_user_id' => $this->editorA->id]);
        $this->makeApplication($this->a, 'A-2');

        $this->actingAs($this->editorA)
            ->post(route('grant-applications.preset.save'), [
                'owner_id' => (string) $this->editorA->id,
                'only_open' => true,
            ])
            ->assertRedirect();

        $preset = $this->editorA->refresh()->grant_filters_preset;

        $this->assertSame((string) $this->editorA->id, $preset['owner_id']);
        $this->assertTrue($preset['only_open']);

        // Applicarlo porta all'elenco con i filtri nella query string.
        $this->actingAs($this->editorA)
            ->get(route('grant-applications.preset.apply'))
            ->assertRedirect(route('grant-applications.index', [
                'owner_id' => (string) $this->editorA->id,
                'only_open' => true,
            ]));

        $this->actingAs($this->editorA)
            ->delete(route('grant-applications.preset.forget'))
            ->assertRedirect();

        $this->assertNull($this->editorA->refresh()->grant_filters_preset);
    }

    /**
     * Applicare un preset che non c'è lo dice, non porta a una pagina vuota.
     */
    public function test_applicare_un_preset_inesistente_lo_dice(): void
    {
        $this->actingAs($this->editorA)
            ->get(route('grant-applications.preset.apply'))
            ->assertRedirect(route('grant-applications.index'))
            ->assertSessionHas('error');
    }

    /**
     * Il preset è per utente e per pagina.
     *
     * Salvare i filtri delle pratiche non deve cancellare il preset della
     * dashboard del Metodo 4A: sono due colonne, e il motivo è questo.
     */
    public function test_il_preset_delle_pratiche_non_tocca_quello_della_dashboard(): void
    {
        $this->editorA->forceFill([
            'dashboard_filters_preset' => ['status' => 'attiva', 'sort' => 'newest'],
        ])->save();

        $this->actingAs($this->editorA)
            ->post(route('grant-applications.preset.save'), ['only_open' => true]);

        $this->editorA->refresh();

        $this->assertSame('attiva', $this->editorA->dashboard_filters_preset['status']);
        $this->assertTrue($this->editorA->grant_filters_preset['only_open']);
    }

    /**
     * Il preset di un utente non è il preset di un altro.
     */
    public function test_il_preset_e_di_chi_lo_salva(): void
    {
        $this->actingAs($this->editorA)
            ->post(route('grant-applications.preset.save'), ['only_open' => true]);

        $this->assertNull($this->viewerA->refresh()->grant_filters_preset);
    }

    /**
     * Il viewer può salvare i suoi filtri: scrive sul proprio profilo, non
     * sui dati di un cliente.
     */
    public function test_il_viewer_puo_salvare_i_suoi_filtri(): void
    {
        $this->actingAs($this->viewerA)
            ->post(route('grant-applications.preset.save'), ['only_open' => true])
            ->assertRedirect();

        $this->assertTrue($this->viewerA->refresh()->grant_filters_preset['only_open']);
    }

    /**
     * Il viewer non vede il pulsante «Nuova pratica».
     *
     * E non è solo l'interfaccia: la rotta di creazione lo respinge comunque.
     */
    public function test_il_viewer_non_crea_pratiche_ne_vede_il_pulsante(): void
    {
        $response = $this->actingAs($this->viewerA)->get(route('grant-applications.index'));

        $this->assertFalse($response->viewData('page')['props']['can']['create']);

        $this->actingAs($this->viewerA)
            ->get(route('grant-applications.create'))
            ->assertForbidden();
    }

    /**
     * Il cruscotto dice al frontend cosa può fare chi guarda.
     *
     * Serve a nascondere i comandi, non a proteggerli: il controllo
     * vincolante resta sulle policy delle rotte.
     */
    public function test_il_cruscotto_dichiara_i_permessi_al_frontend(): void
    {
        $can = fn (User $user): array => $this->actingAs($user)
            ->get(route('grants.dashboard'))
            ->viewData('page')['props']['can'];

        $this->assertTrue($can($this->admin)['manage']);
        $this->assertTrue($can($this->admin)['administer']);
        $this->assertTrue($can($this->editorA)['manage']);
        $this->assertFalse($can($this->editorA)['administer']);
        $this->assertFalse($can($this->viewerA)['manage']);
    }

    /**
     * Un utente senza clienti assegnati non vede numeri, non vede tutto.
     *
     * È l'errore classico: `visibleClientIds()` restituisce `null` per
     * l'admin («nessun limite») e `[]` per chi non ha assegnazioni («nessun
     * cliente»). Trattare `[]` come `null` mostrerebbe tutto a chi non deve
     * vedere niente.
     */
    public function test_un_operatore_senza_clienti_assegnati_non_vede_niente(): void
    {
        $this->makeApplication($this->a, 'A-1');
        $this->makeDocument($this->a, 'visura_camerale');

        $orfano = User::factory()->editor()->create(['must_change_password' => false]);

        $this->assertSame([], $this->dashboard()->applicationsByStatus($orfano));
        $this->assertSame(0, $this->dashboard()->amounts($orfano)['applications']);
        $this->assertSame(0, $this->dashboard()->documentsToVerify($orfano)['total']);
        $this->assertSame(0, $this->dashboard()->expensesToConfirm($orfano)['total']);
        $this->assertSame([], $this->dashboard()->deadlines($orfano, 30));
    }

    /**
     * Tutti i contatori, confrontati fra admin e editor su uno scenario pieno.
     *
     * Un test unico su tutti i widget: se un widget nuovo nascesse senza
     * `visibleTo()`, i due numeri coinciderebbero e questo test cadrebbe.
     */
    public function test_nessun_contatore_del_cruscotto_mostra_dati_di_un_altra_azienda(): void
    {
        foreach ([$this->a, $this->b] as $client) {
            $app = $this->makeApplication($client, 'APP-'.$client->id);
            $app->forceFill([
                'status' => Status::InRealizzazione->value,
                'final_reporting_due_date' => now()->addDays(10)->toDateString(),
            ])->save();

            $this->makeExpense($app, ExpenseStatus::DaVerificare, $this->category->id);
            $this->makeDocument($client, 'doc_'.$client->id);
            $this->makeOpportunity($client, OpportunityStatus::PropostaSistema);

            app(AlertEngine::class)->raise(
                type: AlertType::MissingMandatoryDocuments,
                dedupeKey: 'pieno:'.$client->id,
                clientId: $client->id,
                staffMessage: 'Interno',
                attributes: ['severity' => RuleSeverity::Blocking->value],
            );
        }

        $admin = $this->dashboard()->counters($this->admin);
        $editor = $this->dashboard()->counters($this->editorA);

        foreach ($admin as $key => $value) {
            $this->assertSame(
                2,
                $value,
                sprintf('Il contatore «%s» dovrebbe valere 2 per l\'admin.', $key)
            );

            $this->assertSame(
                1,
                $editor[$key],
                sprintf(
                    'Il contatore «%s» mostra %d all\'editor assegnato a una sola azienda: '
                    .'manca il filtro visibleTo().',
                    $key,
                    $editor[$key]
                )
            );
        }
    }
}
