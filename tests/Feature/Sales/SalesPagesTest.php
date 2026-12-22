<?php

namespace Tests\Feature\Sales;

use App\Jobs\ReadBankStatement;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\Mandate;
use App\Models\SalesTarget;
use App\Models\User;
use App\Services\Mandates\MandateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Le pagine di performance ed estratti conto, e chi ci entra.
 *
 * Due proprietà oltre ai permessi:
 *
 * - **lo stesso file non si carica due volte.** È l'errore che costa: due
 *   serie di righe per lo stesso estratto, e confermate entrambe l'incasso
 *   risulta doppio;
 * - **l'attribuzione si corregge da dove si vede l'errore.** Lo si scopre
 *   guardando le performance, e se correggerlo costasse più che lasciarlo,
 *   resterebbe lì.
 */
class SalesPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisore;

    private User $operatore;

    private User $serena;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->supervisore = User::factory()->supervisor()->create();
        $this->operatore = User::factory()->editor()->create();
        $this->serena = User::factory()->editor()->create(['name' => 'Serena']);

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

    private function voce(): BillableItem
    {
        $mandate = app(MandateService::class)->create(
            $this->client,
            ['scope' => Mandate::SCOPE_FRAMEWORK],
            $this->admin
        );

        app(MandateService::class)->sign($mandate, [
            'signed_at' => Carbon::today(),
        ], $this->admin);

        return BillableItem::query()->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Permessi
    // ------------------------------------------------------------------

    public function test_la_pagina_performance_non_e_per_gli_operatori(): void
    {
        /*
         * Non è prudenza: è una pagina che confronta le persone fra loro, e
         * aperta a tutti cambia significato — da «dove siamo rispetto agli
         * obiettivi» a «chi vende meno di chi».
         */
        $this->actingAs($this->operatore)
            ->get(route('sales.performance'))
            ->assertForbidden();

        $this->actingAs($this->supervisore)
            ->get(route('sales.performance'))
            ->assertOk();
    }

    public function test_gli_estratti_conto_non_sono_per_gli_operatori(): void
    {
        $this->actingAs($this->operatore)
            ->get(route('statements.index'))
            ->assertForbidden();

        $this->actingAs($this->supervisore)
            ->get(route('statements.index'))
            ->assertOk();
    }

    public function test_un_utente_cliente_non_entra(): void
    {
        $utenteCliente = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->client->id,
        ]);

        $this->actingAs($utenteCliente)
            ->get(route('sales.performance'))
            ->assertForbidden();

        $this->actingAs($utenteCliente)
            ->get(route('statements.index'))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // La pagina performance
    // ------------------------------------------------------------------

    public function test_la_pagina_porta_performance_e_conto_economico_insieme(): void
    {
        $this->client->update(['sold_by' => $this->serena->id]);
        $this->voce();

        $this->actingAs($this->supervisore)
            ->get(route('sales.performance'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Sales/Performance')
                ->has('board.people', 1)

                /*
                 * I due si leggono insieme: un fatturato in crescita con gli
                 * incassi fermi è un problema che non si vede guardando un
                 * numero alla volta.
                 */
                ->has('accounting.expected')
                ->has('accounting.overdue')
            );
    }

    public function test_il_supervisore_fissa_un_obiettivo_con_le_tappe(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('sales.targets.store'), [
                'user_id' => $this->serena->id,
                'year' => 2026,
                'measure' => SalesTarget::MEASURE_ACCRUED,
                'amount' => 100000,
                'q1_amount' => 10000,
                'q2_amount' => 20000,
            ])
            ->assertRedirect();

        $obiettivo = SalesTarget::query()->firstOrFail();

        $this->assertSame($this->serena->id, $obiettivo->user_id);
        $this->assertEqualsWithDelta(10000.0, (float) $obiettivo->q1_amount, 0.01);

        // Le tappe non dichiarate restano nulle: non si inventano.
        $this->assertNull($obiettivo->q3_amount);
    }

    /**
     * Gli obiettivi si scrivono all'italiana. «1.800,25» è
     * milleottocentovirgolaventicinque, «1.800» è milleottocento.
     */
    public function test_gli_importi_di_un_obiettivo_all_italiana_si_salvano_giusti(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('sales.targets.store'), [
                'user_id' => $this->serena->id,
                'year' => 2026,
                'measure' => SalesTarget::MEASURE_ACCRUED,
                'amount' => '1.800,25',
                'q1_amount' => '1.800',
            ])
            ->assertSessionHasNoErrors();

        $obiettivo = SalesTarget::query()->firstOrFail();

        $this->assertEqualsWithDelta(1800.25, (float) $obiettivo->amount, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $obiettivo->q1_amount, 0.001);
    }

    public function test_un_operatore_non_fissa_obiettivi(): void
    {
        $this->actingAs($this->operatore)
            ->post(route('sales.targets.store'), [
                'year' => 2026,
                'measure' => SalesTarget::MEASURE_ACCRUED,
                'amount' => 50000,
            ])
            ->assertForbidden();

        $this->assertSame(0, SalesTarget::query()->count());
    }

    public function test_l_attribuzione_si_corregge_dalla_pagina(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->supervisore)
            ->post(route('sales.items.attribute', $voce), [
                'sold_by' => $this->serena->id,
            ])
            ->assertRedirect();

        $voce->refresh();

        $this->assertSame($this->serena->id, $voce->sold_by);
        $this->assertSame($this->serena->id, $voce->credited_to);
    }

    public function test_un_operatore_non_corregge_l_attribuzione(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->operatore)
            ->post(route('sales.items.attribute', $voce), [
                'sold_by' => $this->operatore->id,
            ])
            ->assertForbidden();

        $this->assertNull($voce->refresh()->sold_by);
    }

    // ------------------------------------------------------------------
    // Il caricamento dell'estratto conto
    // ------------------------------------------------------------------

    public function test_caricare_un_estratto_mette_in_coda_la_lettura(): void
    {
        Storage::fake('local');
        Queue::fake();

        $this->actingAs($this->supervisore)
            ->post(route('statements.store'), [
                'file' => UploadedFile::fake()->create('estratto.pdf', 120, 'application/pdf'),
                'period_from' => Carbon::today()->subDays(7)->toDateString(),
                'period_to' => Carbon::today()->toDateString(),
            ])
            ->assertRedirect();

        $estratto = BankStatement::query()->firstOrFail();

        $this->assertSame(BankStatement::STATUS_PENDING, $estratto->status);
        $this->assertNotNull($estratto->file_hash);

        // In coda: la lettura di un PDF costa decine di secondi, e chi carica
        // non deve restare a guardare una pagina che gira.
        Queue::assertPushed(ReadBankStatement::class);
    }

    public function test_lo_stesso_file_caricato_due_volte_riporta_al_primo(): void
    {
        Storage::fake('local');
        Queue::fake();

        $file = UploadedFile::fake()->createWithContent(
            'estratto.pdf',
            'contenuto-identico-del-pdf'
        );

        $this->actingAs($this->supervisore)
            ->post(route('statements.store'), ['file' => $file])
            ->assertRedirect();

        $this->actingAs($this->supervisore)
            ->post(route('statements.store'), [
                'file' => UploadedFile::fake()->createWithContent(
                    'estratto-rinominato.pdf',
                    'contenuto-identico-del-pdf'
                ),
            ])
            ->assertSessionHas('error');

        /*
         * Un solo estratto: due serie di righe per lo stesso bonifico,
         * confermate entrambe, farebbero risultare l'incasso doppio.
         */
        $this->assertSame(1, BankStatement::query()->count());
    }

    public function test_solo_i_pdf(): void
    {
        Storage::fake('local');

        $this->actingAs($this->supervisore)
            ->post(route('statements.store'), [
                'file' => UploadedFile::fake()->create('estratto.xlsx', 10),
            ])
            ->assertSessionHasErrors('file');
    }

    public function test_la_pagina_di_un_estratto_mostra_le_righe_e_l_aliquota(): void
    {
        $estratto = BankStatement::query()->create([
            'tenant_id' => 'default',
            'disk' => 'local',
            'path' => 'statements/x.pdf',
            'original_filename' => 'estratto.pdf',
            'file_hash' => hash('sha256', 'x'),
            'status' => BankStatement::STATUS_READ,
            'uploaded_by' => $this->admin->id,
        ]);

        BankStatementLine::query()->create([
            'tenant_id' => 'default',
            'bank_statement_id' => $estratto->id,
            'value_date' => Carbon::today(),
            'description' => 'BONIFICO DA ALFA',
            'amount' => 1220,
            'direction' => BankStatementLine::DIRECTION_IN,
            'status' => BankStatementLine::STATUS_UNMATCHED,
        ]);

        $this->actingAs($this->supervisore)
            ->get(route('statements.show', $estratto))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Sales/Statement')
                ->has('board.lines', 1)

                // È il numero che decide se i bonifici combaciano: scritto in
                // chiaro, si capisce dove guardare quando non combacia nulla.
                ->has('board.vat_rate')
            );
    }
}
