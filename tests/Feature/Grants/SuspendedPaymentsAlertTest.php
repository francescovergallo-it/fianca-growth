<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus;
use App\Enums\InvoicingMode;
use App\Enums\RuleSeverity;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\PaymentProofService;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Promemoria dei pagamenti sospesi, e canoni di leasing scaduti.
 *
 * Non è «la fattura non è pagata»: è «questo acquisto ha un residuo e il
 * termine si avvicina». Il termine ultimo è la **fine del periodo di
 * realizzazione**: dopo, il bonifico non si può più fare e la spesa non si
 * rendiconta.
 *
 * Per questo l'avviso parte 90 giorni prima e non a scadenza — l'impresa deve
 * avere il tempo di liberare la liquidità — e si scrive **anche al cliente**,
 * perché il bonifico lo fa lui.
 */
class SuspendedPaymentsAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantProgram $programma;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Carbon::setTestNow('2026-11-26');

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function pratica(?string $fineInvestimento): GrantApplication
    {
        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $this->programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'status' => GrantApplicationStatus::InPreparazione->value,
            'investment_end_date' => $fineInvestimento,
            'created_by' => $this->admin->id,
        ]);
    }

    /**
     * L'acquisto della riunione: 500.000, acconto da 30.000 pagato.
     */
    private function acquistoConAcconto(GrantApplication $pratica): Procurement
    {
        $acquisto = app(ProcurementService::class)->create($pratica, [
            'description' => 'Linea di produzione',
            'contract_amount' => 500000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::AccontoSaldo->value,
        ], $this->admin);

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => 'FT-ACC',
            'invoice_date' => '2026-07-01',
            'taxable_amount' => 30000,
            'vat_amount' => 6600,
            'total_amount' => 36600,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-07-15',
            'amount' => 36600, // 30.000 + IVA
            'method' => 'bonifico',
            'bank_reference' => 'TRN-1',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        return $acquisto->fresh();
    }

    private function avviso(AlertType $tipo): ?Alert
    {
        return Alert::query()->where('type', $tipo->value)->first();
    }

    // ------------------------------------------------------------------
    // Il promemoria
    // ------------------------------------------------------------------

    public function test_l_acquisto_con_residuo_genera_il_promemoria(): void
    {
        // Termine fra 60 giorni: dentro il preavviso di 90.
        $pratica = $this->pratica('2027-01-25');

        $this->acquistoConAcconto($pratica);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        $avviso = $this->avviso(AlertType::SuspendedPayments);

        $this->assertNotNull($avviso);
        $this->assertStringContainsString('Linea di produzione', $avviso->staff_message);
        // L'acconto pagato, IVA inclusa: 30.000 + IVA.
        $this->assertStringContainsString('36.600', $avviso->staff_message);

        // Il residuo da FATTURARE compare accanto a quello da pagare: sono
        // due numeri diversi e l'impresa deve conoscerli entrambi.
        $this->assertStringContainsString('470.000', $avviso->staff_message);
        $this->assertStringContainsString('25/01/2027', $avviso->staff_message);
    }

    public function test_al_cliente_si_scrive_perche_il_bonifico_lo_fa_lui(): void
    {
        $pratica = $this->pratica('2027-01-25');
        $this->acquistoConAcconto($pratica);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        /*
         * Un promemoria solo interno non muove il pagamento: è l'impresa che
         * deve disporre il bonifico, e il tempo che le serve è suo.
         */
        $this->assertNotNull($this->avviso(AlertType::SuspendedPayments)?->client_message);
    }

    public function test_fuori_dal_preavviso_non_si_dice_niente(): void
    {
        // Termine fra un anno: l'avviso arriverebbe troppo presto e si
        // imparerebbe a scorrerlo.
        $pratica = $this->pratica('2027-11-25');
        $this->acquistoConAcconto($pratica);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        $this->assertNull($this->avviso(AlertType::SuspendedPayments));
    }

    public function test_dopo_il_termine_l_avviso_diventa_bloccante(): void
    {
        $pratica = $this->pratica('2026-10-31');
        $this->acquistoConAcconto($pratica);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        $avviso = $this->avviso(AlertType::SuspendedPayments);

        $this->assertNotNull($avviso);
        $this->assertStringContainsString('È GIÀ PASSATO', $avviso->staff_message);
        $this->assertSame(RuleSeverity::Blocking, $avviso->severity);
    }

    public function test_senza_termine_l_avviso_non_si_da(): void
    {
        $pratica = $this->pratica(null);
        $this->acquistoConAcconto($pratica);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        /*
         * Un promemoria «entro il —» non dice niente, e un termine inventato
         * farebbe correre l'impresa su una data che non esiste.
         */
        $this->assertNull($this->avviso(AlertType::SuspendedPayments));
    }

    public function test_un_acquisto_pagato_e_fatturato_non_genera_promemoria(): void
    {
        $pratica = $this->pratica('2027-01-25');

        $acquisto = app(ProcurementService::class)->create($pratica, [
            'description' => 'Acquisto chiuso',
            'contract_amount' => 1000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ], $this->admin);

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => 'FT-1',
            'invoice_date' => '2026-11-01',
            'taxable_amount' => 1000,
            'vat_amount' => 220,
            'total_amount' => 1220,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-05',
            'amount' => 1220, // 1.000 + IVA: il bonifico comprende l'IVA
            'method' => 'bonifico',
            'bank_reference' => 'TRN-1',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        $this->assertNull($this->avviso(AlertType::SuspendedPayments));
    }

    // ------------------------------------------------------------------
    // I canoni di leasing
    // ------------------------------------------------------------------

    public function test_un_canone_scaduto_genera_il_suo_avviso(): void
    {
        $pratica = $this->pratica('2027-01-25');

        $acquisto = app(ProcurementService::class)->create($pratica, [
            'description' => 'Macchinario in leasing',
            'contract_amount' => 60000,
            'nature' => ExpenseNature::Leasing->value,
        ], $this->admin);

        app(PaymentProofService::class)->storeLeasePlan($acquisto, [
            ['number' => 1, 'due_date' => '2026-10-31', 'amount' => 1000],
            ['number' => 2, 'due_date' => '2027-03-31', 'amount' => 1000],
        ]);

        app(AlertEngine::class)->applicationAlerts($pratica->fresh());

        $avviso = $this->avviso(AlertType::LeaseInstalmentOverdue);

        $this->assertNotNull($avviso);
        $this->assertStringContainsString('Canone 1', $avviso->staff_message);
        $this->assertStringContainsString('31/10/2026', $avviso->staff_message);

        // Solo quello scaduto: il secondo canone è regolare, e segnalarlo
        // insegnerebbe a ignorare l'avviso.
        $this->assertSame(
            1,
            Alert::query()->where('type', AlertType::LeaseInstalmentOverdue->value)->count()
        );
    }
}
