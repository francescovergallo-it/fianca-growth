<?php

namespace Tests\Feature\Work;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Work\WorkAssignmentAlerts;
use App\Services\Work\WorkItemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gli avvisi «questa pratica è anche tua».
 *
 * Il punto del §7: chi riceve una lavorazione o diventa responsabile deve
 * accorgersene. Un filo solo per persona e pratica, che si chiude quando non
 * c'è più nulla da seguire.
 */
class WorkAssignmentAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operatore;

    private Client $client;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Capo']);
        $this->operatore = User::factory()->editor()->create(['name' => 'Operatore']);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $program = GrantProgram::query()->create(['name' => 'Bando di prova']);

        $this->application = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
        ]);

        $this->operatore->assignedClients()->attach($this->client->id);
    }

    private function items(): WorkItemService
    {
        return app(WorkItemService::class);
    }

    private function openThreads(?User $person = null): int
    {
        return Alert::query()
            ->where('type', AlertType::WorkAssigned->value)
            ->where('status', Alert::STATUS_OPEN)
            ->when($person !== null, fn ($q) => $q->where('assigned_to', $person->id))
            ->count();
    }

    public function test_assegnare_una_lavorazione_apre_un_avviso_per_la_persona(): void
    {
        $this->items()->createManual($this->application, [
            'title' => 'Raccogliere i preventivi',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $alert = Alert::query()
            ->where('type', AlertType::WorkAssigned->value)
            ->where('assigned_to', $this->operatore->id)
            ->firstOrFail();

        $this->assertSame(Alert::STATUS_OPEN, $alert->status);
        $this->assertSame((int) $this->application->id, (int) $alert->grant_application_id);
        // Mai al cliente: è lavoro interno.
        $this->assertNull($alert->client_message);
    }

    public function test_un_solo_filo_per_persona_e_pratica(): void
    {
        $this->items()->createManual($this->application, [
            'title' => 'Prima attività',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->items()->createManual($this->application, [
            'title' => 'Seconda attività',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        // Due lavorazioni, un avviso solo.
        $this->assertSame(1, $this->openThreads($this->operatore));
    }

    public function test_completare_l_ultima_lavorazione_chiude_il_filo(): void
    {
        $item = $this->items()->createManual($this->application, [
            'title' => 'Unica attività',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->assertSame(1, $this->openThreads($this->operatore));

        $this->items()->complete($item->refresh(), $this->operatore);

        // Niente più da seguire: il filo si chiude.
        $this->assertSame(0, $this->openThreads($this->operatore));
    }

    public function test_riassegnare_sposta_il_filo(): void
    {
        $altro = User::factory()->editor()->create(['name' => 'Altro operatore']);
        $altro->assignedClients()->attach($this->client->id);

        $item = $this->items()->createManual($this->application, [
            'title' => 'Da passare',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->items()->assign($item->refresh(), $altro, $this->admin);

        // Il filo del primo si chiude (non gli resta nulla), quello del nuovo si apre.
        $this->assertSame(0, $this->openThreads($this->operatore));
        $this->assertSame(1, $this->openThreads($altro));
    }

    public function test_assegnare_a_se_stessi_non_crea_un_avviso(): void
    {
        // L'operatore si aggiunge un'attività da sé: non gli serve un avviso di
        // ciò che ha appena fatto.
        $this->items()->createManual($this->application, [
            'title' => 'Me la prendo io',
            'assigned_to' => $this->operatore->id,
        ], $this->operatore);

        $this->assertSame(0, $this->openThreads($this->operatore));
    }

    public function test_responsabile_e_attivita_restano_un_filo_solo(): void
    {
        // Nominato responsabile.
        app(GrantApplicationService::class)->update(
            $this->application,
            ['owner_user_id' => $this->operatore->id],
            $this->admin
        );

        $this->assertSame(1, $this->openThreads($this->operatore));

        // E poi riceve anche una lavorazione della stessa pratica: resta un filo.
        $this->items()->createManual($this->application->refresh(), [
            'title' => 'Un\'attività',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->assertSame(1, $this->openThreads($this->operatore));
    }

    public function test_su_pratica_terminale_il_filo_non_si_riapre(): void
    {
        // Filo aperto mentre la pratica è attiva.
        $item = $this->items()->createManual($this->application, [
            'title' => 'Qualcosa',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->assertSame(1, $this->openThreads($this->operatore));

        // La pratica si chiude e i fili con lei.
        app(WorkAssignmentAlerts::class)->closeAll($this->application);
        $this->application->update(['status' => 'chiusa']);
        $this->assertSame(0, $this->openThreads($this->operatore));

        // Un admin completa o riassegna l'attività a pratica chiusa: il filo
        // NON deve riaprirsi, anche se l'operatore risulta ancora coinvolto.
        $this->items()->complete($item->refresh(), $this->admin);
        app(WorkAssignmentAlerts::class)->sync(
            $this->application->refresh(),
            $this->operatore,
            $this->admin,
        );

        $this->assertSame(0, $this->openThreads($this->operatore));
    }

    public function test_chiudere_la_pratica_chiude_i_fili(): void
    {
        $this->items()->createManual($this->application, [
            'title' => 'Qualcosa',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $this->assertSame(1, $this->openThreads());

        app(WorkAssignmentAlerts::class)->closeAll($this->application);

        $this->assertSame(0, $this->openThreads());
    }
}
