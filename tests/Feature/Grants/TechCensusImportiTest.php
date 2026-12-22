<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\Project;
use App\Models\TechCensus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * I costi del censimento tecnologico si scrivono all'italiana: «1.800,25» è
 * milleottocento virgola venticinque, «1.800» è milleottocento.
 */
class TechCensusImportiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa di prova',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);
    }

    public function test_i_costi_tecnologici_all_italiana_si_salvano_giusti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.tech-census.store', $this->project), [
                'tool_category' => 'crm',
                'startup_cost' => '1.800,25',
                'maintenance_cost' => '1.800',
            ])
            ->assertSessionHasNoErrors();

        $voce = TechCensus::query()->latest('id')->firstOrFail();

        $this->assertSame($this->project->id, $voce->project_id);
        $this->assertEqualsWithDelta(1800.25, (float) $voce->startup_cost, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $voce->maintenance_cost, 0.001);
    }
}
