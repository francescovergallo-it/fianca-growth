<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Enums\ExpenseNature;
use App\Enums\GrantApplicationStatus as Status;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ExpenseLine;
use App\Models\ExpenseLineAllocation;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * La classificazione da parte di chi carica (§5.3).
 *
 * Quello che si difende:
 *
 * - **dietro l'interruttore**: spento, niente cambia rispetto a prima;
 * - **nessuna proposta vale da sola**: la scelta dell'impresa e il
 *   riconoscimento a parole chiave sono proposte in coda, e l'abbinamento vale
 *   solo dopo la conferma del personale;
 * - **le domande semplici**: le righe senza nessuna proposta tornano
 *   all'impresa, che può dire a quale voce del piano corrispondono;
 * - **l'isolamento**: una voce o una riga di un'altra pratica non si usano.
 */
class ClientClassificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cliente;

    private GrantApplication $pratica;

    private InvestmentPlanItem $voce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $azienda = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda Mia', 'company_size' => 'micro']);
        $this->cliente = User::factory()->clientUser($azienda->id)->create(['must_change_password' => false]);

        $programma = GrantProgram::factory()->create(['name' => 'Bando di prova']);
        $capitolo = $programma->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 0, 'is_active' => true]);

        $this->pratica = $this->ammessa($azienda, $programma, 'PRA-MIA');

        $versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [['grant_expense_category_id' => $capitolo->id, 'description' => 'Tornio', 'planned_amount' => 10000]],
            $this->admin
        );
        $this->voce = $versione->items()->firstOrFail();
    }

    private function ammessa(Client $azienda, GrantProgram $programma, string $codice): GrantApplication
    {
        $pratica = app(GrantApplicationService::class)->create([
            'client_id' => $azienda->id,
            'grant_program_id' => $programma->id,
            'code' => $codice,
        ], $this->admin);

        $pratica->forceFill(['status' => Status::Ammessa])->save();

        return $pratica->refresh();
    }

    private function accendi(): void
    {
        config(['fianca.classification.client_classification_enabled' => true]);
    }

    private function fatturaXml(string $descrizione = 'Tornio a controllo numerico', string $numero = 'FT-1'): UploadedFile
    {
        $xml = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <p:FatturaElettronica versione="FPR12" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2">
          <FatturaElettronicaHeader>
            <CedentePrestatore>
              <DatiAnagrafici>
                <IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>03288020732</IdCodice></IdFiscaleIVA>
                <Anagrafica><Denominazione>Officine Meccaniche Srl</Denominazione></Anagrafica>
              </DatiAnagrafici>
            </CedentePrestatore>
          </FatturaElettronicaHeader>
          <FatturaElettronicaBody>
            <DatiGenerali>
              <DatiGeneraliDocumento>
                <TipoDocumento>TD01</TipoDocumento>
                <Divisa>EUR</Divisa>
                <Data>2026-03-15</Data>
                <Numero>{$numero}</Numero>
                <ImportoTotaleDocumento>12200.00</ImportoTotaleDocumento>
              </DatiGeneraliDocumento>
            </DatiGenerali>
            <DatiBeniServizi>
              <DettaglioLinee>
                <NumeroLinea>1</NumeroLinea>
                <Descrizione>{$descrizione}</Descrizione>
                <Quantita>1.00</Quantita>
                <PrezzoUnitario>10000.00</PrezzoUnitario>
                <PrezzoTotale>10000.00</PrezzoTotale>
                <AliquotaIVA>22.00</AliquotaIVA>
              </DettaglioLinee>
              <DatiRiepilogo>
                <AliquotaIVA>22.00</AliquotaIVA>
                <ImponibileImporto>10000.00</ImponibileImporto>
                <Imposta>2200.00</Imposta>
              </DatiRiepilogo>
            </DatiBeniServizi>
          </FatturaElettronicaBody>
        </p:FatturaElettronica>
        XML;

        return UploadedFile::fake()->createWithContent('fattura.xml', $xml);
    }

    private function carica(array $extra = [], ?UploadedFile $file = null)
    {
        return $this->actingAs($this->cliente)->post(
            route('client-area.applications.expenses.store', $this->pratica->id),
            ['files' => [$file ?? $this->fatturaXml()]] + $extra
        );
    }

    // ------------------------------------------------------------------
    // L'interruttore
    // ------------------------------------------------------------------

    public function test_a_interruttore_spento_niente_cambia(): void
    {
        $this->carica(['investment_plan_item_id' => $this->voce->id])->assertSessionHas('success');

        $this->assertSame(0, ExpenseLineAllocation::query()->count());
        $this->assertSame(0, Alert::query()->where('type', AlertType::ClientUploadToMatch->value)->count());

        $this->actingAs($this->cliente)
            ->get(route('client-area.applications.show', $this->pratica->id))
            ->assertInertia(fn (Assert $page) => $page->where('classification', null));

        $this->actingAs($this->cliente)
            ->getJson(route('client-area.classification.search', ['q' => 'tornio']))
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Le proposte
    // ------------------------------------------------------------------

    public function test_la_scelta_dell_impresa_e_una_proposta_e_non_vale(): void
    {
        $this->accendi();

        $this->carica(['investment_plan_item_id' => $this->voce->id])->assertSessionHas('success');

        $proposta = ExpenseLineAllocation::query()->where('source', ExpenseLineAllocation::SOURCE_CLIENT)->firstOrFail();

        $this->assertSame($this->voce->id, $proposta->investment_plan_item_id);
        $this->assertSame(10000.0, (float) $proposta->amount);

        // Vale solo dopo la conferma del personale.
        $this->assertNull($proposta->confirmed_at);
        $this->assertSame($this->cliente->id, $proposta->proposed_by);
    }

    public function test_il_riconoscimento_a_parole_chiave_propone_senza_confidenza(): void
    {
        $this->accendi();

        $tassonomia = app(ExpenseTaxonomyService::class);
        $categoria = $tassonomia->upsertCategory(['name' => 'Macchinari']);
        $tassonomia->upsertSubcategory($categoria, ['name' => 'Tornio', 'nature' => ExpenseNature::BeneFisico->value]);

        $this->carica()->assertSessionHas('success');

        $proposta = ExpenseLineAllocation::query()->where('source', ExpenseLineAllocation::SOURCE_KEYWORDS)->firstOrFail();

        /*
         * Nessun numero inventato: senza confidenza, la proposta conta come
         * confidenza bassa e in coda lo dice.
         */
        $this->assertNull($proposta->confidence);
        $this->assertTrue($proposta->isLowConfidence());
        $this->assertNull($proposta->confirmed_at);
    }

    public function test_lo_studio_viene_avvisato(): void
    {
        $this->accendi();

        $this->carica()->assertSessionHas('success');

        $avviso = Alert::query()->where('type', AlertType::ClientUploadToMatch->value)->firstOrFail();

        $this->assertStringContainsString('FT-1', $avviso->staff_message);
        $this->assertStringContainsString('non valgono finché non le confermi', $avviso->staff_message);
    }

    public function test_una_voce_di_un_altra_pratica_si_ignora(): void
    {
        $this->accendi();

        $altra = $this->ammessa(
            Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']),
            $this->pratica->program,
            'PRA-ALTRA'
        );
        $versione = app(InvestmentPlanService::class)->createVersion(
            $altra,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [['grant_expense_category_id' => $this->pratica->program->expenseCategories()->value('id'), 'description' => 'Altro', 'planned_amount' => 1]],
            $this->admin
        );

        $this->carica(['investment_plan_item_id' => $versione->items()->value('id')])->assertSessionHas('success');

        $this->assertSame(0, ExpenseLineAllocation::query()->where('source', ExpenseLineAllocation::SOURCE_CLIENT)->count());
    }

    // ------------------------------------------------------------------
    // Le domande semplici
    // ------------------------------------------------------------------

    public function test_una_riga_senza_proposte_torna_all_impresa_come_domanda(): void
    {
        $this->accendi();

        // Nessuna tassonomia, nessuna scelta: la riga resta senza proposte.
        $this->carica()->assertSessionHas('success');

        $this->actingAs($this->cliente)
            ->get(route('client-area.applications.show', $this->pratica->id))
            ->assertInertia(fn (Assert $page) => $page
                ->has('classification.questions', 1)
                ->where('classification.questions.0.description', 'Tornio a controllo numerico')
                ->has('classification.plan', 1));
    }

    public function test_la_risposta_dell_impresa_diventa_una_proposta_e_la_domanda_sparisce(): void
    {
        $this->accendi();
        $this->carica();

        $riga = ExpenseLine::query()->firstOrFail();

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.lines.answer', [$this->pratica->id, $riga->id]), [
                'investment_plan_item_id' => $this->voce->id,
            ])
            ->assertSessionHas('success');

        $proposta = $riga->allocations()->firstOrFail();
        $this->assertSame(ExpenseLineAllocation::SOURCE_CLIENT, $proposta->source);
        $this->assertNull($proposta->confirmed_at);

        $this->actingAs($this->cliente)
            ->get(route('client-area.applications.show', $this->pratica->id))
            ->assertInertia(fn (Assert $page) => $page->has('classification.questions', 0));
    }

    public function test_non_si_risponde_su_una_riga_di_un_altra_pratica(): void
    {
        $this->accendi();
        $this->carica();
        $riga = ExpenseLine::query()->firstOrFail();

        $altra = $this->ammessa(
            Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']),
            $this->pratica->program,
            'PRA-ALTRA'
        );
        $intruso = User::factory()->clientUser($altra->client_id)->create(['must_change_password' => false]);

        $this->actingAs($intruso)
            ->post(route('client-area.applications.lines.answer', [$altra->id, $riga->id]), [
                'investment_plan_item_id' => $this->voce->id,
            ])
            ->assertNotFound();

        $this->assertSame(0, $riga->allocations()->count());
    }

    public function test_la_ricerca_mostra_solo_nome_e_categoria(): void
    {
        $this->accendi();

        $tassonomia = app(ExpenseTaxonomyService::class);
        $categoria = $tassonomia->upsertCategory(['name' => 'Hardware']);
        $tassonomia->upsertSubcategory($categoria, ['name' => 'Computer portatile', 'nature' => ExpenseNature::BeneFisico->value]);

        $risposta = $this->actingAs($this->cliente)
            ->getJson(route('client-area.classification.search', ['q' => 'computer']))
            ->assertOk()
            ->json();

        $this->assertSame('Computer portatile', $risposta[0]['name']);
        // Ammissibilità e validazione sono lavoro dello studio.
        $this->assertSame(['id', 'name', 'category'], array_keys($risposta[0]));
    }

    // ------------------------------------------------------------------
    // Le statistiche
    // ------------------------------------------------------------------

    public function test_le_statistiche_contano_le_proposte_per_origine(): void
    {
        $this->accendi();
        $this->carica(['investment_plan_item_id' => $this->voce->id]);

        $this->actingAs($this->admin)
            ->get(route('taxonomy.matching-stats'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Taxonomy/MatchingStats')
                ->where('stats.by_source.client.proposed', 1)
                ->where('stats.by_source.client.confirmed', 0)
                ->where('stats.median_hours_to_confirm', null)
                ->where('clientClassificationEnabled', true));
    }
}
