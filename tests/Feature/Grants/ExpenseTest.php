<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\ExpenseCategorySuggester;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\FatturaPaExpenseImporter;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Spese: registrazione, classificazione, conferma, import.
 *
 * La regola che questi test difendono: **la conferma del capitolo è sempre di
 * una persona**. Il sistema propone, con una confidenza e una motivazione; non
 * classifica mai da sé. Una spesa classificata male non si nota fino alla
 * rendicontazione, e a quel punto è un importo non ammissibile già speso.
 */
class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private GrantProgram $program;

    private Client $client;

    private User $admin;

    private GrantApplication $application;

    private GrantExpenseCategory $prod;

    private GrantExpenseCategory $mkt;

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
            'name' => 'Macchinari e attrezzature',
            'is_active' => true,
        ]);

        $this->mkt = $this->program->expenseCategories()->create([
            'code' => 'MKT',
            'name' => 'Comunicazione e marketing digitale',
            'is_active' => true,
        ]);

        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
        ], $this->admin);
    }

    private function expenses(): ExpenseService
    {
        return app(ExpenseService::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function makeExpense(array $overrides = [], array $lines = []): Expense
    {
        return $this->expenses()->create(
            application: $this->application,
            data: array_merge([
                'invoice_number' => 'F001',
                'invoice_date' => now()->subDays(5)->toDateString(),
                'taxable_amount' => 10000,
                'vat_amount' => 2200,
                'total_amount' => 12200,
            ], $overrides),
            actor: $this->admin,
            lines: $lines,
        );
    }

    public function test_una_spesa_nasce_caricata_e_non_confermata(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        // Anche con il capitolo già indicato: la conferma è un atto separato,
        // con un responsabile.
        $this->assertSame(ExpenseStatus::Caricata, $expense->status);
        $this->assertNull($expense->confirmed_by);
    }

    /**
     * Il controllo centrale: senza capitolo non si conferma, perché la spesa
     * non si potrebbe rendicontare e falserebbe ogni quota.
     */
    public function test_senza_capitolo_la_spesa_non_si_conferma(): void
    {
        $expense = $this->makeExpense();

        $this->assertNotEmpty($expense->blockersForConfirmation());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/capitolo di spesa/i');

        $this->expenses()->confirm($expense, $this->admin);
    }

    public function test_con_il_capitolo_la_spesa_si_conferma_con_responsabile(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $confermata = $this->expenses()->confirm($expense, $this->admin);

        $this->assertSame(ExpenseStatus::Confermata, $confermata->status);
        $this->assertSame($this->admin->id, $confermata->confirmed_by);
        $this->assertNotNull($confermata->confirmed_at);
    }

    public function test_senza_data_fattura_la_spesa_non_si_conferma(): void
    {
        $expense = $this->makeExpense([
            'grant_expense_category_id' => $this->prod->id,
            'invoice_date' => null,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/data della fattura/i');

        $this->expenses()->confirm($expense, $this->admin);
    }

    /**
     * Un ammissibile diverso dall'imponibile va spiegato: in rendicontazione
     * quella differenza la chiede l'ente.
     */
    public function test_un_ammissibile_diverso_pretende_una_motivazione(): void
    {
        $expense = $this->makeExpense([
            'grant_expense_category_id' => $this->prod->id,
            'eligible_amount' => 8000,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/differisce/i');

        $this->expenses()->confirm($expense, $this->admin);
    }

    public function test_con_la_motivazione_l_ammissibile_diverso_passa(): void
    {
        $expense = $this->makeExpense([
            'grant_expense_category_id' => $this->prod->id,
            'eligible_amount' => 8000,
            'eligible_amount_note' => 'Quota non agevolabile del bene.',
        ]);

        $confermata = $this->expenses()->confirm($expense, $this->admin);

        $this->assertSame(ExpenseStatus::Confermata, $confermata->status);
        $this->assertSame(8000.0, $confermata->reportableAmount());
    }

    /**
     * Modificare una spesa confermata la riporta in verifica: i dati cambiati
     * non li ha controllati nessuno.
     */
    public function test_modificare_una_spesa_confermata_la_riporta_in_verifica(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);
        $expense = $this->expenses()->confirm($expense, $this->admin);

        $modificata = $this->expenses()->update($expense, ['taxable_amount' => 12000], $this->admin);

        $this->assertSame(ExpenseStatus::DaVerificare, $modificata->status);
        $this->assertNull($modificata->confirmed_by);
    }

    /**
     * Una spesa già inviata all'ente non si modifica in silenzio.
     */
    public function test_una_spesa_rendicontata_non_si_modifica(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);
        $expense->forceFill(['status' => ExpenseStatus::Rendicontata->value])->save();

        $this->expectException(RuntimeException::class);
        $this->expenses()->update($expense->refresh(), ['taxable_amount' => 1], $this->admin);
    }

    public function test_lo_scarto_pretende_una_motivazione(): void
    {
        $expense = $this->makeExpense();

        $this->expectException(RuntimeException::class);
        $this->expenses()->discard($expense, '   ', $this->admin);
    }

    public function test_una_spesa_scartata_conserva_il_motivo(): void
    {
        $expense = $this->makeExpense();

        $scartata = $this->expenses()->discard(
            $expense,
            'Spesa sostenuta prima della data di ammissibilità.',
            $this->admin
        );

        $this->assertSame(ExpenseStatus::Scartata, $scartata->status);
        $this->assertStringContainsString('ammissibilità', (string) $scartata->discard_reason);
    }

    /**
     * Una spesa si registra SEMPRE, anche se sfora: nasconderla renderebbe la
     * bussola inutile proprio nel momento in cui serve.
     */
    public function test_una_spesa_oltre_il_piano_si_registra_comunque(): void
    {
        app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Macchinario',
                'planned_amount' => 5000,
            ]],
            actor: $this->admin,
        );

        $expense = $this->makeExpense([
            'grant_expense_category_id' => $this->prod->id,
            'taxable_amount' => 50000,
        ]);

        $confermata = $this->expenses()->confirm($expense, $this->admin);

        $this->assertSame(ExpenseStatus::Confermata, $confermata->status);
        $this->assertSame(50000.0, $confermata->taxable_amount);
    }

    // ------------------------------------------------------------------
    // Pagamenti
    // ------------------------------------------------------------------

    public function test_un_pagamento_oltre_il_totale_viene_rifiutato(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/supererebbero il totale/i');

        $this->expenses()->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => 20000,
        ], $this->admin);
    }

    public function test_i_pagamenti_rateali_sommano(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $this->expenses()->addPayment($expense, [
            'paid_at' => now()->subDays(30)->toDateString(),
            'amount' => 6100,
        ], $this->admin);

        $expense = $this->expenses()->addPayment($expense->refresh(), [
            'paid_at' => now()->toDateString(),
            'amount' => 6100,
        ], $this->admin);

        $this->verificaTutti($expense);
        $expense->load('payments');

        $this->assertSame(12200.0, $expense->totalPaid());
        $this->assertTrue($expense->isFullyPaid());
    }

    /**
     * Un pagamento da verificare non salda la fattura, ma si dice: senza il
     * numero l'impresa verrebbe sollecitata a pagare una seconda volta.
     */
    public function test_un_pagamento_da_verificare_non_salda_la_fattura(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $expense = $this->expenses()->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => 12200,
        ], $this->admin);

        $expense->load('payments');

        $this->assertSame(0.0, $expense->totalPaid());
        $this->assertSame(12200.0, $expense->awaitingVerificationPaid());
        $this->assertFalse($expense->isFullyPaid());
    }

    /**
     * Fino al 29/11/2026 una fattura con il solo bonifico respinto risultava
     * saldata, ed entrava così nel riepilogo per l'ente.
     */
    public function test_un_pagamento_respinto_non_salda_e_non_blocca_quello_giusto(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $expense = $this->expenses()->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => 12200,
        ], $this->admin);

        ExpensePayment::query()->where('expense_id', $expense->id)
            ->update(['verification_status' => ExpensePayment::VERIFICATION_REJECTED]);

        $this->assertFalse($expense->refresh()->load('payments')->isFullyPaid());

        // Il bonifico giusto si registra: il respinto non conta nel tetto.
        $expense = $this->expenses()->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => 12200,
            'bank_reference' => 'CRO-GIUSTO',
        ], $this->admin);

        ExpensePayment::query()->where('expense_id', $expense->id)
            ->where('bank_reference', 'CRO-GIUSTO')
            ->update(['verification_status' => ExpensePayment::VERIFICATION_VERIFIED]);

        $this->assertTrue($expense->refresh()->load('payments')->isFullyPaid());
    }

    private function verificaTutti(Expense $expense): void
    {
        ExpensePayment::query()->where('expense_id', $expense->id)
            ->update(['verification_status' => ExpensePayment::VERIFICATION_VERIFIED]);
    }

    /**
     * Gli arrotondamenti sui pagamenti rateali fanno mancare pochi centesimi
     * senza che nulla sia sbagliato.
     */
    public function test_una_differenza_di_un_centesimo_conta_come_saldata(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $this->expenses()->addPayment($expense, [
            'paid_at' => now()->toDateString(),
            'amount' => 12199.99,
        ], $this->admin);

        $this->verificaTutti($expense);

        $this->assertTrue($expense->refresh()->load('payments')->isFullyPaid());
    }

    // ------------------------------------------------------------------
    // Suggerimento del capitolo
    // ------------------------------------------------------------------

    /**
     * Il segnale più forte, e senza AI: se il piano dice che quel fornitore
     * serve il capitolo «macchinari», una sua fattura è quasi certamente
     * macchinari.
     */
    public function test_il_fornitore_previsto_in_piano_suggerisce_il_capitolo(): void
    {
        $fornitore = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Officine Meccaniche',
        ]);

        app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Tornio a controllo numerico',
                'planned_amount' => 50000,
                'supplier_id' => $fornitore->id,
            ]],
            actor: $this->admin,
        );

        $expense = $this->makeExpense(['supplier_id' => $fornitore->id]);

        $this->assertSame($this->prod->id, $expense->suggested_category_id);
        $this->assertSame('planned_supplier', $expense->suggestion_source);
        $this->assertGreaterThanOrEqual(0.8, (float) $expense->suggestion_confidence);
        $this->assertStringContainsString('Officine Meccaniche', (string) $expense->suggestion_reason);
    }

    /**
     * Se un fornitore serve due capitoli diversi non si indovina: meglio
     * nessun suggerimento che uno sbagliato.
     */
    public function test_un_fornitore_su_due_capitoli_non_genera_suggerimento(): void
    {
        $fornitore = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Studio Multiservizi',
        ]);

        app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [
                [
                    'grant_expense_category_id' => $this->prod->id,
                    'description' => 'Voce A',
                    'planned_amount' => 1000,
                    'supplier_id' => $fornitore->id,
                ],
                [
                    'grant_expense_category_id' => $this->mkt->id,
                    'description' => 'Voce B',
                    'planned_amount' => 1000,
                    'supplier_id' => $fornitore->id,
                ],
            ],
            actor: $this->admin,
        );

        // Nessuna riga descrittiva: senza il segnale del fornitore non resta
        // niente su cui basarsi.
        $expense = $this->makeExpense(['supplier_id' => $fornitore->id]);

        $this->assertNull($expense->suggested_category_id);
    }

    /**
     * È la descrizione della riga, non il totale, che distingue marketing da
     * macchinari.
     */
    public function test_le_descrizioni_delle_righe_suggeriscono_il_capitolo(): void
    {
        $expense = $this->makeExpense([], [
            [
                'number' => 1,
                'description' => 'Campagna di comunicazione digitale sui social',
                'total' => 10000,
            ],
        ]);

        $this->assertSame($this->mkt->id, $expense->suggested_category_id);
        $this->assertSame('description_match', $expense->suggestion_source);
    }

    /**
     * Il suggerimento testuale non deve mai sembrare tanto sicuro quanto il
     * fornitore previsto in piano.
     */
    public function test_il_suggerimento_testuale_resta_meno_sicuro(): void
    {
        $expense = $this->makeExpense([], [
            [
                'number' => 1,
                'description' => 'Comunicazione marketing digitale',
                'total' => 10000,
            ],
        ]);

        $this->assertLessThan(0.8, (float) $expense->suggestion_confidence);
    }

    /**
     * Un suggerimento debole non si mostra: porterebbe l'operatore a
     * confermare senza guardare.
     */
    public function test_un_suggerimento_sotto_la_soglia_non_si_mostra(): void
    {
        config(['finanza.expense_suggestion.min_confidence' => 0.9]);

        $expense = $this->makeExpense([], [
            ['number' => 1, 'description' => 'Comunicazione digitale', 'total' => 10000],
        ]);

        $this->assertFalse($expense->hasUsableSuggestion());
    }

    /**
     * Il suggerimento NON classifica: scrive solo la propria colonna.
     */
    public function test_il_suggerimento_non_assegna_il_capitolo(): void
    {
        $expense = $this->makeExpense([], [
            ['number' => 1, 'description' => 'Campagna marketing digitale', 'total' => 10000],
        ]);

        $this->assertNotNull($expense->suggested_category_id);
        $this->assertNull(
            $expense->grant_expense_category_id,
            'Il suggerimento non deve mai scrivere il capitolo confermato.'
        );
    }

    public function test_accettare_il_suggerimento_e_un_atto_esplicito(): void
    {
        $expense = $this->makeExpense([], [
            ['number' => 1, 'description' => 'Campagna marketing digitale', 'total' => 10000],
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.expenses.accept-suggestion', [
                $this->application,
                $expense,
            ]))
            ->assertSessionHas('success');

        $this->assertSame($this->mkt->id, $expense->refresh()->grant_expense_category_id);

        // Accettare il capitolo NON conferma la spesa: sono due passaggi.
        $this->assertSame(ExpenseStatus::Caricata, $expense->status);
    }

    // ------------------------------------------------------------------
    // Import FatturaPA
    // ------------------------------------------------------------------

    private function fatturaXml(string $number = '123', string $vat = '03288020732'): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <p:FatturaElettronica versione="FPR12" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2">
          <FatturaElettronicaHeader>
            <CedentePrestatore>
              <DatiAnagrafici>
                <IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>{$vat}</IdCodice></IdFiscaleIVA>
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
                <Numero>{$number}</Numero>
                <ImportoTotaleDocumento>12200.00</ImportoTotaleDocumento>
              </DatiGeneraliDocumento>
            </DatiGenerali>
            <DatiBeniServizi>
              <DettaglioLinee>
                <NumeroLinea>1</NumeroLinea>
                <Descrizione>Tornio a controllo numerico</Descrizione>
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
    }

    private function importXml(string $xml, string $filename = 'fattura.xml'): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fianca_fpa_');
        file_put_contents($path, $xml);

        try {
            return app(FatturaPaExpenseImporter::class)->import(
                $this->application,
                new UploadedFile($path, $filename, 'application/xml', null, true),
                $this->admin
            );
        } finally {
            @unlink($path);
        }
    }

    public function test_l_import_legge_fornitore_numero_data_e_importi(): void
    {
        $result = $this->importXml($this->fatturaXml());
        $expense = $result['expense'];

        $this->assertSame('123', $expense->invoice_number);
        $this->assertSame('2026-03-15', $expense->invoice_date?->toDateString());
        $this->assertSame(2026, $expense->invoice_year);
        $this->assertSame(10000.0, $expense->taxable_amount);
        $this->assertSame(2200.0, $expense->vat_amount);
        $this->assertSame(12200.0, $expense->total_amount);

        $this->assertNotNull($expense->supplier_id);
        $this->assertSame('Officine Meccaniche Srl', $expense->supplier?->name);
        // La partita IVA arriva come «IT032...»: va normalizzata, altrimenti
        // lo stesso fornitore comparirebbe due volte.
        $this->assertSame('03288020732', $expense->supplier?->vat_number);

        $this->assertSame(1, $expense->lines()->count());
        $this->assertStringContainsString('Tornio', (string) $expense->lines()->value('description'));
    }

    /**
     * L'originale si conserva: in sede di controllo l'ente chiede il file
     * firmato, non i dati che ne abbiamo estratto.
     */
    public function test_l_import_conserva_il_file_originale(): void
    {
        $expense = $this->importXml($this->fatturaXml())['expense'];

        $this->assertNotNull($expense->path);
        $this->assertStringStartsWith('private/clients/', $expense->path);
        Storage::disk('local')->assertExists($expense->path);
        $this->assertSame(64, strlen((string) $expense->file_hash));
    }

    public function test_l_import_non_conferma_la_spesa(): void
    {
        $expense = $this->importXml($this->fatturaXml())['expense'];

        $this->assertSame(ExpenseStatus::Caricata, $expense->status);
        $this->assertNull($expense->grant_expense_category_id);
    }

    /**
     * Due import della stessa fattura si segnalano ma non si bloccano: una
     * nota di credito può portare lo stesso numero.
     */
    public function test_i_duplicati_si_segnalano_senza_bloccare(): void
    {
        $this->importXml($this->fatturaXml());
        $secondo = $this->importXml($this->fatturaXml());

        $this->assertCount(1, $secondo['duplicates']);
        // La seconda spesa esiste comunque.
        $this->assertSame(2, $this->application->expenses()->count());
    }

    public function test_due_fatture_diverse_non_sono_duplicati(): void
    {
        $this->importXml($this->fatturaXml('123'));
        $secondo = $this->importXml($this->fatturaXml('124'));

        $this->assertCount(0, $secondo['duplicates']);
    }

    public function test_un_file_che_non_e_una_fattura_viene_rifiutato(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/fattura elettronica/i');

        $this->importXml('<?xml version="1.0"?><qualcosa><altro>x</altro></qualcosa>');
    }

    /**
     * Lo stesso fornitore su due fatture resta una sola anagrafica.
     */
    public function test_l_import_non_duplica_il_fornitore(): void
    {
        $this->importXml($this->fatturaXml('123'));
        $this->importXml($this->fatturaXml('124'));

        $this->assertSame(1, Supplier::query()->where('client_id', $this->client->id)->count());
    }

    public function test_l_import_dalla_rotta_funziona(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fianca_fpa_');
        file_put_contents($path, $this->fatturaXml());

        $this->actingAs($this->admin)
            ->post(route('grant-applications.expenses.import', $this->application), [
                'file' => new UploadedFile($path, 'fattura.xml', 'application/xml', null, true),
            ])
            ->assertSessionHas('success');

        @unlink($path);

        $this->assertSame(1, $this->application->expenses()->count());
    }

    // ------------------------------------------------------------------
    // Isolamento
    // ------------------------------------------------------------------

    public function test_non_si_usa_un_capitolo_di_un_altro_bando(): void
    {
        $altroBando = GrantProgram::factory()->create(['name' => 'Altro bando']);
        $capitoloEstraneo = $altroBando->expenseCategories()->create([
            'code' => 'XXX',
            'name' => 'Estraneo',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.expenses.store', $this->application), [
                'grant_expense_category_id' => $capitoloEstraneo->id,
                'invoice_date' => now()->toDateString(),
                'taxable_amount' => 1000,
            ])
            ->assertSessionHasErrors('grant_expense_category_id');
    }

    public function test_un_operatore_non_vede_le_spese_di_un_altro_cliente(): void
    {
        $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('grant-applications.expenses.index', $this->application))
            ->assertForbidden();
    }

    public function test_ogni_conferma_finisce_nel_registro(): void
    {
        $expense = $this->makeExpense(['grant_expense_category_id' => $this->prod->id]);
        $this->expenses()->confirm($expense, $this->admin);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'expense.confirmed',
            'client_id' => $this->client->id,
        ]);
    }

    /**
     * Ricalcolare i suggerimenti dopo aver compilato il piano: all'import le
     * voci di piano potevano non esistere ancora.
     */
    public function test_i_suggerimenti_si_ricalcolano_dopo_il_piano(): void
    {
        $fornitore = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Officine Meccaniche',
        ]);

        // Spesa importata prima del piano: nessun segnale disponibile.
        $expense = $this->makeExpense(['supplier_id' => $fornitore->id]);
        $this->assertNull($expense->suggested_category_id);

        app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Tornio',
                'planned_amount' => 50000,
                'supplier_id' => $fornitore->id,
            ]],
            actor: $this->admin,
        );

        app(ExpenseCategorySuggester::class)->suggestFor($expense->refresh());

        $this->assertSame($this->prod->id, $expense->refresh()->suggested_category_id);
    }
}
