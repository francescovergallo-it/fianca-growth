<?php

namespace Tests\Feature\Monitoring;

use App\Mail\PlanVarianceDigestMail;
use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\ClientUserAssignment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Monitoring\PlanVarianceDigestBuilder;
use App\Services\Projects\TimeEntryService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Riepilogo settimanale «programmato contro fatto».
 *
 * La differenza da difendere rispetto al digest giornaliero: **questo si
 * manda anche quando è tutto a posto**. Il digest degli avvisi è una coda di
 * lavoro, e una mail quotidiana «tutto a posto» insegna a ignorare il
 * mittente; questo è un riepilogo di stato, e «settimana in ordine, nessun
 * ritardo, tre pratiche in corso» è informazione.
 *
 * Non si manda a chi non ha niente da riepilogare, che è un'altra cosa.
 */
class PlanVarianceDigestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editorA;

    private Client $a;

    private Client $b;

    private Project $projectA;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create([
            'must_change_password' => false,
            'email' => 'admin@studio.test',
        ]);

        $this->a = $this->makeClient('Azienda A');
        $this->b = $this->makeClient('SENTINELLA-AZIENDA-B');

        $this->editorA = User::factory()->editor()->create([
            'must_change_password' => false,
            'email' => 'editor@studio.test',
        ]);

        ClientUserAssignment::query()->create([
            'user_id' => $this->editorA->id,
            'client_id' => $this->a->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);

        $this->projectA = $this->makeProject($this->a, 'Commessa A');
        $this->makeProject($this->b, 'Commessa B');
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    private function makeProject(Client $client, string $name): Project
    {
        return Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'name' => $name,
            'current_phase' => 'azioni',
            'status' => 'attiva',
        ]);
    }

    private function makeApplication(Client $client, string $code, ?string $dueDate = null): GrantApplication
    {
        $application = app(GrantApplicationService::class)->create([
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
            'planned_investment_amount' => 100000,
        ], $this->admin)->refresh();

        if ($dueDate !== null) {
            $application->forceFill(['final_reporting_due_date' => $dueDate])->save();
        }

        return $application->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAction(Project $project, array $overrides = []): ActionPlan
    {
        return $project->actionPlans()->create(array_merge([
            'title' => 'Azione',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'medium',
            'planned_days' => 5,
        ], $overrides));
    }

    private function builder(): PlanVarianceDigestBuilder
    {
        return app(PlanVarianceDigestBuilder::class);
    }

    // ------------------------------------------------------------------
    // Il contenuto
    // ------------------------------------------------------------------

    public function test_il_riepilogo_e_filtrato_sui_clienti_assegnati(): void
    {
        $this->makeAction($this->projectA, ['due_date' => now()->subDays(5)->toDateString()]);

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertSame(1, $digest['totals']['clients']);
        $this->assertSame('Azienda A', $digest['clients'][0]['company_name']);

        $json = (string) json_encode($digest, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('SENTINELLA-AZIENDA-B', $json);
        $this->assertStringNotContainsString('Commessa B', $json);

        // L'admin invece le vede entrambe.
        $this->assertSame(2, $this->builder()->forUser($this->admin)['totals']['clients']);
    }

    public function test_il_riepilogo_conta_ritardi_e_giornate(): void
    {
        $azione = $this->makeAction($this->projectA, [
            'title' => 'Formazione operatori',
            'planned_days' => 5,
            'due_date' => now()->subDays(8)->toDateString(),
        ]);

        app(TimeEntryService::class)->create(
            project: $this->projectA,
            data: [
                'action_plan_id' => $azione->id,
                'phase' => 'azioni',
                'activity_date' => now()->subDays(2)->toDateString(),
                'hours' => 48,
                'description' => 'Lavoro',
            ],
            actor: $this->admin,
        );

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertSame(1, $digest['totals']['late_actions']);
        $this->assertSame(5.0, $digest['totals']['planned_days']);
        $this->assertSame(6.0, $digest['totals']['consumed_days']);
        $this->assertSame(1.0, $digest['totals']['days_variance']);
        $this->assertFalse($digest['all_clear']);

        $commessa = $digest['clients'][0]['projects'][0];

        $this->assertSame(1, $commessa['late']);
        // I titoli delle azioni in ritardo: capire di cosa si tratta senza
        // aprire la piattaforma.
        $this->assertSame(['Formazione operatori'], $commessa['late_titles']);
        $this->assertTrue($digest['clients'][0]['needs_attention']);
    }

    /**
     * Le scadenze contate sono solo quelle nella finestra.
     */
    public function test_il_riepilogo_conta_solo_le_scadenze_nella_finestra(): void
    {
        $this->makeApplication($this->a, 'PRA-VICINA', now()->addDays(10)->toDateString());
        $this->makeApplication($this->a, 'PRA-LONTANA', now()->addMonths(8)->toDateString());

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertSame(2, count($digest['clients'][0]['applications']));
        // Solo la prima ha una scadenza entro 30 giorni.
        $this->assertSame(1, $digest['totals']['deadlines_soon']);

        $vicina = collect($digest['clients'][0]['applications'])
            ->firstWhere('code', 'PRA-VICINA');

        $this->assertCount(1, $vicina['deadlines']);
        $this->assertSame(10, $vicina['deadlines'][0]['days']);

        $lontana = collect($digest['clients'][0]['applications'])
            ->firstWhere('code', 'PRA-LONTANA');

        $this->assertSame([], $lontana['deadlines']);
    }

    /**
     * La finestra è configurabile.
     */
    public function test_la_finestra_delle_scadenze_e_configurabile(): void
    {
        config(['fianca.monitoring.weekly_digest_deadline_days' => 90]);

        $this->makeApplication($this->a, 'PRA-60', now()->addDays(60)->toDateString());

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertSame(90, $digest['deadline_days']);
        $this->assertSame(1, $digest['totals']['deadlines_soon']);
    }

    /**
     * Un'azienda senza commesse e senza pratiche non entra nel riepilogo.
     *
     * In un elenco di venti clienti, quindici righe vuote fanno scorrere
     * oltre quelle che contano.
     */
    public function test_un_azienda_senza_niente_non_entra_nel_riepilogo(): void
    {
        $vuota = $this->makeClient('Azienda senza niente');

        ClientUserAssignment::query()->create([
            'user_id' => $this->editorA->id,
            'client_id' => $vuota->id,
            'assigned_by' => $this->admin->id,
        ]);

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertSame(1, $digest['totals']['clients']);
        $this->assertSame('Azienda A', $digest['clients'][0]['company_name']);
    }

    /**
     * Niente ritardi e niente scadenze: `all_clear`.
     */
    public function test_senza_ritardi_e_senza_scadenze_il_riepilogo_e_in_ordine(): void
    {
        $this->makeAction($this->projectA, ['due_date' => now()->addMonths(3)->toDateString()]);

        $digest = $this->builder()->forUser($this->editorA);

        $this->assertTrue($digest['all_clear']);
        $this->assertSame(0, $digest['totals']['late_actions']);
        $this->assertFalse($digest['clients'][0]['needs_attention']);
    }

    // ------------------------------------------------------------------
    // L'invio
    // ------------------------------------------------------------------

    public function test_il_comando_manda_una_mail_per_operatore(): void
    {
        Mail::fake();

        $this->makeAction($this->projectA, ['due_date' => now()->subDays(3)->toDateString()]);

        $this->artisan('fianca:send-plan-variance-digest')->assertExitCode(0);

        // Admin ed editor: due mail. Una per persona, con i suoi clienti.
        Mail::assertSent(PlanVarianceDigestMail::class, 2);

        Mail::assertSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('editor@studio.test')
        );
    }

    /**
     * Si manda anche quando è tutto a posto.
     *
     * È la differenza dal digest giornaliero degli avvisi: quello è una coda
     * di lavoro (vuota = nessuna mail), questo è un riepilogo di stato, e la
     * conferma settimanale è metà del valore.
     */
    public function test_si_manda_anche_quando_e_tutto_a_posto(): void
    {
        Mail::fake();

        $this->makeAction($this->projectA, ['due_date' => now()->addMonths(6)->toDateString()]);

        $this->artisan('fianca:send-plan-variance-digest');

        Mail::assertSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('editor@studio.test')
                && $mail->digest['all_clear'] === true
        );
    }

    /**
     * A chi non ha niente da riepilogare non si manda.
     *
     * Che è diverso da «tutto a posto»: un operatore senza clienti assegnati
     * riceverebbe una mail vuota ogni lunedì.
     */
    public function test_a_chi_non_ha_portafoglio_non_si_manda_niente(): void
    {
        Mail::fake();

        $orfano = User::factory()->editor()->create([
            'must_change_password' => false,
            'email' => 'orfano@studio.test',
        ]);

        $this->artisan('fianca:send-plan-variance-digest');

        Mail::assertNotSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('orfano@studio.test')
        );
    }

    public function test_chi_ha_disattivato_i_riepiloghi_non_lo_riceve(): void
    {
        Mail::fake();

        $this->makeAction($this->projectA);

        $this->editorA->update(['email_digest_enabled' => false]);

        $this->artisan('fianca:send-plan-variance-digest');

        Mail::assertNotSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('editor@studio.test')
        );

        // L'admin invece lo riceve.
        Mail::assertSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('admin@studio.test')
        );
    }

    /**
     * Il cliente non è fra i destinatari.
     */
    public function test_gli_utenti_cliente_non_ricevono_il_riepilogo_dello_staff(): void
    {
        Mail::fake();

        User::factory()->clientUser($this->a->id)->create([
            'must_change_password' => false,
            'email' => 'cliente@azienda.test',
        ]);

        $this->makeAction($this->projectA);

        $this->artisan('fianca:send-plan-variance-digest');

        Mail::assertNotSent(
            PlanVarianceDigestMail::class,
            fn (PlanVarianceDigestMail $mail): bool => $mail->hasTo('cliente@azienda.test')
        );
    }

    // ------------------------------------------------------------------
    // Il contenuto della mail
    // ------------------------------------------------------------------

    public function test_l_oggetto_dice_quanti_ritardi_ci_sono(): void
    {
        $this->makeAction($this->projectA, ['due_date' => now()->subDays(4)->toDateString()]);

        $digest = $this->builder()->forUser($this->editorA);
        $oggetto = (new PlanVarianceDigestMail($this->editorA, $digest))->envelope()->subject;

        $this->assertStringContainsString('1 azioni in ritardo', $oggetto);
    }

    public function test_l_oggetto_di_una_settimana_in_ordine_lo_dice(): void
    {
        $this->makeAction($this->projectA, ['due_date' => now()->addYear()->toDateString()]);

        $digest = $this->builder()->forUser($this->editorA);
        $oggetto = (new PlanVarianceDigestMail($this->editorA, $digest))->envelope()->subject;

        $this->assertStringContainsString('Settimana in ordine', $oggetto);
    }

    /**
     * La mail non contiene dati di altre aziende, e si rende davvero.
     *
     * Un test sull'oggetto non prova che il corpo si componga: una Blade con
     * un errore si scopre solo rendendola.
     */
    public function test_la_mail_si_rende_e_non_contiene_dati_di_altre_aziende(): void
    {
        $azione = $this->makeAction($this->projectA, [
            'title' => 'Mappatura processi',
            'due_date' => now()->subDays(6)->toDateString(),
        ]);

        app(TimeEntryService::class)->create(
            project: $this->projectA,
            data: [
                'action_plan_id' => $azione->id,
                'phase' => 'azioni',
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 24,
                'description' => 'Lavoro',
            ],
            actor: $this->admin,
        );

        $this->makeApplication($this->a, 'PRA-A', now()->addDays(12)->toDateString());
        $this->makeApplication($this->b, 'PRA-B', now()->addDays(12)->toDateString());

        $digest = $this->builder()->forUser($this->editorA);

        $html = (new PlanVarianceDigestMail($this->editorA, $digest))->render();

        $this->assertStringContainsString('Azienda A', $html);
        $this->assertStringContainsString('Commessa A', $html);
        $this->assertStringContainsString('Mappatura processi', $html);

        $this->assertStringNotContainsString('SENTINELLA-AZIENDA-B', $html);
        $this->assertStringNotContainsString('Commessa B', $html);
        $this->assertStringNotContainsString('PRA-B', $html);
    }

    /**
     * Nella mail le aziende da guardare vengono prima.
     *
     * Se viene letta per metà, deve essere la metà che conta.
     */
    public function test_nella_mail_le_aziende_da_guardare_vengono_prima(): void
    {
        // Due aziende assegnate: una con un ritardo, una in ordine.
        $tranquilla = $this->makeClient('Azienda Tranquilla');

        ClientUserAssignment::query()->create([
            'user_id' => $this->editorA->id,
            'client_id' => $tranquilla->id,
            'assigned_by' => $this->admin->id,
        ]);

        $commessaTranquilla = $this->makeProject($tranquilla, 'Commessa tranquilla');
        $this->makeAction($commessaTranquilla, ['due_date' => now()->addYear()->toDateString()]);

        $this->makeAction($this->projectA, ['due_date' => now()->subDays(5)->toDateString()]);

        $digest = $this->builder()->forUser($this->editorA);

        $html = (new PlanVarianceDigestMail($this->editorA, $digest))->render();

        $posizioneA = mb_strpos($html, 'Azienda A');
        $posizioneTranquilla = mb_strpos($html, 'Azienda Tranquilla');

        $this->assertNotFalse($posizioneA);
        $this->assertNotFalse($posizioneTranquilla);
        $this->assertLessThan(
            $posizioneTranquilla,
            $posizioneA,
            'L\'azienda con il ritardo deve comparire prima di quella in ordine.'
        );
    }

    // ------------------------------------------------------------------
    // La preferenza nel profilo
    // ------------------------------------------------------------------

    public function test_la_preferenza_si_cambia_dal_profilo(): void
    {
        $this->actingAs($this->editorA)
            ->patch(route('profile.update'), [
                'name' => $this->editorA->name,
                'email' => $this->editorA->email,
                'email_digest_enabled' => false,
            ])
            ->assertRedirect();

        $this->assertFalse((bool) $this->editorA->refresh()->email_digest_enabled);
    }

    /**
     * Un form che non invia la preferenza non la azzera.
     *
     * `nullable|boolean` lascia passare l'assenza, e riempire il modello con
     * un null trasformerebbe «questo form non riguarda la preferenza» in
     * «disattivala».
     */
    public function test_un_form_senza_la_preferenza_non_la_azzera(): void
    {
        $this->assertTrue((bool) $this->editorA->email_digest_enabled);

        $this->actingAs($this->editorA)
            ->patch(route('profile.update'), [
                'name' => 'Nome Nuovo',
                'email' => $this->editorA->email,
            ])
            ->assertRedirect();

        $this->editorA->refresh();

        $this->assertSame('Nome Nuovo', $this->editorA->name);
        $this->assertTrue((bool) $this->editorA->email_digest_enabled);
    }

    /**
     * Il comando è schedulato il lunedì.
     */
    public function test_il_comando_e_schedulato_il_lunedi(): void
    {
        $eventi = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains(
                (string) $event->command,
                'fianca:send-plan-variance-digest'
            ));

        $this->assertCount(1, $eventi);
        $this->assertSame('30 7 * * 1', $eventi->first()->expression);
    }
}
