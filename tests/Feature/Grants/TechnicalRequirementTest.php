<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\TechnicalRequirementStatus;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\TechnicalRequirementType;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\ProcurementService;
use App\Services\Grants\TechnicalRequirementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La rendicontazione tecnica: titoli abilitativi e certificazioni.
 *
 * Le tre proprietà che reggono la fase:
 *
 * - **un suggerimento non è un requisito.** Le vetrate divisorie *possono*
 *   richiedere una SCIA, e possono stare in edilizia libera: un requisito
 *   aperto da sé produrrebbe pratiche edilizie su interventi che non le
 *   richiedono;
 * - **«presentato» pretende il protocollo.** È lo stato che permette di
 *   proseguire in attesa su un titolo che dipende da un ufficio esterno, e
 *   senza protocollazione il dossier proseguirebbe su una parola;
 * - **l'avvio in deroga si registra, non si decide.** La riunione non ha
 *   definito una regola comune, e inventarla autorizzerebbe un avvio che
 *   nessuno ha autorizzato.
 */
class TechnicalRequirementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantExpenseCategory $capitolo;

    private InvestmentPlanVersion $versione;

    private TechnicalRequirementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Carbon::setTestNow('2026-11-26');

        $this->admin = User::factory()->admin()->create();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->capitolo = GrantExpenseCategory::query()->create([
            'grant_program_id' => $programma->id,
            'code' => 'opere',
            'name' => 'Opere murarie',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'investment_end_date' => '2027-06-30',
            'created_by' => $this->admin->id,
        ]);

        $this->versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [[
                'grant_expense_category_id' => $this->capitolo->id,
                'description' => 'Vetrate divisorie',
                'planned_amount' => 10000,
            ]],
            $this->admin
        );

        $this->service = app(TechnicalRequirementService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Collega un acquisto con la sottocategoria «vetrate divisorie», che
     * dichiara la SCIA come titolo possibile.
     */
    private function acquistoConVetrate(): void
    {
        $taxonomy = app(ExpenseTaxonomyService::class);
        $categoria = $taxonomy->upsertCategory(['name' => 'Opere murarie']);

        $sotto = $taxonomy->upsertSubcategory($categoria, [
            'name' => 'Vetrate divisorie',
            'nature' => ExpenseNature::Opera->value,
            'potential_technical_requirements' => 'SCIA (possibile, da valutare sull\'intervento)',
        ]);

        app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Vetrate divisorie',
            'contract_amount' => 10000,
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'investment_plan_item_id' => $this->versione->items()->first()->id,
        ], $this->admin);
    }

    private function requisito(): GrantApplicationTechnicalRequirement
    {
        return GrantApplicationTechnicalRequirement::query()->firstOrFail();
    }

    // ------------------------------------------------------------------
    // I suggerimenti
    // ------------------------------------------------------------------

    public function test_la_tassonomia_suggerisce_il_titolo(): void
    {
        $this->acquistoConVetrate();

        $suggeriti = $this->service->suggestFromPlan($this->pratica);

        $this->assertCount(1, $suggeriti);

        $requisito = $this->requisito();

        $this->assertSame(TechnicalRequirementStatus::Suggerito, $requisito->status);
        $this->assertSame('SCIA', $requisito->type?->name);
        $this->assertSame(
            GrantApplicationTechnicalRequirement::ORIGIN_TAXONOMY,
            $requisito->origin
        );

        // La voce di piano resta collegata: una SCIA può coprire più voci, e
        // sapere quali è il modo di non rifarla per ognuna.
        $this->assertSame(['Vetrate divisorie'], $requisito->planItems->pluck('description')->all());
    }

    public function test_un_suggerimento_non_e_un_requisito(): void
    {
        $this->acquistoConVetrate();
        $this->service->suggestFromPlan($this->pratica);

        $checklist = $this->service->checklist($this->pratica);

        /*
         * Sommarli farebbe sembrare in ritardo una pratica che non ha ancora
         * niente da chiedere: le stesse vetrate possono stare in edilizia
         * libera.
         */
        $this->assertSame(1, $checklist['suggestions_count']);
        $this->assertSame(0, $checklist['confirmed_count']);
        $this->assertSame(0, $checklist['pending_count']);
        $this->assertStringContainsString('non è un requisito', $checklist['message']);
    }

    public function test_la_conferma_lo_rende_un_requisito(): void
    {
        $this->acquistoConVetrate();
        $this->service->suggestFromPlan($this->pratica);

        $this->service->confirm($this->requisito(), $this->admin);

        $checklist = $this->service->checklist($this->pratica);

        $this->assertSame(0, $checklist['suggestions_count']);
        $this->assertSame(1, $checklist['confirmed_count']);
        $this->assertSame(1, $checklist['pending_count']);
    }

    public function test_senza_sottocategoria_non_si_suggerisce_niente(): void
    {
        // Un acquisto senza sottocategoria: non si sa che cosa sia, e
        // dedurre il titolo dal nome della voce produrrebbe titoli su parole
        // somiglianti.
        app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Vetrate divisorie',
            'contract_amount' => 10000,
            'investment_plan_item_id' => $this->versione->items()->first()->id,
        ], $this->admin);

        $this->assertSame([], $this->service->suggestFromPlan($this->pratica));
    }

    public function test_rieseguire_il_suggerimento_non_duplica(): void
    {
        $this->acquistoConVetrate();

        $this->service->suggestFromPlan($this->pratica);
        $this->service->suggestFromPlan($this->pratica);

        $this->assertSame(1, GrantApplicationTechnicalRequirement::query()->count());
    }

    public function test_rieseguirlo_non_riapre_un_titolo_dichiarato_non_necessario(): void
    {
        $this->acquistoConVetrate();
        $this->service->suggestFromPlan($this->pratica);

        $requisito = $this->service->confirm($this->requisito(), $this->admin);

        $this->service->transition(
            $requisito,
            TechnicalRequirementStatus::NonNecessario,
            $this->admin,
            ['not_needed_reason' => 'intervento in edilizia libera']
        );

        $this->service->suggestFromPlan($this->pratica);

        /*
         * Riaprirlo cancellerebbe una decisione presa, e la decisione
         * tornerebbe da chiudere ogni volta che il piano cambia.
         */
        $this->assertSame(
            TechnicalRequirementStatus::NonNecessario,
            $this->requisito()->status
        );
    }

    public function test_il_nome_del_tipo_si_normalizza(): void
    {
        $tipo = $this->service->typeFor('SCIA (possibile, da valutare sull\'intervento)');

        /*
         * Il testo della tassonomia è scritto a mano su un foglio:
         * pretenderlo esatto significherebbe perdere i suggerimenti al primo
         * refuso.
         */
        $this->assertSame('SCIA', $tipo->name);
        $this->assertSame('scia', $tipo->code);
    }

    // ------------------------------------------------------------------
    // Gli stati
    // ------------------------------------------------------------------

    private function requisitoConfermato(): GrantApplicationTechnicalRequirement
    {
        $tipo = TechnicalRequirementType::query()->create([
            'code' => 'agibilita',
            'name' => 'Agibilità',
            'client_explanation' => 'Il certificato che dice che i locali si possono usare.',
            'typical_days' => 120,
            'is_active' => true,
        ]);

        $requisito = GrantApplicationTechnicalRequirement::query()->create([
            'grant_application_id' => $this->pratica->id,
            'technical_requirement_type_id' => $tipo->id,
            'status' => TechnicalRequirementStatus::NonAvviato,
            'origin' => GrantApplicationTechnicalRequirement::ORIGIN_APPLICATION,
        ]);

        return $requisito;
    }

    public function test_presentato_pretende_il_protocollo(): void
    {
        $requisito = $this->requisitoConfermato();

        /*
         * «Presentato» è lo stato che permette di proseguire in attesa: senza
         * protocollazione è un'affermazione senza prova, e il dossier
         * proseguirebbe su una parola.
         */
        $this->expectExceptionMessage('protocollo di presentazione');

        $this->service->transition($requisito, TechnicalRequirementStatus::Presentato, $this->admin);
    }

    public function test_con_il_protocollo_presentato_permette_di_proseguire(): void
    {
        $requisito = $this->requisitoConfermato();

        $aggiornato = $this->service->transition(
            $requisito,
            TechnicalRequirementStatus::Presentato,
            $this->admin,
            ['protocol_reference' => 'PROT-2026-12345']
        );

        /*
         * È il caso di Ostuni citato nella riunione: l'agibilità dipende da un
         * ufficio esterno, e il resto del dossier si può fare intanto.
         */
        $this->assertTrue($aggiornato->status->allowsProgress());
        $this->assertFalse($aggiornato->presentedWithoutProtocol());
    }

    public function test_non_necessario_pretende_un_motivo(): void
    {
        $requisito = $this->requisitoConfermato();

        /*
         * «Non serve» senza spiegazione, fra un anno, non si distingue da una
         * dimenticanza — e in istruttoria è la stessa cosa.
         */
        $this->expectExceptionMessage('Serve il motivo');

        $this->service->transition($requisito, TechnicalRequirementStatus::NonNecessario, $this->admin);
    }

    public function test_ottenuto_registra_la_data_se_manca(): void
    {
        $requisito = $this->requisitoConfermato();

        $aggiornato = $this->service->transition(
            $requisito,
            TechnicalRequirementStatus::Ottenuto,
            $this->admin
        );

        $this->assertSame('2026-11-26', $aggiornato->actual_date?->toDateString());
    }

    public function test_un_titolo_in_attesa_vicino_alla_scadenza_si_segnala(): void
    {
        $requisito = $this->requisitoConfermato();

        $this->service->transition(
            $requisito,
            TechnicalRequirementStatus::Presentato,
            $this->admin,
            ['protocol_reference' => 'PROT-1']
        );

        // L'investimento finisce il 30/06/2027: oltre i 60 giorni.
        $this->assertFalse($requisito->fresh()->pendingNearDeadline(Carbon::parse('2027-06-30')));

        // Ma a 30 giorni sì: un titolo in attesa con la pratica che scade è il
        // caso in cui serve un avviso, non dopo.
        $this->assertTrue($requisito->fresh()->pendingNearDeadline(Carbon::parse('2026-12-20')));
    }

    public function test_un_titolo_ottenuto_non_e_in_attesa(): void
    {
        $requisito = $this->requisitoConfermato();

        $this->service->transition($requisito, TechnicalRequirementStatus::Ottenuto, $this->admin);

        $this->assertFalse($requisito->fresh()->pendingNearDeadline(Carbon::parse('2026-12-01')));
    }

    // ------------------------------------------------------------------
    // L'avvio in deroga
    // ------------------------------------------------------------------

    public function test_la_decisione_sull_avvio_nasce_da_decidere(): void
    {
        $requisito = $this->requisitoConfermato();

        /*
         * Nessuna logica automatica: la riunione non ha definito una regola
         * comune, e inventarla autorizzerebbe un avvio che nessuno ha
         * autorizzato.
         */
        $this->assertSame(
            GrantApplicationTechnicalRequirement::START_UNDECIDED,
            $requisito->start_decision
        );
    }

    public function test_procedere_in_deroga_pretende_una_nota(): void
    {
        $requisito = $this->requisitoConfermato();

        /*
         * È la decisione che espone l'impresa: senza il ragionamento scritto,
         * fra sei mesi nessuno sa su che base si è partiti.
         */
        $this->expectExceptionMessage('serve una nota');

        $this->service->recordStartDecision(
            $requisito,
            GrantApplicationTechnicalRequirement::START_PROCEED,
            $this->admin
        );
    }

    public function test_la_decisione_si_registra_con_chi_e_quando(): void
    {
        $requisito = $this->requisitoConfermato();

        $aggiornato = $this->service->recordStartDecision(
            $requisito,
            GrantApplicationTechnicalRequirement::START_PROCEED,
            $this->admin,
            'parere del tecnico del 20/11: si può avviare con la SCIA protocollata'
        );

        $this->assertSame(
            GrantApplicationTechnicalRequirement::START_PROCEED,
            $aggiornato->start_decision
        );
        $this->assertSame($this->admin->id, $aggiornato->start_decided_by);
        $this->assertNotNull($aggiornato->start_decided_at);
    }

    public function test_attendere_non_pretende_una_nota(): void
    {
        $requisito = $this->requisitoConfermato();

        // Attendere è la scelta prudente: non espone nessuno, e pretendere
        // una giustificazione per la prudenza è burocrazia.
        $aggiornato = $this->service->recordStartDecision(
            $requisito,
            GrantApplicationTechnicalRequirement::START_WAIT,
            $this->admin
        );

        $this->assertSame(
            GrantApplicationTechnicalRequirement::START_WAIT,
            $aggiornato->start_decision
        );
    }

    public function test_una_decisione_inventata_viene_rifiutata(): void
    {
        $this->expectExceptionMessage('non riconosciuta');

        $this->service->recordStartDecision(
            $this->requisitoConfermato(),
            'procedi_e_vediamo',
            $this->admin
        );
    }

    // ------------------------------------------------------------------
    // La checklist
    // ------------------------------------------------------------------

    public function test_senza_titoli_la_checklist_lo_dice_senza_rassicurare(): void
    {
        $checklist = $this->service->checklist($this->pratica);

        /*
         * «Nessun titolo registrato» non è «nessun titolo serve»: per
         * l'edilizia libera non serve, per altri interventi sì, e la
         * differenza non la sa il sistema.
         */
        $this->assertSame([], $checklist['requirements']);
        $this->assertStringContainsString('nessuno ne ha aperto uno', $checklist['message']);
    }

    public function test_la_checklist_porta_la_spiegazione_per_il_cliente(): void
    {
        $this->requisitoConfermato();

        $riga = $this->service->checklist($this->pratica)['requirements'][0];

        /*
         * «Agibilità» non vuol dire niente a chi non fa questo lavoro: un
         * elenco di sigle in Area Cliente si traduce in una telefonata per
         * ogni riga.
         */
        $this->assertStringContainsString('locali si possono usare', $riga['client_explanation']);
        $this->assertSame(120, $riga['typical_days']);
    }

    public function test_senza_spiegazione_semplice_si_usa_il_nome_tecnico(): void
    {
        $tipo = TechnicalRequirementType::query()->create([
            'code' => 'cpi',
            'name' => 'Certificato di prevenzione incendi',
            'is_active' => true,
        ]);

        /*
         * Non si inventa una parafrasi: una spiegazione sbagliata di un titolo
         * abilitativo è peggio di una sigla da chiedere.
         */
        $this->assertSame('Certificato di prevenzione incendi', $tipo->explanationForClient());
    }
}
