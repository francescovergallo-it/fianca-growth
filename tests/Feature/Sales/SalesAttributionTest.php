<?php

namespace Tests\Feature\Sales;

use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\Mandate;
use App\Models\SalesTarget;
use App\Models\User;
use App\Services\Mandates\MandateService;
use App\Services\Sales\AttributionService;
use App\Services\Sales\SalesPerformanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Chi ha venduto, a chi conta, e gli obiettivi dell'anno.
 *
 * Le proprietà difese qui:
 *
 * - **due dati distinti.** Chi porta il cliente può non essere chi porta il
 *   fatturato a obiettivo; con un campo solo una delle due domande resta senza
 *   risposta;
 * - **l'attribuzione si scrive quando la voce nasce.** Risolverla in lettura
 *   farebbe cambiare il fatturato di un anno chiuso il giorno in cui un
 *   cliente passa a un altro collega;
 * - **non si attribuisce da sé**, come per gli incassi: decide chi vede
 *   l'intero portafoglio;
 * - **il fatturato senza padrone si dichiara.** Taciuto, è la differenza fra
 *   la somma delle performance e il conto economico;
 * - **senza tappe non si inventa «dove dovrei essere oggi»**: una
 *   proporzione sul tempo passato è un numero preciso che non significa niente
 *   su un anno stagionale.
 */
class SalesAttributionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisore;

    private User $serena;

    private User $operatore;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Francesco']);
        $this->supervisore = User::factory()->supervisor()->create(['name' => 'Supervisore']);
        $this->serena = User::factory()->editor()->create(['name' => 'Serena']);
        $this->operatore = User::factory()->editor()->create(['name' => 'Operatore']);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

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

    private function mandatoFirmato(): Mandate
    {
        $mandate = app(MandateService::class)->create(
            $this->client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        app(MandateService::class)->sign($mandate, [
            'signed_at' => Carbon::today(),
        ], $this->admin);

        return $mandate->refresh();
    }

    // ------------------------------------------------------------------
    // L'eredità: cliente → mandato → voce
    // ------------------------------------------------------------------

    public function test_l_attribuzione_del_cliente_arriva_sulla_voce(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);

        $this->mandatoFirmato();

        $voce = BillableItem::query()->firstOrFail();

        $this->assertSame($this->serena->id, $voce->sold_by);

        /*
         * La produttività segue chi ha venduto, quando nessuno la indica.
         * Lasciarla vuota avrebbe prodotto fatturato che esiste e non conta a
         * nessuno.
         */
        $this->assertSame($this->serena->id, $voce->credited_to);
    }

    public function test_il_mandato_batte_il_cliente(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);

        $mandate = app(MandateService::class)->create(
            $this->client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        $mandate->update(['sold_by' => $this->operatore->id]);

        app(MandateService::class)->sign($mandate, ['signed_at' => Carbon::today()], $this->admin);

        $this->assertSame(
            $this->operatore->id,
            BillableItem::query()->firstOrFail()->sold_by
        );
    }

    public function test_i_due_campi_restano_distinti(): void
    {
        // Serena vende, il fatturato conta a Francesco perché fattura lui.
        $this->client->update([
            'sold_by' => $this->serena->id,
            'credited_to' => $this->admin->id,
        ]);

        $this->mandatoFirmato();

        $voce = BillableItem::query()->firstOrFail();

        $this->assertSame($this->serena->id, $voce->sold_by);
        $this->assertSame($this->admin->id, $voce->credited_to);
    }

    public function test_cambiare_il_cliente_non_muove_le_voci_gia_emesse(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);

        $this->mandatoFirmato();

        $this->client->update(['sold_by' => $this->operatore->id, 'credited_to' => null]);

        /*
         * Il numero di un anno chiuso non si muove perché un cliente è passato
         * a un altro collega. È il motivo per cui l'eredità avviene alla
         * creazione e non in lettura.
         */
        $this->assertSame(
            $this->serena->id,
            BillableItem::query()->firstOrFail()->refresh()->credited_to
        );
    }

    // ------------------------------------------------------------------
    // Chi decide
    // ------------------------------------------------------------------

    public function test_un_operatore_non_si_attribuisce_il_fatturato(): void
    {
        $this->mandatoFirmato();

        $voce = BillableItem::query()->firstOrFail();

        $this->expectException(RuntimeException::class);

        app(AttributionService::class)->reassign($voce, $this->operatore, null, $this->operatore);
    }

    public function test_il_supervisore_corregge_un_attribuzione(): void
    {
        $this->mandatoFirmato();

        $voce = BillableItem::query()->firstOrFail();

        app(AttributionService::class)->reassign($voce, $this->serena, null, $this->supervisore);

        $voce->refresh();

        $this->assertSame($this->serena->id, $voce->sold_by);
        $this->assertSame($this->serena->id, $voce->credited_to);
    }

    public function test_non_si_attribuisce_a_un_utente_cliente(): void
    {
        $utenteCliente = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->client->id,
        ]);

        $this->mandatoFirmato();

        $this->expectException(RuntimeException::class);

        app(AttributionService::class)->reassign(
            BillableItem::query()->firstOrFail(),
            $utenteCliente,
            null,
            $this->admin
        );
    }

    public function test_l_elenco_degli_attribuibili_esclude_clienti_e_visualizzatori(): void
    {
        User::factory()->viewer()->create(['name' => 'Visualizzatore']);
        User::factory()->create(['role' => 'client', 'client_id' => $this->client->id, 'name' => 'Cliente']);

        $nomi = array_column(app(AttributionService::class)->attributable(), 'label');

        $this->assertContains('Serena', $nomi);
        $this->assertNotContains('Cliente', $nomi);

        // Un visualizzatore non vende e non ha obiettivi: offrirlo
        // produrrebbe attribuzioni che non si possono interpretare.
        $this->assertNotContains('Visualizzatore', $nomi);
    }

    // ------------------------------------------------------------------
    // Il quadro e gli obiettivi
    // ------------------------------------------------------------------

    public function test_maturato_e_incassato_sono_due_numeri_diversi(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);
        $this->mandatoFirmato();

        $voce = BillableItem::query()->firstOrFail();

        BillablePayment::query()->create([
            'tenant_id' => 'default',
            'billable_item_id' => $voce->id,
            'client_id' => $this->client->id,
            'amount' => 400,
            'received_at' => Carbon::today(),
            'confirmed_by' => $this->supervisore->id,
            'confirmed_at' => Carbon::now(),
        ]);

        $quadro = app(SalesPerformanceService::class)->overview((int) Carbon::today()->year);

        $riga = collect($quadro['people'])->firstWhere('name', 'Serena');

        $this->assertEqualsWithDelta(1000.0, $riga['accrued'], 0.01);
        $this->assertEqualsWithDelta(400.0, $riga['collected'], 0.01);
    }

    public function test_il_fatturato_senza_padrone_si_dichiara(): void
    {
        // Nessuna attribuzione sul cliente: la voce nasce orfana.
        $this->mandatoFirmato();

        $quadro = app(SalesPerformanceService::class)->overview((int) Carbon::today()->year);

        $this->assertEqualsWithDelta(1000.0, $quadro['unattributed']['accrued'], 0.01);

        // E non compare attribuito a qualcuno.
        $this->assertSame([], $quadro['people']);
    }

    public function test_l_obiettivo_si_confronta_con_la_misura_dichiarata(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);
        $this->mandatoFirmato();

        app(SalesPerformanceService::class)->setTarget([
            'year' => (int) Carbon::today()->year,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 4000,
        ], $this->admin, $this->serena);

        $quadro = app(SalesPerformanceService::class)->overview((int) Carbon::today()->year);
        $riga = collect($quadro['people'])->firstWhere('name', 'Serena');

        $this->assertSame(SalesTarget::MEASURE_ACCRUED, $riga['target']['measure']);
        $this->assertSame(25.0, $riga['target']['percent']);
    }

    public function test_senza_tappe_non_si_inventa_dove_dovrei_essere(): void
    {
        app(SalesPerformanceService::class)->setTarget([
            'year' => (int) Carbon::today()->year,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 100000,
        ], $this->admin, $this->serena);

        $quadro = app(SalesPerformanceService::class)->overview((int) Carbon::today()->year);
        $riga = collect($quadro['people'])->firstWhere('name', 'Serena');

        /*
         * «Siamo a maggio quindi dovresti essere al 42%» è un numero preciso
         * che non significa niente su un anno in cui i bandi aprono a
         * settembre — e detto così verrebbe creduto.
         */
        $this->assertNull($riga['target']['expected_by_now']);
        $this->assertNull($riga['target']['on_track']);
    }

    public function test_con_le_tappe_si_sa_se_si_e_in_ritardo(): void
    {
        $anno = 2026;

        app(SalesPerformanceService::class)->setTarget([
            'year' => $anno,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 100000,
            'q1_amount' => 10000,
            'q2_amount' => 20000,
            'q3_amount' => 30000,
            'q4_amount' => 40000,
        ], $this->admin, $this->serena);

        // Al 15 agosto sono conclusi due trimestri: l'atteso è 10.000 + 20.000.
        $quadro = app(SalesPerformanceService::class)
            ->overview($anno, Carbon::create($anno, 8, 15));

        $riga = collect($quadro['people'])->firstWhere('name', 'Serena');

        $this->assertEqualsWithDelta(30000.0, (float) $riga['target']['expected_by_now'], 0.01);
        $this->assertFalse($riga['target']['on_track']);
        $this->assertEqualsWithDelta(30000.0, (float) $riga['target']['behind_by'], 0.01);
    }

    public function test_le_tappe_che_non_sommano_al_totale_si_dichiarano(): void
    {
        app(SalesPerformanceService::class)->setTarget([
            'year' => 2026,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 100000,
            'q1_amount' => 10000,
            'q2_amount' => 10000,
            'q3_amount' => 10000,
            'q4_amount' => 10000,
        ], $this->admin, $this->serena);

        $quadro = app(SalesPerformanceService::class)->overview(2026, Carbon::create(2026, 8, 15));
        $riga = collect($quadro['people'])->firstWhere('name', 'Serena');

        /*
         * Non è un errore — un anno stagionale ha trimestri diversissimi — ma
         * chi legge «obiettivo 100.000» e tappe che arrivano a 40.000 deve
         * saperlo, altrimenti crede che una delle due cifre sia sbagliata.
         */
        $this->assertEqualsWithDelta(60000.0, (float) $riga['target']['milestones_mismatch'], 0.01);
    }

    public function test_un_operatore_non_si_fissa_gli_obiettivi(): void
    {
        $this->expectException(RuntimeException::class);

        app(SalesPerformanceService::class)->setTarget([
            'year' => 2026,
            'amount' => 50000,
        ], $this->serena, $this->serena);
    }

    public function test_due_obiettivi_sullo_stesso_anno_non_convivono(): void
    {
        $dati = [
            'year' => 2026,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 50000,
        ];

        app(SalesPerformanceService::class)->setTarget($dati, $this->admin, $this->serena);
        app(SalesPerformanceService::class)->setTarget(
            array_merge($dati, ['amount' => 80000]),
            $this->admin,
            $this->serena
        );

        /*
         * Due obiettivi sullo stesso anno mostrerebbero due percentuali di
         * avanzamento diverse senza che si capisca quale vale.
         */
        $this->assertSame(1, SalesTarget::query()->where('user_id', $this->serena->id)->count());
        $this->assertEqualsWithDelta(
            80000.0,
            (float) SalesTarget::query()->where('user_id', $this->serena->id)->value('amount'),
            0.01
        );
    }

    public function test_un_obiettivo_a_zero_viene_rifiutato(): void
    {
        $this->expectException(RuntimeException::class);

        app(SalesPerformanceService::class)->setTarget([
            'year' => 2026,
            'amount' => 0,
        ], $this->admin, $this->serena);
    }

    public function test_l_obiettivo_dello_studio_esiste_a_parte(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);
        $this->mandatoFirmato();

        app(SalesPerformanceService::class)->setTarget([
            'year' => (int) Carbon::today()->year,
            'measure' => SalesTarget::MEASURE_ACCRUED,
            'amount' => 500000,
        ], $this->admin, null);

        $quadro = app(SalesPerformanceService::class)->overview((int) Carbon::today()->year);

        // Non è la somma degli obiettivi delle persone: è un numero suo.
        $this->assertSame(500000.0, $quadro['totals']['target']['amount']);
        $this->assertEqualsWithDelta(1000.0, $quadro['totals']['accrued'], 0.01);
    }
}
