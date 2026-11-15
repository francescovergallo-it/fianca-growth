<?php

namespace Tests\Feature;

use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\NormativeReference;
use App\Models\Project;
use App\Models\ProjectGrantChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class RoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_admin_can_access_users_index_but_collaborator_cannot(): void
    {
        $admin = User::factory()->admin()->create();
        $collaborator = User::factory()->collaborator()->create();

        $this->actingAs($admin)
            ->get(route('users.index'))
            ->assertOk();

        $this->actingAs($collaborator)
            ->get(route('users.index'))
            ->assertForbidden();
    }

    public function test_client_can_access_client_area_but_collaborator_cannot(): void
    {
        $client = $this->makeClient('Cliente Area');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $collaborator = User::factory()->collaborator()->create();

        $this->actingAs($clientUser)
            ->get(route('client-area.index'))
            ->assertOk();

        $this->actingAs($collaborator)
            ->get(route('client-area.index'))
            ->assertForbidden();
    }

    public function test_client_can_only_view_own_project(): void
    {
        $ownedClient = $this->makeClient('Cliente Proprietario');
        $otherClient = $this->makeClient('Cliente Altro');
        $clientUser = User::factory()->clientUser($ownedClient->id)->create();

        $ownedProject = $this->makeProject($ownedClient, 'Commessa Owner');
        $otherProject = $this->makeProject($otherClient, 'Commessa Altra');

        $this->actingAs($clientUser)
            ->get(route('projects.show', $ownedProject))
            ->assertOk();

        $this->actingAs($clientUser)
            ->get(route('projects.show', $otherProject))
            ->assertForbidden();
    }

    public function test_client_cannot_access_project_create_but_collaborator_can(): void
    {
        $client = $this->makeClient('Cliente ACL');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $collaborator = User::factory()->collaborator()->create();

        $this->actingAs($clientUser)
            ->get(route('projects.create'))
            ->assertForbidden();

        $this->actingAs($collaborator)
            ->get(route('projects.create'))
            ->assertOk();
    }

    public function test_client_cannot_create_action_but_collaborator_can(): void
    {
        $client = $this->makeClient('Cliente Azioni');
        $project = $this->makeProject($client, 'Commessa Azioni');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $collaborator = User::factory()->collaborator()->create();

        $payload = [
            'title' => 'Nuova azione',
            'priority' => 'medium',
            'status' => 'planned',
        ];

        $this->actingAs($clientUser)
            ->post(route('projects.actions-board.actions.store', $project), $payload)
            ->assertForbidden();

        $this->actingAs($collaborator)
            ->post(route('projects.actions-board.actions.store', $project), $payload)
            ->assertRedirect();
    }

    public function test_client_cannot_manage_grant_checklist_or_upload_drive(): void
    {
        $client = $this->makeClient('Cliente Checklist');
        $project = $this->makeProject($client, 'Commessa Checklist');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $checklist = ProjectGrantChecklist::query()->create([
            'project_id' => $project->id,
            'document_name' => 'Documento 1',
            'status' => 'todo',
        ]);

        $this->actingAs($clientUser)
            ->post(route('projects.grant-checklists.store', $project), [
                'document_name' => 'Nuovo documento',
            ])
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->patch(route('projects.grant-checklists.update', [$project, $checklist]), [
                'document_name' => 'Documento aggiornato',
                'status' => 'in_progress',
            ])
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->delete(route('projects.grant-checklists.destroy', [$project, $checklist]))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->post(route('projects.grant-checklists.upload-drive', [$project, $checklist]), [
                'document' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            ])
            ->assertForbidden();
    }

    public function test_client_cannot_send_project_update_email(): void
    {
        $client = $this->makeClient('Cliente Email');
        $project = $this->makeProject($client, 'Commessa Email');
        $clientUser = User::factory()->clientUser($client->id)->create();

        $this->actingAs($clientUser)
            ->post(route('projects.send-update-email', $project), [
                'recipient_email' => 'destinatario@example.com',
                'report_scope' => 'general',
            ])
            ->assertForbidden();
    }

    public function test_client_cannot_upload_contract_plan_but_collaborator_can(): void
    {
        $client = $this->makeClient('Cliente Contratto');
        $project = $this->makeProject($client, 'Commessa Contratto');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $collaborator = User::factory()->collaborator()->create();

        $payload = [
            'document' => UploadedFile::fake()->create('preventivo.pdf', 10, 'application/pdf'),
            'context_notes' => 'Contesto iniziale',
        ];

        $this->actingAs($clientUser)
            ->post(route('projects.contract-plan.upload', $project), $payload)
            ->assertForbidden();

        $this->actingAs($collaborator)
            ->post(route('projects.contract-plan.upload', $project), $payload)
            ->assertRedirect();
    }

    public function test_client_cannot_bulk_update_actions(): void
    {
        $client = $this->makeClient('Cliente Bulk');
        $project = $this->makeProject($client, 'Commessa Bulk');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $action = ActionPlan::query()->create([
            'project_id' => $project->id,
            'title' => 'Azione da bloccare',
            'priority' => 'medium',
            'status' => 'planned',
        ]);

        $this->actingAs($clientUser)
            ->post(route('projects.actions-board.actions.bulk-update', $project), [
                'action_ids' => [$action->id],
                'status' => 'completed',
            ])
            ->assertForbidden();
    }

    public function test_only_admin_can_create_users(): void
    {
        $admin = User::factory()->admin()->create();
        $collaborator = User::factory()->collaborator()->create();

        $payload = [
            'name' => 'Nuovo Utente',
            'email' => 'nuovo.utente@example.com',
            'password' => 'password123',
            'role' => 'collaborator',
        ];

        $this->actingAs($collaborator)
            ->post(route('users.store'), $payload)
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('users.store'), $payload)
            ->assertRedirect(route('users.index'));
    }

    public function test_collaborator_can_create_client_but_client_user_cannot(): void
    {
        $collaborator = User::factory()->collaborator()->create();
        $client = $this->makeClient('Cliente Blocco');
        $clientUser = User::factory()->clientUser($client->id)->create();

        $payload = [
            'company_name' => 'Cliente Nuovo',
            'company_size' => 'micro',
        ];

        $this->actingAs($collaborator)
            ->post(route('clients.store'), $payload)
            ->assertRedirect();

        $this->actingAs($clientUser)
            ->post(route('clients.store'), $payload)
            ->assertForbidden();
    }

    public function test_collaborator_can_update_compliance_but_client_cannot(): void
    {
        $client = $this->makeClient('Cliente Compliance');
        $project = $this->makeProject($client, 'Commessa Compliance');
        $normative = $this->makeNormative('NORM-COMP-1');
        $collaborator = User::factory()->collaborator()->create();
        $clientUser = User::factory()->clientUser($client->id)->create();

        $payload = [
            'normative_id' => $normative->id,
            'status' => 'partial',
            'priority' => 'medium',
        ];

        $this->actingAs($collaborator)
            ->post(route('projects.compliance.store', $project), $payload)
            ->assertRedirect(route('projects.compliance.index', $project));

        $this->actingAs($clientUser)
            ->post(route('projects.compliance.store', $project), $payload)
            ->assertForbidden();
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

    private function makeNormative(string $code): NormativeReference
    {
        return NormativeReference::query()->create([
            'code' => $code,
            'name' => 'Norma test '.$code,
            'category' => 'altro',
            'is_mandatory' => false,
        ]);
    }
}
