<?php

namespace Tests\Feature\Mandates;

use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Mandate;
use App\Models\User;
use App\Models\WorkItemTemplate;
use App\Services\Mandates\CollectionService;
use App\Services\Mandates\MandateService;
use App\Services\Work\WorkItemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Incassi, e il lavoro che non parte finché il denaro non è entrato.
 *
 * Due regole, e sono la stessa regola vista da due lati:
 *
 * - **conferma il supervisore**, non chi lavora la pratica. Chi lavora ha un
 *   interesse a dichiararla pagata — sblocca l'istruttoria, chiude una riga
 *   che dà fastidio — e il modo più semplice per non mettere nessuno in
 *   quella posizione è non dargli il bottone;
 * - **si guarda l'incassato, non l'atteso**: una scadenza di incasso fissata
 *   non è un incasso, e fra le due cose passano settimane di lavoro.
 */
class CollectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisore;

    private User $operatore;

    private Client $client;

    private Mandate $mandate;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->supervisore = User::factory()->supervisor()->create();
        $this->operatore = User::factory()->editor()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->operatore->assignedClients()->attach($this->client->id);

        $programma = GrantProgram::query()->create(['name' => 'Bando di prova']);

        $listino = FeeSchedule::query()->create([
            'tenant_id' => 'default',
            'name' => 'Listino',
            'setup_fee' => 1000,
            'success_fee_minimum' => 2000,
            'bracket_mode' => FeeSchedule::MODE_ON_TOTAL,
            'is_active' => true,
        ]);

        $listino->brackets()->create(['from_amount' => 0, 'to_amount' => null, 'percent' => 5]);

        $this->mandate = app(MandateService::class)->create(
            $this->client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        app(MandateService::class)->sign($this->mandate, [
            'signed_at' => Carbon::today()->subDays(5),
        ], $this->admin);

        $this->mandate->refresh();

        $this->application = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
        ]);
    }

    private function setupItem(): BillableItem
    {
        return BillableItem::query()->where('kind', BillableItem::KIND_SETUP)->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Chi conferma
    // ------------------------------------------------------------------

    public function test_l_operatore_non_conferma_gli_incassi(): void
    {
        $this->actingAs($this->operatore)
            ->post(route('collections.store', $this->setupItem()), [
                'amount' => 1000,
                'received_at' => Carbon::today()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertSame(0, BillablePayment::query()->count());
    }

    public function test_il_supervisore_conferma_importo_e_scadenza(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('collections.store', $this->setupItem()), [
                'amount' => 1000,
                'due_at' => Carbon::today()->addDays(30)->toDateString(),
            ])
            ->assertRedirect();

        $pagamento = BillablePayment::query()->firstOrFail();

        $this->assertEqualsWithDelta(1000.0, $pagamento->amount, 0.01);
        $this->assertSame($this->supervisore->id, $pagamento->confirmed_by);

        /*
         * Atteso, non ricevuto: due date diverse.
         *
         * Con una colonna sola non si potrebbe rispondere a «cosa doveva
         * entrare questo mese e non è entrato».
         */
        $this->assertFalse($pagamento->isReceived());
        $this->assertSame(BillableItem::STATUS_PENDING, $this->setupItem()->status);
    }

    public function test_quando_arriva_il_denaro_la_voce_passa_a_incassata(): void
    {
        $service = app(CollectionService::class);

        $pagamento = $service->confirm($this->setupItem(), [
            'amount' => 1000,
            'due_at' => Carbon::today()->toDateString(),
        ], $this->supervisore);

        $service->markReceived($pagamento, $this->supervisore, Carbon::today());

        $this->assertSame(BillableItem::STATUS_PAID, $this->setupItem()->refresh()->status);
    }

    public function test_non_si_incassa_piu_di_quanto_e_maturato(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('collections.store', $this->setupItem()), [
                'amount' => 5000,
                'received_at' => Carbon::today()->toDateString(),
            ])
            ->assertSessionHas('error');

        /*
         * Un importo più alto della voce non è un pagamento generoso: è un
         * errore di digitazione o la riga sbagliata, e lasciato passare
         * falserebbe l'incassato di tutto lo studio.
         */
        $this->assertSame(0, BillablePayment::query()->count());
    }

    public function test_un_incasso_in_due_volte_si_somma(): void
    {
        $service = app(CollectionService::class);

        $service->confirm($this->setupItem(), [
            'amount' => 400,
            'received_at' => Carbon::today()->toDateString(),
        ], $this->supervisore);

        // Ancora non copre: la voce resta da incassare.
        $this->assertSame(BillableItem::STATUS_PENDING, $this->setupItem()->refresh()->status);

        $service->confirm($this->setupItem(), [
            'amount' => 600,
            'received_at' => Carbon::today()->toDateString(),
        ], $this->supervisore);

        $this->assertSame(BillableItem::STATUS_PAID, $this->setupItem()->refresh()->status);
    }

    public function test_l_importo_all_italiana_si_registra_giusto(): void
    {
        // Una voce capiente: l'incasso non può superare il residuo della voce.
        $voce = BillableItem::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'mandate_id' => $this->mandate->id,
            'kind' => BillableItem::KIND_SUCCESS,
            'description' => 'Compenso di successo',
            'amount' => 5000,
            'status' => BillableItem::STATUS_PENDING,
        ]);

        $this->actingAs($this->supervisore)
            ->post(route('collections.store', $voce), [
                'amount' => '1.800,25',
                'due_at' => '2024-01-01',
            ])
            ->assertRedirect();

        $pagamento = BillablePayment::query()->latest('id')->firstOrFail();

        // «1.800,25» è milleottocento e venticinque, non 1,8.
        $this->assertEqualsWithDelta(1800.25, (float) $pagamento->amount, 0.001);

        // Un anno a cinque cifre nella scadenza viene rifiutato.
        $this->actingAs($this->supervisore)
            ->post(route('collections.store', $voce), [
                'amount' => '1.800,25',
                'due_at' => '20300-01-01',
            ])
            ->assertSessionHasErrors('due_at');
    }

    // ------------------------------------------------------------------
    // Il lavoro parte a pagamento ricevuto
    // ------------------------------------------------------------------

    public function test_senza_incasso_le_attivita_non_si_generano(): void
    {
        config(['fianca.work.requires_paid_setup' => true]);

        WorkItemTemplate::query()->create([
            'tenant_id' => 'default',
            'title' => 'Raccolta documenti',
            'weight' => 3,
            'days_before_reference' => 10,
            'is_active' => true,
        ]);

        $prontezza = app(WorkItemService::class)->readiness($this->application);

        $this->assertFalse($prontezza['allowed']);
        $this->assertStringContainsString('non risulta incassata', (string) $prontezza['reason']);
    }

    public function test_una_scadenza_di_incasso_fissata_non_e_un_incasso(): void
    {
        config(['fianca.work.requires_paid_setup' => true]);

        app(CollectionService::class)->confirm($this->setupItem(), [
            'amount' => 1000,
            'due_at' => Carbon::today()->addDays(30)->toDateString(),
        ], $this->supervisore);

        /*
         * Fra la promessa e il bonifico passano settimane, e sono settimane di
         * lavoro fatto su una promessa: e' esattamente la distinzione che il
         * committente ha chiesto.
         */
        $this->assertFalse(app(WorkItemService::class)->readiness($this->application)['allowed']);
    }

    public function test_incassata_l_istruttoria_il_lavoro_parte(): void
    {
        config(['fianca.work.requires_paid_setup' => true]);

        WorkItemTemplate::query()->create([
            'tenant_id' => 'default',
            'title' => 'Raccolta documenti',
            'weight' => 3,
            'days_before_reference' => 10,
            'is_active' => true,
        ]);

        app(CollectionService::class)->confirm($this->setupItem(), [
            'amount' => 1000,
            'received_at' => Carbon::today()->toDateString(),
        ], $this->supervisore);

        $this->assertTrue(app(WorkItemService::class)->readiness($this->application)['allowed']);

        $create = app(WorkItemService::class)->generate($this->application, $this->admin);

        $this->assertCount(1, $create);
    }

    public function test_con_l_interruttore_spento_il_lavoro_parte_lo_stesso(): void
    {
        config(['fianca.work.requires_paid_setup' => false]);

        // Le pratiche gia' in corso non hanno incassi registrati: acceso su un
        // archivio esistente, il vincolo bloccherebbe tutto il lavoro in essere.
        $this->assertTrue(app(WorkItemService::class)->readiness($this->application)['allowed']);
    }

    // ------------------------------------------------------------------
    // Il quadro contabile
    // ------------------------------------------------------------------

    public function test_il_quadro_separa_incassato_atteso_e_scaduto(): void
    {
        $service = app(CollectionService::class);

        $service->confirm($this->setupItem(), [
            'amount' => 400,
            'received_at' => Carbon::today()->toDateString(),
        ], $this->supervisore);

        $service->confirm($this->setupItem(), [
            'amount' => 600,
            'due_at' => Carbon::today()->subDays(5)->toDateString(),
        ], $this->supervisore);

        $quadro = $service->accounting();

        $this->assertEqualsWithDelta(1000.0, $quadro['accrued'], 0.01);
        $this->assertEqualsWithDelta(400.0, $quadro['collected'], 0.01);
        $this->assertEqualsWithDelta(600.0, $quadro['expected'], 0.01);
        $this->assertEqualsWithDelta(600.0, $quadro['overdue'], 0.01);
    }

    public function test_cio_che_non_ha_nemmeno_una_scadenza_si_vede_a_parte(): void
    {
        $quadro = app(CollectionService::class)->accounting();

        /*
         * Una voce senza nessun incasso registrato non e' «da incassare fra
         * poco»: e' denaro di cui nessuno si e' ancora occupato, e senza
         * questa riga si confonderebbe con quello che ha una scadenza.
         */
        $this->assertEqualsWithDelta(1000.0, $quadro['unscheduled'], 0.01);
    }

    public function test_la_pagina_contabile_non_e_per_gli_operatori(): void
    {
        $this->actingAs($this->operatore)
            ->get(route('work.accounting'))
            ->assertForbidden();

        $this->actingAs($this->supervisore)
            ->get(route('work.accounting'))
            ->assertOk();
    }

    // ------------------------------------------------------------------
    // La consegna all'hub
    // ------------------------------------------------------------------

    public function test_senza_hub_collegato_le_voci_restano_da_fatturare(): void
    {
        $this->artisan('fianca:billing-handoff')
            ->expectsOutputToContain('non è collegata')
            ->assertSuccessful();

        /*
         * Un comando che va in errore ogni notte per un'integrazione non
         * ancora attiva insegna a ignorare gli errori di quel comando.
         */
        $this->assertSame(BillableItem::STATUS_PENDING, $this->setupItem()->refresh()->status);
    }

    public function test_il_contenuto_da_consegnare_si_puo_leggere(): void
    {
        $this->artisan('fianca:billing-handoff', ['--json' => true])
            ->expectsOutputToContain('Istruttoria')
            ->assertSuccessful();
    }
}
