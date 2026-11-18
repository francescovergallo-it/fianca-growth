<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function makeClient(string $name, string $tenant = 'default'): Client
    {
        return Client::query()->create([
            'tenant_id' => $tenant,
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    public function test_un_utente_senza_ruolo_viene_bloccato_sulla_pagina_di_attesa(): void
    {
        $user = User::factory()->withoutRole()->create();

        $this->assertFalse($user->hasRole());

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('pending-activation'));

        $this->actingAs($user)
            ->get(route('projects.index'))
            ->assertRedirect(route('pending-activation'));

        $this->actingAs($user)
            ->get(route('pending-activation'))
            ->assertOk();
    }

    public function test_un_utente_con_ruolo_non_viene_deviato(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('dashboard'))
            ->assertOk();
    }

    public function test_il_ruolo_viene_letto_come_enum(): void
    {
        $user = User::factory()->editor()->create();

        $this->assertSame(UserRole::Editor, $user->refresh()->role);
        $this->assertTrue($user->isEditor());
        $this->assertTrue($user->isStaff());
        $this->assertTrue($user->canWrite());
        $this->assertFalse($user->isAdmin());

        $viewer = User::factory()->viewer()->create();
        $this->assertTrue($viewer->isStaff());
        $this->assertFalse($viewer->canWrite());
    }

    public function test_visibilita_clienti_per_ruolo(): void
    {
        $clientA = $this->makeClient('Azienda A');
        $clientB = $this->makeClient('Azienda B');

        $admin = User::factory()->admin()->create();
        $editor = User::factory()->editor()->create();
        $viewer = User::factory()->viewer()->create();
        $clientUser = User::factory()->clientUser($clientA->id)->create();
        $pending = User::factory()->withoutRole()->create();

        $editor->assignedClients()->attach($clientA->id);
        $viewer->assignedClients()->attach($clientB->id);

        // null = nessun limite
        $this->assertNull($admin->visibleClientIds());
        $this->assertSame([$clientA->id], $editor->visibleClientIds());
        $this->assertSame([$clientB->id], $viewer->visibleClientIds());
        $this->assertSame([$clientA->id], $clientUser->visibleClientIds());
        $this->assertSame([], $pending->visibleClientIds());
    }

    public function test_assegnazione_cliente_non_duplicabile(): void
    {
        $client = $this->makeClient('Azienda unica');
        $editor = User::factory()->editor()->create();

        $editor->assignedClients()->attach($client->id);

        $this->expectException(UniqueConstraintViolationException::class);
        $editor->assignedClients()->attach($client->id);
    }

    public function test_il_token_google_non_viene_condiviso_col_frontend(): void
    {
        $admin = User::factory()->admin()->create([
            'google_workspace_id' => 'g-123',
            'google_workspace_email' => 'admin@example.com',
            'google_workspace_token' => ['access_token' => 'segreto-da-non-esporre'],
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('segreto-da-non-esporre');

        $authProps = $response->viewData('page')['props']['auth'];

        $this->assertArrayNotHasKey('google_workspace_token', $authProps['user']);
        $this->assertSame('admin', $authProps['user']['role']);
        $this->assertTrue($authProps['user']['google_workspace_connected']);
        $this->assertTrue($authProps['can']['manage']);
        $this->assertTrue($authProps['can']['administer']);
    }

    public function test_il_viewer_non_riceve_i_permessi_di_scrittura_nel_frontend(): void
    {
        $response = $this->actingAs(User::factory()->viewer()->create())
            ->get(route('dashboard'));

        $authProps = $response->viewData('page')['props']['auth'];

        $this->assertFalse($authProps['can']['manage']);
        $this->assertTrue($authProps['can']['is_viewer']);
        $this->assertFalse($authProps['can']['export_bulk']);
    }

    public function test_tenancy_spenta_non_filtra_nulla(): void
    {
        config(['fianca.tenancy_enforced' => false]);

        $this->makeClient('Studio uno', 'studio-1');
        $this->makeClient('Studio due', 'studio-2');

        $this->assertSame(2, Client::query()->count());
    }

    public function test_tenancy_accesa_filtra_per_tenant_dell_utente(): void
    {
        /*
         * Gli studi vanno creati davvero.
         *
         * `users.tenant_id` ha una chiave esterna verso `tenants`: su MariaDB
         * un utente con un tenant inesistente viene rifiutato dal database.
         * Su SQLite, che qui non ha il vincolo, passerebbe - ed e' la ragione
         * per cui la suite si rifa' anche su MariaDB.
         */
        Tenant::query()->create(['id' => 'studio-1', 'name' => 'Studio uno']);
        Tenant::query()->create(['id' => 'studio-2', 'name' => 'Studio due']);

        $clientStudio1 = $this->makeClient('Studio uno', 'studio-1');
        $this->makeClient('Studio due', 'studio-2');

        Project::query()->create([
            'tenant_id' => 'studio-1',
            'client_id' => $clientStudio1->id,
            'name' => 'Progetto studio 1',
        ]);
        $client2 = Client::withoutTenancy()->where('tenant_id', 'studio-2')->first();
        Project::query()->create([
            'tenant_id' => 'studio-2',
            'client_id' => $client2->id,
            'name' => 'Progetto studio 2',
        ]);

        /*
         * Il tenant sta su `users`, non dedotto dall'azienda collegata.
         *
         * Prima questa riga era `->create(['client_id' => ...])` e il tenant
         * si ricavava dal join con `clients`. Per un operatore, che non ha
         * un'azienda, quel join dava null e **ogni** utente di **ogni** studio
         * finiva su `default`: il filtro sembrava funzionare perché il test
         * passava un cliente a un utente dello staff, cosa che in esercizio
         * non succede.
         */
        $userStudio1 = User::factory()->editor()->create(['tenant_id' => 'studio-1']);

        config(['fianca.tenancy_enforced' => true]);
        Client::flushResolvedTenantIds();

        $this->actingAs($userStudio1);

        $this->assertSame(1, Client::query()->count());
        $this->assertSame('Studio uno', Client::query()->first()->company_name);
        $this->assertSame(1, Project::query()->count());
        $this->assertSame('Progetto studio 1', Project::query()->first()->name);

        // La query senza scope resta disponibile per manutenzione e migrazioni dati.
        $this->assertSame(2, Client::withoutTenancy()->count());
    }

    public function test_tenant_id_valorizzato_automaticamente_alla_creazione(): void
    {
        config(['fianca.tenancy_enforced' => false]);

        $client = Client::query()->create([
            'company_name' => 'Senza tenant esplicito',
            'company_size' => 'micro',
        ]);

        $this->assertSame('default', $client->refresh()->tenant_id);
    }
}
