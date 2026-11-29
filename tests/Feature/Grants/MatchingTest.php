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
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\MatchingService;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * L'abbinamento fra progetto e documenti.
 *
 * Il riferimento del controllo è **la voce prevista nel progetto**: ogni
 * documento si confronta con quella. Le tre regole che il servizio non piega:
 *
 * 1. **vale solo da confermato.** Una proposta — dell'AI, del cliente, delle
 *    parole chiave — non imputa niente: se imputasse, la responsabilità della
 *    rendicontazione finirebbe su un modello;
 * 2. **la somma delle imputazioni non supera la riga**, e il resto non
 *    imputato resta visibile come tale;
 * 3. **«entro tolleranza» non è «uguale»**: è una differenza che si è deciso
 *    di accettare, e resta leggibile.
 */
class MatchingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantProgram $programma;

    private GrantExpenseCategory $capitolo;

    private InvestmentPlanVersion $versione;

    private MatchingService $matching;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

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

        $this->capitolo = GrantExpenseCategory::query()->create([
            'grant_program_id' => $this->programma->id,
            'code' => 'macchinari',
            'name' => 'Macchinari e attrezzature',
            'sort_order' => 1,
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

        $this->versione = app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [[
                'grant_expense_category_id' => $this->capitolo->id,
                'description' => 'Linea di produzione',
                'planned_amount' => 10000,
            ]],
            $this->admin
        );

        $this->matching = app(MatchingService::class);
    }

    private function voce(): InvestmentPlanItem
    {
        return $this->versione->items()->firstOrFail();
    }

    private function acquisto(?float $contrattuale = 10000, ?int $voceId = null): Procurement
    {
        return app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Linea di produzione',
            'contract_amount' => $contrattuale,
            'nature' => ExpenseNature::BeneFisico->value,
            'invoicing_mode' => InvoicingMode::Unica->value,
            'investment_plan_item_id' => $voceId ?? $this->voce()->id,
        ], $this->admin);
    }

    private function fattura(?Procurement $acquisto, float $imponibile): Expense
    {
        return Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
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

    private function riga(Expense $fattura, string $descrizione, float $totale): ExpenseLine
    {
        return ExpenseLine::query()->create([
            'expense_id' => $fattura->id,
            'description' => $descrizione,
            'quantity' => 1,
            'unit_price' => $totale,
            'total' => $totale,
            'vat_rate' => 22,
        ]);
    }

    private function sottocategoria(string $nome): ExpenseTaxonomySubcategory
    {
        $taxonomy = app(ExpenseTaxonomyService::class);
        $categoria = $taxonomy->upsertCategory(['name' => 'Hardware']);

        return $taxonomy->upsertSubcategory($categoria, [
            'name' => $nome,
            'nature' => ExpenseNature::BeneFisico->value,
        ]);
    }

    // ------------------------------------------------------------------
    // Vale solo da confermato
    // ------------------------------------------------------------------

    public function test_una_proposta_non_imputa_niente(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->matching->propose($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_AI,
            'confidence' => 95,
        ], $this->admin);

        /*
         * Se una proposta imputasse, la responsabilità della rendicontazione
         * finirebbe su un modello.
         */
        $this->assertSame(0.0, $riga->fresh()->allocatedAmount());
        $this->assertSame(1000.0, $riga->fresh()->unallocatedAmount());
        $this->assertFalse($riga->fresh()->isFullyAllocated());
    }

    public function test_la_conferma_imputa_e_porta_un_nome(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $proposta = $this->matching->propose($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_AI,
        ], $this->admin);

        $confermata = $this->matching->confirm($proposta, $this->admin);

        $this->assertTrue($confermata->isConfirmed());
        $this->assertSame($this->admin->id, $confermata->confirmed_by);
        $this->assertSame(1000.0, $riga->fresh()->allocatedAmount());
    }

    public function test_confermare_due_volte_non_raddoppia(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $proposta = $this->matching->propose($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
        ], $this->admin);

        $this->matching->confirm($proposta, $this->admin);
        $this->matching->confirm($proposta->fresh(), $this->admin);

        $this->assertSame(1000.0, $riga->fresh()->allocatedAmount());
    }

    // ------------------------------------------------------------------
    // La quadratura
    // ------------------------------------------------------------------

    public function test_non_si_imputa_piu_del_totale_della_riga(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->expectExceptionMessage('Non si possono imputare');

        $this->matching->allocate($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1500,
        ], $this->admin);
    }

    public function test_la_somma_delle_imputazioni_non_supera_la_riga(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->matching->allocate($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 700,
        ], $this->admin);

        $seconda = $this->matching->propose($riga->fresh(), [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 500,
        ], $this->admin);

        /*
         * La quadratura si verifica alla CONFERMA, non alla proposta: due
         * ipotesi sulla stessa riga sono normali, ed è confermandole che si
         * decide.
         */
        $this->expectExceptionMessage('non può superare la riga');

        $this->matching->confirm($seconda, $this->admin);
    }

    public function test_una_riga_si_ripartisce_su_piu_voci(): void
    {
        $altraVoce = InvestmentPlanItem::query()->create([
            'investment_plan_version_id' => $this->versione->id,
            'grant_expense_category_id' => $this->capitolo->id,
            'description' => 'Impianto elettrico',
            'planned_amount' => 5000,
            'sort_order' => 2,
        ]);

        $riga = $this->riga($this->fattura(null, 10000), 'Impianto completo', 10000);

        $fatte = $this->matching->split($riga, [
            ['investment_plan_item_id' => $this->voce()->id, 'amount' => 6000],
            ['investment_plan_item_id' => $altraVoce->id, 'amount' => 4000],
        ], $this->admin);

        $this->assertCount(2, $fatte);
        $this->assertSame(10000.0, $riga->fresh()->allocatedAmount());
        $this->assertTrue($riga->fresh()->isFullyAllocated());
    }

    public function test_la_ripartizione_che_sfonda_viene_rifiutata(): void
    {
        $riga = $this->riga($this->fattura(null, 10000), 'Impianto', 10000);

        $this->expectExceptionMessage('La ripartizione somma');

        $this->matching->split($riga, [
            ['investment_plan_item_id' => $this->voce()->id, 'amount' => 6000],
            ['investment_plan_item_id' => $this->voce()->id, 'amount' => 5000],
        ], $this->admin);
    }

    public function test_ripartire_di_nuovo_sostituisce_e_non_somma(): void
    {
        $riga = $this->riga($this->fattura(null, 10000), 'Impianto', 10000);

        $this->matching->split($riga, [
            ['investment_plan_item_id' => $this->voce()->id, 'amount' => 10000],
        ], $this->admin);

        $this->matching->split($riga->fresh(), [
            ['investment_plan_item_id' => $this->voce()->id, 'amount' => 8000],
        ], $this->admin);

        /*
         * Una ripartizione che si sommasse a quelle già presenti sfonderebbe
         * il totale al secondo salvataggio, e l'operatore vedrebbe un errore
         * su una ripartizione scritta giusta.
         */
        $this->assertSame(8000.0, $riga->fresh()->allocatedAmount());
        $this->assertSame(2000.0, $riga->fresh()->unallocatedAmount());
    }

    public function test_la_fattura_con_righe_di_quattro_sottocategorie_quadra(): void
    {
        $fattura = $this->fattura(null, 10000);

        $righe = [
            $this->riga($fattura, 'Computer', 4000),
            $this->riga($fattura, 'Fotocamere', 2000),
            $this->riga($fattura, 'Plotter', 1500),
            $this->riga($fattura, 'Scaffali', 2500),
        ];

        foreach ($righe as $riga) {
            $this->matching->allocate($riga, [
                'investment_plan_item_id' => $this->voce()->id,
                'amount' => (float) $riga->total,
            ], $this->admin);
        }

        $esito = $this->matching->reconcile($fattura->fresh());

        $this->assertTrue($esito['balanced']);
        $this->assertSame(10000.0, $esito['allocated']);
        $this->assertSame(0.0, $esito['unallocated']);
        $this->assertNull($esito['header_mismatch']);
    }

    public function test_le_righe_non_imputate_restano_visibili(): void
    {
        $fattura = $this->fattura(null, 10000);

        $prima = $this->riga($fattura, 'Computer', 6000);
        $this->riga($fattura, 'Plotter', 4000);

        $this->matching->allocate($prima, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 6000,
        ], $this->admin);

        $esito = $this->matching->reconcile($fattura->fresh());

        /*
         * Azzerarlo d'ufficio, o ripartirlo in proporzione, produrrebbe un
         * totale che quadra su numeri che nessuno ha scelto - e l'ente
         * leggerebbe quei numeri come una dichiarazione dell'impresa.
         */
        $this->assertFalse($esito['balanced']);
        $this->assertSame(4000.0, $esito['unallocated']);
        $this->assertStringContainsString('4.000,00 € non imputati', $esito['message']);
    }

    public function test_una_fattura_senza_righe_non_e_quadrata(): void
    {
        $esito = $this->matching->reconcile($this->fattura(null, 5000));

        /*
         * Non si può dire che tutto sia imputato quando non c'è niente da
         * imputare: l'imponibile di testata esiste e non è stato assegnato.
         */
        $this->assertFalse($esito['has_lines']);
        $this->assertFalse($esito['balanced']);
        $this->assertSame(5000.0, $esito['unallocated']);
    }

    public function test_lo_scarto_fra_righe_e_testata_si_dichiara(): void
    {
        $fattura = $this->fattura(null, 10000);

        // Le righe sommano 9.500: manca una riga, o c'è uno sconto a piè di
        // fattura.
        $this->riga($fattura, 'Computer', 6000);
        $this->riga($fattura, 'Plotter', 3500);

        $esito = $this->matching->reconcile($fattura->fresh());

        /*
         * Scegliere in silenzio uno dei due numeri significherebbe
         * rendicontare un importo che non sta sul documento.
         */
        $this->assertSame(-500.0, $esito['header_mismatch']);
    }

    // ------------------------------------------------------------------
    // La vista affiancata
    // ------------------------------------------------------------------

    public function test_il_confronto_dichiara_corrispondenza_e_scostamenti(): void
    {
        $acquisto = $this->acquisto(10000);

        $fattura = $this->fattura($acquisto, 10000);

        ExpensePayment::query()->create([
            'expense_id' => $fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 12200,
            'method' => 'bonifico',
            'bank_reference' => 'CRO1',
            // Con il CRO e verificato: solo cosi' un pagamento conta come pagato.
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);

        $esito = $this->matching->comparison($acquisto->fresh());

        $perChiave = collect($esito['comparisons'])->keyBy('key');

        $this->assertSame('corrispondente', $perChiave['progetto_contratto']['status']);
        $this->assertSame('corrispondente', $perChiave['contratto_fatture']['status']);
        $this->assertSame('corrispondente', $perChiave['fatture_pagamenti']['status']);
        $this->assertSame([], $esito['relevant_issues']);
    }

    public function test_uno_scostamento_rilevante_viene_segnalato(): void
    {
        $acquisto = $this->acquisto(12000);

        $esito = $this->matching->comparison($acquisto);

        $confronto = collect($esito['comparisons'])->firstWhere('key', 'progetto_contratto');

        // Nel piano 10.000, il contratto 12.000, e nessuna tolleranza
        // impostata: ogni scostamento è rilevante.
        $this->assertSame('scostamento_rilevante', $confronto['status']);
        $this->assertSame(2000.0, $confronto['delta']);
        $this->assertNotEmpty($esito['relevant_issues']);
    }

    public function test_entro_tolleranza_non_e_corrispondente(): void
    {
        ToleranceRule::query()->create([
            'comparison' => ToleranceRule::COMPARISON_AMOUNT,
            'amount_threshold' => 100,
            'severity' => 'warning',
            'is_active' => true,
        ]);

        $acquisto = $this->acquisto(10050);

        $confronto = collect($this->matching->comparison($acquisto)['comparisons'])
            ->firstWhere('key', 'progetto_contratto');

        /*
         * «Entro tolleranza» è una differenza che si è deciso di accettare,
         * non un'uguaglianza: resta leggibile, con il suo numero.
         */
        $this->assertSame('entro_tolleranza', $confronto['status']);
        $this->assertSame(50.0, $confronto['delta']);
        $this->assertStringContainsString('50,00', $confronto['message']);
    }

    public function test_senza_voce_di_piano_il_confronto_si_dichiara_impossibile(): void
    {
        $acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Acquisto senza voce',
            'contract_amount' => 5000,
        ], $this->admin);

        $esito = $this->matching->comparison($acquisto);

        /*
         * Il riferimento del controllo È la voce prevista: senza, dire «tutto
         * corrisponde» significherebbe confrontare un documento con se stesso.
         */
        $this->assertTrue($esito['plan_item_missing']);
        $this->assertNull($esito['plan_item']);

        /*
         * «Non confrontabile», non «mancante»: il documento c'e' (il
         * contratto), ma il termine di confronto no. Chiamarlo «mancante»
         * manderebbe a cercare un documento che non serve.
         */
        $confronto = collect($esito['comparisons'])->firstWhere('key', 'progetto_contratto');
        $this->assertSame('non_confrontabile', $confronto['status']);

        /*
         * Il confronto contratto -> fatture resta «mancante», e giustamente:
         * li' il termine di confronto c'e' (il contratto da 5.000) e le
         * fatture no. E' una cosa da fare, al contrario del confronto con un
         * piano che non esiste.
         */
        $fatture = collect($esito['comparisons'])->firstWhere('key', 'contratto_fatture');
        $this->assertSame('mancante', $fatture['status']);
    }

    public function test_il_fornitore_diverso_e_informativo_e_non_un_errore(): void
    {
        $previsto = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->pratica->client_id,
            'name' => 'Fornitore Previsto',
        ]);

        $effettivo = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->pratica->client_id,
            'name' => 'Fornitore Diverso',
        ]);

        $this->voce()->update(['supplier_id' => $previsto->id]);

        $acquisto = $this->acquisto(10000);
        $acquisto->update(['supplier_id' => $effettivo->id]);

        $confronto = collect($this->matching->comparison($acquisto->fresh())['comparisons'])
            ->firstWhere('key', 'fornitore');

        /*
         * Cambiare fornitore a parità di bene è normale: trattarlo come
         * scostamento rilevante riempirebbe la pagina di allarmi su fatti
         * regolari, e dopo il terzo nessuno guarderebbe più nemmeno quelli
         * veri.
         */
        $this->assertSame('informativo', $confronto['status']);
        $this->assertStringContainsString('Non è un errore in sé', $confronto['message']);
    }

    public function test_il_confronto_fra_descrizioni_resta_a_una_persona(): void
    {
        $confronto = collect($this->matching->comparison($this->acquisto())['comparisons'])
            ->firstWhere('key', 'bene');

        /*
         * «Scaffalatura metallica 5 ripiani» e «scaffali magazzino» sono lo
         * stesso bene; «server» e «servizio» si somigliano e non lo sono.
         * Qualunque soglia di somiglianza produrrebbe sia falsi allarmi sia
         * silenzi.
         */
        $this->assertSame('da_verificare', $confronto['status']);
        $this->assertStringContainsString('lo fa una persona', $confronto['message']);
    }

    // ------------------------------------------------------------------
    // La coda da abbinare
    // ------------------------------------------------------------------

    public function test_una_riga_senza_proposte_finisce_in_coda_con_il_motivo(): void
    {
        $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $coda = $this->matching->pendingQueue($this->pratica->id);

        $this->assertCount(1, $coda);
        $this->assertStringContainsString('va classificata', $coda[0]['reason']);
    }

    public function test_due_proposte_in_disaccordo_finiscono_in_coda(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer portatile', 1000);

        $computer = $this->sottocategoria('Computer');
        $altro = $this->sottocategoria('Periferiche');

        $this->matching->propose($riga, [
            'expense_taxonomy_subcategory_id' => $computer->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_AI,
            'confidence' => 90,
        ], $this->admin);

        $this->matching->propose($riga, [
            'expense_taxonomy_subcategory_id' => $altro->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_CLIENT,
        ], $this->admin);

        $coda = $this->matching->pendingQueue($this->pratica->id);

        /*
         * È il caso che il brief chiede di non perdere: scegliere una delle
         * due in automatico significherebbe decidere nel punto in cui si sa
         * di non sapere.
         */
        $this->assertStringContainsString('in disaccordo', $coda[0]['reason']);
        $this->assertCount(2, $coda[0]['proposals']);
    }

    public function test_la_confidenza_bassa_manda_in_coda(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Articolo generico', 1000);

        $this->matching->propose($riga, [
            'expense_taxonomy_subcategory_id' => $this->sottocategoria('Computer')->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_AI,
            'confidence' => 30,
        ], $this->admin);

        $coda = $this->matching->pendingQueue($this->pratica->id);

        $this->assertStringContainsString('confidenza bassa', $coda[0]['reason']);
        $this->assertTrue($coda[0]['proposals'][0]['low_confidence']);
    }

    public function test_una_proposta_senza_confidenza_conta_come_bassa(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Articolo', 1000);

        $proposta = $this->matching->propose($riga, [
            'expense_taxonomy_subcategory_id' => $this->sottocategoria('Computer')->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_CLIENT,
        ], $this->admin);

        // Nessuna confidenza dichiarata non è «confidenza alta».
        $this->assertTrue($proposta->isLowConfidence());
    }

    public function test_una_riga_confermata_esce_dalla_coda(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->matching->allocate($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
        ], $this->admin);

        $this->assertSame([], $this->matching->pendingQueue($this->pratica->id));
    }

    // ------------------------------------------------------------------
    // Le statistiche
    // ------------------------------------------------------------------

    public function test_la_percentuale_non_si_pubblica_su_pochi_casi(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->matching->allocate($riga, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
        ], $this->admin);

        $statistiche = $this->matching->statistics($this->pratica->id);

        /*
         * «Il 100% delle proposte accettate» su una proposta è vero e non
         * significa niente: pubblicarlo farebbe decidere di tenere una
         * funzione su un caso.
         */
        $this->assertNull($statistiche['acceptance_rate']);
        $this->assertStringContainsString('Troppe poche proposte', $statistiche['rate_note']);
    }

    public function test_le_statistiche_distinguono_l_origine_delle_proposte(): void
    {
        $fattura = $this->fattura(null, 3000);

        $daAi = $this->riga($fattura, 'Computer', 1000);
        $daCliente = $this->riga($fattura, 'Plotter', 1000);

        $this->matching->propose($daAi, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_AI,
            'confidence' => 90,
        ], $this->admin);

        $this->matching->propose($daCliente, [
            'investment_plan_item_id' => $this->voce()->id,
            'amount' => 1000,
            'source' => ExpenseLineAllocation::SOURCE_CLIENT,
        ], $this->admin);

        $statistiche = $this->matching->statistics($this->pratica->id);

        // Serve a decidere dopo la prova se tenere la funzione: senza numeri
        // la decisione si prenderebbe sull'impressione dell'ultimo caso.
        $this->assertSame(1, $statistiche['by_source']['ai']['proposed']);
        $this->assertSame(1, $statistiche['by_source']['client']['proposed']);
        $this->assertSame(0, $statistiche['by_source']['ai']['confirmed']);
    }

    // ------------------------------------------------------------------
    // Classificazione
    // ------------------------------------------------------------------

    public function test_la_classificazione_e_separata_dall_imputazione(): void
    {
        $riga = $this->riga($this->fattura(null, 1000), 'Computer', 1000);

        $this->matching->classify(
            $riga,
            $this->sottocategoria('Computer'),
            ExpenseLineAllocation::SOURCE_KEYWORDS,
            80
        );

        /*
         * Sapere CHE COSA è un bene e sapere SU QUALE VOCE va sono due
         * informazioni diverse: tenerle insieme obbligherebbe a inventare una
         * voce di piano per poter classificare.
         */
        $this->assertSame('Computer', $riga->fresh()->subcategory?->name);
        $this->assertSame(0.0, $riga->fresh()->allocatedAmount());
    }

    public function test_l_interruttore_della_classificazione_del_cliente_e_spento(): void
    {
        /*
         * È un'ipotesi da provare sul campo, non un requisito: accenderla per
         * impostazione predefinita significherebbe mandare in produzione una
         * funzione che la riunione ha deciso di sperimentare.
         */
        $this->assertFalse(
            (bool) config('fianca.classification.client_classification_enabled')
        );
    }
}
