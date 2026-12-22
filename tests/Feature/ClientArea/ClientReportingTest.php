<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\InvoicingMode;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\GrantProgram;
use App\Models\IntegrationRequest;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use App\Models\TechnicalRequirementType;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\IntegrationRequestService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\ProcurementService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * La rendicontazione nell'Area Cliente (§12 del brief).
 *
 * Quello che si difende:
 *
 * - **l'isolamento**: l'impresa non vede gli acquisti di un'altra impresa, e
 *   non può fare domande né segnalare PEC su pratiche che non sono sue;
 * - **le frasi**: «manca la contabile del bonifico eseguito per la fattura
 *   n. 12», non «passo pagamento: da verificare»;
 * - **quello che non esce**: suggerimenti di titoli tecnici, controlli
 *   sull'effetto incentivazione, note interne, dati di firma;
 * - **la risposta la dà lo studio**: la domanda sulla variazione produce un
 *   avviso con l'esito del simulatore, e al cliente non arriva l'esito.
 */
class ClientReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cliente;

    private GrantApplication $pratica;

    private GrantApplication $altra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $mia = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Mia',
            'company_size' => 'micro',
        ]);
        $estranea = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Altra',
            'company_size' => 'micro',
        ]);

        $this->cliente = User::factory()->clientUser($mia->id)->create(['must_change_password' => false]);

        $programma = GrantProgram::factory()->create(['name' => 'Bando di prova']);
        $programma->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Investimento produttivo',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->pratica = $this->ammessa($mia, $programma, 'PRA-MIA');
        $this->altra = $this->ammessa($estranea, $programma, 'PRA-ALTRA');
    }

    private function ammessa(Client $client, GrantProgram $programma, string $codice): GrantApplication
    {
        $pratica = app(GrantApplicationService::class)->create([
            'client_id' => $client->id,
            'grant_program_id' => $programma->id,
            'code' => $codice,
            'planned_investment_amount' => 100000,
        ], $this->admin);

        /*
         * Lo stato si imposta direttamente: qui interessa che la pratica sia
         * ammessa, non il percorso per arrivarci (che ha i suoi test).
         */
        $pratica->forceFill([
            'status' => Status::Ammessa,
            'investment_end_date' => Carbon::today()->addDays(30),
        ])->save();

        return $pratica->refresh();
    }

    private function acquisto(GrantApplication $pratica, string $descrizione = 'Tornio CNC', ?int $voceId = null): Procurement
    {
        return app(ProcurementService::class)->create($pratica, [
            'description' => $descrizione,
            'contract_amount' => 10000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
            'investment_plan_item_id' => $voceId,
        ], $this->admin);
    }

    private function fattura(GrantApplication $pratica, Procurement $acquisto, string $numero = '12'): Expense
    {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => $numero,
            'invoice_date' => '2026-11-10',
            'taxable_amount' => 10000,
            'vat_amount' => 2200,
            'total_amount' => 12200,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);
    }

    private function pagina(): array
    {
        $props = [];

        $this->actingAs($this->cliente)
            ->get(route('client-area.applications.show', $this->pratica->id))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $page->component('ClientArea/Application');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    // ------------------------------------------------------------------
    // Isolamento
    // ------------------------------------------------------------------

    public function test_l_impresa_non_vede_gli_acquisti_di_un_altra(): void
    {
        $this->acquisto($this->pratica, 'Tornio CNC');
        $this->acquisto($this->altra, 'ACQUISTO-DI-UN-ALTRA-IMPRESA');

        $props = $this->pagina();

        $this->assertCount(1, $props['reporting']['procurements']);
        $this->assertStringNotContainsString('ACQUISTO-DI-UN-ALTRA-IMPRESA', json_encode($props));
    }

    public function test_la_pratica_di_un_altra_impresa_non_si_apre(): void
    {
        $this->actingAs($this->cliente)
            ->get(route('client-area.applications.show', $this->altra->id))
            ->assertNotFound();
    }

    public function test_non_si_chiede_una_variazione_su_un_acquisto_altrui(): void
    {
        $estraneo = $this->acquisto($this->altra);

        // Anche passando la pratica giusta e l'acquisto sbagliato.
        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $estraneo->id]), [
                'change' => 'Vorrei comprare una fresatrice al posto del tornio.',
            ])
            ->assertNotFound();

        $this->assertSame(0, Alert::query()->where('type', AlertType::VariationQuestion->value)->count());
    }

    public function test_non_si_segnala_una_pec_su_una_pratica_altrui(): void
    {
        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.pec.store', $this->altra->id), [
                'received_at' => Carbon::today()->toDateString(),
            ])
            ->assertNotFound();

        $this->assertSame(0, IntegrationRequest::query()->count());
    }

    // ------------------------------------------------------------------
    // Le frasi
    // ------------------------------------------------------------------

    public function test_il_pagamento_mancante_si_dice_fattura_per_fattura(): void
    {
        $acquisto = $this->acquisto($this->pratica);
        $this->fattura($this->pratica, $acquisto, '12');

        $daFare = $this->pagina()['reporting']['procurements'][0]['to_do'];

        $this->assertContains('Manca la contabile del bonifico eseguito per la fattura n. 12.', $daFare);
    }

    public function test_un_bonifico_senza_cro_si_spiega(): void
    {
        $acquisto = $this->acquisto($this->pratica);
        $fattura = $this->fattura($this->pratica, $acquisto, '12');

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 12200,
            'method' => 'bonifico',
        ]);

        $daFare = implode(' ', $this->pagina()['reporting']['procurements'][0]['to_do']);

        // Il CRO è sulla contabile, non sulla disposizione: è lì che va cercato.
        $this->assertStringContainsString('manca il numero CRO o TRN', $daFare);
        $this->assertStringContainsString('fattura n. 12', $daFare);
    }

    public function test_il_controllo_sulle_date_non_arriva_al_cliente(): void
    {
        $this->acquisto($this->pratica);

        $props = $this->pagina();

        /*
         * È una verifica dello studio: mostrarla come «mancante» manderebbe
         * l'impresa a cercare un documento che non esiste.
         */
        $this->assertStringNotContainsString('incentivazione', mb_strtolower(json_encode($props['reporting'], JSON_UNESCAPED_UNICODE)));
    }

    public function test_un_bene_fisico_chiede_la_prova_di_consegna(): void
    {
        $this->acquisto($this->pratica);

        $daFare = implode(' ', $this->pagina()['reporting']['procurements'][0]['to_do']);

        $this->assertStringContainsString('DDT', $daFare);
    }

    // ------------------------------------------------------------------
    // Promemoria, integrazioni, titoli
    // ------------------------------------------------------------------

    public function test_il_promemoria_dice_quanto_e_entro_quando(): void
    {
        $acquisto = $this->acquisto($this->pratica);
        $this->fattura($this->pratica, $acquisto);

        $promemoria = $this->pagina()['reporting']['payment_reminders'];

        $this->assertCount(1, $promemoria);
        $this->assertSame(30, $promemoria[0]['days_left']);
        $this->assertStringContainsString('entro il', $promemoria[0]['message']);
    }

    public function test_senza_termine_il_promemoria_non_si_inventa(): void
    {
        $this->pratica->forceFill(['investment_end_date' => null])->save();
        $acquisto = $this->acquisto($this->pratica);
        $this->fattura($this->pratica, $acquisto);

        $this->assertSame([], $this->pagina()['reporting']['payment_reminders']);
    }

    public function test_l_impresa_vede_solo_gli_elementi_che_toccano_a_lei(): void
    {
        $servizio = app(IntegrationRequestService::class);
        $richiesta = $servizio->create($this->pratica, ['received_at' => Carbon::today()->subDay()]);
        $servizio->addItem($richiesta, ['description' => 'Visura aggiornata', 'responsible' => 'impresa']);
        $servizio->addItem($richiesta, ['description' => 'ELEMENTO-DELLO-STUDIO', 'responsible' => 'studio']);

        $integrazioni = $this->pagina()['reporting']['integrations'];

        $this->assertCount(1, $integrazioni);
        $this->assertSame(['Visura aggiornata'], array_column($integrazioni[0]['items'], 'description'));
        $this->assertSame(1, $integrazioni[0]['studio_items_pending']);
    }

    public function test_i_titoli_suggeriti_non_arrivano_al_cliente(): void
    {
        $tipo = TechnicalRequirementType::query()->firstOrCreate(
            ['code' => 'scia_prova'],
            ['name' => 'SCIA', 'is_active' => true]
        );

        GrantApplicationTechnicalRequirement::query()->create([
            'grant_application_id' => $this->pratica->id,
            'technical_requirement_type_id' => $tipo->id,
            'status' => 'suggerito',
        ]);

        // Un suggerimento non è un requisito: dirlo farebbe aprire una pratica
        // edilizia che forse non serve.
        $this->assertSame([], $this->pagina()['reporting']['technical']);

        GrantApplicationTechnicalRequirement::query()->update(['status' => 'non_avviato']);

        $this->assertCount(1, $this->pagina()['reporting']['technical']);
    }

    public function test_nessun_dato_di_firma_o_timbro_nel_payload(): void
    {
        $this->acquisto($this->pratica);

        /*
         * Si guardano le CHIAVI, non i testi: «preventivo accettato e
         * firmato» è una frase legittima, una chiave `signature` no.
         */
        $chiavi = [];
        array_walk_recursive(
            $this->pagina()['reporting'],
            function ($valore, $chiave) use (&$chiavi): void {
                $chiavi[] = mb_strtolower((string) $chiave);
            }
        );
        $chiavi = implode(' ', $chiavi);

        foreach (['signature', 'firma', 'timbro', 'stamp', 'delegation', 'delega'] as $parola) {
            $this->assertStringNotContainsString($parola, $chiavi);
        }
    }

    // ------------------------------------------------------------------
    // «Ho ricevuto una PEC»
    // ------------------------------------------------------------------

    public function test_la_pec_segnalata_apre_una_richiesta_e_avvisa_lo_studio(): void
    {
        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.pec.store', $this->pratica->id), [
                'received_at' => Carbon::today()->subDays(2)->toDateString(),
                'subject' => 'Richiesta integrazione documentale',
                'file' => UploadedFile::fake()->create('pec.pdf', 20, 'application/pdf'),
            ])
            ->assertSessionHas('success');

        $richiesta = IntegrationRequest::query()->firstOrFail();

        $this->assertSame(IntegrationRequest::ORIGIN_CLIENT, $richiesta->origin);
        $this->assertSame(Carbon::today()->subDays(2)->toDateString(), $richiesta->received_at->toDateString());
        $this->assertNotNull($richiesta->pec_document_id);

        $avviso = Alert::query()->where('type', AlertType::ClientReportedPec->value)->firstOrFail();
        $this->assertStringContainsString('Il termine decorre dalla ricezione', $avviso->staff_message);
    }

    public function test_la_pec_si_segnala_anche_senza_allegato(): void
    {
        /*
         * Chi la segnala dal telefono può non averla sottomano: rifiutare la
         * segnalazione per l'allegato farebbe perdere la data.
         */
        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.pec.store', $this->pratica->id), [
                'received_at' => Carbon::today()->toDateString(),
            ])
            ->assertSessionHas('success');

        $this->assertNull(IntegrationRequest::query()->firstOrFail()->pec_document_id);
        $this->assertStringContainsString(
            'non è stata allegata',
            Alert::query()->where('type', AlertType::ClientReportedPec->value)->firstOrFail()->staff_message
        );
    }

    public function test_la_pec_vuole_la_data_e_non_nel_futuro(): void
    {
        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.pec.store', $this->pratica->id), [])
            ->assertSessionHasErrors('received_at');

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.pec.store', $this->pratica->id), [
                'received_at' => Carbon::tomorrow()->toDateString(),
            ])
            ->assertSessionHasErrors('received_at');

        $this->assertSame(0, IntegrationRequest::query()->count());
    }

    // ------------------------------------------------------------------
    // «Posso cambiare questo acquisto?»
    // ------------------------------------------------------------------

    public function test_la_domanda_porta_il_simulatore_allo_studio_e_non_al_cliente(): void
    {
        $versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [[
                'grant_expense_category_id' => $this->pratica->program->expenseCategories()->first()->id,
                'description' => 'Tornio',
                'planned_amount' => 10000,
            ]],
            $this->admin
        );

        $acquisto = $this->acquisto($this->pratica, 'Tornio CNC', $versione->items()->first()->id);

        $risposta = $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $acquisto->id]), [
                'change' => 'Vorrei una fresatrice al posto del tornio, costa meno.',
                'estimated_amount' => 8000,
            ]);

        $risposta->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'non procedete'));

        $avviso = Alert::query()->where('type', AlertType::VariationQuestion->value)->firstOrFail();

        $this->assertStringContainsString('fresatrice', $avviso->staff_message);
        $this->assertStringContainsString('Esito del simulatore', $avviso->staff_message);
        $this->assertTrue($avviso->context['simulation']['ok']);

        // Al cliente arriva «vi rispondiamo noi», non l'esito.
        $this->assertStringNotContainsString('simulatore', mb_strtolower($avviso->client_message));
    }

    public function test_senza_voce_di_piano_la_simulazione_non_eseguita_si_dichiara(): void
    {
        $acquisto = $this->acquisto($this->pratica);

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $acquisto->id]), [
                'change' => 'Vorrei una fresatrice al posto del tornio.',
            ])
            ->assertSessionHas('success');

        $this->assertStringContainsString(
            'Simulazione non eseguita',
            Alert::query()->where('type', AlertType::VariationQuestion->value)->firstOrFail()->staff_message
        );
    }

    public function test_l_importo_stimato_all_italiana_si_legge_giusto(): void
    {
        $versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [[
                'grant_expense_category_id' => $this->pratica->program->expenseCategories()->first()->id,
                'description' => 'Tornio',
                'planned_amount' => 10000,
            ]],
            $this->admin
        );

        $acquisto = $this->acquisto($this->pratica, 'Tornio CNC', $versione->items()->first()->id);

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $acquisto->id]), [
                'change' => 'Vorrei una fresatrice al posto del tornio, costa un po\' meno.',
                'estimated_amount' => '1.800,25',
            ])
            ->assertSessionHasNoErrors();

        $avviso = Alert::query()->where('type', AlertType::VariationQuestion->value)->firstOrFail();

        /*
         * «1.800,25» è milleottocento e venticinque, non 1,8: se lo leggesse
         * 1,8 scriverebbe «1,80 €» e il simulatore girerebbe su 1,8.
         */
        $this->assertStringContainsString('Importo stimato: 1.800,25 €', $avviso->staff_message);

        // La voce di piano vale 10.000, quindi il min() non taglia l'importo.
        $this->assertEqualsWithDelta(1800.25, (float) $avviso->context['simulation']['amount'], 0.001);
    }

    public function test_un_importo_stimato_non_numerico_viene_rifiutato(): void
    {
        $acquisto = $this->acquisto($this->pratica);

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $acquisto->id]), [
                'change' => 'Vorrei una fresatrice al posto del tornio.',
                'estimated_amount' => 'tanti soldi',
            ])
            ->assertSessionHasErrors('estimated_amount');
    }

    public function test_la_domanda_vuole_qualche_parola(): void
    {
        $acquisto = $this->acquisto($this->pratica);

        $this->actingAs($this->cliente)
            ->post(route('client-area.applications.variation.ask', [$this->pratica->id, $acquisto->id]), [
                'change' => 'no',
            ])
            ->assertSessionHasErrors('change');
    }
}
