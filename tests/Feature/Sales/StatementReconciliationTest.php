<?php

namespace Tests\Feature\Sales;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\Mandate;
use App\Models\User;
use App\Services\Mandates\MandateService;
use App\Services\Sales\ReconciliationMatcher;
use App\Services\Sales\StatementReconciliationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * La riconciliazione dell'estratto conto.
 *
 * È il punto in cui un errore costa più caro di tutti: un incasso attribuito
 * alla fattura di un altro cliente si scopre quando quel cliente riceve un
 * sollecito in meno, cioè mai.
 *
 * Le proprietà difese qui:
 *
 * - **l'abbinamento è in PHP, non nel modello.** Riproducibile, e si prova
 *   senza chiamare nessuno;
 * - **senza l'importo non si abbina**, nemmeno con il nome giusto;
 * - **con l'IVA**: in banca arriva il lordo, le voci sono il netto;
 * - **acconti e saldi**: si confronta anche il lordo del residuo;
 * - **pari merito non è una scelta**: se due voci combaciano allo stesso modo
 *   il punteggio scende e si dicono entrambe;
 * - **il suggerimento propone, non decide**: finché il supervisore non
 *   conferma non esiste nessun incasso;
 * - **l'incasso passa dal percorso che esiste già**, non da una seconda
 *   strada con controlli diversi;
 * - **niente doppio incasso**: né lo stesso file due volte, né la stessa riga.
 */
class StatementReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisore;

    private User $operatore;

    private Client $alfa;

    private Client $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'fianca.invoicing.vat_rate' => 22,
            'fianca.invoicing.match_tolerance' => 0.02,
            'fianca.invoicing.match_window_days' => 180,
        ]);

        $this->admin = User::factory()->admin()->create();
        $this->supervisore = User::factory()->supervisor()->create();
        $this->operatore = User::factory()->editor()->create();

        $this->alfa = $this->azienda('ALFA COSTRUZIONI S.R.L.');
        $this->beta = $this->azienda('Beta Impianti S.p.A.');

        $listino = FeeSchedule::query()->create([
            'tenant_id' => 'default',
            'name' => 'Listino',
            'setup_fee' => 1000,
            'success_fee_minimum' => 2000,
            'bracket_mode' => FeeSchedule::MODE_ON_TOTAL,
            'is_active' => true,
        ]);

        $listino->brackets()->create(['from_amount' => 0, 'to_amount' => null, 'percent' => 5]);
    }

    private function azienda(string $nome): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
        ]);
    }

    /**
     * Una voce da incassare da 1.000 € netti (1.220 lordi).
     */
    private function voce(Client $client): BillableItem
    {
        $mandate = app(MandateService::class)->create(
            $client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        app(MandateService::class)->sign($mandate, [
            'signed_at' => Carbon::today()->subDays(10),
        ], $this->admin);

        return BillableItem::query()
            ->where('mandate_id', $mandate->id)
            ->where('kind', BillableItem::KIND_SETUP)
            ->firstOrFail();
    }

    private function estratto(): BankStatement
    {
        return BankStatement::query()->create([
            'tenant_id' => 'default',
            'disk' => 'local',
            'path' => 'statements/prova.pdf',
            'original_filename' => 'estratto.pdf',
            'file_hash' => hash('sha256', uniqid('', true)),
            'period_from' => Carbon::today()->subDays(7),
            'period_to' => Carbon::today(),
            'uploaded_by' => $this->admin->id,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $righe
     */
    private function leggi(array $righe): BankStatement
    {
        $estratto = $this->estratto();

        app(StatementReconciliationService::class)->storeLines($estratto, $righe);

        return $estratto->refresh();
    }

    // ------------------------------------------------------------------
    // L'importo, con IVA
    // ------------------------------------------------------------------

    public function test_il_lordo_si_ricostruisce_con_l_aliquota(): void
    {
        $this->assertEqualsWithDelta(
            1220.0,
            app(ReconciliationMatcher::class)->gross(1000.0),
            0.01
        );
    }

    public function test_un_bonifico_del_lordo_viene_abbinato(): void
    {
        $voce = $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->subDays(2)->toDateString(),
            'description' => 'BONIFICO DA ALFA COSTRUZIONI SRL PER FATTURA 12/2026',
            'amount' => 1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        $this->assertSame(BankStatementLine::STATUS_SUGGESTED, $riga->status);
        $this->assertSame($voce->id, $riga->suggested_item_id);

        // Nome dentro la descrizione e importo esatto: molto probabile.
        $this->assertGreaterThanOrEqual(85.0, (float) $riga->suggestion_confidence);
        $this->assertSame('Molto probabile', $riga->confidenceLabel());
    }

    public function test_senza_l_importo_non_si_abbina_nemmeno_col_nome_giusto(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO DA ALFA COSTRUZIONI SRL',
            'amount' => 999.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        /*
         * Un bonifico dello stesso cliente per un importo diverso è un'altra
         * cosa — un acconto non previsto, un rimborso, una fattura che non è
         * nostra — e attribuirlo alla voce aperta falserebbe l'incassato.
         */
        $this->assertSame(BankStatementLine::STATUS_UNMATCHED, $riga->status);
        $this->assertNull($riga->suggested_item_id);
        $this->assertStringContainsString('Nessuna voce', (string) $riga->suggestion_reason);
    }

    public function test_il_saldo_combacia_col_residuo_e_non_col_totale(): void
    {
        $voce = $this->voce($this->alfa);

        // Acconto di 500 netti già incassato: restano 500 netti, 610 lordi.
        BillablePayment::query()->create([
            'tenant_id' => 'default',
            'billable_item_id' => $voce->id,
            'client_id' => $this->alfa->id,
            'amount' => 500,
            'received_at' => Carbon::today()->subDays(20),
            'confirmed_by' => $this->supervisore->id,
            'confirmed_at' => Carbon::now(),
        ]);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI SALDO',
            'amount' => 610.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        $this->assertSame($voce->id, $riga->suggested_item_id);
        $this->assertStringContainsString('residuo', (string) $riga->suggestion_reason);
    }

    // ------------------------------------------------------------------
    // Il nome
    // ------------------------------------------------------------------

    public function test_le_forme_societarie_non_contano(): void
    {
        $matcher = app(ReconciliationMatcher::class);

        // La banca scrive SRL, l'anagrafica S.R.L.: è la stessa azienda.
        $this->assertSame(
            1.0,
            $matcher->nameSimilarity('BONIFICO DA ALFA COSTRUZIONI SRL', 'ALFA COSTRUZIONI S.R.L.')
        );
    }

    public function test_un_nome_che_non_c_entra_abbassa_il_punteggio(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO DA TIZIO CAIO SEMPRONIO',
            'amount' => 1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        /*
         * L'importo da solo vale poco: due clienti con lo stesso compenso sono
         * la norma. Il suggerimento c'è ma dichiara di essere incerto.
         */
        $this->assertSame(BankStatementLine::STATUS_SUGGESTED, $riga->status);
        $this->assertLessThan(85.0, (float) $riga->suggestion_confidence);
        $this->assertStringContainsString('NON somiglia', (string) $riga->suggestion_reason);
    }

    public function test_due_voci_pari_merito_non_diventano_una_scelta(): void
    {
        // Due aziende diverse con lo stesso compenso: capita sempre.
        $this->voce($this->alfa);
        $this->voce($this->beta);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ESTERO IMPORTO 1220',
            'amount' => 1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        /*
         * Scegliere la prima darebbe un suggerimento sicuro su una base che
         * non lo è: il punteggio scende e si dice che c'è ambiguità.
         */
        $this->assertLessThanOrEqual(55.0, (float) $riga->suggestion_confidence);
        $this->assertStringContainsString('non è determinata dai dati', (string) $riga->suggestion_reason);
        $this->assertNotEmpty($riga->other_candidates);
    }

    // ------------------------------------------------------------------
    // Le uscite
    // ------------------------------------------------------------------

    public function test_le_uscite_si_leggono_e_non_si_abbinano(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'COMMISSIONI BONIFICO',
            'amount' => -1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        $this->assertSame(BankStatementLine::DIRECTION_OUT, $riga->direction);
        $this->assertNull($riga->suggested_item_id);

        // Si leggono comunque: una trascrizione che salta le uscite sembra
        // incompleta, e chi confronta col PDF non si fida più.
        $this->assertEqualsWithDelta(1220.0, $riga->amount, 0.01);
    }

    // ------------------------------------------------------------------
    // La conferma
    // ------------------------------------------------------------------

    public function test_il_suggerimento_da_solo_non_incassa_niente(): void
    {
        $voce = $this->voce($this->alfa);

        $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI',
            'amount' => 1220.00,
        ]]);

        // Nessun pagamento, e la voce è ancora da incassare.
        $this->assertSame(0, BillablePayment::query()->count());
        $this->assertSame(BillableItem::STATUS_PENDING, $voce->refresh()->status);
    }

    public function test_l_operatore_non_conferma_una_riconciliazione(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI',
            'amount' => 1220.00,
        ]]);

        $this->expectException(RuntimeException::class);

        app(StatementReconciliationService::class)
            ->confirm($estratto->lines()->firstOrFail(), $this->operatore);
    }

    public function test_confermando_si_registra_il_netto_e_la_voce_si_chiude(): void
    {
        $voce = $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->subDay()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI SRL',
            'amount' => 1220.00,
        ]]);

        $riga = app(StatementReconciliationService::class)
            ->confirm($estratto->lines()->firstOrFail(), $this->supervisore);

        $pagamento = BillablePayment::query()->firstOrFail();

        /*
         * Si registra il NETTO: registrando il lordo la voce risulterebbe
         * incassata per più del suo valore, e il controllo del residuo
         * rifiuterebbe parlando di un errore di digitazione che non c'è.
         */
        $this->assertEqualsWithDelta(1000.0, $pagamento->amount, 0.01);
        $this->assertSame(BillableItem::STATUS_PAID, $voce->refresh()->status);

        // La data è quella della banca, non quella di oggi.
        $this->assertSame(
            Carbon::today()->subDay()->toDateString(),
            $pagamento->received_at?->toDateString()
        );

        $this->assertSame(BankStatementLine::STATUS_CONFIRMED, $riga->status);
        $this->assertSame($pagamento->id, $riga->billable_payment_id);
    }

    public function test_la_stessa_riga_non_si_conferma_due_volte(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI',
            'amount' => 1220.00,
        ]]);

        $servizio = app(StatementReconciliationService::class);
        $riga = $estratto->lines()->firstOrFail();

        $servizio->confirm($riga, $this->supervisore);

        try {
            $servizio->confirm($riga->refresh(), $this->supervisore);

            $this->fail('La stessa riga è stata confermata due volte.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('due volte', $exception->getMessage());
        }

        $this->assertSame(1, BillablePayment::query()->count());
    }

    public function test_si_puo_confermare_su_una_voce_diversa_da_quella_suggerita(): void
    {
        $this->voce($this->alfa);
        $voceBeta = $this->voce($this->beta);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI SRL',
            'amount' => 1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        /*
         * Correggere un suggerimento sbagliato deve costare meno che inserire
         * l'incasso a mano da un'altra pagina: altrimenti si fa a mano e la
         * riga resta lì a sembrare da fare.
         */
        app(StatementReconciliationService::class)
            ->confirm($riga, $this->supervisore, $voceBeta);

        $this->assertSame(
            $voceBeta->id,
            BillablePayment::query()->firstOrFail()->billable_item_id
        );
    }

    public function test_una_riga_messa_da_parte_non_chiede_piu_niente(): void
    {
        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'ACCREDITO INTERESSI',
            'amount' => 3.21,
        ]]);

        $riga = app(StatementReconciliationService::class)
            ->ignore($estratto->lines()->firstOrFail(), $this->supervisore);

        $this->assertSame(BankStatementLine::STATUS_IGNORED, $riga->status);

        $quadro = app(StatementReconciliationService::class)->board($estratto->refresh());

        $this->assertSame(0, $quadro['summary']['to_decide']);
        $this->assertSame(1, $quadro['summary']['ignored']);
    }

    public function test_una_riga_gia_incassata_non_si_mette_da_parte(): void
    {
        $this->voce($this->alfa);

        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI',
            'amount' => 1220.00,
        ]]);

        $servizio = app(StatementReconciliationService::class);
        $riga = $estratto->lines()->firstOrFail();

        $servizio->confirm($riga, $this->supervisore);

        $this->expectException(RuntimeException::class);

        // Nasconderla lascerebbe l'incasso registrato e invisibile.
        $servizio->ignore($riga->refresh(), $this->supervisore);
    }

    // ------------------------------------------------------------------
    // Il doppio caricamento
    // ------------------------------------------------------------------

    public function test_lo_stesso_file_non_si_carica_due_volte(): void
    {
        $hash = hash('sha256', 'estratto-della-settimana');

        $dati = [
            'tenant_id' => 'default',
            'disk' => 'local',
            'path' => 'statements/a.pdf',
            'original_filename' => 'estratto.pdf',
            'file_hash' => $hash,
            'uploaded_by' => $this->admin->id,
        ];

        BankStatement::query()->create($dati);

        /*
         * Caricare di nuovo l'estratto della settimana scorsa produrrebbe una
         * seconda serie di righe identiche, e due suggerimenti per lo stesso
         * bonifico: confermati entrambi, l'incasso risulterebbe doppio.
         */
        $this->expectException(QueryException::class);

        BankStatement::query()->create(array_merge($dati, ['path' => 'statements/b.pdf']));
    }

    // ------------------------------------------------------------------
    // Il suggerimento invecchia
    // ------------------------------------------------------------------

    public function test_il_suggerimento_si_ricalcola_quando_il_quadro_cambia(): void
    {
        // Prima la riga, poi la voce: all'inizio non c'è niente da abbinare.
        $estratto = $this->leggi([[
            'date' => Carbon::today()->toDateString(),
            'description' => 'BONIFICO ALFA COSTRUZIONI SRL',
            'amount' => 1220.00,
        ]]);

        $riga = $estratto->lines()->firstOrFail();

        $this->assertSame(BankStatementLine::STATUS_UNMATCHED, $riga->status);

        $voce = $this->voce($this->alfa);

        $riga = app(StatementReconciliationService::class)->refreshSuggestion($riga);

        /*
         * Un suggerimento calcolato una volta sola invecchia: la riga
         * resterebbe «senza abbinamento» anche dopo che la fattura a cui
         * corrisponde è stata emessa.
         */
        $this->assertSame($voce->id, $riga->suggested_item_id);
    }

    public function test_il_quadro_dice_con_che_aliquota_ha_ragionato(): void
    {
        $estratto = $this->leggi([]);

        $quadro = app(StatementReconciliationService::class)->board($estratto);

        // È il numero che decide se i bonifici combaciano: scritto in chiaro,
        // si capisce dove guardare quando non ne combacia nessuno.
        $this->assertSame(22.0, $quadro['vat_rate']);
    }
}
