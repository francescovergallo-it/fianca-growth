<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\InvoicingMode;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\LeaseInstalment;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Grants\PaymentProofService;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La prova del pagamento eseguito, e il piano canoni del leasing.
 *
 * La condizione che non si negozia: un pagamento si verifica solo se ha un
 * **riferimento di esecuzione** (CRO/TRN per un bonifico). Lo assegna la banca
 * *dopo* l'esecuzione, ed è l'unico dato che distingue una **disposizione** da
 * un pagamento avvenuto — una disposizione può essere revocata, può non avere
 * fondi, può restare sospesa.
 *
 * Rendicontare una disposizione significa dichiarare una spesa che forse non è
 * mai partita, e la differenza si scopre al controllo, quando il termine per
 * rifare il bonifico è passato.
 */
class PaymentProofTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantProgram $programma;

    private PaymentProofService $service;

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

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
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

        $this->service = app(PaymentProofService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function fattura(float $imponibile = 1000): Expense
    {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'invoice_number' => 'FT-'.uniqid(),
            'invoice_date' => '2026-11-10',
            'taxable_amount' => $imponibile,
            'vat_amount' => round($imponibile * 0.22, 2),
            'total_amount' => round($imponibile * 1.22, 2),
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function pagamento(Expense $fattura, float $importo, array $extra = []): ExpensePayment
    {
        return ExpensePayment::query()->create(array_merge([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => $importo,
            'method' => 'bonifico',
        ], $extra));
    }

    // ------------------------------------------------------------------
    // Il CRO
    // ------------------------------------------------------------------

    public function test_senza_cro_un_pagamento_non_si_verifica(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000);

        /*
         * È una disposizione, non un pagamento: permettere la verifica
         * trasformerebbe «verificato» in «qualcuno ha cliccato».
         */
        $this->assertFalse($pagamento->mayBeVerified());

        $this->expectExceptionMessage('CRO/TRN');

        $this->service->verify($pagamento, $this->admin);
    }

    public function test_con_il_cro_si_verifica_e_porta_un_nome(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, [
            'bank_reference' => 'TRN-123456789',
        ]);

        $verificato = $this->service->verify($pagamento, $this->admin);

        $this->assertTrue($verificato->isVerified());
        $this->assertSame($this->admin->id, $verificato->verified_by);
        $this->assertNotNull($verificato->verified_at);
    }

    public function test_un_pagamento_appena_inserito_non_e_verificato(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, [
            'bank_reference' => 'TRN-1',
        ]);

        /*
         * Nemmeno con il CRO: la verifica è un atto separato, come per i
         * documenti. Un pagamento registrato non è un pagamento verificato, e
         * confonderli fa risultare pagata una fattura su cui nessuno ha visto
         * una contabile.
         */
        $this->assertFalse($pagamento->isVerified());
        $this->assertSame(ExpensePayment::VERIFICATION_PENDING, $pagamento->verification_status);
    }

    public function test_il_rifiuto_pretende_un_motivo(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, ['bank_reference' => 'TRN-1']);

        $this->expectExceptionMessage('Serve il motivo');

        $this->service->reject($pagamento, $this->admin, '   ');
    }

    public function test_il_rifiuto_con_motivo_si_registra(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, ['bank_reference' => 'TRN-1']);

        $respinto = $this->service->reject($pagamento, $this->admin, 'importo diverso dalla fattura');

        $this->assertSame(ExpensePayment::VERIFICATION_REJECTED, $respinto->verification_status);
        $this->assertSame('importo diverso dalla fattura', $respinto->verification_note);
    }

    // ------------------------------------------------------------------
    // Il saldo conta solo il verificato
    // ------------------------------------------------------------------

    public function test_il_saldo_conta_solo_i_pagamenti_verificati(): void
    {
        $fattura = $this->fattura(1000);

        $pagamento = $this->pagamento($fattura, 1000, ['bank_reference' => 'TRN-1']);

        $saldo = $this->service->invoiceBalance($fattura->fresh());

        /*
         * Se contasse anche il non verificato, la fattura risulterebbe pagata
         * sulla parola di chi ha inserito la riga, e il residuo direbbe zero
         * su un bonifico che nessuno ha visto.
         */
        $this->assertSame(1000.0, $saldo['paid_recorded']);
        $this->assertSame(0.0, $saldo['paid_verified']);
        $this->assertSame(1000.0, $saldo['remaining']);
        $this->assertFalse($saldo['fully_paid']);
        $this->assertSame(1000.0, $saldo['awaiting_verification']);

        $this->service->verify($pagamento, $this->admin);

        $saldo = $this->service->invoiceBalance($fattura->fresh());

        $this->assertSame(0.0, $saldo['remaining']);
        $this->assertTrue($saldo['fully_paid']);
        $this->assertSame(0.0, $saldo['awaiting_verification']);
    }

    // ------------------------------------------------------------------
    // Quello che il bando pretende, e quello che non si sa
    // ------------------------------------------------------------------

    public function test_il_cup_non_si_pretende_se_il_bando_non_lo_dice(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, [
            'bank_reference' => 'TRN-1',
            'payer_name' => 'Alfa S.r.l.',
            'beneficiary_name' => 'Fornitore S.p.A.',
        ]);

        $esito = $this->service->review($pagamento, $this->programma);

        /*
         * Un controllo su una regola inventata farebbe risultare non
         * verificabili pagamenti in regola, e dopo il secondo falso allarme
         * l'avviso si ignora.
         */
        $this->assertSame([], $esito['problems']);

        /*
         * Ma lo dice: un elenco di problemi vuoto su controlli mai eseguiti è
         * indistinguibile da uno su controlli superati.
         */
        $this->assertNotEmpty($esito['not_checked']);
        $this->assertStringContainsString('non dichiara', implode(' ', $esito['not_checked']));
    }

    public function test_se_il_bando_pretende_il_cup_la_mancanza_si_segnala(): void
    {
        $this->programma->update(['requires_cup_in_payment_reason' => true]);

        $pagamento = $this->pagamento($this->fattura(), 1000, [
            'bank_reference' => 'TRN-1',
            'payer_name' => 'Alfa S.r.l.',
            'beneficiary_name' => 'Fornitore S.p.A.',
            'has_grant_reference' => false,
        ]);

        $esito = $this->service->review($pagamento, $this->programma->fresh());

        $this->assertContains('cup', array_column($esito['problems'], 'key'));

        /*
         * Il CUP non e' piu' fra i non controllati, ma il riferimento alla
         * fattura si': sono due pretese diverse, e il bando ne ha dichiarata
         * una sola.
         */
        $nonControllati = implode(' ', $esito['not_checked']);
        $this->assertStringNotContainsString('CUP', $nonControllati);
        $this->assertStringContainsString('fattura', $nonControllati);
    }

    public function test_se_il_bando_dichiara_di_non_pretenderlo_non_si_segnala(): void
    {
        $this->programma->update(['requires_cup_in_payment_reason' => false]);

        $pagamento = $this->pagamento($this->fattura(), 1000, [
            'bank_reference' => 'TRN-1',
            'payer_name' => 'Alfa S.r.l.',
            'beneficiary_name' => 'Fornitore S.p.A.',
        ]);

        $esito = $this->service->review($pagamento, $this->programma->fresh());

        $this->assertSame([], array_column($esito['problems'], 'key'));

        // `false` è una risposta: il controllo è stato fatto e non serve.
        $this->assertNotContains(
            'CUP in causale: il bando non dichiara se lo pretende.',
            $esito['not_checked']
        );
    }

    public function test_ordinante_e_beneficiario_mancanti_si_segnalano(): void
    {
        $pagamento = $this->pagamento($this->fattura(), 1000, ['bank_reference' => 'TRN-1']);

        $esito = $this->service->review($pagamento, $this->programma);

        /*
         * Un bonifico pagato da un conto che non è dell'impresa, o a un
         * soggetto che non è il fornitore, non è ammissibile: senza i due nomi
         * quel controllo non si può fare.
         */
        $this->assertContains('parti', array_column($esito['problems'], 'key'));
    }

    // ------------------------------------------------------------------
    // Il piano canoni
    // ------------------------------------------------------------------

    private function documento(): ClientDocument
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'contratto_leasing'],
            ['name' => 'Contratto di leasing', 'is_base_document' => false]
        );

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->pratica->client_id,
            'document_type_id' => $tipo->id,
            'title' => 'Contratto di leasing',
            'disk' => 'local',
            'path' => 'clients/1/leasing-'.uniqid().'.pdf',
            'original_filename' => 'leasing.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);
    }

    private function leasing(): Procurement
    {
        return app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Macchinario in leasing',
            'contract_amount' => 60000,
            'nature' => ExpenseNature::Leasing->value,
        ], $this->admin);
    }

    public function test_senza_piano_canoni_il_quadro_lo_dice(): void
    {
        $esito = $this->service->leasePlan($this->leasing());

        $this->assertFalse($esito['has_plan']);
        $this->assertStringContainsString('deve risultare dal', $esito['message']);
    }

    public function test_il_piano_canoni_si_registra(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [
            ['number' => 1, 'due_date' => '2027-01-31', 'amount' => 1000, 'is_eligible' => true],
            ['number' => 2, 'due_date' => '2027-02-28', 'amount' => 1000, 'is_eligible' => true],
        ], $this->documento()->id);

        $esito = $this->service->leasePlan($acquisto->fresh());

        $this->assertTrue($esito['has_plan']);
        $this->assertSame(2, $esito['count']);
        $this->assertSame(2000.0, $esito['total']);
        $this->assertSame(2000.0, $esito['eligible_total']);
    }

    public function test_un_canone_senza_ammissibilita_decisa_si_conta_a_parte(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [
            ['number' => 1, 'amount' => 1000, 'is_eligible' => true],
            ['number' => 2, 'amount' => 5000],
        ], $this->documento()->id);

        $esito = $this->service->leasePlan($acquisto->fresh());

        /*
         * Dare per ammissibile ogni canone gonfierebbe la rendicontazione con
         * quote che il bando esclude: interessi, maxicanone, riscatto.
         */
        $this->assertSame(1, $esito['undecided_count']);
        $this->assertSame(1000.0, $esito['eligible_total']);
        $this->assertStringContainsString('non si assume', $esito['message']);
    }

    public function test_un_piano_senza_contratto_come_fonte_si_segnala(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [
            ['number' => 1, 'amount' => 1000, 'is_eligible' => true],
        ]);

        $esito = $this->service->leasePlan($acquisto->fresh());

        /*
         * Un piano inserito a mano senza il contratto che lo conferma è una
         * dichiarazione dell'operatore su numeri che l'ente leggerà come
         * dell'impresa.
         */
        $this->assertSame(1, $esito['without_contract']);
        $this->assertStringContainsString('risultare dal contratto', $esito['message']);
    }

    public function test_il_piano_canoni_si_registra_solo_su_un_leasing(): void
    {
        $acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Acquisto normale',
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ], $this->admin);

        $this->expectExceptionMessage('solo su un acquisto in leasing');

        $this->service->storeLeasePlan($acquisto, [['number' => 1, 'amount' => 100]]);
    }

    public function test_registrare_di_nuovo_lo_stesso_canone_aggiorna(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [['number' => 1, 'amount' => 1000]], $this->documento()->id);
        $this->service->storeLeasePlan($acquisto, [['number' => 1, 'amount' => 1200]], $this->documento()->id);

        // Il piano si corregge quando il contratto si legge meglio: due righe
        // con lo stesso numero darebbero un totale doppio.
        $this->assertSame(1, $acquisto->fresh()->leaseInstalments()->count());
        $this->assertSame(1200.0, (float) $acquisto->fresh()->leaseInstalments()->first()->amount);
    }

    public function test_un_canone_scaduto_e_non_pagato_e_in_ritardo(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [
            ['number' => 1, 'due_date' => '2026-10-31', 'amount' => 1000],
        ], $this->documento()->id);

        $rata = $acquisto->fresh()->leaseInstalments()->first();

        $this->assertTrue($rata->isOverdue());
    }

    public function test_un_canone_senza_data_non_e_in_ritardo(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [['number' => 1, 'amount' => 1000]], $this->documento()->id);

        /*
         * Un canone senza data non è in ritardo: dichiararlo tale produrrebbe
         * un avviso su un piano incompleto invece che su un pagamento mancato
         * — due problemi diversi, che si risolvono in due modi diversi.
         */
        $this->assertFalse($acquisto->fresh()->leaseInstalments()->first()->isOverdue());
    }

    public function test_un_canone_pagato_non_e_in_ritardo(): void
    {
        $acquisto = $this->leasing();

        $this->service->storeLeasePlan($acquisto, [
            [
                'number' => 1,
                'due_date' => '2026-10-31',
                'amount' => 1000,
                'status' => LeaseInstalment::STATUS_PAID,
            ],
        ], $this->documento()->id);

        $this->assertFalse($acquisto->fresh()->leaseInstalments()->first()->isOverdue());
    }
}
