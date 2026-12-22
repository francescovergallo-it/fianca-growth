<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\CompassService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantApplicationStateMachine;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La bussola.
 *
 * Il calcolo che conta davvero in tutta la fase 3: è il numero che l'operatore
 * guarda per decidere se la pratica sta andando bene. Un errore qui non si
 * nota — i numeri sembrano comunque plausibili — e porta a rendicontare meno
 * di quanto si potrebbe, o a presentare spese non ammissibili.
 *
 * Lo scenario è quello citato dal committente: investimento produttivo quasi
 * tutto speso, innovazione e marketing sotto la quota minima del 10%.
 */
class CompassTest extends TestCase
{
    use RefreshDatabase;

    private GrantProgram $program;

    private Client $client;

    private User $admin;

    private GrantApplication $application;

    private GrantExpenseCategory $prod;

    private GrantExpenseCategory $inn;

    private GrantExpenseCategory $mkt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando con soglia']);

        $this->prod = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Investimento produttivo',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->inn = $this->program->expenseCategories()->create([
            'code' => 'INN',
            'name' => 'Innovazione tecnologica',
            'counts_toward_threshold' => true,
            'threshold_group' => 'innovazione_marketing',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->mkt = $this->program->expenseCategories()->create([
            'code' => 'MKT',
            'name' => 'Comunicazione e marketing',
            'counts_toward_threshold' => true,
            'threshold_group' => 'innovazione_marketing',
            'sort_order' => 2,
            'is_active' => true,
        ]);

        // La regola citata dal committente, come DATO.
        $this->program->rules()->create([
            'type' => GrantRuleType::MinShare->value,
            'scope' => ['threshold_group' => 'innovazione_marketing'],
            'params' => ['percent' => 10],
            'message' => 'Innovazione e marketing devono pesare almeno il 10% del totale.',
            'severity' => RuleSeverity::Blocking->value,
            'is_active' => true,
        ]);

        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
        ], $this->admin);
    }

    private function compass(): CompassService
    {
        return app(CompassService::class);
    }

    /**
     * @param  array<int, array{0: GrantExpenseCategory, 1: float, 2?: string}>  $rows
     */
    private function makePlan(array $rows): InvestmentPlanVersion
    {
        return app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: array_map(fn (array $row): array => [
                'grant_expense_category_id' => $row[0]->id,
                'description' => $row[2] ?? 'Voce',
                'planned_amount' => $row[1],
            ], $rows),
            actor: $this->admin,
        );
    }

    private function makeExpense(
        GrantExpenseCategory $category,
        float $amount,
        ExpenseStatus $status = ExpenseStatus::Confermata,
        ?int $planItemId = null,
        ?int $supplierId = null,
    ): Expense {
        $expense = app(ExpenseService::class)->create(
            application: $this->application,
            data: [
                'grant_expense_category_id' => $category->id,
                'investment_plan_item_id' => $planItemId,
                'supplier_id' => $supplierId,
                'invoice_number' => 'F'.random_int(1000, 9999),
                'invoice_date' => now()->subDays(5)->toDateString(),
                'taxable_amount' => $amount,
                'vat_amount' => round($amount * 0.22, 2),
                'total_amount' => round($amount * 1.22, 2),
            ],
            actor: $this->admin,
        );

        // Lo stato si imposta direttamente: il passaggio per confirm() ha le
        // sue precondizioni e qui interessa solo il calcolo.
        $expense->forceFill(['status' => $status->value])->save();

        return $expense->refresh();
    }

    public function test_i_totali_sommano_solo_le_spese_confermate(): void
    {
        $this->makePlan([[$this->prod, 90000], [$this->inn, 10000]]);

        $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);
        $this->makeExpense($this->prod, 20000, ExpenseStatus::DaVerificare);
        $this->makeExpense($this->prod, 5000, ExpenseStatus::Scartata);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame(100000.0, $compass['totals']['planned']);
        // Solo la confermata: una in verifica potrebbe essere scartata.
        $this->assertSame(50000.0, $compass['totals']['confirmed']);
        $this->assertSame(20000.0, $compass['totals']['pending']);
        // La scartata non compare in nessuno dei due.
        $this->assertSame(50000.0, $compass['totals']['remaining']);
    }

    /**
     * Una spesa rendicontata continua a contare: è già stata inviata
     * all'ente, e togliendola il totale confermato scenderebbe dopo il SAL.
     */
    public function test_le_spese_rendicontate_contano_nel_confermato(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $this->makeExpense($this->prod, 30000, ExpenseStatus::Rendicontata);
        $this->makeExpense($this->prod, 20000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame(50000.0, $compass['totals']['confirmed']);
    }

    /**
     * L'ammissibile vince sull'imponibile: l'ente può ammettere meno di
     * quanto fatturato, e sommare l'imponibile gonfierebbe la bussola.
     */
    public function test_la_bussola_usa_l_importo_ammissibile_quando_indicato(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $expense = $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);
        $expense->forceFill([
            'eligible_amount' => 40000,
            'eligible_amount_note' => 'Quota non agevolabile del bene.',
        ])->save();

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame(40000.0, $compass['totals']['confirmed']);
    }

    /**
     * L'IVA non è ammissibile: sommare i totali documento gonfierebbe la
     * bussola di circa un quinto.
     */
    public function test_la_bussola_non_somma_l_iva(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);

        // 50.000 imponibile, non 61.000 di totale documento.
        $this->assertSame(50000.0, $compass['totals']['confirmed']);
    }

    /**
     * Le spese senza capitolo esistono — sono quelle appena importate — e
     * vanno dichiarate: altrimenti i totali non quadrano e nessuno capisce
     * perché.
     */
    public function test_le_spese_senza_capitolo_vengono_dichiarate_a_parte(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $senzaCapitolo = app(ExpenseService::class)->create(
            application: $this->application,
            data: [
                'invoice_number' => 'F001',
                'invoice_date' => now()->toDateString(),
                'taxable_amount' => 7000,
            ],
            actor: $this->admin,
        );
        $senzaCapitolo->forceFill(['status' => ExpenseStatus::Confermata->value])->save();

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame(0.0, $compass['totals']['confirmed']);
        $this->assertSame(7000.0, $compass['totals']['unclassified']);
    }

    /**
     * LO SCENARIO DEL COMMITTENTE: produttivo quasi tutto speso, innovazione e
     * marketing sotto la soglia minima del 10%.
     */
    public function test_la_regola_di_quota_minima_segnala_quanto_manca(): void
    {
        $this->makePlan([
            [$this->prod, 98000],
            [$this->inn, 1000],
            [$this->mkt, 1000],
        ]);

        $compass = $this->compass()->forApplication($this->application);

        $rule = $compass['rules'][0];

        $this->assertFalse($rule['satisfied']);
        $this->assertTrue($rule['blocks_progress']);

        // 2.000 su 100.000 = 2%.
        $this->assertSame(2.0, $rule['current_share']);

        // Quanto manca sul totale PROIETTATO: aggiungere spesa alza anche il
        // totale, quindi non bastano 8.000.
        //   (2000 + x) / (100000 + x) = 0,10  ->  x = 8.888,89
        $this->assertNotNull($rule['missing_amount']);
        $this->assertSame(8888.89, round($rule['missing_amount'], 2));

        // Il messaggio deve contenere il numero: «sotto soglia» non dice cosa
        // fare, «mancano circa 8.889 euro» sì.
        $this->assertStringContainsString('mancano circa', (string) $rule['detail']);
    }

    /**
     * La soglia si calcola sul GRUPPO, non su un capitolo: è questo che rende
     * «innovazione + marketing ≥ 10%» un dato e non un `if`.
     */
    public function test_la_soglia_somma_i_capitoli_dello_stesso_gruppo(): void
    {
        $this->makePlan([
            [$this->prod, 90000],
            [$this->inn, 6000],
            [$this->mkt, 4000],
        ]);

        $compass = $this->compass()->forApplication($this->application);
        $rule = $compass['rules'][0];

        // 6.000 + 4.000 = 10.000 su 100.000 = 10%: rispettata.
        $this->assertTrue($rule['satisfied']);
        $this->assertSame(10.0, $rule['current_share']);
    }

    /**
     * Le regole si verificano sul totale PROIETTATO: al 30%
     * dell'investimento, giudicare sul confermato farebbe comparire allarmi
     * rossi su una pratica che sta andando bene.
     */
    public function test_le_regole_si_verificano_sulla_proiezione_non_sul_confermato(): void
    {
        $this->makePlan([
            [$this->prod, 90000],
            [$this->inn, 10000],
        ]);

        // Spesa solo sul produttivo: il confermato darebbe innovazione a 0%.
        $this->makeExpense($this->prod, 30000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);
        $rule = $compass['rules'][0];

        // Il piano prevede il 10%: la regola non deve allarmare.
        $this->assertTrue(
            $rule['satisfied'],
            'Giudicare sul confermato farebbe allarmare una pratica in regola.'
        );
    }

    /**
     * Se il confermato supera il previsto su un capitolo, la proiezione segue
     * il confermato: il piano è stato superato nei fatti.
     */
    public function test_la_proiezione_segue_il_confermato_quando_supera_il_piano(): void
    {
        $this->makePlan([
            [$this->prod, 50000],
            [$this->inn, 5000],
            [$this->mkt, 5000],
        ]);

        // Sul produttivo si è speso il doppio del previsto.
        $this->makeExpense($this->prod, 100000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);
        $rule = $compass['rules'][0];

        // Proiezione: PROD 100.000, INN 5.000, MKT 5.000 → 10.000/110.000 = 9,09%.
        $this->assertFalse($rule['satisfied']);
        $this->assertSame(9.1, round((float) $rule['current_share'], 1));
    }

    /**
     * Una regola senza il suo parametro non verifica nulla: tacerla la
     * farebbe sembrare rispettata, che è il caso peggiore.
     */
    public function test_una_regola_incompleta_viene_segnalata_non_ignorata(): void
    {
        $this->program->rules()->create([
            'type' => GrantRuleType::MaxShare->value,
            'scope' => ['category_codes' => ['PROD']],
            'params' => [],
            'message' => 'Il produttivo non può superare una certa quota.',
            'severity' => RuleSeverity::Warning->value,
            'is_active' => true,
        ]);

        $this->makePlan([[$this->prod, 100000]]);

        $compass = $this->compass()->forApplication($this->application);

        $incompleta = collect($compass['rules'])->firstWhere('not_evaluated', true);

        $this->assertNotNull($incompleta);
        $this->assertFalse($incompleta['satisfied']);
        $this->assertStringContainsString('non è configurata', $incompleta['message']);
    }

    public function test_le_regole_disattivate_non_si_valutano(): void
    {
        $this->program->rules()->update(['is_active' => false]);
        $this->makePlan([[$this->prod, 100000]]);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame([], $compass['rules']);
    }

    /**
     * Le fatture attese: un preventivo da 70.000 con una fattura da 20.000
     * non è una voce conclusa.
     */
    public function test_le_fatture_attese_si_calcolano_per_voce_di_piano(): void
    {
        $plan = $this->makePlan([[$this->prod, 70000, 'Preventivo macchinario']]);
        $item = $plan->items()->firstOrFail();

        $this->makeExpense($this->prod, 20000, ExpenseStatus::Confermata, $item->id);

        $compass = $this->compass()->forApplication($this->application);

        $row = $compass['plan_items'][0];

        $this->assertSame(70000.0, $row['planned_amount']);
        $this->assertSame(20000.0, $row['invoiced_amount']);
        $this->assertSame(50000.0, $row['remaining_amount']);
        $this->assertSame(50000.0, $compass['totals']['expected']);
    }

    /**
     * Fornitore diverso dal previsto: AVVISO, non blocco. Il criterio di
     * rendicontazione è il capitolo, il fornitore è un'informazione di
     * controllo.
     */
    public function test_un_fornitore_diverso_dal_previsto_genera_un_avviso(): void
    {
        $previsto = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Fornitore previsto',
        ]);

        $altro = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Fornitore diverso',
        ]);

        $plan = app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Macchinario',
                'planned_amount' => 50000,
                'supplier_id' => $previsto->id,
            ]],
            actor: $this->admin,
        );

        $item = $plan->items()->firstOrFail();

        $expense = $this->makeExpense(
            $this->prod,
            50000,
            ExpenseStatus::Confermata,
            $item->id,
            $altro->id
        );

        $compass = $this->compass()->forApplication($this->application);
        $row = $compass['plan_items'][0];

        $this->assertContains('Fornitore diverso', $row['different_suppliers']);

        // La spesa resta confermata e conta: nessun blocco.
        $this->assertSame(ExpenseStatus::Confermata, $expense->status);
        $this->assertSame(50000.0, $compass['totals']['confirmed']);
    }

    /**
     * Una fattura non pagata non si rendiconta, e scoprirlo al SAL significa
     * rifare il lavoro.
     */
    public function test_le_fatture_non_pagate_vengono_segnalate(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $expense = $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertCount(1, $compass['payments']['unpaid']);
        $this->assertSame(
            round($expense->total_amount, 2),
            $compass['payments']['unpaid'][0]['missing_amount']
        );
    }

    public function test_una_fattura_saldata_non_viene_segnalata(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $expense = $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);

        app(ExpenseService::class)->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => $expense->total_amount,
            'method' => 'bonifico',
            'has_grant_reference' => true,
        ], $this->admin);

        // Conta come pagato solo il bonifico verificato (fase 5).
        ExpensePayment::query()->where('expense_id', $expense->id)
            ->update(['verification_status' => ExpensePayment::VERIFICATION_VERIFIED]);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertSame([], $compass['payments']['unpaid']);
        $this->assertSame([], $compass['payments']['without_grant_reference']);
    }

    public function test_i_pagamenti_senza_riferimento_al_bando_vengono_segnalati(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $expense = $this->makeExpense($this->prod, 50000, ExpenseStatus::Confermata);

        app(ExpenseService::class)->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => $expense->total_amount,
            'method' => 'bonifico',
            'has_grant_reference' => false,
        ], $this->admin);

        $compass = $this->compass()->forApplication($this->application);

        $this->assertCount(1, $compass['payments']['without_grant_reference']);
    }

    /**
     * Le regole bloccanti fermano la rendicontazione finale, e solo lì: è
     * l'ultimo momento utile per rimediare.
     */
    public function test_una_regola_bloccante_ferma_la_rendicontazione_finale(): void
    {
        $this->makePlan([
            [$this->prod, 98000],
            [$this->inn, 2000],
        ]);

        $this->application->forceFill([
            'status' => Status::InRealizzazione->value,
            'granted_at' => now()->subMonths(2)->toDateString(),
            'investment_start_date' => now()->subMonth()->toDateString(),
        ])->save();

        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($this->application->refresh(), Status::RendicontazioneFinale);

        $this->assertNotEmpty($blockers);
        $this->assertStringContainsString('10%', implode(' ', $blockers));
    }

    /**
     * Una regola bloccante NON deve fermare la presentazione della domanda: in
     * quel momento il piano è un'ipotesi e le spese non esistono ancora.
     */
    public function test_una_regola_bloccante_non_ferma_la_presentazione(): void
    {
        $this->makePlan([
            [$this->prod, 98000],
            [$this->inn, 2000],
        ]);

        $this->application->forceFill([
            'status' => Status::InPreparazione->value,
            'planned_investment_amount' => 100000,
        ])->save();

        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($this->application->refresh(), Status::Presentata);

        $this->assertSame([], $blockers);
    }

    public function test_senza_regole_violate_la_rendicontazione_passa(): void
    {
        $this->makePlan([
            [$this->prod, 85000],
            [$this->inn, 10000],
            [$this->mkt, 5000],
        ]);

        $this->application->forceFill([
            'status' => Status::InRealizzazione->value,
            'granted_at' => now()->subMonths(2)->toDateString(),
        ])->save();

        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($this->application->refresh(), Status::RendicontazioneFinale);

        $this->assertSame([], $blockers);
    }

    /**
     * Senza piano la bussola non mente: dichiara di non avere un riferimento
     * invece di mostrare zero come se fosse un dato.
     */
    public function test_senza_piano_la_bussola_lo_dichiara(): void
    {
        $compass = $this->compass()->forApplication($this->application);

        $this->assertFalse($compass['has_plan']);
        $this->assertNull($compass['totals']['progress_percent']);
    }

    /**
     * Una bozza di piano non è un riferimento: un'estrazione AI sbagliata
     * falserebbe tutto l'avanzamento.
     */
    public function test_una_bozza_di_piano_non_alimenta_la_bussola(): void
    {
        app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Voce da bozza',
                'planned_amount' => 100000,
            ]],
            actor: $this->admin,
            source: InvestmentPlanVersion::SOURCE_AI,
            isDraft: true,
        );

        $compass = $this->compass()->forApplication($this->application);

        $this->assertFalse($compass['has_plan']);
        $this->assertSame(0.0, $compass['totals']['planned']);
    }

    /**
     * Lo scostamento fra l'importo dichiarato sulla pratica e la somma del
     * piano si dichiara, invece di sceglierne uno in silenzio.
     */
    public function test_lo_scostamento_con_l_importo_della_pratica_viene_segnalato(): void
    {
        $this->makePlan([[$this->prod, 100000]]);

        $this->application->forceFill(['admitted_investment_amount' => 80000])->save();

        $compass = $this->compass()->forApplication($this->application->refresh());

        $this->assertTrue($compass['totals']['differs_from_application']);
        $this->assertSame(80000.0, $compass['totals']['application_reference']);
    }

    /**
     * Un capitolo disattivato nel catalogo ma con spese imputate deve
     * restare visibile: nasconderlo perderebbe quelle spese dalla vista.
     */
    public function test_un_capitolo_disattivato_con_spese_resta_visibile(): void
    {
        $this->makePlan([[$this->prod, 50000], [$this->inn, 50000]]);
        $this->makeExpense($this->inn, 20000, ExpenseStatus::Confermata);

        $this->inn->update(['is_active' => false]);

        $compass = $this->compass()->forApplication($this->application);

        $codes = array_column($compass['categories'], 'code');

        $this->assertContains('INN', $codes);
    }

    public function test_il_superamento_del_massimale_di_capitolo_viene_segnalato(): void
    {
        $this->prod->update(['max_amount' => 40000]);

        $this->makePlan([[$this->prod, 50000]]);
        $this->makeExpense($this->prod, 45000, ExpenseStatus::Confermata);

        $compass = $this->compass()->forApplication($this->application);

        $row = collect($compass['categories'])->firstWhere('code', 'PROD');

        $this->assertTrue($row['over_category_max']);
    }

    public function test_la_pagina_delle_spese_mostra_la_bussola(): void
    {
        $this->makePlan([[$this->prod, 100000]]);
        $this->makeExpense($this->prod, 25000, ExpenseStatus::Confermata);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.expenses.index', $this->application))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Grants/Expenses/Index')
                ->where('compass.totals.confirmed', 25000)
                ->where('compass.totals.planned', 100000)
                ->has('expenses', 1)
            );
    }

    // ------------------------------------------------------------------
    // Le spese seguono il piano quando cambia versione
    // ------------------------------------------------------------------

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function variante(array $items): InvestmentPlanVersion
    {
        return app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: $items,
            actor: $this->admin,
            reason: 'Prova',
        );
    }

    public function test_una_nuova_versione_non_azzera_il_fatturato_delle_voci(): void
    {
        $piano = $this->makePlan([[$this->prod, 90000, 'Tornio'], [$this->inn, 10000, 'Software']]);
        $spesa = $this->makeExpense($this->prod, 30000, planItemId: $piano->items->firstWhere('description', 'Tornio')->id);

        $nuova = $this->variante([
            ['grant_expense_category_id' => $this->prod->id, 'description' => 'Tornio', 'planned_amount' => 85000],
            ['grant_expense_category_id' => $this->inn->id, 'description' => 'Software', 'planned_amount' => 15000],
        ]);

        $voci = collect($this->compass()->forApplication($this->application->refresh())['plan_items']);

        $this->assertSame(30000.0, (float) $voci->firstWhere('description', 'Tornio')['invoiced_amount']);
        $this->assertSame(
            $nuova->items()->where('description', 'Tornio')->value('id'),
            $spesa->refresh()->investment_plan_item_id
        );
    }

    public function test_la_voce_rinominata_si_riconosce_dalla_riga_di_origine(): void
    {
        $piano = $this->makePlan([[$this->prod, 90000, 'Tornio']]);
        $origine = $piano->items->first();
        $spesa = $this->makeExpense($this->prod, 30000, planItemId: $origine->id);

        $nuova = $this->variante([[
            'grant_expense_category_id' => $this->prod->id,
            'description' => 'Tornio a controllo numerico',
            'planned_amount' => 90000,
            'previous_item_id' => $origine->id,
        ]]);

        $this->assertSame($nuova->items()->value('id'), $spesa->refresh()->investment_plan_item_id);
    }

    public function test_due_voci_uguali_non_si_abbinano_a_caso(): void
    {
        $piano = $this->makePlan([[$this->prod, 50000, 'Macchina'], [$this->prod, 40000, 'Macchina']]);
        $origine = $piano->items->first();
        $spesa = $this->makeExpense($this->prod, 30000, planItemId: $origine->id);

        $this->variante([
            ['grant_expense_category_id' => $this->prod->id, 'description' => 'Macchina', 'planned_amount' => 60000],
            ['grant_expense_category_id' => $this->prod->id, 'description' => 'Macchina', 'planned_amount' => 30000],
        ]);

        // Nel dubbio il collegamento resta dov'era: lo sceglie una persona.
        $this->assertSame($origine->id, $spesa->refresh()->investment_plan_item_id);
    }

    public function test_una_bozza_non_sposta_le_spese_finche_non_si_conferma(): void
    {
        $piano = $this->makePlan([[$this->prod, 90000, 'Tornio']]);
        $origine = $piano->items->first();
        $spesa = $this->makeExpense($this->prod, 30000, planItemId: $origine->id);
        $servizio = app(InvestmentPlanService::class);

        $bozza = $servizio->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: [['grant_expense_category_id' => $this->prod->id, 'description' => 'Tornio', 'planned_amount' => 80000]],
            actor: $this->admin,
            reason: 'Prova',
            isDraft: true,
        );

        $this->assertSame($origine->id, $spesa->refresh()->investment_plan_item_id);

        $servizio->confirmDraft($bozza, $this->admin);

        $this->assertSame($bozza->items()->value('id'), $spesa->refresh()->investment_plan_item_id);
    }

    public function test_correggere_il_piano_non_scollega_le_spese(): void
    {
        $piano = $this->makePlan([[$this->prod, 90000, 'Tornio']]);
        $spesa = $this->makeExpense($this->prod, 30000, planItemId: $piano->items->first()->id);

        app(InvestmentPlanService::class)->updateItems($piano, [
            ['grant_expense_category_id' => $this->prod->id, 'description' => 'Tornio', 'planned_amount' => 95000],
        ], $this->admin);

        $this->assertSame(1, $piano->items()->count());
        $this->assertSame($piano->items()->value('id'), $spesa->refresh()->investment_plan_item_id);
    }
}
