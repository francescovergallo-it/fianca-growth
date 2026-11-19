<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Grants\CompassService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * I capitoli di spesa su tutte le pratiche insieme.
 *
 * La proprietà che conta più di tutte è la **prima**: gli stessi importi,
 * letti dalla pagina d'insieme e dalla bussola di una pratica, devono dare lo
 * stesso numero. Erano due letture possibili degli stessi dati — quali stati
 * contano, quanto è rendicontabile di una fattura — e due letture che
 * divergono producono due risposte alla stessa domanda, con il cliente a
 * scoprirlo.
 *
 * Poi tre cose che si possono leggere male, e che la pagina dichiara:
 *
 * - il **tetto è per pratica**: confrontarlo con il totale di dieci pratiche
 *   farebbe risultare sfondato un capitolo che nessuno ha sforato;
 * - le pratiche **senza piano** non hanno pianificato: senza dirlo, il totale
 *   sembrerebbe coprirle;
 * - le spese **senza capitolo** non stanno in nessuna riga, ed è il motivo per
 *   cui la somma può non quadrare con l'archivio.
 */
class ExpenseChaptersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantProgram $program;

    private GrantExpenseCategory $impianti;

    private GrantExpenseCategory $consulenze;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $this->program = GrantProgram::query()->create(['name' => 'Bando Alfa']);

        $this->impianti = $this->program->expenseCategories()->create([
            'code' => 'IMP',
            'name' => 'Impianti e macchinari',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->consulenze = $this->program->expenseCategories()->create([
            'code' => 'CON',
            'name' => 'Consulenze',
            'max_amount' => 10000,
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------
    // La proprietà che conta
    // ------------------------------------------------------------------

    public function test_i_numeri_coincidono_con_la_bussola_della_pratica(): void
    {
        $pratica = $this->pratica();

        $this->conPiano($pratica, [
            [$this->impianti, 100000.0],
            [$this->consulenze, 20000.0],
        ]);

        $this->conSpesa($pratica, $this->impianti, 40000.0, ExpenseStatus::Confermata);
        $this->conSpesa($pratica, $this->impianti, 15000.0, ExpenseStatus::DaVerificare);
        $this->conSpesa($pratica, $this->consulenze, 8000.0, ExpenseStatus::Rendicontata);

        $compass = app(CompassService::class);

        $bussola = $compass->forApplication($pratica);
        $insieme = $compass->chaptersAcross([$pratica]);

        /*
         * Su una pratica sola, le due letture devono dare lo stesso numero.
         * È l'unico modo di impedire che la pagina d'insieme diventi una
         * seconda verità.
         */
        $this->assertEqualsWithDelta(
            $bussola['totals']['planned'],
            $insieme['totals']['planned'],
            0.01
        );
        $this->assertEqualsWithDelta(
            $bussola['totals']['confirmed'],
            $insieme['totals']['confirmed'],
            0.01
        );
        $this->assertEqualsWithDelta(
            $bussola['totals']['pending'],
            $insieme['totals']['pending'],
            0.01
        );
        $this->assertEqualsWithDelta(
            $bussola['totals']['expected'],
            $insieme['totals']['expected'],
            0.01
        );

        // E capitolo per capitolo, non solo nei totali.
        foreach ($bussola['categories'] as $capitolo) {
            $riga = collect($insieme['chapters'])
                ->firstWhere('category_id', $capitolo['id']);

            $this->assertNotNull($riga, 'Capitolo mancante: '.$capitolo['code']);
            $this->assertEqualsWithDelta($capitolo['planned'], $riga['planned'], 0.01);
            $this->assertEqualsWithDelta($capitolo['confirmed'], $riga['confirmed'], 0.01);
            $this->assertEqualsWithDelta($capitolo['pending'], $riga['pending'], 0.01);
        }
    }

    public function test_le_spese_in_verifica_non_entrano_nel_confermato(): void
    {
        $pratica = $this->pratica();
        $this->conPiano($pratica, [[$this->impianti, 50000.0]]);

        $this->conSpesa($pratica, $this->impianti, 10000.0, ExpenseStatus::Confermata);
        $this->conSpesa($pratica, $this->impianti, 30000.0, ExpenseStatus::Caricata);
        $this->conSpesa($pratica, $this->impianti, 5000.0, ExpenseStatus::Scartata);

        $insieme = app(CompassService::class)->chaptersAcross([$pratica]);
        $riga = $insieme['chapters'][0];

        // Una spesa in verifica può essere scartata: contarla farebbe credere
        // di aver speso di ammissibile più di quanto si è speso.
        $this->assertEqualsWithDelta(10000.0, $riga['confirmed'], 0.01);
        $this->assertEqualsWithDelta(30000.0, $riga['pending'], 0.01);

        // E la scartata non sta da nessuna parte.
        $this->assertEqualsWithDelta(0.0, $insieme['totals']['unclassified'], 0.01);
    }

    // ------------------------------------------------------------------
    // Somma su più pratiche
    // ------------------------------------------------------------------

    public function test_due_pratiche_dello_stesso_bando_si_sommano(): void
    {
        $prima = $this->pratica('PRT-0001');
        $seconda = $this->pratica('PRT-0002');

        $this->conPiano($prima, [[$this->impianti, 100000.0]]);
        $this->conPiano($seconda, [[$this->impianti, 60000.0]]);

        $this->conSpesa($prima, $this->impianti, 40000.0, ExpenseStatus::Confermata);
        $this->conSpesa($seconda, $this->impianti, 10000.0, ExpenseStatus::Confermata);

        $insieme = app(CompassService::class)->chaptersAcross([$prima, $seconda]);
        $riga = $insieme['chapters'][0];

        $this->assertEqualsWithDelta(160000.0, $riga['planned'], 0.01);
        $this->assertEqualsWithDelta(50000.0, $riga['confirmed'], 0.01);
        $this->assertSame(2, $riga['applications']);
        $this->assertSame(31.3, $riga['progress_percent']);
    }

    public function test_lo_stesso_codice_su_due_bandi_resta_separato(): void
    {
        $altroBando = GrantProgram::query()->create(['name' => 'Bando Beta']);

        $altriImpianti = $altroBando->expenseCategories()->create([
            'code' => 'IMP',
            'name' => 'Impianti',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $prima = $this->pratica('PRT-0001');
        $seconda = $this->pratica('PRT-0002', $altroBando);

        $this->conPiano($prima, [[$this->impianti, 100000.0]]);
        $this->conPiano($seconda, [[$altriImpianti, 70000.0]]);

        $insieme = app(CompassService::class)->chaptersAcross([$prima, $seconda]);

        /*
         * «IMP» di due bandi diversi sono due cose diverse: hanno definizioni,
         * tetti e regole di ammissibilità proprie. Sommarle darebbe un numero
         * che non significa niente.
         */
        $this->assertCount(2, $insieme['chapters']);

        $nomi = collect($insieme['chapters'])->pluck('program_name')->sort()->values()->all();
        $this->assertSame(['Bando Alfa', 'Bando Beta'], $nomi);
    }

    // ------------------------------------------------------------------
    // Le tre letture sbagliate
    // ------------------------------------------------------------------

    public function test_il_tetto_si_conta_per_pratica_e_non_si_somma(): void
    {
        $prima = $this->pratica('PRT-0001');
        $seconda = $this->pratica('PRT-0002');

        $this->conPiano($prima, [[$this->consulenze, 9000.0]]);
        $this->conPiano($seconda, [[$this->consulenze, 9000.0]]);

        // Nessuna delle due sfora il tetto di 10.000, ma insieme fanno 18.000.
        $this->conSpesa($prima, $this->consulenze, 9000.0, ExpenseStatus::Confermata);
        $this->conSpesa($seconda, $this->consulenze, 9000.0, ExpenseStatus::Confermata);

        $insieme = app(CompassService::class)->chaptersAcross([$prima, $seconda]);
        $riga = $insieme['chapters'][0];

        $this->assertEqualsWithDelta(18000.0, $riga['confirmed'], 0.01);

        /*
         * Zero, non uno: il tetto è per pratica. Confrontandolo con il totale
         * si segnalerebbe uno sforamento che non esiste, e un avviso rosso
         * falso insegna a ignorare quelli veri.
         */
        $this->assertSame(0, $riga['over_cap_applications']);
        $this->assertEqualsWithDelta(10000.0, (float) $riga['max_amount_per_application'], 0.01);
    }

    public function test_una_pratica_che_sfora_il_tetto_si_conta(): void
    {
        $pratica = $this->pratica();

        $this->conPiano($pratica, [[$this->consulenze, 12000.0]]);
        $this->conSpesa($pratica, $this->consulenze, 12000.0, ExpenseStatus::Confermata);

        $insieme = app(CompassService::class)->chaptersAcross([$pratica]);

        $this->assertSame(1, $insieme['chapters'][0]['over_cap_applications']);
    }

    public function test_le_pratiche_senza_piano_si_dichiarano(): void
    {
        $conPiano = $this->pratica('PRT-0001');
        $senzaPiano = $this->pratica('PRT-0002');

        $this->conPiano($conPiano, [[$this->impianti, 50000.0]]);

        $insieme = app(CompassService::class)->chaptersAcross([$conPiano, $senzaPiano]);

        /*
         * Senza questa riga si leggerebbe «lo studio ha pianificato 50.000»
         * come se riguardasse entrambe le pratiche.
         */
        $this->assertSame(2, $insieme['applications_counted']);
        $this->assertSame(1, $insieme['applications_without_plan']);
    }

    public function test_le_spese_senza_capitolo_si_vedono_a_parte(): void
    {
        $pratica = $this->pratica();
        $this->conPiano($pratica, [[$this->impianti, 50000.0]]);

        // Una fattura appena importata, che nessuno ha ancora imputato.
        $this->conSpesa($pratica, null, 7000.0, ExpenseStatus::Caricata);

        $insieme = app(CompassService::class)->chaptersAcross([$pratica]);

        $this->assertEqualsWithDelta(7000.0, $insieme['totals']['unclassified'], 0.01);

        // E non è finita in nessun capitolo.
        $this->assertEqualsWithDelta(0.0, $insieme['totals']['pending'], 0.01);
    }

    public function test_un_capitolo_senza_movimenti_non_compare(): void
    {
        $pratica = $this->pratica();
        $this->conPiano($pratica, [[$this->impianti, 50000.0]]);

        $insieme = app(CompassService::class)->chaptersAcross([$pratica]);

        // Solo impianti: «consulenze» non ha né piano né spese, e una riga di
        // zeri allunga la pagina senza dire niente.
        $this->assertCount(1, $insieme['chapters']);
        $this->assertSame('IMP', $insieme['chapters'][0]['code']);
    }

    // ------------------------------------------------------------------
    // La pagina
    // ------------------------------------------------------------------

    /**
     * Gli importi tondi arrivano al frontend come interi.
     *
     * `round(20000.0)` serializzato in JSON diventa `20000`, non `20000.0`:
     * il confronto va fatto su quello che la pagina riceve davvero.
     */
    public function test_la_pagina_risponde_e_porta_i_capitoli(): void
    {
        $pratica = $this->pratica();
        $this->conPiano($pratica, [[$this->impianti, 50000.0]]);
        $this->conSpesa($pratica, $this->impianti, 20000.0, ExpenseStatus::Confermata);

        $this->actingAs($this->admin)
            ->get(route('grants.expense-chapters'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Grants/ExpenseChapters')
                ->where('board.totals.confirmed', 20000)
                ->count('board.chapters', 1)
            );
    }

    public function test_un_editor_vede_solo_i_propri_clienti(): void
    {
        $operatore = User::factory()->editor()->create();

        $miaPratica = $this->pratica('PRT-0001');
        $altraPratica = $this->pratica('PRT-0002');

        $operatore->assignedClients()->attach($miaPratica->client_id);

        $this->conPiano($miaPratica, [[$this->impianti, 10000.0]]);
        $this->conPiano($altraPratica, [[$this->impianti, 90000.0]]);

        /*
         * L'aggregato è filtrato da `visibleTo`, come ogni altro elenco: un
         * totale di studio mostrato a chi non vede quei clienti sarebbe una
         * fuga di dati travestita da numero.
         */
        $this->actingAs($operatore)
            ->get(route('grants.expense-chapters'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('board.totals.planned', 10000));
    }

    public function test_il_cliente_non_entra(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Cliente S.r.l.',
            'company_size' => 'micro',
        ]);

        $utenteCliente = User::factory()->create([
            'role' => 'client',
            'client_id' => $client->id,
        ]);

        $this->actingAs($utenteCliente)
            ->get(route('grants.expense-chapters'))
            ->assertForbidden();
    }

    public function test_il_filtro_per_bando_restringe(): void
    {
        $altroBando = GrantProgram::query()->create(['name' => 'Bando Beta']);
        $altriImpianti = $altroBando->expenseCategories()->create([
            'code' => 'IMP',
            'name' => 'Impianti',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $prima = $this->pratica('PRT-0001');
        $seconda = $this->pratica('PRT-0002', $altroBando);

        $this->conPiano($prima, [[$this->impianti, 100000.0]]);
        $this->conPiano($seconda, [[$altriImpianti, 70000.0]]);

        $this->actingAs($this->admin)
            ->get(route('grants.expense-chapters', ['program' => $altroBando->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('board.totals.planned', 70000)
                ->count('board.chapters', 1)
            );
    }

    // ------------------------------------------------------------------
    // Aiuti
    // ------------------------------------------------------------------

    private function pratica(string $codice = 'PRT-0001', ?GrantProgram $program = null): GrantApplication
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda '.$codice,
            'company_size' => 'micro',
        ]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => ($program ?? $this->program)->id,
            'code' => $codice,
            'status' => 'in_realizzazione',
        ]);
    }

    /**
     * @param  array<int, array{0: GrantExpenseCategory, 1: float}>  $voci
     */
    private function conPiano(GrantApplication $application, array $voci): InvestmentPlanVersion
    {
        $versione = InvestmentPlanVersion::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $application->id,
            'version_number' => 1,
            'kind' => 'initial',
            'is_current' => true,
            'is_draft' => false,
        ]);

        foreach ($voci as $indice => [$categoria, $importo]) {
            InvestmentPlanItem::query()->create([
                'investment_plan_version_id' => $versione->id,
                'grant_expense_category_id' => $categoria->id,
                'description' => 'Voce '.($indice + 1),
                'planned_amount' => $importo,
                'sort_order' => $indice,
            ]);
        }

        return $versione;
    }

    private function conSpesa(
        GrantApplication $application,
        ?GrantExpenseCategory $categoria,
        float $importo,
        ExpenseStatus $stato
    ): Expense {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $application->id,
            'grant_expense_category_id' => $categoria?->id,
            'taxable_amount' => $importo,
            'vat_amount' => 0,
            'total_amount' => $importo,
            'status' => $stato,
            'source' => Expense::SOURCE_STAFF,
        ]);
    }
}
