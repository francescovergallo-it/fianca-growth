<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Enums\SpendingConstraint;
use App\Enums\VariationRequestStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantRule;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Models\VariationRequest;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\VariationRequestService;
use App\Services\Grants\VariationSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Variazioni, tolleranze e il simulatore «cosa succede se».
 *
 * Il caso della riunione, riprodotto: 180.000 previsti di scaffalature,
 * 170.000 spesi, 10.000 da destinare a vetrate divisorie — che rientrano nelle
 * opere murarie, categoria che il bando limita al 20% del totale.
 *
 * Le proprietà con più peso:
 *
 * - il simulatore **non salva niente**: è una domanda, non una decisione;
 * - segnala solo le regole che passano **da rispettate a violate**, perché un
 *   bando già fuori regola prima lo resterebbe comunque, e attribuire quella
 *   violazione alla variazione farebbe cercare la causa nel posto sbagliato;
 * - una richiesta **prima dell'approvazione non modifica nulla**, e non si
 *   approva senza essere stata inviata;
 * - dove non c'è una tolleranza dichiarata, ogni scostamento è rilevante.
 */
class VariationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantProgram $programma;

    private GrantExpenseCategory $macchinari;

    private GrantExpenseCategory $opere;

    private GrantExpenseCategory $arredi;

    private InvestmentPlanVersion $versione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
            'spending_constraint' => SpendingConstraint::Categoria->value,
        ]);

        $this->macchinari = GrantExpenseCategory::query()->create([
            'grant_program_id' => $this->programma->id,
            'code' => 'macchinari',
            'name' => 'Macchinari e attrezzature',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->opere = GrantExpenseCategory::query()->create([
            'grant_program_id' => $this->programma->id,
            'code' => 'opere',
            'name' => 'Opere murarie e assimilate',
            'max_share_percent' => 20,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $this->arredi = GrantExpenseCategory::query()->create([
            'grant_program_id' => $this->programma->id,
            'code' => 'arredi',
            'name' => 'Arredi',
            'sort_order' => 3,
            'is_active' => true,
        ]);

        // La regola che il simulatore deve far scattare: le opere murarie non
        // oltre il 20% del totale.
        GrantRule::query()->create([
            'grant_program_id' => $this->programma->id,
            'type' => GrantRuleType::MaxShare->value,

            // Lo scope e i parametri sono JSON: la regola si limita ai
            // capitoli indicati per codice.
            'scope' => ['category_codes' => ['opere']],
            'params' => ['percent' => 20],

            'severity' => RuleSeverity::Blocking->value,
            'message' => 'Le opere murarie non possono superare il 20% del totale.',
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);

        /*
         * Il piano del caso: 180.000 di scaffalature e 20.000 di opere.
         *
         * Totale 200.000, quindi le opere sono al 10%: c'è spazio fino al 20%,
         * cioè fino a 40.000.
         */
        $this->versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [
                [
                    'grant_expense_category_id' => $this->macchinari->id,
                    'description' => 'Scaffalature',
                    'planned_amount' => 180000,
                ],
                [
                    'grant_expense_category_id' => $this->opere->id,
                    'description' => 'Opere varie',
                    'planned_amount' => 20000,
                ],
            ],
            $this->admin
        );
    }

    private function scaffalature(): InvestmentPlanItem
    {
        return $this->versione->items()->where('description', 'Scaffalature')->firstOrFail();
    }

    private function vetrate(): ExpenseTaxonomySubcategory
    {
        $taxonomy = app(ExpenseTaxonomyService::class);

        $categoria = $taxonomy->upsertCategory(['name' => 'Opere murarie']);

        return $taxonomy->upsertSubcategory($categoria, [
            'name' => 'Vetrate divisorie',
            'nature' => ExpenseNature::Opera->value,
            'potential_technical_requirements' => 'SCIA (possibile, da valutare sull\'intervento)',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function simula(
        float $importo,
        ?GrantExpenseCategory $destinazione = null,
        ?ExpenseTaxonomySubcategory $sotto = null,
    ): array {
        return app(VariationSimulator::class)->simulate(
            $this->pratica,
            $this->scaffalature(),
            $importo,
            $destinazione,
            $sotto
        );
    }

    // ------------------------------------------------------------------
    // Il caso della riunione
    // ------------------------------------------------------------------

    public function test_il_simulatore_ricalcola_le_quote(): void
    {
        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        $this->assertTrue($esito['ok']);

        $righe = collect($esito['shares'])->keyBy('category_id');

        // Scaffalature: 180.000 → 170.000. Opere: 20.000 → 30.000.
        $this->assertSame(170000.0, $righe[$this->macchinari->id]['after']);
        $this->assertSame(30000.0, $righe[$this->opere->id]['after']);

        // E le quote: le opere passano dal 10% al 15%, sotto il 20%.
        $this->assertSame(10.0, $righe[$this->opere->id]['share_before']);
        $this->assertSame(15.0, $righe[$this->opere->id]['share_after']);
    }

    public function test_il_simulatore_non_salva_niente(): void
    {
        $prima = $this->scaffalature()->planned_amount;

        $this->simula(10000, $this->opere, $this->vetrate());

        /*
         * È una domanda, non una decisione: trasformarla in una modifica
         * cambierebbe il riferimento del controllo su una simulazione.
         */
        $this->assertSame($prima, $this->scaffalature()->fresh()->planned_amount);
        $this->assertSame(1, $this->pratica->planVersions()->count());
    }

    public function test_lo_spostamento_che_sfonda_il_peso_massimo_viene_segnalato(): void
    {
        // 30.000 sulle opere le porta a 50.000 su 200.000 = 25%, oltre il 20%.
        $esito = $this->simula(30000, $this->opere, $this->vetrate());

        $this->assertNotEmpty($esito['new_violations']);
        $this->assertStringContainsString('20%', $esito['new_violations'][0]['message']);
        $this->assertStringContainsString('farebbe violare', $esito['summary']);
    }

    public function test_una_regola_gia_violata_prima_non_si_attribuisce_alla_variazione(): void
    {
        // Si gonfiano le opere fin da subito: la regola è già violata.
        $this->versione->items()
            ->where('description', 'Opere varie')
            ->update(['planned_amount' => 100000]);

        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        /*
         * Un bando già fuori regola resterebbe fuori regola comunque:
         * attribuire quella violazione alla variazione farebbe scartare una
         * proposta innocente, oppure cercare la causa nel posto sbagliato.
         */
        $this->assertSame([], $esito['new_violations']);
        $this->assertNotEmpty($esito['rules_after']);
        $this->assertStringContainsString('Nessuna regola', $esito['summary']);
    }

    public function test_il_simulatore_propone_le_alternative_con_capienza(): void
    {
        $esito = $this->simula(30000, $this->opere, $this->vetrate());

        $categorie = array_column($esito['alternatives'], 'category');

        /*
         * Nel caso della riunione: se le opere murarie non ci stanno, gli
         * arredi sì - e nel piano erano vuoti.
         */
        $this->assertContains('arredi — Arredi', $categorie);

        $arredi = collect($esito['alternatives'])->firstWhere('category', 'arredi — Arredi');
        $this->assertTrue($arredi['empty_in_plan']);
    }

    public function test_senza_problemi_non_si_propongono_alternative(): void
    {
        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        /*
         * Proporle sempre trasformerebbe un «si può fare» in una scelta fra
         * opzioni, e chi legge si convincerebbe di dover decidere qualcosa.
         */
        $this->assertSame([], $esito['alternatives']);
    }

    public function test_il_simulatore_segnala_i_titoli_tecnici_possibili(): void
    {
        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        $this->assertNotEmpty($esito['technical_requirements']);
        $this->assertStringContainsString('SCIA', $esito['technical_requirements'][0]);
        $this->assertStringContainsString('possibilità da', $esito['summary']);
    }

    public function test_l_ammissibilita_non_registrata_si_dichiara_e_non_si_assume(): void
    {
        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        /*
         * Una variazione proposta su una voce che il bando non copre si scopre
         * in istruttoria, quando l'acquisto è già stato fatto.
         */
        $this->assertSame('unknown', $esito['destination']['eligibility']['status']);
        $this->assertStringContainsString('non è registrata', $esito['summary']);
    }

    public function test_una_destinazione_non_ammissibile_viene_detta(): void
    {
        $vetrate = $this->vetrate();

        app(ExpenseTaxonomyService::class)->setEligibility(
            $this->opere,
            $vetrate->category,
            $vetrate,
            ['is_eligible' => false, 'eligibility_note' => 'escluse dall\'Avviso']
        );

        $esito = $this->simula(10000, $this->opere, $vetrate);

        $this->assertSame('not_eligible', $esito['destination']['eligibility']['status']);
        $this->assertStringContainsString('NON ammissibile', $esito['summary']);
    }

    public function test_spostare_piu_di_quello_che_c_e_viene_segnalato(): void
    {
        $esito = $this->simula(200000, $this->opere, $this->vetrate());

        /*
         * Senza il controllo la simulazione mostrerebbe un capitolo negativo e
         * il totale resterebbe giusto: il piano sembrerebbe coerente mentre
         * una voce è stata svuotata oltre il fondo.
         */
        $this->assertTrue($esito['exceeds_source']);
        $this->assertStringContainsString('oltre il fondo', $esito['summary']);
    }

    // ------------------------------------------------------------------
    // Serve una richiesta formale?
    // ------------------------------------------------------------------

    public function test_lo_spostamento_fra_capitoli_richiede_sempre_una_richiesta(): void
    {
        $esito = $this->simula(10000, $this->opere, $this->vetrate());

        /*
         * Anche su un bando che ammette variazioni dentro la categoria:
         * cambiare la ripartizione fra categorie cambia le quote su cui
         * l'ente ha deliberato.
         */
        $this->assertTrue($esito['formal_request']['required']);
        $this->assertStringContainsString('capitoli di spesa diversi', $esito['formal_request']['reason']);
    }

    public function test_dentro_la_categoria_con_vincolo_di_categoria_non_serve(): void
    {
        $esito = $this->simula(10000, $this->macchinari);

        $this->assertFalse($esito['formal_request']['required']);
        $this->assertStringContainsString('Non serve una richiesta formale', $esito['summary']);
    }

    public function test_con_il_vincolo_sul_preventivo_serve_anche_dentro_la_categoria(): void
    {
        $this->programma->update([
            'spending_constraint' => SpendingConstraint::DettaglioPreventivo->value,
        ]);

        $esito = $this->simula(10000, $this->macchinari);

        $this->assertTrue($esito['formal_request']['required']);
        $this->assertStringContainsString('cambio del bene', $esito['formal_request']['reason']);
    }

    public function test_il_vincolo_altro_si_comporta_come_il_piu_restrittivo(): void
    {
        $this->programma->update(['spending_constraint' => SpendingConstraint::Altro->value]);

        /*
         * «Regole da leggere a parte» non vuol dire «nessuna regola»: finché
         * qualcuno non le ha lette, chiedere una variazione in più costa una
         * PEC, non chiederla costa la spesa.
         */
        $this->assertTrue($this->simula(10000, $this->macchinari)['formal_request']['required']);
    }

    // ------------------------------------------------------------------
    // Le richieste di variazione
    // ------------------------------------------------------------------

    private function richiesta(): VariationRequest
    {
        return app(VariationRequestService::class)->create($this->pratica, [
            'type' => VariationRequest::TYPE_CAMBIO_CATEGORIA,
            'description' => 'Da scaffalature a vetrate divisorie',
            'from_investment_plan_item_id' => $this->scaffalature()->id,
            'to_grant_expense_category_id' => $this->opere->id,
            'amount' => 10000,
        ], $this->admin);
    }

    public function test_una_richiesta_nasce_in_bozza_e_non_tocca_il_piano(): void
    {
        $richiesta = $this->richiesta();

        $this->assertSame(VariationRequestStatus::Bozza, $richiesta->status);
        $this->assertSame(1, $this->pratica->planVersions()->count());
        $this->assertSame(180000.0, (float) $this->scaffalature()->planned_amount);
    }

    public function test_non_si_approva_una_richiesta_mai_inviata(): void
    {
        $richiesta = $this->richiesta();

        /*
         * Sarebbe una variazione che l'ente non ha mai visto, e il piano
         * cambierebbe su un'autorizzazione che non esiste.
         */
        $this->expectExceptionMessage('non si passa a');

        app(VariationRequestService::class)->transition(
            $richiesta,
            VariationRequestStatus::Approvata,
            $this->admin
        );
    }

    public function test_l_approvazione_genera_una_nuova_versione_del_piano(): void
    {
        $servizio = app(VariationRequestService::class);
        $richiesta = $this->richiesta();

        $servizio->transition($richiesta, VariationRequestStatus::InValutazioneInterna, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Inviata, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Approvata, $this->admin);

        $richiesta->refresh();

        $this->assertNotNull($richiesta->resulting_plan_version_id);
        $this->assertSame(2, $this->pratica->planVersions()->count());

        $nuova = $richiesta->resultingVersion;

        $this->assertNotNull($nuova);
        $this->assertSame(InvestmentPlanVersion::KIND_VARIANT, $nuova->kind);

        // La traccia: fra un anno il «perché» è la prima domanda di qualunque
        // controllo.
        $this->assertStringContainsString('Variazione #'.$richiesta->id, (string) $nuova->reason);

        $scaffalature = $nuova->items()->where('description', 'Scaffalature')->first();
        $this->assertSame(170000.0, (float) $scaffalature->planned_amount);

        $vetrate = $nuova->items()
            ->where('grant_expense_category_id', $this->opere->id)
            ->where('planned_amount', 10000)
            ->first();

        $this->assertNotNull($vetrate);
    }

    public function test_approvare_due_volte_non_genera_due_versioni(): void
    {
        $servizio = app(VariationRequestService::class);
        $richiesta = $this->richiesta();

        $servizio->transition($richiesta, VariationRequestStatus::InValutazioneInterna, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Inviata, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Approvata, $this->admin);

        $servizio->applyToPlan($richiesta->refresh(), $this->admin);

        /*
         * Un doppio clic produrrebbe due versioni identiche: la pratica
         * avrebbe due piani «correnti» a un secondo di distanza, e il
         * confronto fra versioni diventerebbe illeggibile.
         */
        $this->assertSame(2, $this->pratica->planVersions()->count());
    }

    public function test_una_richiesta_respinta_non_tocca_il_piano(): void
    {
        $servizio = app(VariationRequestService::class);
        $richiesta = $this->richiesta();

        $servizio->transition($richiesta, VariationRequestStatus::InValutazioneInterna, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Inviata, $this->admin);
        $servizio->transition($richiesta, VariationRequestStatus::Respinta, $this->admin, 'non ammessa');

        $this->assertSame(1, $this->pratica->planVersions()->count());
        $this->assertSame('non ammessa', $richiesta->fresh()->answer_note);
    }

    public function test_una_voce_di_un_altra_pratica_non_si_usa(): void
    {
        $altroClient = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        $altraPratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroClient->id,
            'grant_program_id' => $this->programma->id,
            'title' => 'Altra pratica',
            'created_by' => $this->admin->id,
        ]);

        /*
         * Senza il controllo l'approvazione genererebbe una versione di piano
         * con una voce che non c'entra.
         */
        $this->expectExceptionMessage('non appartiene al piano di questa pratica');

        app(VariationRequestService::class)->create($altraPratica, [
            'type' => VariationRequest::TYPE_CAMBIO_CATEGORIA,
            'description' => 'Tentativo',
            'from_investment_plan_item_id' => $this->scaffalature()->id,
            'amount' => 1000,
        ], $this->admin);
    }

    public function test_la_proposta_del_cliente_si_distingue(): void
    {
        $richiesta = app(VariationRequestService::class)->create(
            $this->pratica,
            [
                'type' => VariationRequest::TYPE_ALTRO,
                'description' => 'Posso usare il risparmio per le vetrate?',
            ],
            $this->admin,
            VariationRequest::ORIGIN_CLIENTE
        );

        /*
         * Distinguere l'origine evita che una domanda del cliente risulti una
         * decisione dello studio.
         */
        $this->assertTrue($richiesta->isFromClient());
    }

    public function test_una_richiesta_senza_descrizione_non_si_registra(): void
    {
        $this->expectExceptionMessage('senza descrizione');

        app(VariationRequestService::class)->create($this->pratica, ['description' => ' '], $this->admin);
    }

    // ------------------------------------------------------------------
    // Le tolleranze
    // ------------------------------------------------------------------

    public function test_senza_righe_ogni_scostamento_e_rilevante(): void
    {
        $esito = app(VariationSimulator::class)->compare(
            10000.0,
            10050.0,
            (int) $this->programma->id,
            null
        );

        /*
         * Una soglia inventata farebbe passare in silenzio differenze che
         * nessuno ha accettato.
         */
        $this->assertSame('scostamento_rilevante', $esito['status']);
        $this->assertStringContainsString('Nessuna tolleranza impostata', $esito['tolerance']['describe']);
    }

    public function test_cento_euro_dentro_e_centouno_fuori(): void
    {
        ToleranceRule::query()->create([
            'comparison' => ToleranceRule::COMPARISON_AMOUNT,
            'amount_threshold' => 100,
            'severity' => RuleSeverity::Warning->value,
            'is_active' => true,
        ]);

        $simulatore = app(VariationSimulator::class);

        // L'esempio della riunione.
        $this->assertSame(
            'entro_tolleranza',
            $simulatore->compare(10000.0, 10100.0, null, null)['status']
        );
        $this->assertSame(
            'scostamento_rilevante',
            $simulatore->compare(10000.0, 10101.0, null, null)['status']
        );
    }

    public function test_la_riga_piu_specifica_vince(): void
    {
        $vetrate = $this->vetrate();

        // Generale: 1.000 euro di tolleranza.
        ToleranceRule::query()->create([
            'comparison' => ToleranceRule::COMPARISON_AMOUNT,
            'amount_threshold' => 1000,
            'severity' => RuleSeverity::Warning->value,
            'is_active' => true,
        ]);

        // Sulle vetrate, su questo bando: nessuna tolleranza.
        ToleranceRule::query()->create([
            'grant_program_id' => $this->programma->id,
            'expense_taxonomy_subcategory_id' => $vetrate->id,
            'comparison' => ToleranceRule::COMPARISON_AMOUNT,
            'amount_threshold' => 0,
            'severity' => RuleSeverity::Blocking->value,
            'is_active' => true,
        ]);

        $esito = app(VariationSimulator::class)->compare(
            10000.0,
            10500.0,
            (int) $this->programma->id,
            $vetrate
        );

        /*
         * Senza un ordine per specificità, la tolleranza applicata
         * dipenderebbe da quale riga il database restituisce prima - e
         * cambierebbe senza che nessuno abbia cambiato niente.
         */
        $this->assertSame('scostamento_rilevante', $esito['status']);
        $this->assertSame('blocking', $esito['tolerance']['severity']);
    }

    public function test_entrambi_significa_che_basta_una_delle_due(): void
    {
        ToleranceRule::query()->create([
            'comparison' => ToleranceRule::COMPARISON_BOTH,
            'amount_threshold' => 100,
            'percent_threshold' => 5,
            'severity' => RuleSeverity::Warning->value,
            'is_active' => true,
        ]);

        $simulatore = app(VariationSimulator::class);

        // 300 su 10.000 = 3%: fuori dai 100 euro, dentro il 5%.
        $this->assertSame(
            'entro_tolleranza',
            $simulatore->compare(10000.0, 10300.0, null, null)['status']
        );

        // 800 su 10.000 = 8%: fuori da entrambe.
        $this->assertSame(
            'scostamento_rilevante',
            $simulatore->compare(10000.0, 10800.0, null, null)['status']
        );
    }

    public function test_importo_identico_e_corrispondente(): void
    {
        $esito = app(VariationSimulator::class)->compare(10000.0, 10000.0, null, null);

        $this->assertSame('corrispondente', $esito['status']);
        $this->assertSame(0.0, $esito['delta']);
    }

    // ------------------------------------------------------------------
    // Il totale non cambia da solo, e le spese seguono il piano
    // ------------------------------------------------------------------

    private function approva(VariationRequest $richiesta): VariationRequest
    {
        $servizio = app(VariationRequestService::class);

        foreach ([
            VariationRequestStatus::InValutazioneInterna,
            VariationRequestStatus::Inviata,
            VariationRequestStatus::Approvata,
        ] as $stato) {
            $richiesta = $servizio->transition($richiesta, $stato, $this->admin);
        }

        return $richiesta;
    }

    private function spesaSu(InvestmentPlanItem $voce, float $importo = 50000): Expense
    {
        return app(ExpenseService::class)->create(
            application: $this->pratica,
            data: [
                'grant_expense_category_id' => $voce->grant_expense_category_id,
                'investment_plan_item_id' => $voce->id,
                'invoice_number' => 'F-1',
                'invoice_date' => now()->subDays(5)->toDateString(),
                'taxable_amount' => $importo,
                'vat_amount' => 0,
                'total_amount' => $importo,
            ],
            actor: $this->admin,
        );
    }

    public function test_senza_capitolo_di_arrivo_l_importo_resta_nello_stesso_capitolo(): void
    {
        $richiesta = $this->approva(app(VariationRequestService::class)->create($this->pratica, [
            'type' => VariationRequest::TYPE_CAMBIO_BENE,
            'description' => 'Soppalco al posto di parte delle scaffalature',
            'from_investment_plan_item_id' => $this->scaffalature()->id,
            'amount' => 10000,
        ], $this->admin));

        $nuova = $richiesta->resultingVersion;

        // «Lo stesso capitolo» non vuol dire «da nessuna parte».
        $this->assertSame(200000.0, (float) $nuova->items()->sum('planned_amount'));
        $this->assertSame(180000.0, (float) $nuova->items()
            ->where('grant_expense_category_id', $this->macchinari->id)->sum('planned_amount'));
        $this->assertSame(170000.0, (float) $nuova->items()
            ->where('description', 'Scaffalature')->value('planned_amount'));
    }

    public function test_dopo_la_variante_la_spesa_segue_la_voce_nel_piano_nuovo(): void
    {
        $spesa = $this->spesaSu($this->scaffalature());

        $nuova = $this->approva($this->richiesta())->resultingVersion;
        $voce = $nuova->items()->where('description', 'Scaffalature')->firstOrFail();

        $this->assertSame($voce->id, $spesa->refresh()->investment_plan_item_id);
        $this->assertSame(120000.0, $voce->remainingToInvoice());
    }

    public function test_una_richiesta_aperta_segue_la_voce_se_il_piano_cambia_prima(): void
    {
        $prima = $this->richiesta();
        $seconda = $this->richiesta();

        $this->approva($prima);
        $nuova = $this->approva($seconda->refresh())->resultingVersion;

        // Due variazioni da 10.000 approvate: ne devono risultare due.
        $this->assertSame(160000.0, (float) $nuova->items()
            ->where('description', 'Scaffalature')->value('planned_amount'));
        $this->assertSame(200000.0, (float) $nuova->items()->sum('planned_amount'));
    }

    public function test_se_la_voce_non_c_e_piu_l_approvazione_si_ferma(): void
    {
        $richiesta = $this->richiesta();

        app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_VARIANT,
            [[
                'grant_expense_category_id' => $this->arredi->id,
                'description' => 'Scrivanie',
                'planned_amount' => 200000,
            ]],
            $this->admin,
            'Piano rifatto'
        );

        try {
            $this->approva($richiesta->refresh());
            $this->fail('Una variazione che non cambia niente non si può dichiarare approvata.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('non c\'è più', $e->getMessage());
        }

        $this->assertSame(VariationRequestStatus::Inviata, $richiesta->refresh()->status);
        $this->assertSame(2, $this->pratica->planVersions()->count());
    }
}
