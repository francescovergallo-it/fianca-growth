<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gli importi della commessa si scrivono all'italiana. «1.800.000,50» è un
 * milione e ottocentomila, «1.800» è milleottocento (non 1,8).
 */
class ProjectImportiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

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
    }

    private function makeProject(): Project
    {
        return Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa di prova',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);
    }

    public function test_creando_la_commessa_gli_importi_all_italiana_si_salvano_giusti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.store'), [
                'client_id' => $this->client->id,
                'name' => 'Commessa importi',
                'total_investment_amount' => '1.800.000,50',
                'intervention_amount' => '1.800',
            ])
            ->assertSessionHasNoErrors();

        $project = Project::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(1800000.50, (float) $project->total_investment_amount, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $project->intervention_amount, 0.001);
    }

    public function test_modificando_la_commessa_gli_importi_all_italiana_si_salvano_giusti(): void
    {
        $project = $this->makeProject();

        $this->actingAs($this->admin)
            ->patch(route('projects.update', $project), [
                'client_id' => $this->client->id,
                'name' => 'Commessa importi',
                'total_investment_amount' => '1.800.000,50',
                'intervention_amount' => '1.800',
            ])
            ->assertSessionHasNoErrors();

        $project->refresh();

        $this->assertEqualsWithDelta(1800000.50, (float) $project->total_investment_amount, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $project->intervention_amount, 0.001);
    }

    public function test_un_anno_a_cinque_cifre_nella_scadenza_viene_rifiutato(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.store'), [
                'client_id' => $this->client->id,
                'name' => 'Commessa data sbagliata',
                'final_reporting_due_date' => '20300-12-01',
            ])
            ->assertSessionHasErrors('final_reporting_due_date');
    }
}
