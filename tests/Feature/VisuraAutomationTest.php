<?php

namespace Tests\Feature;

use App\Jobs\IngestVisuraFromDrive;
use App\Models\AiInteraction;
use App\Models\Client;
use App\Models\Project;
use App\Services\Automation\VisuraAutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class VisuraAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_command_queues_jobs_for_projects_with_drive_folder(): void
    {
        Queue::fake();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'PAN Test',
            'company_size' => 'micro',
            'google_drive_folder_id' => 'folder123',
        ]);

        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'name' => 'Progetto Test',
            'google_drive_folder_id' => 'folder123',
            'visura_sync_status' => 'idle',
        ]);

        $this->artisan('app:sync-visure-from-drive')
            ->assertExitCode(0);

        Queue::assertPushed(IngestVisuraFromDrive::class, function (IngestVisuraFromDrive $job) use ($project) {
            return $job->projectId === $project->id;
        });

        $project->refresh();
        $this->assertSame('queued', $project->visura_sync_status);
    }

    public function test_ingest_job_normalizes_client_fields_and_updates_project_name(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Vecchia',
            'company_size' => 'micro',
            'google_drive_folder_id' => 'folder123',
        ]);

        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'name' => 'Onboarding',
            'visura_sync_status' => 'idle',
        ]);

        $service = Mockery::mock(VisuraAutomationService::class);
        $service->shouldReceive('ingestFromLatestVisura')
            ->once()
            ->andReturn([
                'company_name' => 'Nuova Impresa SRL',
                'vat_number' => 'IT 0123-456-7890',
                'fiscal_code' => ' abcd1234ef ',
                'pec' => 'INFO@PEC.EXAMPLE.IT ',
                'ateco_code' => '47.11 A',
                'city' => 'Lecce',
                'province' => 'LE',
                '_visura_file_id' => 'drive-file-1',
                'persone_e_soci' => [['nome' => 'Mario Prova', 'tipo' => 'persona', 'ruoli' => ['socio'], 'percentuale' => 100]],
                '_raw_response' => '{"persone_e_soci":[{"nome":"Mario Prova"}]}',
                '_model' => 'gemini-2.5-flash',
            ]);

        (new IngestVisuraFromDrive($project->id))->handle($service);

        $client->refresh();
        $project->refresh();

        $this->assertSame('IT01234567890', $client->vat_number);
        $this->assertSame('ABCD1234EF', $client->fiscal_code);
        $this->assertSame('info@pec.example.it', $client->pec);
        $this->assertSame('47.11', $client->ateco_code);
        $this->assertSame('Censimento Nuova Impresa SRL', $project->name);
        $this->assertSame('synced', $project->visura_sync_status);
        $this->assertSame('drive-file-1', $project->last_visura_drive_file_id);

        $this->assertSame(100.0, $client->people()->sole()->ownership_percent);

        $log = AiInteraction::query()->where('project_id', $project->id)->sole();
        $this->assertStringContainsString('Nuova Impresa SRL', $log->response_received);
        $this->assertStringNotContainsString('Mario Prova', $log->response_received, 'I soci non restano nel registro dell\'AI.');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
