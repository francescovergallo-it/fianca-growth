<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\DigitalChannel;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Il budget mensile di un canale digitale si scrive all'italiana: «1.800,25» è
 * milleottocento virgola venticinque, non 1,80025.
 */
class DigitalChannelImportiTest extends TestCase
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

    public function test_il_budget_mensile_all_italiana_si_salva_giusto(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.digital-channels.store', $this->project), [
                'channel_type' => 'website',
                'monthly_budget' => '1.800,25',
            ])
            ->assertSessionHasNoErrors();

        $canale = DigitalChannel::query()->latest('id')->firstOrFail();

        $this->assertSame($this->project->id, $canale->project_id);
        $this->assertEqualsWithDelta(1800.25, (float) $canale->monthly_budget, 0.001);
    }
}
