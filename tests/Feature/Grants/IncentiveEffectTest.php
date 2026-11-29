<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\InvoicingMode;
use App\Enums\ProcurementDocumentRole;
use App\Enums\ProcurementStatus;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Grants\IncentiveEffectChecker;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Effetto incentivazione: gli impegni di spesa non prima della domanda.
 *
 * La regola e l'unica eccezione: il **preventivo** può essere datato prima — è
 * un'offerta del fornitore, non un impegno dell'impresa. Accettazione,
 * conferma d'ordine, contratto, fatture, DDT e pagamenti no: se sono datati
 * prima, l'impegno risulta assunto prima della domanda e l'agevolazione si
 * perde.
 *
 * Le tre proprietà difese qui:
 *
 * - il preventivo anteriore **non** è un problema, e una data anteriore su
 *   tutto il resto **lo è**;
 * - una data **mancante** è un problema, non un'assenza di problema: senza
 *   data non si può dire che il documento sia successivo;
 * - un controllo **non eseguito** (manca la data della domanda) non è «a
 *   posto», ma **non blocca**: pretendere quello che non si è potuto
 *   verificare fermerebbe ogni dossier di ogni pratica non ancora presentata.
 */
class IncentiveEffectTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantApplication $pratica;

    private ProcurementService $service;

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

        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',

            // La domanda è stata presentata il 1° giugno 2026.
            'submitted_at' => '2026-06-01',

            'created_by' => $this->admin->id,
        ]);

        $this->service = app(ProcurementService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function acquisto(): Procurement
    {
        return $this->service->create($this->pratica, [
            'description' => 'Linea di produzione',
            'contract_amount' => 1000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ], $this->admin);
    }

    private function documento(string $code, ?string $data): ClientDocument
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => ucfirst(str_replace('_', ' ', $code)), 'is_base_document' => false]
        );

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $tipo->id,
            'title' => 'Documento '.$code,
            'disk' => 'local',
            'path' => 'clients/1/'.$code.'-'.uniqid().'.pdf',
            'original_filename' => $code.'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'document_date' => $data,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function controlla(Procurement $acquisto): array
    {
        return app(IncentiveEffectChecker::class)->check($acquisto->fresh());
    }

    // ------------------------------------------------------------------
    // La regola e la sua eccezione
    // ------------------------------------------------------------------

    public function test_il_preventivo_anteriore_alla_domanda_va_bene(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('preventivo', '2026-04-15'),
            ProcurementDocumentRole::Preventivo,
            $this->admin
        );

        $esito = $this->controlla($acquisto);

        /*
         * È un'offerta del fornitore, non un impegno dell'impresa: è l'unica
         * eccezione della regola, e segnalarla come problema produrrebbe un
         * avviso su ogni pratica regolare.
         */
        $this->assertTrue($esito['checked']);
        $this->assertSame([], $esito['problems']);
        $this->assertFalse($esito['blocks_completion']);
    }

    public function test_l_accettazione_anteriore_alla_domanda_e_un_problema(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo', '2026-05-20'),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        $esito = $this->controlla($acquisto);

        $this->assertCount(1, $esito['problems']);
        $this->assertSame('data_anteriore', $esito['problems'][0]['issue']);
        $this->assertStringContainsString('20/05/2026', $esito['problems'][0]['message']);
        $this->assertStringContainsString('prima della domanda', $esito['problems'][0]['message']);
        $this->assertTrue($esito['blocks_completion']);
    }

    public function test_una_fattura_anteriore_alla_domanda_e_un_problema(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('fattura', '2026-03-01'),
            ProcurementDocumentRole::FatturaUnica,
            $this->admin
        );

        $this->assertTrue($this->controlla($acquisto)['blocks_completion']);
    }

    public function test_una_data_mancante_e_un_problema(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('ddt', null),
            ProcurementDocumentRole::Ddt,
            $this->admin
        );

        $esito = $this->controlla($acquisto);

        /*
         * Senza data non si può dire che il documento sia successivo alla
         * domanda: trattarla come «va bene» sposterebbe il rischio
         * sull'operatore che non ha compilato un campo.
         */
        $this->assertCount(1, $esito['problems']);
        $this->assertSame('data_mancante', $esito['problems'][0]['issue']);
    }

    public function test_le_date_successive_passano(): void
    {
        $acquisto = $this->acquisto();

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
        ] as $code => $ruolo) {
            $this->service->attach(
                $acquisto,
                $this->documento($code, '2026-07-10'),
                $ruolo,
                $this->admin
            );
        }

        $esito = $this->controlla($acquisto);

        $this->assertSame([], $esito['problems']);
        $this->assertStringContainsString('successive alla domanda', $esito['message']);
    }

    public function test_lo_stesso_giorno_della_domanda_va_bene(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo', '2026-06-01'),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        // «Successivo» include il giorno stesso: un ordine firmato il giorno
        // della presentazione non è un impegno anteriore.
        $this->assertSame([], $this->controlla($acquisto)['problems']);
    }

    // ------------------------------------------------------------------
    // Il controllo non eseguito
    // ------------------------------------------------------------------

    public function test_senza_la_data_della_domanda_il_controllo_si_dichiara_non_fatto(): void
    {
        $this->pratica->update(['submitted_at' => null]);

        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo', '2020-01-01'),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        $esito = $this->controlla($acquisto);

        /*
         * Rispondere «nessun problema» su un controllo che non è stato fatto
         * è il modo più rapido per far credere verificata una pratica che non
         * lo è.
         */
        $this->assertFalse($esito['checked']);
        $this->assertStringContainsString('non è stato fatto', $esito['message']);
        $this->assertStringContainsString('Non vuol dire che sia a posto', $esito['message']);
    }

    public function test_il_controllo_non_eseguito_non_blocca_il_completamento(): void
    {
        $this->pratica->update(['submitted_at' => null]);

        $acquisto = $this->acquisto();

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => 'FT-1',
            'invoice_date' => '2026-11-10',
            'taxable_amount' => 1000,
            'vat_amount' => 220,
            'total_amount' => 1220,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 1220, // 1.000 + IVA: il bonifico comprende l'IVA
            'method' => 'bonifico',
            'bank_reference' => 'CRO1',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $this->service->attach($acquisto, $this->documento($code, '2026-11-01'), $ruolo, $this->admin);
        }

        $this->service->refreshStatus($acquisto->fresh());

        /*
         * Pretendere quello che non si è potuto verificare fermerebbe ogni
         * dossier di ogni pratica non ancora presentata: cioè esattamente
         * quelle su cui si sta lavorando.
         */
        $this->assertSame(ProcurementStatus::Completo, $acquisto->fresh()->status);
    }

    public function test_una_data_anteriore_blocca_il_completamento(): void
    {
        $acquisto = $this->acquisto();

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => 'FT-1',
            'invoice_date' => '2026-11-10',
            'taxable_amount' => 1000,
            'vat_amount' => 220,
            'total_amount' => 1220,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 1220, // 1.000 + IVA: il bonifico comprende l'IVA
            'method' => 'bonifico',
            'bank_reference' => 'CRO1',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        // Tutto a posto, tranne l'accettazione datata prima della domanda.
        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo', '2026-05-01'),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        foreach ([
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $this->service->attach($acquisto, $this->documento($code, '2026-11-01'), $ruolo, $this->admin);
        }

        $this->service->refreshStatus($acquisto->fresh());

        /*
         * Il dossier non si chiude da sé su un dubbio: la domanda si può
         * ancora presentare, ma «completo» pretende che qualcuno abbia
         * guardato quelle date.
         */
        $this->assertNotSame(ProcurementStatus::Completo, $acquisto->fresh()->status);
    }

    public function test_il_problema_compare_nella_checklist_con_il_documento_indicato(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('contratto', '2026-01-10'),
            ProcurementDocumentRole::Contratto,
            $this->admin
        );

        $passo = collect($this->service->checklist($acquisto->fresh()))
            ->firstWhere('key', 'effetto_incentivazione');

        $this->assertNotNull($passo);
        $this->assertSame('mancante', $passo['status']);
        $this->assertStringContainsString('Possibile perdita', $passo['note']);
        $this->assertCount(1, $passo['problems']);

        // Il documento indicato: senza, chi legge sa che c'è un problema ma
        // non su quale carta.
        $this->assertStringContainsString('Documento contratto', $passo['problems'][0]['title']);
    }

    public function test_il_passo_compare_come_da_verificare_quando_non_si_puo_controllare(): void
    {
        $this->pratica->update(['submitted_at' => null]);

        $acquisto = $this->acquisto();

        $passo = collect($this->service->checklist($acquisto))
            ->firstWhere('key', 'effetto_incentivazione');

        // Tre esiti e non due: «non controllato» non è «a posto».
        $this->assertSame('da_verificare', $passo['status']);
        $this->assertFalse($passo['blocks']);
    }

    // ------------------------------------------------------------------
    // L'evento di riferimento, per bando
    // ------------------------------------------------------------------

    private function conAccettazione(string $data): Procurement
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo', $data),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        return $acquisto;
    }

    public function test_senza_evento_sul_bando_vale_la_domanda_come_prima(): void
    {
        $esito = $this->controlla($this->conAccettazione('2026-05-20'));

        $this->assertSame('2026-06-01', $esito['reference_date']);
        $this->assertSame('domanda', $esito['reference_event']);
        $this->assertCount(1, $esito['problems']);
    }

    public function test_con_la_concessione_conta_la_data_di_concessione(): void
    {
        $this->pratica->program->update(['incentive_reference_event' => GrantProgram::INCENTIVE_FROM_GRANT]);
        $this->pratica->update(['granted_at' => '2026-09-01']);

        // Accettazione dopo la domanda ma prima della concessione: con questo
        // bando è un problema, e il messaggio dice da quale evento.
        $esito = $this->controlla($this->conAccettazione('2026-07-10'));

        $this->assertSame('2026-09-01', $esito['reference_date']);
        $this->assertCount(1, $esito['problems']);
        $this->assertStringContainsString('prima della concessione', $esito['problems'][0]['message']);
    }

    public function test_con_la_concessione_non_ancora_arrivata_il_controllo_non_si_fa(): void
    {
        $this->pratica->program->update(['incentive_reference_event' => GrantProgram::INCENTIVE_FROM_GRANT]);

        $esito = $this->controlla($this->conAccettazione('2026-07-10'));

        /*
         * Ripiegare sulla domanda darebbe un esito su una data che il bando
         * dice di non usare: il controllo si dichiara non fatto.
         */
        $this->assertFalse($esito['checked']);
        $this->assertStringContainsString('(concessione)', $esito['message']);
    }

    public function test_con_la_data_fissa_conta_quella_del_bando(): void
    {
        $this->pratica->program->update([
            'incentive_reference_event' => GrantProgram::INCENTIVE_FROM_FIXED_DATE,
            'incentive_reference_date' => '2026-03-01',
        ]);

        // Accettazione prima della domanda ma dopo la data dell'Avviso: va bene.
        $esito = $this->controlla($this->conAccettazione('2026-04-10'));

        $this->assertSame('2026-03-01', $esito['reference_date']);
        $this->assertSame([], $esito['problems']);
        $this->assertStringContainsString("data indicata dall'Avviso", $esito['message']);
    }

    public function test_un_evento_sconosciuto_ricade_sulla_domanda(): void
    {
        $this->pratica->program->update(['incentive_reference_event' => 'inventato']);

        $this->assertSame('2026-06-01', $this->controlla($this->conAccettazione('2026-07-10'))['reference_date']);
    }
}
