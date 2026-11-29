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
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Il dossier di spesa: il ciclo documentale di un acquisto.
 *
 * Il livello che mancava sopra le fatture. Un acquisto da 500.000 euro con un
 * acconto da 30.000 è *una* spesa con due fatture, un DDT, due bonifici e una
 * liberatoria: guardando le fatture una per una si vede una fattura pagata e
 * si conclude che è tutto a posto, mentre restano 470.000 da fatturare.
 *
 * Le due proprietà che reggono la fase:
 *
 * - **la checklist si genera** da natura e modalità di fatturazione. Una
 *   checklist uguale per tutti insegnerebbe a marcare «non applicabile» senza
 *   guardare, e a quel punto segnala solo il fastidio di chiuderla;
 * - **lo stato si calcola** dai documenti e dai pagamenti. Uno stato scritto a
 *   mano diverge dai fatti al primo documento caricato da qualcun altro, e poi
 *   nessuno si fida più della colonna.
 */
class ProcurementTest extends TestCase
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
            'created_by' => $this->admin->id,
        ]);

        $this->service = app(ProcurementService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function sottocategoria(
        string $nome,
        ExpenseNature $natura,
    ): ExpenseTaxonomySubcategory {
        $taxonomy = app(ExpenseTaxonomyService::class);

        /** @var ExpenseTaxonomyCategory $categoria */
        $categoria = $taxonomy->upsertCategory(['name' => 'Categoria di prova']);

        return $taxonomy->upsertSubcategory($categoria, [
            'name' => $nome,
            'nature' => $natura->value,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function acquisto(array $extra = []): Procurement
    {
        return $this->service->create($this->pratica, array_merge([
            'description' => 'Linea di produzione',
            'contract_amount' => 500000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::AccontoSaldo->value,
        ], $extra), $this->admin);
    }

    private function documento(string $code = 'contabile_bonifico'): ClientDocument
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
            'document_date' => '2026-11-01',
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);
    }

    private function fattura(Procurement $acquisto, float $imponibile): Expense
    {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'procurement_id' => $acquisto->id,
            'invoice_number' => 'FT-'.uniqid(),
            'invoice_date' => '2026-11-10',
            'taxable_amount' => $imponibile,
            'vat_amount' => round($imponibile * 0.22, 2),
            'total_amount' => round($imponibile * 1.22, 2),
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);
    }

    private function pagamento(Expense $fattura, float $importo): ExpensePayment
    {
        return ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => $importo,
            'method' => 'bonifico',
            'bank_reference' => 'CRO123456',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function passo(Procurement $acquisto, string $chiave): array
    {
        foreach ($this->service->checklist($acquisto) as $passo) {
            if ($passo['key'] === $chiave) {
                return $passo;
            }
        }

        $this->fail("Passo «{$chiave}» non presente nella checklist.");
    }

    // ------------------------------------------------------------------
    // Il caso della riunione
    // ------------------------------------------------------------------

    public function test_un_acconto_lascia_il_ciclo_aperto(): void
    {
        $acquisto = $this->acquisto();

        $fattura = $this->fattura($acquisto, 30000);
        $this->pagamento($fattura, 36600); // 30.000 + IVA

        $this->service->refreshStatus($acquisto);
        $acquisto->refresh();

        /*
         * Il caso citato nella riunione: 500.000 contrattuali, acconto da
         * 30.000 pagato. Guardando la sola fattura sembrerebbe tutto pagato;
         * la domanda vera è se la SPESA è completa, e non lo è.
         */
        $this->assertSame(470000.0, $acquisto->remainingToInvoice());
        $this->assertSame(0.0, $acquisto->remainingToPay());
        $this->assertTrue($acquisto->isFullyPaid());
        $this->assertFalse($acquisto->isFullyInvoiced());
        /*
         * E lo stato NON e' «pagato integralmente».
         *
         * Le fatture che esistono sono pagate, ma mancano 470.000 da
         * fatturare: dirlo «pagato integralmente» farebbe sembrare chiusa una
         * spesa aperta, che e' l'equivoco che questo livello doveva togliere.
         */
        $this->assertSame(ProcurementStatus::DocumentazioneInCorso, $acquisto->status);
        $this->assertFalse($acquisto->status->isReportable());
    }

    public function test_il_passo_fatture_dice_quanto_resta_da_fatturare(): void
    {
        $acquisto = $this->acquisto();
        $this->fattura($acquisto, 30000);

        $passo = $this->passo($acquisto, 'fatture');

        // Dirlo con i numeri evita che qualcuno «sistemi» un dossier che sta
        // andando come deve.
        $this->assertStringContainsString('470.000,00 € da fatturare', $passo['note']);
    }

    public function test_il_sovrafatturato_viene_segnalato(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 10000]);
        $this->fattura($acquisto, 12000);

        $passo = $this->passo($acquisto, 'fatture');

        $this->assertStringContainsString('ATTENZIONE', $passo['note']);
        $this->assertStringContainsString('2.000,00 € in più', $passo['note']);
    }

    // ------------------------------------------------------------------
    // La checklist dipende dalla natura
    // ------------------------------------------------------------------

    public function test_il_ddt_si_pretende_per_un_bene_fisico(): void
    {
        $acquisto = $this->acquisto();

        $this->assertSame('mancante', $this->passo($acquisto, 'consegna')['status']);

        $this->service->attach(
            $acquisto,
            $this->documento('ddt'),
            ProcurementDocumentRole::Ddt,
            $this->admin
        );

        $this->assertSame('caricato', $this->passo($acquisto->fresh(), 'consegna')['status']);
    }

    public function test_per_un_software_la_consegna_e_non_applicabile_con_il_motivo(): void
    {
        $sotto = $this->sottocategoria('Licenze software', ExpenseNature::Software);

        $acquisto = $this->acquisto([
            'nature' => null,
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $passo = $this->passo($acquisto, 'consegna');

        /*
         * «Non applicabile» con il motivo, non «mancante»: un servizio non ha
         * niente da consegnare, e chiedergli il DDT insegnerebbe a ignorare il
         * passo - e con lui tutti gli altri.
         */
        $this->assertSame('non_applicabile', $passo['status']);
        $this->assertStringContainsString('nessuna consegna da provare', $passo['note']);
    }

    public function test_la_natura_si_eredita_dalla_sottocategoria(): void
    {
        $sotto = $this->sottocategoria('Vetrate divisorie', ExpenseNature::Opera);

        $acquisto = $this->acquisto([
            'nature' => null,
            'expense_taxonomy_subcategory_id' => $sotto->id,
        ]);

        // Chiederla due volte - nel catalogo e qui - sarebbe il modo di
        // averla diversa nei due posti.
        $this->assertSame(ExpenseNature::Opera, $acquisto->nature);
    }

    public function test_la_fattura_accompagnatoria_sostituisce_il_ddt(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('fattura_accompagnatoria'),
            ProcurementDocumentRole::FatturaAccompagnatoria,
            $this->admin
        );

        // Pretenderli entrambi farebbe risultare incompleto un acquisto in
        // regola.
        $this->assertSame('caricato', $this->passo($acquisto->fresh(), 'consegna')['status']);
    }

    public function test_il_leasing_chiede_il_piano_rate_e_non_il_saldo(): void
    {
        $sotto = $this->sottocategoria('Leasing strumentale', ExpenseNature::Leasing);

        $acquisto = $this->acquisto([
            'nature' => null,
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        /*
         * La modalità si corregge da sé: un acquisto di natura «leasing»
         * fatturato «unica» sarebbe una contraddizione che nessun controllo
         * successivo riprenderebbe, e la checklist chiederebbe una fattura di
         * saldo che non esisterà mai.
         */
        $this->assertSame(InvoicingMode::CanoniLeasing, $acquisto->invoicing_mode);
        $this->assertSame('mancante', $this->passo($acquisto, 'piano_rate')['status']);
    }

    public function test_senza_leasing_il_passo_piano_rate_non_compare(): void
    {
        $acquisto = $this->acquisto();

        $chiavi = array_column($this->service->checklist($acquisto), 'key');

        $this->assertNotContains('piano_rate', $chiavi);
    }

    // ------------------------------------------------------------------
    // L'avvio della spesa
    // ------------------------------------------------------------------

    public function test_il_preventivo_da_solo_non_apre_la_spesa(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('preventivo'),
            ProcurementDocumentRole::Preventivo,
            $this->admin
        );

        $passo = $this->passo($acquisto->fresh(), 'avvio');

        /*
         * Il preventivo è il documento che può essere datato prima della
         * domanda, e per questo non dimostra nessun impegno: l'impegno è
         * l'accettazione. Contarlo come avvio farebbe risultare avviata una
         * spesa che nessuno ha ancora ordinato.
         */
        $this->assertSame('mancante', $passo['status']);
        $this->assertStringContainsString('non dimostra l\'impegno di spesa', $passo['note']);
    }

    public function test_l_accettazione_del_preventivo_apre_la_spesa(): void
    {
        $acquisto = $this->acquisto();

        $this->service->attach(
            $acquisto,
            $this->documento('accettazione_preventivo'),
            ProcurementDocumentRole::AccettazionePreventivo,
            $this->admin
        );

        $this->assertSame('caricato', $this->passo($acquisto->fresh(), 'avvio')['status']);
    }

    // ------------------------------------------------------------------
    // Lo stato calcolato
    // ------------------------------------------------------------------

    public function test_un_acquisto_appena_creato_e_aperto(): void
    {
        $this->assertSame(ProcurementStatus::Aperto, $this->acquisto()->status);
    }

    public function test_un_pagamento_parziale_non_e_pagato_integralmente(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 1000]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 400);

        $this->service->refreshStatus($acquisto);

        $this->assertSame(ProcurementStatus::PagamentiParziali, $acquisto->fresh()->status);
    }

    public function test_completo_pretende_pagamento_e_documenti(): void
    {
        $acquisto = $this->acquisto([
            'contract_amount' => 1000,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 1220); // 1.000 + IVA: il bonifico comprende l'IVA

        $this->service->refreshStatus($acquisto);

        /*
         * Pagato per intero ma senza documenti: NON completo. Un acquisto
         * pagato al 100% senza il DDT non si dimostra.
         */
        $this->assertSame(ProcurementStatus::PagatoIntegralmente, $acquisto->fresh()->status);

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $this->service->attach($acquisto, $this->documento($code), $ruolo, $this->admin);
        }

        $this->service->refreshStatus($acquisto->fresh());

        $this->assertSame(ProcurementStatus::Completo, $acquisto->fresh()->status);
        $this->assertTrue($acquisto->fresh()->status->isReportable());
    }

    public function test_la_liberatoria_non_blocca_il_completamento(): void
    {
        $acquisto = $this->acquisto([
            'contract_amount' => 1000,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 1220); // 1.000 + IVA: il bonifico comprende l'IVA

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $this->service->attach($acquisto, $this->documento($code), $ruolo, $this->admin);
        }

        $this->service->refreshStatus($acquisto->fresh());

        /*
         * Senza liberatoria: completo comunque. Renderla obbligatoria per
         * tutti bloccherebbe acquisti che il bando considera a posto - la sua
         * obbligatorietà è un dato da bando, e il campo non c'è ancora.
         */
        $this->assertSame(ProcurementStatus::Completo, $acquisto->fresh()->status);
        $this->assertFalse($acquisto->fresh()->hasRole(ProcurementDocumentRole::Liberatoria));
    }

    public function test_senza_importo_contrattuale_non_si_puo_dichiarare_completo(): void
    {
        $acquisto = $this->acquisto([
            'contract_amount' => null,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 1220); // 1.000 + IVA: il bonifico comprende l'IVA

        $this->service->refreshStatus($acquisto);

        /*
         * Non si può dichiarare completo un acquisto di cui non si conosce la
         * misura: senza contrattuale, «tutto fatturato» non è verificabile.
         */
        $this->assertNotSame(ProcurementStatus::Completo, $acquisto->fresh()->status);
        $this->assertStringContainsString(
            'non indicato',
            $this->passo($acquisto->fresh(), 'fatture')['note']
        );
    }

    public function test_rendicontato_non_si_ricalcola(): void
    {
        $acquisto = $this->acquisto();
        $acquisto->update(['status' => ProcurementStatus::Rendicontato]);

        $this->service->attach(
            $acquisto,
            $this->documento('ddt'),
            ProcurementDocumentRole::Ddt,
            $this->admin
        );

        /*
         * Dipende da un atto esterno - il riepilogo è stato inviato all'ente -
         * e ricalcolarlo lo cancellerebbe al primo documento aggiunto dopo
         * l'invio.
         */
        $this->assertSame(ProcurementStatus::Rendicontato, $acquisto->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Quanto è rendicontabile
    // ------------------------------------------------------------------

    public function test_con_la_regola_none_una_spesa_a_meta_non_e_rendicontabile(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 1000]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 400);

        $esito = $this->service->reportableAmount($acquisto);

        // Il default prudente: rendicontare una quota che il bando non ammette
        // si scopre al controllo, con la revoca di quella voce.
        $this->assertSame('none', $esito['rule']);
        $this->assertSame(0.0, $esito['amount']);
        $this->assertStringContainsString('non è ancora rendicontabile', $esito['note']);
    }

    public function test_con_la_regola_pro_quota_si_rendiconta_il_pagato(): void
    {
        $this->pratica->program->update(['partial_payment_reporting' => 'pro_quota']);

        $acquisto = $this->acquisto(['contract_amount' => 1000]);

        $fattura = $this->fattura($acquisto, 1000);
        // Metà della fattura da 1.220 € (1.000 + IVA).
        $this->pagamento($fattura, 610);

        $esito = $this->service->reportableAmount($acquisto->fresh());

        // Si rendiconta metà dell'IMPONIBILE, non il bonificato: l'IVA non è
        // una spesa rendicontabile.
        $this->assertSame('pro_quota', $esito['rule']);
        $this->assertSame(500.0, $esito['amount']);
    }

    /**
     * Il caso della domanda A5-bis: un bonifico pari all'imponibile non salda
     * una fattura con l'IVA. Fino al 29/11/2026 l'acquisto si chiudeva così
     * con 2.200 € ancora da pagare.
     */
    public function test_un_bonifico_pari_all_imponibile_non_salda_l_acquisto(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 10000]);

        $fattura = $this->fattura($acquisto, 10000);
        $this->pagamento($fattura, 10000);

        $acquisto->refresh();

        $this->assertSame(12200.0, $acquisto->invoicedTotalAmount());
        $this->assertSame(2200.0, $acquisto->remainingToPay());
        $this->assertFalse($acquisto->isFullyPaid());
    }

    public function test_una_spesa_chiusa_si_rendiconta_per_intero(): void
    {
        $acquisto = $this->acquisto([
            'contract_amount' => 1000,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 1220); // 1.000 + IVA: il bonifico comprende l'IVA

        $this->assertSame(1000.0, $this->service->reportableAmount($acquisto)['amount']);
    }

    // ------------------------------------------------------------------
    // I confini
    // ------------------------------------------------------------------

    public function test_un_documento_di_un_altra_azienda_non_si_allega(): void
    {
        $altro = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'ddt'],
            ['name' => 'DDT', 'is_base_document' => false]
        );

        $documentoAltrui = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altro->id,
            'document_type_id' => $tipo->id,
            'title' => 'DDT di un altro',
            'disk' => 'local',
            'path' => 'clients/2/ddt.pdf',
            'original_filename' => 'ddt.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);

        /*
         * Senza il controllo il dossier sembrerebbe completo, e il riepilogo
         * per l'ente porterebbe una spesa che non è di questa impresa.
         */
        $this->expectExceptionMessage('appartiene a un\'altra azienda');

        $this->service->attach(
            $this->acquisto(),
            $documentoAltrui,
            ProcurementDocumentRole::Ddt,
            $this->admin
        );
    }

    public function test_lo_stesso_documento_non_si_allega_due_volte_con_lo_stesso_ruolo(): void
    {
        $acquisto = $this->acquisto();
        $documento = $this->documento('ddt');

        $this->service->attach($acquisto, $documento, ProcurementDocumentRole::Ddt, $this->admin);
        $this->service->attach($acquisto, $documento, ProcurementDocumentRole::Ddt, $this->admin);

        // Un doppio clic non deve far comparire due fatture di saldo: la somma
        // supererebbe il contrattuale per un errore di interfaccia.
        $this->assertSame(1, $acquisto->documents()->count());
    }

    public function test_un_acquisto_senza_descrizione_non_si_registra(): void
    {
        $this->expectExceptionMessage('senza descrizione');

        $this->service->create($this->pratica, ['description' => '  '], $this->admin);
    }

    public function test_togliere_un_documento_riporta_indietro_lo_stato(): void
    {
        $acquisto = $this->acquisto([
            'contract_amount' => 1000,
            'invoicing_mode' => InvoicingMode::Unica->value,
        ]);

        $fattura = $this->fattura($acquisto, 1000);
        $this->pagamento($fattura, 1220); // 1.000 + IVA: il bonifico comprende l'IVA

        $righe = [];

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $righe[$code] = $this->service->attach(
                $acquisto,
                $this->documento($code),
                $ruolo,
                $this->admin
            );
        }

        $this->service->refreshStatus($acquisto->fresh());
        $this->assertSame(ProcurementStatus::Completo, $acquisto->fresh()->status);

        $this->service->detach($righe['ddt']);

        // Lo stato segue i fatti in entrambe le direzioni: se seguisse solo
        // in avanti, un documento tolto per errore lascerebbe «completo» un
        // dossier che non lo è più.
        $this->assertSame(ProcurementStatus::PagatoIntegralmente, $acquisto->fresh()->status);
    }

    public function test_il_riepilogo_elenca_cosa_manca(): void
    {
        $acquisto = $this->acquisto();
        $this->fattura($acquisto, 30000);

        $riepilogo = $this->service->summary($acquisto);

        $this->assertSame(470000.0, $riepilogo['amounts']['remaining_to_invoice']);
        $this->assertNotEmpty($riepilogo['missing']);
        $this->assertSame('documentazione_in_corso', $riepilogo['status']);
    }

    // ------------------------------------------------------------------
    // Conta come pagato solo il verificato
    // ------------------------------------------------------------------

    public function test_un_pagamento_non_verificato_non_paga_l_acquisto(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 1000, 'invoicing_mode' => InvoicingMode::Unica->value]);
        $fattura = $this->fattura($acquisto, 1000);

        /*
         * Una disposizione registrata e mai controllata.
         *
         * Prima del 27/11/2026 bastava questa riga per rendere l'acquisto
         * «pagato», e con i documenti «completo»: entrava nel riepilogo per
         * l'ente su un bonifico che nessuno aveva visto.
         */
        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 1000,
            'method' => 'bonifico',
        ]);

        $acquisto->refresh();

        $this->assertSame(0.0, $acquisto->paidAmount());
        $this->assertSame(1000.0, $acquisto->awaitingVerificationAmount());
        $this->assertFalse($acquisto->isFullyPaid());
    }

    public function test_un_pagamento_respinto_non_conta(): void
    {
        $acquisto = $this->acquisto(['contract_amount' => 1000, 'invoicing_mode' => InvoicingMode::Unica->value]);
        $fattura = $this->fattura($acquisto, 1000);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 1000,
            'method' => 'bonifico',
            'bank_reference' => 'CRO999',
            'verification_status' => ExpensePayment::VERIFICATION_REJECTED,
            'verification_note' => "Ordinante diverso dall'impresa.",
        ]);

        $acquisto->refresh();

        $this->assertSame(0.0, $acquisto->paidAmount());
        $this->assertSame(0.0, $acquisto->awaitingVerificationAmount());
        $this->assertNotSame('pagato_integralmente', $this->service->computeStatus($acquisto)->value);
    }
}
