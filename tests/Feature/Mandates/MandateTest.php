<?php

namespace Tests\Feature\Mandates;

use App\Enums\GrantApplicationStatus;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Mandate;
use App\Models\User;
use App\Services\Grants\GrantApplicationStateMachine;
use App\Services\Mandates\BillingLedger;
use App\Services\Mandates\FeeCalculator;
use App\Services\Mandates\MandateExporter;
use App\Services\Mandates\MandateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Mandato professionale e condizioni economiche.
 *
 * I test che contano riguardano **soldi**:
 *
 * - le condizioni si **congelano** sul mandato, quindi ritoccare un listino
 *   non cambia quanto deve chi ha già firmato;
 * - i due modi di applicare gli scaglioni danno risultati diversi, e il
 *   sistema usa quello scritto nel contratto invece di sceglierne uno;
 * - «rendicontazione da decidere» **non è** «rendicontazione esclusa».
 */
class MandateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::query()->create([
            'name' => 'Bando di prova',
            'funding_entity' => 'Regione',
        ]);
    }

    private function makeSchedule(array $brackets, array $attributes = []): FeeSchedule
    {
        $schedule = FeeSchedule::query()->create(array_merge([
            'tenant_id' => 'default',
            'grant_program_id' => null,
            'name' => 'Listino standard',
            'setup_fee' => 1000,
            'success_fee_minimum' => 2000,
            'bracket_mode' => FeeSchedule::MODE_ON_TOTAL,
            'is_active' => true,
        ], $attributes));

        foreach ($brackets as $bracket) {
            $schedule->brackets()->create($bracket);
        }

        return $schedule->fresh();
    }

    // ------------------------------------------------------------------
    // Il calcolo
    // ------------------------------------------------------------------

    public function test_i_due_modi_di_applicare_gli_scaglioni_danno_numeri_diversi(): void
    {
        $brackets = [
            ['from' => 0, 'to' => 100000, 'percent' => 5],
            ['from' => 100000, 'to' => null, 'percent' => 3],
        ];

        $calcolatore = app(FeeCalculator::class);

        $suTotale = $calcolatore->successFee(300000, $brackets, 0, FeeSchedule::MODE_ON_TOTAL);
        $perScaglioni = $calcolatore->successFee(300000, $brackets, 0, FeeSchedule::MODE_MARGINAL);

        /*
         * 9.000 contro 11.000: duemila euro di differenza su un solo cliente.
         *
         * Nessuno dei due è «il modo giusto» in assoluto — dipende da come è
         * scritto il contratto. Per questo è un dato del listino e non una
         * scelta fatta nel codice.
         */
        $this->assertEqualsWithDelta(9000.0, $suTotale['amount'], 0.01);
        $this->assertEqualsWithDelta(11000.0, $perScaglioni['amount'], 0.01);

        // E il risultato dice sempre quale modo ha usato.
        $this->assertStringContainsString('intero importo', $suTotale['mode_label']);
        $this->assertStringContainsString('scaglioni', $perScaglioni['mode_label']);
    }

    public function test_il_minimo_vince_quando_la_percentuale_fa_meno(): void
    {
        $risultato = app(FeeCalculator::class)->successFee(
            30000,
            [['from' => 0, 'to' => null, 'percent' => 5]],
            2000
        );

        // 5% di 30.000 = 1.500, sotto il minimo di 2.000.
        $this->assertEqualsWithDelta(2000.0, $risultato['amount'], 0.01);
        $this->assertStringContainsString('minimo', $risultato['explanation']);
    }

    public function test_il_risultato_spiega_come_ci_si_e_arrivati(): void
    {
        $risultato = app(FeeCalculator::class)->successFee(
            200000,
            [['from' => 0, 'to' => null, 'percent' => 4]],
            0
        );

        /*
         * Una cifra secca viene contestata al telefono e ricalcolata a mano
         * ogni volta. Con la spiegazione la conversazione finisce.
         */
        $this->assertStringContainsString('200.000,00 €', $risultato['explanation']);
        $this->assertStringContainsString('4%', $risultato['explanation']);
    }

    public function test_un_importo_oltre_l_ultimo_scaglione_usa_l_ultimo(): void
    {
        $risultato = app(FeeCalculator::class)->successFee(
            500000,
            [
                ['from' => 0, 'to' => 100000, 'percent' => 5],
                ['from' => 100000, 'to' => 200000, 'percent' => 3],
            ],
            0
        );

        /*
         * Il listino si ferma a 200.000 e l'agevolazione è 500.000.
         *
         * L'alternativa - nessuna percentuale, compenso zero - sarebbe un
         * errore silenzioso proprio sui casi più grossi.
         */
        $this->assertEqualsWithDelta(15000.0, $risultato['amount'], 0.01);
    }

    public function test_senza_scaglioni_non_si_fattura_zero_in_silenzio(): void
    {
        $risultato = app(FeeCalculator::class)->successFee(100000, [], 0);

        $this->assertEqualsWithDelta(0.0, $risultato['amount'], 0.01);
        $this->assertStringContainsString('non calcolabile', $risultato['explanation']);
    }

    // ------------------------------------------------------------------
    // Le condizioni si congelano
    // ------------------------------------------------------------------

    public function test_le_condizioni_restano_quelle_del_giorno_della_firma(): void
    {
        $listino = $this->makeSchedule([
            ['from_amount' => 0, 'to_amount' => null, 'percent' => 5],
        ]);

        $mandate = app(MandateService::class)->create($this->client, [
            'scope' => Mandate::SCOPE_FRAMEWORK,
        ], $this->admin);

        $this->assertEqualsWithDelta(1000.0, $mandate->setup_fee, 0.01);

        // Il listino cambia dopo.
        $listino->update(['setup_fee' => 5000]);
        $listino->brackets()->delete();
        $listino->brackets()->create(['from_amount' => 0, 'to_amount' => null, 'percent' => 9]);

        $quadro = app(MandateService::class)->economics($mandate->refresh(), 100000);

        /*
         * Il cliente ha firmato quelle condizioni, non queste.
         *
         * Se il mandato leggesse il listino a ogni calcolo, ritoccarlo
         * cambierebbe retroattivamente quanto deve chi ha firmato un anno fa —
         * e la differenza si scoprirebbe in sede di contestazione.
         */
        $this->assertEqualsWithDelta(1000.0, $quadro['setup_fee'], 0.01);
        $this->assertEqualsWithDelta(5000.0, $quadro['success']['amount'], 0.01);
    }

    public function test_rendicontazione_da_decidere_non_e_rendicontazione_esclusa(): void
    {
        $this->makeSchedule([['from_amount' => 0, 'to_amount' => null, 'percent' => 5]]);

        $mandate = app(MandateService::class)->create($this->client, [
            'scope' => Mandate::SCOPE_FRAMEWORK,
        ], $this->admin);

        $quadro = app(MandateService::class)->economics($mandate);

        /*
         * `null` non è «no». Trattarlo come un no farebbe comparire un importo
         * a parte per un servizio che il cliente credeva compreso, e quella
         * discussione si fa a lavoro finito.
         */
        $this->assertNull($quadro['reporting']['included']);
        $this->assertStringContainsString('da decidere', $quadro['reporting']['explanation']);
    }

    // ------------------------------------------------------------------
    // Copertura
    // ------------------------------------------------------------------

    public function test_un_mandato_per_singola_misura_senza_bando_non_si_crea(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.mandates.store', $this->client), [
                'scope' => Mandate::SCOPE_SINGLE,
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, Mandate::query()->count());
    }

    public function test_il_mandato_quadro_copre_tutti_i_bandi(): void
    {
        $mandate = $this->signedMandate(['scope' => Mandate::SCOPE_FRAMEWORK]);

        $altroBando = GrantProgram::query()->create(['name' => 'Altro bando']);

        $pratica = $this->makeApplication($altroBando);

        $this->assertNotNull(app(MandateService::class)->coveringMandate($pratica));
    }

    public function test_il_mandato_singolo_non_copre_un_altro_bando(): void
    {
        $this->signedMandate([
            'scope' => Mandate::SCOPE_SINGLE,
            'grant_program_id' => $this->program->id,
        ]);

        $altroBando = GrantProgram::query()->create(['name' => 'Altro bando']);
        $pratica = $this->makeApplication($altroBando);

        $this->assertNull(app(MandateService::class)->coveringMandate($pratica));
    }

    public function test_un_mandato_scaduto_non_copre_piu_niente(): void
    {
        $this->signedMandate([
            'scope' => Mandate::SCOPE_FRAMEWORK,
            'valid_from' => Carbon::today()->subYears(2),
            'valid_until' => Carbon::today()->subDay(),
        ]);

        $pratica = $this->makeApplication($this->program);

        /*
         * Firmato ≠ valido.
         *
         * Un mandato scaduto resta firmato: usare `isSigned()` dove serve
         * questa risposta farebbe lavorare su un mandato finito.
         */
        $this->assertNull(app(MandateService::class)->coveringMandate($pratica));
    }

    public function test_una_pratica_non_si_collega_a_un_mandato_che_non_la_copre(): void
    {
        $altroBando = GrantProgram::query()->create(['name' => 'Altro bando']);

        $mandate = $this->signedMandate([
            'scope' => Mandate::SCOPE_SINGLE,
            'grant_program_id' => $altroBando->id,
        ]);

        $pratica = $this->makeApplication($this->program);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.attach-mandate', $pratica), [
                'mandate_id' => $mandate->id,
            ])
            ->assertSessionHas('error');

        $this->assertNull($pratica->refresh()->mandate_id);
    }

    // ------------------------------------------------------------------
    // Il blocco
    // ------------------------------------------------------------------

    public function test_senza_mandato_la_pratica_non_si_presenta(): void
    {
        config(['fianca.mandates.required_to_submit' => true]);

        $pratica = $this->makeApplication($this->program, [
            'requested_aid_amount' => 50000,
        ]);

        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($pratica, GrantApplicationStatus::Presentata);

        $this->assertNotEmpty(array_filter(
            $blockers,
            fn (string $b): bool => str_contains($b, 'mandato')
        ));
    }

    public function test_con_il_mandato_firmato_il_blocco_cade(): void
    {
        config(['fianca.mandates.required_to_submit' => true]);

        $this->signedMandate(['scope' => Mandate::SCOPE_FRAMEWORK]);

        $pratica = $this->makeApplication($this->program, [
            'requested_aid_amount' => 50000,
        ]);

        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($pratica, GrantApplicationStatus::Presentata);

        $this->assertEmpty(array_filter(
            $blockers,
            fn (string $b): bool => str_contains($b, 'mandato')
        ));
    }

    public function test_con_l_interruttore_spento_niente_blocco(): void
    {
        config(['fianca.mandates.required_to_submit' => false]);

        $pratica = $this->makeApplication($this->program, [
            'requested_aid_amount' => 50000,
        ]);

        /*
         * Spento per default: le pratiche già in corso non hanno un mandato
         * registrato, e accendere l'interruttore su un archivio esistente le
         * bloccherebbe tutte insieme.
         */
        $blockers = app(GrantApplicationStateMachine::class)
            ->blockers($pratica, GrantApplicationStatus::Presentata);

        $this->assertEmpty(array_filter(
            $blockers,
            fn (string $b): bool => str_contains($b, 'mandato')
        ));
    }

    // ------------------------------------------------------------------
    // Ciclo di vita e documento
    // ------------------------------------------------------------------

    public function test_le_condizioni_non_si_cambiano_dopo_l_invio(): void
    {
        $this->makeSchedule([['from_amount' => 0, 'to_amount' => null, 'percent' => 5]]);

        $service = app(MandateService::class);
        $mandate = $service->create($this->client, ['scope' => Mandate::SCOPE_FRAMEWORK], $this->admin);
        $service->markSent($mandate, $this->admin);

        $this->expectExceptionMessageMatches('/solo in bozza/');

        $service->updateConditions($mandate->refresh(), ['setup_fee' => 9999], $this->admin);
    }

    public function test_il_mandato_esce_in_pdf_sulla_carta_intestata(): void
    {
        config(['owner_company.display_name' => 'Studio Bianchi S.r.l.']);

        $this->makeSchedule([
            ['from_amount' => 0, 'to_amount' => 50000, 'percent' => 6],
            ['from_amount' => 50000, 'to_amount' => null, 'percent' => 4],
        ]);

        $mandate = app(MandateService::class)->create(
            $this->client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        $payload = app(MandateExporter::class)->payload($mandate);

        $this->assertSame('Studio Bianchi S.r.l.', $payload['studio']['name']);

        // Gli scaglioni si leggono in parole, non come numeri sciolti.
        $this->assertStringContainsString('fino a', $payload['mandate']['brackets'][0]);
        $this->assertStringContainsString('oltre', $payload['mandate']['brackets'][1]);

        $risposta = $this->actingAs($this->admin)
            ->get(route('clients.mandates.pdf', [$this->client, $mandate]));

        $risposta->assertOk();
        $this->assertStringStartsWith('%PDF-', $risposta->getContent());
    }

    public function test_un_visualizzatore_non_crea_mandati(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->actingAs($viewer)
            ->post(route('clients.mandates.store', $this->client), [
                'scope' => Mandate::SCOPE_FRAMEWORK,
            ])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Cosa matura, e quando
    // ------------------------------------------------------------------

    public function test_alla_firma_matura_l_istruttoria(): void
    {
        $mandate = $this->signedMandate(['scope' => Mandate::SCOPE_FRAMEWORK]);

        $voce = BillableItem::query()->firstOrFail();

        $this->assertSame(BillableItem::KIND_SETUP, $voce->kind);
        $this->assertEqualsWithDelta(1000.0, $voce->amount, 0.01);
        $this->assertSame($mandate->id, $voce->mandate_id);

        /*
         * Non e' una fattura: e' l'evento che le dara' origine.
         *
         * L'emissione sta nell'hub. Ma l'importo si congela adesso, con le
         * condizioni di questo mandato.
         */
        $this->assertSame(BillableItem::STATUS_PENDING, $voce->status);
    }

    public function test_rifirmare_non_crea_due_voci(): void
    {
        $mandate = $this->signedMandate(['scope' => Mandate::SCOPE_FRAMEWORK]);

        app(BillingLedger::class)->onMandateSigned($mandate->refresh(), $this->admin);
        app(BillingLedger::class)->onMandateSigned($mandate->refresh(), $this->admin);

        // Due fatture per lo stesso servizio se ne accorge il cliente.
        $this->assertSame(1, BillableItem::query()->where('kind', BillableItem::KIND_SETUP)->count());
    }

    public function test_alla_concessione_matura_il_compenso_di_successo(): void
    {
        $mandate = $this->signedMandate(['scope' => Mandate::SCOPE_FRAMEWORK]);

        $pratica = $this->makeApplication($this->program, [
            'granted_aid_amount' => 100000,
            'granted_at' => Carbon::today(),
        ]);

        app(BillingLedger::class)->onApplicationGranted($pratica, $mandate, $this->admin);

        $voce = BillableItem::query()->where('kind', BillableItem::KIND_SUCCESS)->firstOrFail();

        // 5% di 100.000, sopra il minimo di 2.000.
        $this->assertEqualsWithDelta(5000.0, $voce->amount, 0.01);

        /*
         * La spiegazione viaggia con l'importo.
         *
         * Fra sei mesi, senza, nessuno sa da dove viene il numero e la
         * verifica si rifa' a mano su un listino nel frattempo cambiato.
         */
        $this->assertStringContainsString('100.000,00 €', (string) $voce->explanation);
    }

    public function test_senza_mandato_non_matura_nessun_compenso(): void
    {
        $pratica = $this->makeApplication($this->program, [
            'granted_aid_amount' => 100000,
            'granted_at' => Carbon::today(),
        ]);

        /*
         * Nessuna percentuale concordata: inventarne una sarebbe peggio che
         * non avere il dato.
         */
        $this->assertNull(app(MandateService::class)->coveringMandate($pratica));
        $this->assertSame(0, BillableItem::query()->where('kind', BillableItem::KIND_SUCCESS)->count());
    }

    // ------------------------------------------------------------------
    // Importi all'italiana
    // ------------------------------------------------------------------

    /**
     * Le condizioni economiche si scrivono all'italiana. «1.800» è
     * milleottocento, non 1,8.
     */
    public function test_le_condizioni_all_italiana_si_salvano_giuste(): void
    {
        $this->makeSchedule([['from_amount' => 0, 'to_amount' => null, 'percent' => 5]]);

        $this->actingAs($this->admin)
            ->post(route('clients.mandates.store', $this->client), [
                'scope' => Mandate::SCOPE_FRAMEWORK,
                'setup_fee' => '1.800,25',
                'success_fee_minimum' => '1.800',
                'valid_from' => '2024-01-01',
            ])
            ->assertSessionHasNoErrors();

        $mandate = Mandate::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(1800.25, (float) $mandate->setup_fee, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $mandate->success_fee_minimum, 0.001);
    }

    public function test_un_anno_a_cinque_cifre_nella_validita_viene_rifiutato(): void
    {
        $this->makeSchedule([['from_amount' => 0, 'to_amount' => null, 'percent' => 5]]);

        $this->actingAs($this->admin)
            ->post(route('clients.mandates.store', $this->client), [
                'scope' => Mandate::SCOPE_FRAMEWORK,
                'valid_from' => '20300-01-01',
            ])
            ->assertSessionHasErrors('valid_from');
    }

    // ------------------------------------------------------------------
    // Supporto
    // ------------------------------------------------------------------

    private function signedMandate(array $attributes = []): Mandate
    {
        $this->makeSchedule([['from_amount' => 0, 'to_amount' => null, 'percent' => 5]]);

        $service = app(MandateService::class);

        $mandate = $service->create($this->client, array_merge([
            'scope' => Mandate::SCOPE_FRAMEWORK,
        ], $attributes), $this->admin);

        if (array_key_exists('valid_until', $attributes)) {
            $mandate->update([
                'valid_from' => $attributes['valid_from'] ?? null,
                'valid_until' => $attributes['valid_until'],
            ]);
        }

        return $service->sign($mandate->refresh(), [
            'signed_at' => $attributes['valid_from'] ?? Carbon::today(),
            'signed_by_name' => 'Mario Rossi',
        ], $this->admin);
    }

    private function makeApplication(GrantProgram $program, array $attributes = []): GrantApplication
    {
        return GrantApplication::query()->create(array_merge([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRT-'.uniqid(),
            'status' => 'in_preparazione',
        ], $attributes));
    }
}
