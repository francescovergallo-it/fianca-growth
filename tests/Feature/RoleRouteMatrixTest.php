<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\NormativeReference;
use App\Models\Project;
use App\Models\ProjectGrantChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoleRouteMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $collaborator;
    private User $clientUser;
    private Client $ownedClient;
    private Project $ownedProject;
    private NormativeReference $normative;
    private ProjectGrantChecklist $checklist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->ownedClient = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Cliente Matrix',
            'company_size' => 'micro',
        ]);

        $this->ownedProject = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->ownedClient->id,
            'name' => 'Progetto Matrix',
        ]);

        $this->normative = NormativeReference::query()->create([
            'code' => 'NORM-MATRIX',
            'name' => 'Norma Matrix',
            'category' => 'altro',
            'is_mandatory' => false,
        ]);

        $this->checklist = ProjectGrantChecklist::query()->create([
            'project_id' => $this->ownedProject->id,
            'document_name' => 'Checklist Matrix',
            'status' => 'todo',
        ]);

        $this->admin = User::factory()->admin()->create();
        $this->collaborator = User::factory()->collaborator()->create();
        $this->clientUser = User::factory()->clientUser($this->ownedClient->id)->create();
    }

    public function test_role_route_matrix_for_key_endpoints(): void
    {
        $scenarios = [
            [
                'name' => 'users.index',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'users.store',
                'method' => 'POST',
                'params' => [],
                'allowed' => ['admin'],
                'payload' => fn (string $role) => [
                    'name' => 'Utente '.$role,
                    'email' => 'matrix_'.Str::lower($role).'_'.Str::random(6).'@example.com',
                    'password' => 'password123',
                    'role' => 'collaborator',
                ],
            ],
            [
                'name' => 'clients.index',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'clients.store',
                'method' => 'POST',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn (string $role) => [
                    'company_name' => 'Cliente '.$role.' '.Str::random(5),
                    'company_size' => 'micro',
                ],
            ],
            [
                'name' => 'projects.index',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin', 'collaborator', 'client'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.create',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'drive.browse',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'google-workspace.connect',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'google-workspace.disconnect',
                'method' => 'POST',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.store',
                'method' => 'POST',
                'params' => [],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn (string $role) => [
                    'client_id' => $this->ownedClient->id,
                    'name' => 'Progetto '.$role.' '.Str::random(5),
                ],
            ],
            [
                'name' => 'projects.show',
                'method' => 'GET',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator', 'client'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.actions-board',
                'method' => 'GET',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator', 'client'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.actions-board.actions.store',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'title' => 'Azione Matrix '.Str::random(5),
                    'priority' => 'medium',
                    'status' => 'planned',
                ],
            ],
            [
                'name' => 'projects.actions-board.actions.bulk-update',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'action_ids' => [],
                    'status' => 'in_progress',
                ],
            ],
            [
                'name' => 'projects.send-update-email',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'recipient_email' => 'destinatario@example.com',
                    'report_scope' => 'general',
                ],
            ],
            [
                'name' => 'projects.compliance.index',
                'method' => 'GET',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator', 'client'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.compliance.store',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'normative_id' => $this->normative->id,
                    'status' => 'partial',
                ],
            ],
            [
                'name' => 'projects.compliance.auto-ingest-visura',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.grant-checklists.store',
                'method' => 'POST',
                'params' => [$this->ownedProject],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'document_name' => 'Nuovo documento '.Str::random(4),
                    'status' => 'todo',
                ],
            ],
            [
                'name' => 'projects.grant-checklists.update',
                'method' => 'PATCH',
                'params' => [$this->ownedProject, $this->checklist],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'document_name' => 'Checklist aggiornata',
                    'status' => 'in_progress',
                ],
            ],
            [
                'name' => 'projects.grant-checklists.destroy',
                'method' => 'DELETE',
                'params' => [$this->ownedProject, $this->checklist],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [],
            ],
            [
                'name' => 'projects.grant-checklists.upload-drive',
                'method' => 'POST',
                'params' => [$this->ownedProject, $this->checklist],
                'allowed' => ['admin', 'collaborator'],
                'payload' => fn () => [
                    'document' => UploadedFile::fake()->create('matrix.pdf', 10, 'application/pdf'),
                ],
            ],
            [
                'name' => 'client-area.index',
                'method' => 'GET',
                'params' => [],
                'allowed' => ['client'],
                'payload' => fn () => [],
            ],
        ];

        foreach ($scenarios as $scenario) {
            foreach (['admin', 'collaborator', 'client'] as $role) {
                $user = $this->userByRole($role);
                $payload = $scenario['payload']($role);
                $url = route($scenario['name'], $scenario['params']);

                if ($scenario['name'] === 'projects.actions-board.actions.bulk-update') {
                    $action = $this->ownedProject->actionPlans()->create([
                        'title' => 'Bulk action '.Str::random(4),
                        'priority' => 'medium',
                        'status' => 'planned',
                    ]);
                    $payload['action_ids'] = [$action->id];
                }

                if ($scenario['name'] === 'projects.grant-checklists.destroy') {
                    $freshChecklist = ProjectGrantChecklist::query()->create([
                        'project_id' => $this->ownedProject->id,
                        'document_name' => 'Checklist delete '.Str::random(4),
                        'status' => 'todo',
                    ]);
                    $url = route($scenario['name'], [$this->ownedProject, $freshChecklist]);
                }

                $response = match ($scenario['method']) {
                    'GET' => $this->actingAs($user)->get($url),
                    'POST' => $this->actingAs($user)->post($url, $payload),
                    'PATCH' => $this->actingAs($user)->patch($url, $payload),
                    'DELETE' => $this->actingAs($user)->delete($url, $payload),
                    default => throw new \RuntimeException('Metodo non supportato nel test matrix.'),
                };

                $shouldAllow = in_array($role, $scenario['allowed'], true);

                if ($shouldAllow) {
                    $this->assertNotSame(
                        403,
                        $response->getStatusCode(),
                        "Atteso accesso consentito per ruolo {$role} su {$scenario['name']}, ricevuto 403."
                    );
                } else {
                    $response->assertForbidden();
                }
            }
        }
    }

    private function userByRole(string $role): User
    {
        return match ($role) {
            'admin' => $this->admin,
            'collaborator' => $this->collaborator,
            'client' => $this->clientUser,
            default => throw new \RuntimeException('Ruolo non supportato nel test matrix.'),
        };
    }
}
