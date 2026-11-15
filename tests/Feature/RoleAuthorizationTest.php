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

/**
 * Autorizzazioni per ruolo sulle rotte interne.
 *
 * Modello di riferimento:
 * - admin         -> tutto, su tutti i clienti
 * - editor/viewer -> solo i clienti assegnati (client_user_assignments)
 * - viewer        -> sola lettura
 * - client        -> mai nelle pagine interne, solo /area-cliente
 */
class RoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_admin_can_access_users_index_but_editor_cannot(): void
    {
        $admin = User::factory()->admin()->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($admin)
            ->get(route('users.index'))
            ->assertOk();

        $this->actingAs($editor)
            ->get(route('users.index'))
            ->assertForbidden();
    }

    public function test_client_can_access_client_area_but_editor_cannot(): void
    {
        $client = $this->makeClient('Cliente Area');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($clientUser)
            ->get(route('client-area.index'))
            ->assertOk();

        $this->actingAs($editor)
            ->get(route('client-area.index'))
            ->assertForbidden();
    }

    public function test_il_cliente_non_entra_nelle_pagine_interne_nemmeno_sui_propri_progetti(): void
    {
        $ownedClient = $this->makeClient('Cliente Proprietario');
        $otherClient = $this->makeClient('Cliente Altro');
        $clientUser = User::factory()->clientUser($ownedClient->id)->create();

        $ownedProject = $this->makeProject($ownedClient, 'Commessa Owner');
        $otherProject = $this->makeProject($otherClient, 'Commessa Altra');

        // Anche sul progetto della propria azienda: le pagine interne sono
        // riservate allo staff, il cliente usa l'Area Cliente.
        $this->actingAs($clientUser)
            ->get(route('projects.show', $ownedProject))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->get(route('projects.show', $otherProject))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->get(route('projects.index'))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->get(route('dashboard'))
            ->assertForbidden();
    }

    public function test_editor_vede_solo_i_clienti_assegnati(): void
    {
        $clientA = $this->makeClient('Azienda A');
        $clientB = $this->makeClient('Azienda B');
        $projectA = $this->makeProject($clientA, 'Commessa A');
        $projectB = $this->makeProject($clientB, 'Commessa B');

        $editor = $this->makeEditorFor($clientA);

        $this->actingAs($editor)
            ->get(route('projects.show', $projectA))
            ->assertOk();

        $this->actingAs($editor)
            ->get(route('projects.show', $projectB))
            ->assertForbidden();

        $this->actingAs($editor)
            ->get(route('clients.show', $clientA))
            ->assertOk();

        $this->actingAs($editor)
            ->get(route('clients.show', $clientB))
            ->assertForbidden();
    }

    public function test_editor_senza_assegnazioni_non_vede_nessun_progetto(): void
    {
        $client = $this->makeClient('Azienda Senza Assegnazione');
        $project = $this->makeProject($client, 'Commessa Non Assegnata');

        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)
            ->get(route('projects.show', $project))
            ->assertForbidden();

        $response = $this->actingAs($editor)->get(route('projects.index'));
        $response->assertOk();
        $this->assertSame(
            0,
            $response->viewData('page')['props']['projects']['total'],
            'Un editor senza assegnazioni non deve vedere progetti in elenco.'
        );
    }

    public function test_viewer_legge_ma_non_scrive(): void
    {
        $client = $this->makeClient('Azienda Viewer');
        $project = $this->makeProject($client, 'Commessa Viewer');

        $viewer = User::factory()->viewer()->create();
        $viewer->assignedClients()->attach($client->id);

        $this->actingAs($viewer)
            ->get(route('projects.show', $project))
            ->assertOk();

        $this->actingAs($viewer)
            ->get(route('projects.processes.index', $project))
            ->assertOk();

        // Scrittura negata
        $this->actingAs($viewer)
            ->post(route('projects.actions-board.actions.store', $project), [
                'title' => 'Azione vietata',
                'priority' => 'medium',
                'status' => 'planned',
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->get(route('projects.edit', $project))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->get(route('projects.create'))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post(route('clients.store'), [
                'company_name' => 'Cliente da viewer',
                'company_size' => 'micro',
            ])
            ->assertForbidden();
    }

    public function test_viewer_puo_esportare_la_singola_commessa_ma_non_la_dashboard(): void
    {
        $client = $this->makeClient('Azienda Export');
        $project = $this->makeProject($client, 'Commessa Export');

        $viewer = User::factory()->viewer()->create();
        $viewer->assignedClients()->attach($client->id);

        // Export della singola commessa: ammesso.
        $this->actingAs($viewer)
            ->get(route('projects.processes.export-pdf', $project))
            ->assertOk();

        // Export aggregati di dashboard: negati.
        $this->actingAs($viewer)
            ->get(route('dashboard.export-csv'))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->get(route('dashboard.export-xlsx'))
            ->assertForbidden();
    }

    public function test_client_cannot_access_project_create_but_editor_can(): void
    {
        $client = $this->makeClient('Cliente ACL');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($clientUser)
            ->get(route('projects.create'))
            ->assertForbidden();

        $this->actingAs($editor)
            ->get(route('projects.create'))
            ->assertOk();
    }

    public function test_client_cannot_create_action_but_editor_can(): void
    {
        $client = $this->makeClient('Cliente Azioni');
        $project = $this->makeProject($client, 'Commessa Azioni');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $editor = $this->makeEditorFor($client);

        $payload = [
            'title' => 'Nuova azione',
            'priority' => 'medium',
            'status' => 'planned',
        ];

        $this->actingAs($clientUser)
            ->post(route('projects.actions-board.actions.store', $project), $payload)
            ->assertForbidden();

        $this->actingAs($editor)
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

    public function test_una_checklist_di_un_altro_progetto_non_e_raggiungibile(): void
    {
        $clientA = $this->makeClient('Azienda Checklist A');
        $clientB = $this->makeClient('Azienda Checklist B');
        $projectA = $this->makeProject($clientA, 'Commessa A');
        $projectB = $this->makeProject($clientB, 'Commessa B');

        $checklistB = ProjectGrantChecklist::query()->create([
            'project_id' => $projectB->id,
            'document_name' => 'Documento di B',
            'status' => 'todo',
        ]);

        $admin = User::factory()->admin()->create();

        // Progetto visibile, figlio di un altro progetto: 404 grazie a
        // scopeBindings, prima di entrare nel controller.
        $this->actingAs($admin)
            ->patch(route('projects.grant-checklists.update', [$projectA, $checklistB]), [
                'document_name' => 'Tentativo di modifica',
                'status' => 'in_progress',
            ])
            ->assertNotFound();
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

    public function test_client_cannot_upload_contract_plan_but_editor_can(): void
    {
        $client = $this->makeClient('Cliente Contratto');
        $project = $this->makeProject($client, 'Commessa Contratto');
        $clientUser = User::factory()->clientUser($client->id)->create();
        $editor = $this->makeEditorFor($client);

        $payload = [
            'document' => UploadedFile::fake()->create('preventivo.pdf', 10, 'application/pdf'),
            'context_notes' => 'Contesto iniziale',
        ];

        $this->actingAs($clientUser)
            ->post(route('projects.contract-plan.upload', $project), $payload)
            ->assertForbidden();

        $this->actingAs($editor)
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
        $editor = User::factory()->editor()->create();

        $payload = [
            'name' => 'Nuovo Utente',
            'email' => 'nuovo.utente@example.com',
            'password' => 'password123',
            'role' => 'editor',
        ];

        $this->actingAs($editor)
            ->post(route('users.store'), $payload)
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('users.store'), $payload)
            ->assertRedirect(route('users.index'));
    }

    public function test_editor_can_create_client_but_client_user_cannot(): void
    {
        $editor = User::factory()->editor()->create();
        $client = $this->makeClient('Cliente Blocco');
        $clientUser = User::factory()->clientUser($client->id)->create();

        $payload = [
            'company_name' => 'Cliente Nuovo',
            'company_size' => 'micro',
        ];

        $this->actingAs($editor)
            ->post(route('clients.store'), $payload)
            ->assertRedirect();

        // Il cliente creato da un editor gli viene assegnato subito,
        // altrimenti perderebbe l'accesso a quello che ha appena creato.
        $this->assertTrue(
            $editor->refresh()->assignedClients()->where('company_name', 'Cliente Nuovo')->exists()
        );

        $this->actingAs($clientUser)
            ->post(route('clients.store'), $payload)
            ->assertForbidden();
    }

    public function test_editor_can_update_compliance_but_client_cannot(): void
    {
        $client = $this->makeClient('Cliente Compliance');
        $project = $this->makeProject($client, 'Commessa Compliance');
        $normative = $this->makeNormative('NORM-COMP-1');
        $editor = $this->makeEditorFor($client);
        $clientUser = User::factory()->clientUser($client->id)->create();

        $payload = [
            'normative_id' => $normative->id,
            'status' => 'partial',
            'priority' => 'medium',
        ];

        $this->actingAs($editor)
            ->post(route('projects.compliance.store', $project), $payload)
            ->assertRedirect(route('projects.compliance.index', $project));

        $this->actingAs($clientUser)
            ->post(route('projects.compliance.store', $project), $payload)
            ->assertForbidden();
    }

    public function test_un_editor_non_puo_agganciare_una_commessa_a_un_cliente_non_assegnato(): void
    {
        $assigned = $this->makeClient('Azienda Assegnata');
        $foreign = $this->makeClient('Azienda Estranea');
        $editor = $this->makeEditorFor($assigned);

        $this->actingAs($editor)
            ->post(route('projects.store'), [
                'client_id' => $foreign->id,
                'name' => 'Commessa su cliente altrui',
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertDatabaseMissing('projects', ['name' => 'Commessa su cliente altrui']);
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

    private function makeEditorFor(Client $client): User
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($client->id);

        return $editor;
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
