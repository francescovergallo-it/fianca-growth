<?php

namespace Tests\Feature\Security;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dashboard, elenchi ed export devono contenere solo i progetti visibili.
 * Prima dell'hardening la dashboard caricava Project::query() senza filtri.
 */
class DashboardVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Client $clientA;

    private Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->clientA = $this->makeClient('Azienda A');
        $this->clientB = $this->makeClient('Azienda B');

        $this->makeProject($this->clientA, 'Commessa Alfa');
        $this->makeProject($this->clientB, 'Commessa Beta');
    }

    public function test_la_dashboard_dell_admin_contiene_tutti_i_progetti(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())->get(route('dashboard'));

        $response->assertOk();
        $nomi = $this->projectNamesFrom($response);

        $this->assertContains('Commessa Alfa', $nomi);
        $this->assertContains('Commessa Beta', $nomi);
    }

    public function test_la_dashboard_dell_editor_contiene_solo_i_clienti_assegnati(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $response = $this->actingAs($editor)->get(route('dashboard'));

        $response->assertOk();
        $nomi = $this->projectNamesFrom($response);

        $this->assertContains('Commessa Alfa', $nomi);
        $this->assertNotContains('Commessa Beta', $nomi);
        $this->assertSame(1, $response->viewData('page')['props']['kpi']['projects_total']);
    }

    public function test_l_export_csv_dell_editor_contiene_solo_i_clienti_assegnati(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $response = $this->actingAs($editor)->get(route('dashboard.export-csv'));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Commessa Alfa', $csv);
        $this->assertStringNotContainsString('Commessa Beta', $csv);
        $this->assertStringNotContainsString('Azienda B', $csv);
    }

    public function test_l_elenco_progetti_dell_editor_contiene_solo_i_clienti_assegnati(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $response = $this->actingAs($editor)->get(route('projects.index'));

        $response->assertOk();
        $righe = collect($response->viewData('page')['props']['projects']['data']);

        $this->assertSame(['Commessa Alfa'], $righe->pluck('name')->all());
    }

    public function test_le_select_del_form_progetto_mostrano_solo_i_clienti_assegnati(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $response = $this->actingAs($editor)->get(route('projects.create'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame(['Azienda A'], collect($props['clients'])->pluck('company_name')->all());
        $this->assertSame(['Commessa Alfa'], collect($props['parentProjects'])->pluck('name')->all());
    }

    public function test_l_elenco_clienti_dell_editor_contiene_solo_i_clienti_assegnati(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $response = $this->actingAs($editor)->get(route('clients.index'));

        $response->assertOk();
        $righe = collect($response->viewData('page')['props']['clients']['data']);

        $this->assertSame(['Azienda A'], $righe->pluck('company_name')->all());
    }

    /**
     * @return array<int, string>
     */
    private function projectNamesFrom(TestResponse $response): array
    {
        return collect($response->viewData('page')['props']['projectRows']['data'])
            ->pluck('name')
            ->all();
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
        ]);
    }
}
