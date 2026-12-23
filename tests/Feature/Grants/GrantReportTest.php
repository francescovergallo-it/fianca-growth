<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantReport;
use App\Models\GrantReportTemplate;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Rendicontazione assistita.
 *
 * I file generati vengono **aperti davvero** nei test: un XLSX che si scrive
 * senza errori ma non si apre è indistinguibile da uno corretto finché non
 * arriva all'ente.
 */
class GrantReportTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    private GrantProgram $program;

    private GrantApplication $application;

    private GrantExpenseCategory $prod;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);

        $this->prod = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Macchinari',
            'is_active' => true,
        ]);

        $this->supplier = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Officine Meccaniche Srl',
            'vat_number' => '03288020732',
        ]);

        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
            'cup' => 'CUP123',
        ], $this->admin);
    }

    private function reports(): GrantReportService
    {
        return app(GrantReportService::class);
    }

    /**
     * Crea una spesa confermata, opzionalmente saldata e con un file.
     */
    private function makeExpense(
        float $amount,
        bool $paid = true,
        ?string $withFileContent = null,
        ?string $invoiceNumber = null,
    ): Expense {
        $expense = app(ExpenseService::class)->create(
            application: $this->application,
            data: [
                'grant_expense_category_id' => $this->prod->id,
                'supplier_id' => $this->supplier->id,
                'invoice_number' => $invoiceNumber ?? ('F'.random_int(1000, 9999)),
                'invoice_date' => now()->subDays(20)->toDateString(),
                'taxable_amount' => $amount,
                'vat_amount' => round($amount * 0.22, 2),
                'total_amount' => round($amount * 1.22, 2),
            ],
            actor: $this->admin,
        );

        if ($withFileContent !== null) {
            $path = sprintf('private/clients/%d/fatture/%d.xml', $this->client->id, $expense->id);
            Storage::disk('local')->put($path, $withFileContent);

            $expense->forceFill([
                'disk' => 'local',
                'path' => $path,
                'original_filename' => 'fattura_'.$expense->id.'.xml',
            ])->save();
        }

        $expense->forceFill(['status' => ExpenseStatus::Confermata->value])->save();

        if ($paid) {
            app(ExpenseService::class)->addPayment($expense->refresh(), [
                'paid_at' => now()->subDays(5)->toDateString(),
                'amount' => $expense->total_amount,
                'method' => 'bonifico',
                'has_grant_reference' => true,
            ], $this->admin);
        }

        return $expense->refresh();
    }

    // ------------------------------------------------------------------
    // Spese rendicontabili
    // ------------------------------------------------------------------

    /**
     * Una spesa in verifica potrebbe essere scartata: averla già dichiarata
     * all'ente obbligherebbe a una comunicazione di rettifica.
     */
    public function test_solo_le_spese_confermate_sono_rendicontabili(): void
    {
        $confermata = $this->makeExpense(10000);

        $inVerifica = app(ExpenseService::class)->create(
            application: $this->application,
            data: [
                'grant_expense_category_id' => $this->prod->id,
                'invoice_number' => 'F999',
                'invoice_date' => now()->toDateString(),
                'taxable_amount' => 5000,
            ],
            actor: $this->admin,
        );

        $ids = $this->reports()->reportableExpenses($this->application)
            ->map(fn (array $row): int => $row['expense']->id)
            ->all();

        $this->assertContains($confermata->id, $ids);
        $this->assertNotContains($inVerifica->id, $ids);
    }

    public function test_una_spesa_senza_capitolo_non_e_rendicontabile(): void
    {
        $expense = app(ExpenseService::class)->create(
            application: $this->application,
            data: [
                'invoice_number' => 'F001',
                'invoice_date' => now()->toDateString(),
                'taxable_amount' => 5000,
            ],
            actor: $this->admin,
        );

        $expense->forceFill(['status' => ExpenseStatus::Confermata->value])->save();

        $this->assertCount(0, $this->reports()->reportableExpenses($this->application));
    }

    /**
     * Il controllo che evita il danno peggiore: dichiarare due volte la stessa
     * fattura è il modo più rapido per far decadere l'intera pratica.
     */
    public function test_una_spesa_gia_rendicontata_non_si_ripropone(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        // Finché è bozza, la spesa resta rendicontabile: una bozza si può
        // ancora cambiare.
        $this->assertCount(1, $this->reports()->reportableExpenses($this->application));

        $this->reports()->generateFiles($report, $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        // Dopo l'invio, no.
        $this->assertCount(0, $this->reports()->reportableExpenses($this->application));
    }

    /**
     * La stessa fattura può essere rendicontata in parte su un SAL e in parte
     * sul finale: il residuo deve restare disponibile.
     */
    public function test_il_residuo_di_una_spesa_parzialmente_rendicontata_resta_disponibile(): void
    {
        $expense = $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        // Si rendiconta solo metà dell'importo.
        $report->expenses()->updateExistingPivot($expense->id, ['reported_amount' => 4000]);
        $report->update(['reported_amount' => 4000]);

        $this->reports()->generateFiles($report->refresh(), $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        $reportable = $this->reports()->reportableExpenses($this->application);

        $this->assertCount(1, $reportable);
        $this->assertSame(4000.0, $reportable->first()['already']);
        $this->assertSame(6000.0, $reportable->first()['remaining']);

        // La spesa non è «rendicontata»: il residuo può ancora entrare in un
        // SAL successivo.
        $this->assertSame(ExpenseStatus::Confermata, $expense->refresh()->status);
    }

    public function test_una_spesa_coperta_per_intero_passa_a_rendicontata(): void
    {
        $expense = $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_FINAL,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        $this->assertSame(ExpenseStatus::Rendicontata, $expense->refresh()->status);
    }

    public function test_senza_spese_rendicontabili_non_si_crea_una_bozza(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Nessuna spesa rendicontabile/i');

        $this->reports()->createDraft($this->application, GrantReport::KIND_INTERIM, $this->admin);
    }

    public function test_si_possono_scegliere_le_spese_da_includere(): void
    {
        $prima = $this->makeExpense(10000);
        $this->makeExpense(5000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin,
            expenseIds: [$prima->id]
        );

        $this->assertSame(1, $report->expenses()->count());
        $this->assertSame(10000.0, $report->reported_amount);
    }

    public function test_i_sal_si_numerano_progressivamente(): void
    {
        $this->makeExpense(10000);
        $primo = $this->reports()->createDraft($this->application, GrantReport::KIND_INTERIM, $this->admin);

        $this->makeExpense(5000);
        $secondo = $this->reports()->createDraft($this->application, GrantReport::KIND_INTERIM, $this->admin);

        $this->assertSame(1, $primo->sequence);
        $this->assertSame(2, $secondo->sequence);
    }

    // ------------------------------------------------------------------
    // Quadro riepilogativo
    // ------------------------------------------------------------------

    public function test_il_quadro_raggruppa_per_capitolo(): void
    {
        $mkt = $this->program->expenseCategories()->create([
            'code' => 'MKT',
            'name' => 'Marketing',
            'is_active' => true,
        ]);

        $this->makeExpense(10000);

        $spesaMkt = $this->makeExpense(3000);
        $spesaMkt->update(['grant_expense_category_id' => $mkt->id]);
        $spesaMkt->forceFill(['status' => ExpenseStatus::Confermata->value])->save();

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $summary = $this->reports()->summary($report);

        $byCode = collect($summary['by_category'])->keyBy('code');

        $this->assertSame(10000.0, $byCode['PROD']['reported']);
        $this->assertSame(3000.0, $byCode['MKT']['reported']);
        $this->assertSame(13000.0, $summary['total_reported']);
    }

    /**
     * Una fattura non pagata l'ente la rifiuta: si segnala PRIMA di generare i
     * file, non dopo l'invio.
     */
    public function test_il_quadro_segnala_le_fatture_non_pagate(): void
    {
        $this->makeExpense(10000, paid: false);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $summary = $this->reports()->summary($report);

        $this->assertCount(1, $summary['unpaid']);
        $this->assertSame(12200.0, $summary['unpaid'][0]['missing']);
    }

    // ------------------------------------------------------------------
    // File generati: vengono aperti davvero
    // ------------------------------------------------------------------

    /**
     * Il foglio di calcolo viene APERTO e letto: un XLSX che si scrive senza
     * errori ma non si apre è indistinguibile da uno corretto finché non
     * arriva all'ente.
     */
    public function test_il_foglio_di_calcolo_generato_si_apre_e_contiene_i_dati(): void
    {
        $this->makeExpense(10000, invoiceNumber: 'F123');

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $files = $this->reports()->generateFiles($report, $this->admin);

        $sheetFile = collect($files)->firstWhere('kind', 'quadro_spese');
        $this->assertNotNull($sheetFile);

        Storage::disk('local')->assertExists($sheetFile['path']);

        // Si apre davvero.
        $absolute = Storage::disk('local')->path($sheetFile['path']);
        $spreadsheet = IOFactory::load($absolute);

        $this->assertSame(
            ['Quadro per capitolo', 'Elenco spese', 'Elenco pagamenti'],
            $spreadsheet->getSheetNames()
        );

        // Il quadro contiene la pratica e il CUP.
        $quadro = $spreadsheet->getSheetByName('Quadro per capitolo');
        $this->assertSame('PRA-001', $quadro->getCell('B1')->getValue());
        $this->assertSame('CUP123', $quadro->getCell('B2')->getValue());

        // L'elenco spese contiene la fattura, con il fornitore e la P.IVA.
        $spese = $spreadsheet->getSheetByName('Elenco spese');
        $this->assertSame('PROD — Macchinari', $spese->getCell('A2')->getValue());
        $this->assertSame('Officine Meccaniche Srl', $spese->getCell('B2')->getValue());
        $this->assertSame('03288020732', (string) $spese->getCell('C2')->getValue());
        $this->assertSame('F123', (string) $spese->getCell('D2')->getValue());
        $this->assertSame(10000.0, (float) $spese->getCell('F2')->getValue());

        // L'elenco pagamenti contiene il bonifico.
        $pagamenti = $spreadsheet->getSheetByName('Elenco pagamenti');
        $this->assertSame('F123', (string) $pagamenti->getCell('A2')->getValue());
        $this->assertSame('Sì', $pagamenti->getCell('G2')->getValue());
    }

    /**
     * Lo ZIP viene aperto e il contenuto confrontato: uno ZIP corrotto o con
     * gli allegati sbagliati si scopre solo all'ente.
     */
    public function test_lo_zip_degli_allegati_si_apre_e_contiene_i_file(): void
    {
        $this->makeExpense(
            10000,
            withFileContent: '<?xml version="1.0"?><fattura>contenuto di prova</fattura>',
            invoiceNumber: 'F123'
        );

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $files = $this->reports()->generateFiles($report, $this->admin);

        $zipFile = collect($files)->firstWhere('kind', 'allegati');
        $this->assertNotNull($zipFile);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($zipFile['path'])) === true);
        $this->assertSame(1, $zip->numFiles);

        $name = $zip->getNameIndex(0);

        // Il nome segue la convenzione predefinita:
        // {capitolo}_{fornitore}_{numero_fattura}_{data}
        $this->assertStringStartsWith('PROD_officine-meccaniche-srl_f123_', (string) $name);
        $this->assertStringEndsWith('.xml', (string) $name);

        // Il contenuto è quello della fattura, non un file vuoto.
        $this->assertStringContainsString(
            'contenuto di prova',
            (string) $zip->getFromIndex(0)
        );

        $zip->close();
    }

    /**
     * La convenzione del modello vince su quella predefinita: ogni ente ne
     * pretende una sua.
     */
    public function test_la_convenzione_del_modello_determina_i_nomi_dei_file(): void
    {
        $template = GrantReportTemplate::query()->create([
            'grant_program_id' => $this->program->id,
            'name' => 'Modello Regione',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            'filename_convention' => '{progressivo}-{cup}-{capitolo}',
            'is_active' => true,
        ]);

        $this->makeExpense(10000, withFileContent: 'x', invoiceNumber: 'F1');
        $this->makeExpense(5000, withFileContent: 'y', invoiceNumber: 'F2');

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin,
            templateId: $template->id
        );

        $files = $this->reports()->generateFiles($report, $this->admin);
        $zipFile = collect($files)->firstWhere('kind', 'allegati');

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($zipFile['path']));

        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }

        $zip->close();

        $this->assertSame(['001-CUP123-PROD.xml', '002-CUP123-PROD.xml'], $names);
    }

    /**
     * Un segnaposto inventato lascerebbe graffe nel nome, e l'ente lo
     * rifiuterebbe.
     */
    public function test_un_segnaposto_inesistente_non_lascia_graffe_nel_nome(): void
    {
        $template = GrantReportTemplate::query()->create([
            'name' => 'Modello con errore',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            'filename_convention' => '{capitolo}_{inventato}_{numero_fattura}',
            'is_active' => true,
        ]);

        $this->makeExpense(10000, withFileContent: 'x', invoiceNumber: 'F1');

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin,
            templateId: $template->id
        );

        $files = $this->reports()->generateFiles($report, $this->admin);
        $zipFile = collect($files)->firstWhere('kind', 'allegati');

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($zipFile['path']));
        $name = (string) $zip->getNameIndex(0);
        $zip->close();

        $this->assertStringNotContainsString('{', $name);
        $this->assertStringNotContainsString('}', $name);
    }

    /**
     * Due allegati con lo stesso nome: lo ZIP li sovrascriverebbe in silenzio
     * e all'ente arriverebbero meno allegati di quelli dichiarati.
     */
    public function test_i_nomi_duplicati_nello_zip_vengono_distinti(): void
    {
        $template = GrantReportTemplate::query()->create([
            'name' => 'Convenzione che collide',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            // Nessun elemento variabile: tutti i file avrebbero lo stesso nome.
            'filename_convention' => '{capitolo}',
            'is_active' => true,
        ]);

        $this->makeExpense(1000, withFileContent: 'a', invoiceNumber: 'F1');
        $this->makeExpense(2000, withFileContent: 'b', invoiceNumber: 'F2');
        $this->makeExpense(3000, withFileContent: 'c', invoiceNumber: 'F3');

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin,
            templateId: $template->id
        );

        $files = $this->reports()->generateFiles($report, $this->admin);
        $zipFile = collect($files)->firstWhere('kind', 'allegati');

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($zipFile['path']));

        $this->assertSame(3, $zip->numFiles, 'Tutti gli allegati devono finire nello ZIP.');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertSame($names, array_unique($names));
    }

    public function test_senza_allegati_non_si_genera_uno_zip_vuoto(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $files = $this->reports()->generateFiles($report, $this->admin);

        $this->assertNull(collect($files)->firstWhere('kind', 'allegati'));
        $this->assertCount(1, $files);
    }

    /**
     * Un allegato mancante sul disco non deve far fallire tutto lo ZIP: meglio
     * uno ZIP incompleto alla vigilia della scadenza che nessuno ZIP.
     */
    public function test_un_allegato_mancante_non_fa_fallire_lo_zip(): void
    {
        $buono = $this->makeExpense(1000, withFileContent: 'ok', invoiceNumber: 'F1');
        $rotto = $this->makeExpense(2000, withFileContent: 'perduto', invoiceNumber: 'F2');

        // Il file sparisce dal disco.
        Storage::disk('local')->delete((string) $rotto->path);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $files = $this->reports()->generateFiles($report, $this->admin);
        $zipFile = collect($files)->firstWhere('kind', 'allegati');

        $this->assertNotNull($zipFile);

        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($zipFile['path']));
        $this->assertSame(1, $zip->numFiles);
        $zip->close();
    }

    // ------------------------------------------------------------------
    // Congelamento
    // ------------------------------------------------------------------

    public function test_un_sal_inviato_non_si_rigenera(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/già stato inviato/i');

        $this->reports()->generateFiles($report->refresh(), $this->admin);
    }

    public function test_un_sal_in_bozza_non_si_dichiara_inviato(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Genera prima i file/i');

        $this->reports()->markSubmitted($report, $this->admin);
    }

    public function test_un_sal_inviato_non_si_elimina(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        $this->expectException(RuntimeException::class);
        $this->reports()->discard($report->refresh());
    }

    public function test_una_bozza_si_elimina(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->discard($report);

        $this->assertNull(GrantReport::query()->find($report->id));
    }

    public function test_l_invio_finisce_nel_registro(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);
        $this->reports()->markSubmitted($report->refresh(), $this->admin);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'grant_report.submitted',
            'client_id' => $this->client->id,
        ]);
    }

    // ------------------------------------------------------------------
    // Rotte e isolamento
    // ------------------------------------------------------------------

    public function test_la_pagina_elenca_le_spese_rendicontabili(): void
    {
        $this->makeExpense(10000);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.reports.index', $this->application))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Grants/Reports/Index')
                ->has('reportable', 1)
                ->has('reports', 0)
            );
    }

    /**
     * L'importo chiesto si scrive all'italiana: «1.800,25» è
     * milleottocentovirgolaventicinque.
     */
    public function test_l_importo_chiesto_all_italiana_si_salva_giusto(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.reports.submit', [$this->application, $report]), [
                'requested_amount' => '1.800,25',
                'submitted_at' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(1800.25, (float) $report->refresh()->requested_amount, 0.001);
    }

    public function test_un_anno_a_cinque_cifre_nella_data_di_invio_viene_rifiutato(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.reports.submit', [$this->application, $report]), [
                'requested_amount' => '1.800,25',
                'submitted_at' => '20300-12-01',
            ])
            ->assertSessionHasErrors('submitted_at');
    }

    public function test_un_operatore_non_vede_le_rendicontazioni_di_un_altro_cliente(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('grant-applications.reports.index', $this->application))
            ->assertForbidden();
    }

    /**
     * Un SAL di un'altra pratica non si apre da questo URL: mescolerebbe la
     * rendicontazione di due aziende.
     */
    public function test_un_sal_di_un_altra_pratica_non_si_apre(): void
    {
        $this->makeExpense(10000);

        $altraPratica = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-002',
        ], $this->admin);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->actingAs($this->admin)
            ->get(route('grant-applications.reports.show', [$altraPratica, $report]))
            ->assertNotFound();
    }

    public function test_il_download_di_un_file_finisce_nel_registro(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->reports()->generateFiles($report, $this->admin);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.reports.download', [$this->application, $report, 0]))
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.downloaded',
            'client_id' => $this->client->id,
        ]);
    }

    public function test_un_indice_di_file_inesistente_risponde_404(): void
    {
        $this->makeExpense(10000);

        $report = $this->reports()->createDraft(
            $this->application,
            GrantReport::KIND_INTERIM,
            $this->admin
        );

        $this->actingAs($this->admin)
            ->get(route('grant-applications.reports.download', [$this->application, $report, 99]))
            ->assertNotFound();
    }

    /**
     * I modelli generici valgono per tutti i bandi: molti enti chiedono lo
     * stesso formato.
     */
    public function test_i_modelli_generici_sono_disponibili_su_ogni_bando(): void
    {
        GrantReportTemplate::query()->create([
            'name' => 'Modello generico',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            'is_active' => true,
        ]);

        GrantReportTemplate::query()->create([
            'grant_program_id' => $this->program->id,
            'name' => 'Modello del bando',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            'is_active' => true,
        ]);

        $altroBando = GrantProgram::factory()->create();

        GrantReportTemplate::query()->create([
            'grant_program_id' => $altroBando->id,
            'name' => 'Modello di un altro bando',
            'format' => GrantReportTemplate::FORMAT_XLSX,
            'is_active' => true,
        ]);

        $names = $this->reports()->templatesFor($this->application)->pluck('name')->all();

        // Il modello del bando prima di quello generico; quello di un altro
        // bando non compare.
        $this->assertSame(['Modello del bando', 'Modello generico'], $names);
    }
}
