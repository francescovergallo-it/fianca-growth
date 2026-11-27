<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\InvoicingMode;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\ExpenseLineAllocation;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use App\Models\TechnicalRequirementType;
use App\Models\User;
use App\Models\VariationRequest;
use App\Services\Grants\IntegrationRequestService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\MatchingService;
use App\Services\Grants\ProcurementService;
use App\Services\Grants\VariationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Le pagine del dossier di rendicontazione.
 *
 * Le regole stanno nei servizi e hanno i loro test: qui si difendono le tre
 * cose che sono della pagina.
 *
 * - **l'appartenenza**: imputazioni, pagamenti ed elementi d'integrazione non
 *   hanno la pratica nell'URL, e senza controllo cambiando un numero si
 *   confermerebbe l'imputazione di un'altra pratica;
 * - **i permessi**: chi legge vede, chi non scrive non conferma;
 * - **il messaggio del servizio arriva intero**: è scritto per chi deve
 *   rimediare, e una pagina che lo sostituisce con «errore» lo spreca.
 */
class ReportingDossierPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantApplication $altra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $this->pratica = $this->nuovaPratica('Alfa S.r.l.', 'PR-1');
        $this->altra = $this->nuovaPratica('Beta S.r.l.', 'PR-2');
    }

    private function nuovaPratica(string $azienda, string $codice): GrantApplication
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $azienda,
            'company_size' => 'micro',
        ]);

        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA '.$codice,
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica '.$codice,
            'code' => $codice,
            'created_by' => $this->admin->id,
        ]);
    }

    private function acquisto(GrantApplication $pratica): Procurement
    {
        return app(ProcurementService::class)->create($pratica, [
            'description' => 'Linea di produzione',
            'contract_amount' => 10000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ], $this->admin);
    }

    private function fattura(GrantApplication $pratica, ?Procurement $acquisto = null, float $imponibile = 1000): Expense
    {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $pratica->id,
            'procurement_id' => $acquisto?->id,
            'invoice_number' => 'FT-'.uniqid(),
            'invoice_date' => '2026-11-10',
            'taxable_amount' => $imponibile,
            'vat_amount' => round($imponibile * 0.22, 2),
            'total_amount' => round($imponibile * 1.22, 2),
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);
    }

    private function riga(Expense $fattura, float $totale = 1000): ExpenseLine
    {
        return ExpenseLine::query()->create([
            'expense_id' => $fattura->id,
            'description' => 'Computer',
            'quantity' => 1,
            'unit_price' => $totale,
            'total' => $totale,
            'vat_rate' => 22,
        ]);
    }

    private function proposta(ExpenseLine $riga, float $importo = 1000): ExpenseLineAllocation
    {
        return app(MatchingService::class)->propose($riga, [
            'amount' => $importo,
            'explanation' => 'Proposta di prova',
        ]);
    }

    private function pagamento(Expense $fattura, array $extra = []): ExpensePayment
    {
        return ExpensePayment::query()->create(array_merge([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 1220,
            'method' => 'bonifico',
        ], $extra));
    }

    // ------------------------------------------------------------------
    // Le pagine si aprono
    // ------------------------------------------------------------------

    public function test_il_dossier_mostra_le_cinque_sezioni(): void
    {
        $this->acquisto($this->pratica);
        $this->riga($this->fattura($this->pratica));

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Grants/Dossier/Index')
                ->has('procurements', 1)
                ->has('queue', 1)
                ->has('technical')
                ->has('integrations.requests')
                ->has('regional.pending_rows', 1)
                ->where('can.update', true));
    }

    public function test_la_riga_in_coda_dice_perche_ci_sta(): void
    {
        $this->riga($this->fattura($this->pratica));

        /*
         * «Nessuno l'ha guardata» si risolve guardandola, «due proposte
         * diverse» scegliendo: il motivo cambia il lavoro.
         */
        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertInertia(fn (Assert $page) => $page
                ->where('queue.0.reason', 'nessuna proposta: va classificata'));
    }

    public function test_la_scheda_acquisto_mostra_checklist_e_confronto(): void
    {
        $acquisto = $this->acquisto($this->pratica);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.show', [$this->pratica, $acquisto]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Grants/Dossier/Show')
                ->has('procurement.checklist')
                ->has('comparison.comparisons')
                // Senza voce di piano il confronto non si fa, e lo si dice.
                ->where('comparison.plan_item_missing', true)
                ->has('release.message'));
    }

    public function test_un_acquisto_di_un_altra_pratica_non_si_apre(): void
    {
        $estraneo = $this->acquisto($this->altra);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.show', [$this->pratica, $estraneo]))
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // I permessi
    // ------------------------------------------------------------------

    public function test_chi_legge_vede_ma_non_conferma(): void
    {
        $lettore = User::factory()->viewer()->create();
        // Chi legge vede solo le aziende assegnate: senza, il 403 coprirebbe la prova.
        $lettore->assignedClients()->attach($this->pratica->client_id);
        $allocazione = $this->proposta($this->riga($this->fattura($this->pratica)));

        $this->actingAs($lettore)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.update', false));

        $this->actingAs($lettore)
            ->post(route('grant-applications.dossier.allocation.confirm', [$this->pratica, $allocazione]))
            ->assertForbidden();

        $this->assertNull($allocazione->fresh()->confirmed_at);
    }

    public function test_il_cliente_non_entra_nel_dossier(): void
    {
        $cliente = User::factory()->clientUser($this->pratica->client_id)->create();

        $this->actingAs($cliente)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Abbinamento
    // ------------------------------------------------------------------

    public function test_la_conferma_porta_nome_e_data(): void
    {
        $allocazione = $this->proposta($this->riga($this->fattura($this->pratica)));

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.allocation.confirm', [$this->pratica, $allocazione]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $allocazione->refresh();

        $this->assertSame($this->admin->id, $allocazione->confirmed_by);
        $this->assertNotNull($allocazione->confirmed_at);
    }

    public function test_non_si_conferma_l_imputazione_di_un_altra_pratica(): void
    {
        $estranea = $this->proposta($this->riga($this->fattura($this->altra)));

        // La pratica nell'URL è la nostra, l'imputazione no.
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.allocation.confirm', [$this->pratica, $estranea]))
            ->assertNotFound();

        $this->assertNull($estranea->fresh()->confirmed_at);
    }

    public function test_l_errore_del_servizio_arriva_intero(): void
    {
        $riga = $this->riga($this->fattura($this->pratica), 1000);
        $prima = $this->proposta($riga, 800);
        $seconda = $this->proposta($riga, 800);

        app(MatchingService::class)->confirm($prima, $this->admin);

        /*
         * La seconda porterebbe la riga a 1.600 su 1.000. Il servizio lo dice
         * con i numeri: la pagina non lo deve ridurre a «errore».
         */
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.allocation.confirm', [$this->pratica, $seconda]))
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'non può superare la riga'));

        $this->assertNull($seconda->fresh()->confirmed_at);
    }

    public function test_l_imputazione_a_mano_si_conferma_subito(): void
    {
        $riga = $this->riga($this->fattura($this->pratica), 500);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.line.allocate', [$this->pratica, $riga]), [
                'amount' => 500,
            ])
            ->assertSessionHas('success');

        $this->assertSame(1, $riga->allocations()->whereNotNull('confirmed_at')->count());
    }

    public function test_non_si_imputa_su_un_acquisto_di_un_altra_pratica(): void
    {
        $riga = $this->riga($this->fattura($this->pratica), 500);
        $estraneo = $this->acquisto($this->altra);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.line.allocate', [$this->pratica, $riga]), [
                'amount' => 500,
                'procurement_id' => $estraneo->id,
            ])
            ->assertSessionHasErrors('procurement_id');

        $this->assertSame(0, $riga->allocations()->count());
    }

    // ------------------------------------------------------------------
    // Acquisti e documenti
    // ------------------------------------------------------------------

    public function test_un_acquisto_nuovo_apre_la_sua_scheda(): void
    {
        $risposta = $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.store', $this->pratica), [
                'description' => 'Software gestionale',
                'nature' => ExpenseNature::Software->value,
            ]);

        $acquisto = Procurement::query()->where('description', 'Software gestionale')->firstOrFail();

        $risposta->assertRedirect(route('grant-applications.dossier.show', [$this->pratica, $acquisto]));
        $this->assertSame((int) $this->pratica->id, (int) $acquisto->grant_application_id);
    }

    public function test_un_acquisto_senza_descrizione_non_si_registra(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.store', $this->pratica), ['description' => ''])
            ->assertSessionHasErrors('description');

        $this->assertSame(0, Procurement::query()->count());
    }

    // ------------------------------------------------------------------
    // Pagamenti
    // ------------------------------------------------------------------

    public function test_un_pagamento_senza_cro_non_si_verifica_e_lo_dice(): void
    {
        $pagamento = $this->pagamento($this->fattura($this->pratica));

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.payment.verify', [$this->pratica, $pagamento]))
            ->assertSessionHas('error');

        $this->assertSame(ExpensePayment::VERIFICATION_PENDING, $pagamento->fresh()->verification_status);
    }

    public function test_un_pagamento_si_respinge_solo_con_il_motivo(): void
    {
        $pagamento = $this->pagamento($this->fattura($this->pratica));

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.payment.reject', [$this->pratica, $pagamento]), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(ExpensePayment::VERIFICATION_PENDING, $pagamento->fresh()->verification_status);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.payment.reject', [$this->pratica, $pagamento]), [
                'reason' => 'Il bonifico è intestato a un altro fornitore.',
            ])
            ->assertSessionHas('success');

        $this->assertSame(ExpensePayment::VERIFICATION_REJECTED, $pagamento->fresh()->verification_status);
    }

    public function test_non_si_verifica_il_pagamento_di_un_altra_pratica(): void
    {
        $estraneo = $this->pagamento($this->fattura($this->altra), ['bank_reference' => 'CRO123456789']);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.payment.verify', [$this->pratica, $estraneo]))
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Titoli tecnici e integrazioni
    // ------------------------------------------------------------------

    private function titolo(GrantApplication $pratica): GrantApplicationTechnicalRequirement
    {
        $tipo = TechnicalRequirementType::query()->firstOrCreate(
            ['code' => 'scia_prova'],
            ['name' => 'SCIA', 'is_active' => true]
        );

        return GrantApplicationTechnicalRequirement::query()->create([
            'grant_application_id' => $pratica->id,
            'technical_requirement_type_id' => $tipo->id,
            'status' => 'non_avviato',
        ]);
    }

    public function test_non_necessario_senza_motivo_non_passa(): void
    {
        $titolo = $this->titolo($this->pratica);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.technical.transition', [$this->pratica, $titolo]), [
                'status' => 'non_necessario',
            ])
            ->assertSessionHas('error');

        $this->assertSame('non_avviato', $titolo->fresh()->status->value);
    }

    public function test_non_si_cambia_il_titolo_di_un_altra_pratica(): void
    {
        $estraneo = $this->titolo($this->altra);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.technical.transition', [$this->pratica, $estraneo]), [
                'status' => 'in_preparazione',
            ])
            ->assertNotFound();
    }

    private function integrazione(GrantApplication $pratica): IntegrationRequest
    {
        $servizio = app(IntegrationRequestService::class);

        $richiesta = $servizio->create($pratica, [
            'received_at' => Carbon::parse('2026-11-20'),
            'subject' => 'Integrazione documentale',
        ]);

        $servizio->addItem($richiesta, ['description' => 'Visura aggiornata']);

        return $richiesta->refresh();
    }

    public function test_un_elemento_si_scarta_solo_con_il_motivo(): void
    {
        $elemento = $this->integrazione($this->pratica)->items()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.dismiss', [$this->pratica, $elemento]), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(IntegrationRequestItem::STATUS_REQUESTED, $elemento->fresh()->status);
    }

    public function test_la_risposta_non_si_segna_inviata_con_elementi_mancanti(): void
    {
        $richiesta = $this->integrazione($this->pratica);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.sent', [$this->pratica, $richiesta]))
            ->assertSessionHas('error');
    }

    public function test_non_si_tocca_l_integrazione_di_un_altra_pratica(): void
    {
        $elemento = $this->integrazione($this->altra)->items()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.provide', [$this->pratica, $elemento]))
            ->assertNotFound();

        $this->assertSame(IntegrationRequestItem::STATUS_REQUESTED, $elemento->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Riepilogo per l'ente
    // ------------------------------------------------------------------

    public function test_il_riepilogo_si_scarica_e_si_apre(): void
    {
        $this->acquisto($this->pratica);

        $risposta = $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.summary', $this->pratica))
            ->assertOk();

        /*
         * Il file si APRE, non basta che esista: un export che produce un
         * file corrotto passa un test che guarda solo lo stato HTTP.
         */
        $percorso = $risposta->baseResponse->getFile()->getPathname();
        $libro = IOFactory::load($percorso);

        $this->assertNotNull($libro->getSheetByName('Riepilogo'));
        $this->assertNotNull($libro->getSheetByName('Da completare'));

        // L'acquisto aperto è fuori dal foglio per l'ente.
        $fuori = collect($libro->getSheetByName('Da completare')->toArray())->flatten()->filter()->implode(' ');
        $dentro = collect($libro->getSheetByName('Riepilogo')->toArray())->flatten()->filter()->implode(' ');

        $this->assertStringContainsString('Linea di produzione', $fuori);
        $this->assertStringNotContainsString('Linea di produzione', $dentro);
    }

    // ------------------------------------------------------------------
    // Variazioni: il simulatore e le richieste
    // ------------------------------------------------------------------

    /**
     * @return array{0: InvestmentPlanItem, 1: GrantExpenseCategory, 2: GrantExpenseCategory}
     */
    private function pianoConDueCapitoli(GrantApplication $pratica): array
    {
        $programma = $pratica->program;

        $macchinari = $programma->expenseCategories()->create([
            'code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 1, 'is_active' => true,
        ]);
        $opere = $programma->expenseCategories()->create([
            'code' => 'OPE', 'name' => 'Opere murarie', 'sort_order' => 2, 'is_active' => true,
        ]);

        $versione = app(InvestmentPlanService::class)->createVersion(
            $pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [
                ['grant_expense_category_id' => $macchinari->id, 'description' => 'Tornio', 'planned_amount' => 8000],
                ['grant_expense_category_id' => $opere->id, 'description' => 'Pavimento', 'planned_amount' => 2000],
            ],
            $this->admin
        );

        return [$versione->items()->where('description', 'Tornio')->firstOrFail(), $macchinari, $opere];
    }

    public function test_il_simulatore_risponde_e_non_salva_niente(): void
    {
        [$voce, , $opere] = $this->pianoConDueCapitoli($this->pratica);
        $versioni = InvestmentPlanVersion::query()->count();

        $this->actingAs($this->admin)
            ->postJson(route('grant-applications.dossier.variation.simulate', $this->pratica), [
                'from_investment_plan_item_id' => $voce->id,
                'amount' => 1000,
                'to_grant_expense_category_id' => $opere->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('amount', 1000)
            ->assertJsonStructure(['shares', 'new_violations', 'formal_request']);

        // È una domanda, non una decisione.
        $this->assertSame(0, VariationRequest::query()->count());
        $this->assertSame($versioni, InvestmentPlanVersion::query()->count());
    }

    public function test_chi_legge_puo_simulare(): void
    {
        [$voce] = $this->pianoConDueCapitoli($this->pratica);

        $lettore = User::factory()->viewer()->create();
        $lettore->assignedClients()->attach($this->pratica->client_id);

        $this->actingAs($lettore)
            ->postJson(route('grant-applications.dossier.variation.simulate', $this->pratica), [
                'from_investment_plan_item_id' => $voce->id,
                'amount' => 500,
            ])
            ->assertOk();
    }

    public function test_non_si_simula_su_una_voce_di_un_altra_pratica(): void
    {
        [$voceAltrui] = $this->pianoConDueCapitoli($this->altra);

        $this->actingAs($this->admin)
            ->postJson(route('grant-applications.dossier.variation.simulate', $this->pratica), [
                'from_investment_plan_item_id' => $voceAltrui->id,
                'amount' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_una_variazione_non_si_approva_senza_essere_inviata(): void
    {
        [$voce, , $opere] = $this->pianoConDueCapitoli($this->pratica);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.variation.store', $this->pratica), [
                'type' => 'cambio_categoria',
                'description' => 'Sposto 1.000 € sulle opere',
                'from_investment_plan_item_id' => $voce->id,
                'to_grant_expense_category_id' => $opere->id,
                'amount' => 1000,
            ])
            ->assertSessionHas('success');

        $richiesta = VariationRequest::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.variation.transition', [$this->pratica, $richiesta]), [
                'status' => 'approvata',
            ])
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'dopo essere stata inviata'));

        $this->assertSame('bozza', $richiesta->fresh()->status->value);
    }

    public function test_approvata_dopo_l_invio_il_piano_ha_una_versione_nuova(): void
    {
        [$voce, , $opere] = $this->pianoConDueCapitoli($this->pratica);

        $this->actingAs($this->admin)->post(route('grant-applications.dossier.variation.store', $this->pratica), [
            'type' => 'cambio_categoria',
            'description' => 'Sposto 1.000 € sulle opere',
            'from_investment_plan_item_id' => $voce->id,
            'to_grant_expense_category_id' => $opere->id,
            'amount' => 1000,
        ]);

        $richiesta = VariationRequest::query()->firstOrFail();
        $versioni = InvestmentPlanVersion::query()->count();

        foreach (['in_valutazione_interna', 'inviata', 'approvata'] as $stato) {
            $this->actingAs($this->admin)
                ->post(route('grant-applications.dossier.variation.transition', [$this->pratica, $richiesta]), [
                    'status' => $stato,
                    'note' => 'Prova',
                ])
                ->assertSessionHas('success');
        }

        $this->assertSame($versioni + 1, InvestmentPlanVersion::query()->count());
    }

    public function test_la_variazione_di_un_altra_pratica_non_si_tocca(): void
    {
        $estranea = app(VariationRequestService::class)->create($this->altra, [
            'type' => 'altro',
            'description' => 'Non mia',
        ], $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.variation.transition', [$this->pratica, $estranea]), [
                'status' => 'in_valutazione_interna',
            ])
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // La PEC registrata dallo studio, e i suoi elementi
    // ------------------------------------------------------------------

    public function test_la_pec_vuole_la_ricezione_e_un_termine_dopo(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.store', $this->pratica), [])
            ->assertSessionHasErrors('received_at');

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.store', $this->pratica), [
                'received_at' => '2026-11-20',
                'due_date' => '2026-11-10',
            ])
            ->assertSessionHasErrors('due_date');

        $this->assertSame(0, IntegrationRequest::query()->count());
    }

    public function test_la_pec_si_registra_con_il_termine_scritto(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.store', $this->pratica), [
                'received_at' => '2026-11-20',
                'due_date' => '2026-12-05',
                'subject' => 'Integrazione',
            ])
            ->assertSessionHas('success');

        $richiesta = IntegrationRequest::query()->firstOrFail();
        $this->assertSame('2026-12-05', $richiesta->due_date->toDateString());
        $this->assertSame(IntegrationRequest::ORIGIN_STUDIO, $richiesta->origin);
    }

    public function test_il_termine_del_bando_arriva_alla_pagina_come_proposta(): void
    {
        $this->pratica->program->update(['integration_response_days' => 15]);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertInertia(fn (Assert $page) => $page->where('integrationResponseDays', 15));
    }

    public function test_un_elemento_si_aggiunge_solo_alla_propria_richiesta(): void
    {
        $estranea = $this->integrazione($this->altra);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.item', [$this->pratica, $estranea]), [
                'description' => 'Visura',
                'responsible' => 'impresa',
            ])
            ->assertNotFound();

        $mia = $this->integrazione($this->pratica);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.item', [$this->pratica, $mia]), [
                'description' => 'Visura',
                'responsible' => 'chiunque',
            ])
            ->assertSessionHasErrors('responsible');

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.integration.item', [$this->pratica, $mia]), [
                'description' => 'Bilancio 2025',
                'responsible' => 'impresa',
            ])
            ->assertSessionHas('success');

        $this->assertSame(2, $mia->items()->count());
    }

    public function test_senza_piano_il_suggerimento_dei_titoli_lo_dice(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.technical.suggest', $this->pratica))
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'Nessun titolo nuovo'));
    }
}
