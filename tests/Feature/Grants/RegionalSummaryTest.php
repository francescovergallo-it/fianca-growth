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
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\SupplierRelease;
use App\Models\User;
use App\Services\Grants\ProcurementService;
use App\Services\Grants\RegionalSummarySheet;
use App\Services\Grants\SupplierReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Il riepilogo per l'ente, e le liberatorie dei fornitori.
 *
 * La regola che dà senso al resto: nel riepilogo entrano **solo gli acquisti
 * completi**, e gli altri vanno in un **foglio separato con il motivo**.
 *
 * Perché non tutti insieme con una colonna «stato»: un riepilogo che contiene
 * righe non rendicontabili è un riepilogo che l'ente scarta, e lo scarto
 * arriva su tutta la rendicontazione, non su quella riga.
 */
class RegionalSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantApplication $pratica;

    private GrantProgram $programma;

    private GrantExpenseCategory $capitolo;

    private Supplier $fornitore;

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
            'vat_number' => '01234567890',
        ]);

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->capitolo = GrantExpenseCategory::query()->create([
            'grant_program_id' => $this->programma->id,
            'code' => 'macchinari',
            'name' => 'Macchinari e attrezzature',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $this->programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);

        $this->fornitore = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Fornitore S.p.A.',
            'vat_number' => '09876543210',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function documento(string $code): ClientDocument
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

    /**
     * Un acquisto completo: fatturato, pagato, con i documenti.
     */
    private function acquistoCompleto(string $descrizione = 'Linea di produzione'): Procurement
    {
        $acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => $descrizione,
            'contract_amount' => 1000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
            'supplier_id' => $this->fornitore->id,
        ], $this->admin);

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'procurement_id' => $acquisto->id,
            'grant_expense_category_id' => $this->capitolo->id,
            'supplier_id' => $this->fornitore->id,
            'invoice_number' => 'FT-'.uniqid(),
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
            'bank_reference' => 'TRN-998877',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        $servizio = app(ProcurementService::class);

        foreach ([
            'accettazione_preventivo' => ProcurementDocumentRole::AccettazionePreventivo,
            'ddt' => ProcurementDocumentRole::Ddt,
            'contabile_bonifico' => ProcurementDocumentRole::ContabileBonifico,
            'estratto_conto' => ProcurementDocumentRole::EstrattoConto,
        ] as $code => $ruolo) {
            $servizio->attach($acquisto, $this->documento($code), $ruolo, $this->admin);
        }

        $servizio->refreshStatus($acquisto->fresh());

        return $acquisto->fresh();
    }

    /**
     * Un acquisto con solo un acconto: resta aperto.
     */
    private function acquistoConAcconto(): Procurement
    {
        $acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Impianto da completare',
            'contract_amount' => 500000,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::AccontoSaldo->value,
            'supplier_id' => $this->fornitore->id,
        ], $this->admin);

        $fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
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

        app(ProcurementService::class)->refreshStatus($acquisto->fresh());

        return $acquisto->fresh();
    }

    // ------------------------------------------------------------------
    // Il riepilogo
    // ------------------------------------------------------------------

    public function test_nel_riepilogo_entrano_solo_gli_acquisti_completi(): void
    {
        $this->acquistoCompleto();
        $this->acquistoConAcconto();

        $file = sys_get_temp_dir().'/riepilogo-'.uniqid().'.xlsx';

        $esito = app(RegionalSummarySheet::class)->write($this->pratica, $file);

        $this->assertSame(1, $esito['reported_procurements']);
        $this->assertSame(1, $esito['pending_procurements']);
        $this->assertSame(1000.0, $esito['reported_total']);
        $this->assertStringContainsString('foglio «Da completare»', $esito['message']);

        // Il foglio si APRE e si guarda: un export verificato dal solo fatto
        // che il file esiste non dice niente.
        $libro = IOFactory::load($file);

        $titoli = array_map(fn ($f) => $f->getTitle(), $libro->getAllSheets());
        $this->assertSame(['Riepilogo', 'Da completare'], $titoli);

        $riepilogo = $libro->getSheetByName('Riepilogo')->toArray(null, true, false, false);

        // Una riga di intestazione e una sola riga di dati.
        $this->assertCount(2, array_filter(
            $riepilogo,
            fn (array $r): bool => trim(implode('', array_map('strval', $r))) !== ''
        ));

        $this->assertSame('Linea di produzione', $riepilogo[1][0]);
        $this->assertSame('Fornitore S.p.A.', $riepilogo[1][2]);
        $this->assertSame('09876543210', $riepilogo[1][3]);
        $this->assertSame('TRN-998877', $riepilogo[1][9]);

        @unlink($file);
    }

    public function test_il_foglio_da_completare_dice_il_motivo(): void
    {
        $this->acquistoConAcconto();

        $file = sys_get_temp_dir().'/riepilogo-'.uniqid().'.xlsx';

        app(RegionalSummarySheet::class)->write($this->pratica, $file);

        $libro = IOFactory::load($file);
        $righe = $libro->getSheetByName('Da completare')->toArray(null, true, false, false);

        /*
         * «Documentazione in corso» non dice che fare. «Restano 470.000 € da
         * fatturare» sì: questo foglio serve a chiudere i dossier, non a
         * contarli.
         */
        $motivo = (string) $righe[1][6];

        $this->assertStringContainsString('470.000,00', $motivo);
        $this->assertStringContainsString('da fatturare', $motivo);

        @unlink($file);
    }

    public function test_senza_acquisti_da_completare_il_foglio_lo_dice(): void
    {
        $this->acquistoCompleto();

        $file = sys_get_temp_dir().'/riepilogo-'.uniqid().'.xlsx';

        $esito = app(RegionalSummarySheet::class)->write($this->pratica, $file);

        $this->assertNull($esito['message']);

        $libro = IOFactory::load($file);
        $righe = $libro->getSheetByName('Da completare')->toArray(null, true, false, false);

        $this->assertStringContainsString('Nessun acquisto da completare', (string) $righe[1][0]);

        @unlink($file);
    }

    public function test_l_anteprima_dice_quanto_resta_fuori_in_euro(): void
    {
        $this->acquistoCompleto();
        $this->acquistoConAcconto();

        $anteprima = app(RegionalSummarySheet::class)->preview($this->pratica);

        /*
         * È il numero che fa decidere se inviare adesso o aspettare: due
         * acquisti fuori su venti non sono un problema, due acquisti fuori che
         * valgono metà dell'investimento sì.
         */
        $this->assertSame(2, $anteprima['total']);
        $this->assertSame(1, $anteprima['reportable']);
        $this->assertSame(1000.0, $anteprima['reportable_total']);
        $this->assertSame(30000.0, $anteprima['pending_total']);
        $this->assertNotEmpty($anteprima['pending_rows'][0]['missing']);
    }

    public function test_si_marca_rendicontato_solo_dopo_l_invio(): void
    {
        $acquisto = $this->acquistoCompleto();

        $file = sys_get_temp_dir().'/riepilogo-'.uniqid().'.xlsx';
        app(RegionalSummarySheet::class)->write($this->pratica, $file);

        /*
         * Un foglio generato e non inviato non ha rendicontato niente:
         * marcarlo renderebbe quegli acquisti non più disponibili per il
         * riepilogo vero.
         */
        $this->assertSame(ProcurementStatus::Completo, $acquisto->fresh()->status);

        $marcati = app(RegionalSummarySheet::class)->markReported($this->pratica);

        $this->assertSame(1, $marcati);
        $this->assertSame(ProcurementStatus::Rendicontato, $acquisto->fresh()->status);

        @unlink($file);
    }

    // ------------------------------------------------------------------
    // Le liberatorie
    // ------------------------------------------------------------------

    public function test_la_liberatoria_si_apre_una_sola_volta(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);

        $prima = $servizio->open($acquisto, $this->admin);
        $dopo = $servizio->open($acquisto->fresh(), $this->admin);

        $this->assertSame($prima->id, $dopo->id);
        $this->assertSame(SupplierRelease::STATUS_REQUESTED, $prima->status);
    }

    public function test_il_facsimile_porta_fatture_e_pagamenti(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);
        $liberatoria = $servizio->open($acquisto, $this->admin);

        $dati = $servizio->facsimileData($liberatoria);

        /*
         * Una liberatoria che dica «per le fatture emesse» senza numeri non
         * prova niente: il fornitore deve dichiarare di aver incassato QUELLE
         * fatture, e l'ente confronta i numeri.
         */
        $this->assertSame('Alfa S.r.l.', $dati['company']['name']);
        $this->assertSame('Fornitore S.p.A.', $dati['supplier']['name']);
        $this->assertCount(1, $dati['invoices']);
        $this->assertSame('TRN-998877', $dati['invoices'][0]['payments'][0]['reference']);
        $this->assertSame([], $dati['missing']);
    }

    public function test_il_facsimile_dichiara_che_cosa_manca(): void
    {
        $acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Acquisto senza niente',
            'contract_amount' => 1000,
        ], $this->admin);

        $servizio = app(SupplierReleaseService::class);
        $dati = $servizio->facsimileData($servizio->open($acquisto, $this->admin));

        /*
         * Un facsimile con i campi vuoti è peggio di nessun facsimile: il
         * fornitore lo firma così com'è, e la liberatoria torna con «importo
         * ______» — che non dimostra niente e va rifatta.
         */
        $this->assertNotEmpty($dati['missing']);
        $this->assertStringContainsString('fornitore', implode(' ', $dati['missing']));
        $this->assertStringContainsString('nessuna fattura', implode(' ', $dati['missing']));
    }

    public function test_il_link_monouso_si_chiude_dopo_l_uso(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);
        $liberatoria = $servizio->issueUploadLink($servizio->open($acquisto, $this->admin));

        $this->assertTrue($liberatoria->tokenIsValid());
        $this->assertNull($liberatoria->tokenProblem());

        $firmata = $this->documento('liberatoria_fornitore');
        $servizio->receive($liberatoria, $firmata, daLink: true);

        /*
         * Un link che resta valido dopo l'uso gira nelle email del fornitore
         * per mesi, e un indirizzo email non è un posto sicuro.
         */
        $this->assertFalse($liberatoria->fresh()->tokenIsValid());
        $this->assertStringContainsString('già stato usato', (string) $liberatoria->fresh()->tokenProblem());
    }

    public function test_un_link_scaduto_lo_dice(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);
        $liberatoria = $servizio->issueUploadLink($servizio->open($acquisto, $this->admin), 1);

        Carbon::setTestNow('2026-12-10');

        /*
         * «Pagina non trovata» manderebbe il fornitore a scrivere
         * all'impresa, che scrive allo studio, che rigenera il link. Dirlo
         * risparmia due passaggi.
         */
        $this->assertFalse($liberatoria->fresh()->tokenIsValid());
        $this->assertStringContainsString('scaduto', (string) $liberatoria->fresh()->tokenProblem());
    }

    public function test_un_link_nuovo_riapre_il_caricamento(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);
        $liberatoria = $servizio->issueUploadLink($servizio->open($acquisto, $this->admin));

        $servizio->receive($liberatoria, $this->documento('liberatoria_fornitore'), daLink: true);

        $rinnovata = $servizio->issueUploadLink($liberatoria->fresh());

        /*
         * Serve per il caso «il fornitore ha caricato il file sbagliato»:
         * senza, il secondo link resterebbe chiuso dall'uso del primo e
         * nessuno capirebbe perché.
         */
        $this->assertTrue($rinnovata->tokenIsValid());
    }

    public function test_il_facsimile_non_diventa_la_liberatoria(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);
        $liberatoria = $servizio->open($acquisto, $this->admin);

        $facsimile = $this->documento('liberatoria_fornitore');

        $servizio->markSent($liberatoria, 'fornitore@example.test', $facsimile->id);

        /*
         * Se il documento che arriva è lo stesso che abbiamo mandato, il
         * dossier risulterebbe completo con un documento scritto da noi.
         */
        $this->expectExceptionMessage('facsimile che abbiamo mandato noi');

        $servizio->receive($liberatoria->fresh(), $facsimile);
    }

    public function test_non_si_verifica_una_liberatoria_che_non_e_arrivata(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);

        $this->expectExceptionMessage('nessuna liberatoria firmata');

        $servizio->verify($servizio->open($acquisto, $this->admin), $this->admin);
    }

    public function test_il_rifiuto_pretende_il_motivo(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);

        $this->expectExceptionMessage('Serve il motivo');

        $servizio->reject($servizio->open($acquisto, $this->admin), $this->admin, ' ');
    }

    public function test_un_email_non_valido_viene_rifiutato(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);

        $this->expectExceptionMessage('non è un indirizzo email valido');

        $servizio->markSent($servizio->open($acquisto, $this->admin), 'non-un-email');
    }

    public function test_l_obbligatorieta_ha_tre_esiti(): void
    {
        $acquisto = $this->acquistoCompleto();

        $servizio = app(SupplierReleaseService::class);

        // Non dichiarata: consigliata, non blocca.
        $esito = $servizio->requirement($acquisto);
        $this->assertFalse($esito['required']);
        $this->assertFalse($esito['known']);
        $this->assertStringContainsString('non dichiara', $esito['message']);

        $this->programma->update(['requires_supplier_release' => true]);
        $esito = $servizio->requirement($acquisto->fresh());
        $this->assertTrue($esito['required']);
        $this->assertTrue($esito['known']);

        $this->programma->update(['requires_supplier_release' => false]);
        $esito = $servizio->requirement($acquisto->fresh());
        $this->assertFalse($esito['required']);
        $this->assertTrue($esito['known']);
        $this->assertStringContainsString('buona prassi', $esito['message']);
    }
}
