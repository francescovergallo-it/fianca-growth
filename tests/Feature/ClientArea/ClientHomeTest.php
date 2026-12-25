<?php

namespace Tests\Feature\ClientArea;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La home e la pratica dicono la stessa cosa, e quello che è successo davvero. */
class ClientHomeTest extends TestCase
{
    use RefreshDatabase;

    private User $person;

    private Client $client;

    private DocumentType $type;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda', 'company_size' => 'micro']);
        $this->person = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $this->type = DocumentType::query()->firstOrCreate(['code' => 'visura_prova'], ['name' => 'Visura di prova']);
        $program = GrantProgram::factory()->create(['window_closes_at' => now()->addDays(20)->toDateString()]);
        $program->documentRequirements()->create([
            'document_type_id' => $this->type->id, 'phase' => 'application', 'scope' => 'base', 'is_mandatory' => true, 'is_active' => true,
        ]);
        $this->application = app(GrantApplicationService::class)->create(['client_id' => $this->client->id, 'grant_program_id' => $program->id], $admin);
    }

    private function send(array $attributes): void
    {
        $document = ClientDocument::query()->create([
            'tenant_id' => 'default', 'client_id' => $this->client->id, 'document_type_id' => $this->type->id, 'title' => 'Visura',
            'disk' => 'local', 'path' => 'x.pdf', 'original_filename' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 1,
            'is_current' => true, 'version' => 1, ...$attributes,
        ]);
        $this->application->documents()->update(['client_document_id' => $document->id]);
    }

    public function test_ogni_pratica_dice_il_prossimo_passo_la_scadenza_e_a_che_punto_sono_i_documenti(): void
    {
        $this->actingAs($this->person)->get(route('client-area.index'))->assertInertia(fn ($page) => $page
            ->where('applications.0.next_step', 'Mandateci: Visura di prova.')
            ->where('applications.0.needs_client', true)
            ->where('applications.0.deadline.date', now()->addDays(20)->toDateString())
            ->where('applications.0.documents', ['total' => 1, 'accepted' => 0, 'in_review' => 0]));

        $this->send(['verification_status' => 'da_verificare']);
        $this->get(route('client-area.index'))->assertInertia(fn ($page) => $page
            ->where('applications.0.needs_client', false)
            ->where('applications.0.documents.in_review', 1)
            ->has('todo.documents', 0));
    }

    public function test_un_documento_da_sostituire_mostra_sempre_il_motivo(): void
    {
        foreach ([
            // Scritto dallo studio, non scritto, e scaduto senza che nessuno lo abbia toccato.
            [['verification_status' => 'rifiutato', 'verification_note' => 'È del 2019.'], 'È del 2019.'],
            [['verification_status' => 'rifiutato', 'verification_note' => null], ClientDocument::REJECTED_WITHOUT_REASON],
            [['verification_status' => 'verificato', 'expires_at' => now()->subDay()->toDateString()], now()->subDay()->format('d/m/Y')],
        ] as [$attributes, $reason]) {
            ClientDocument::query()->forceDelete();
            $this->send($attributes);
            $hasReason = fn (?string $text): bool => str_contains((string) $text, $reason);

            $this->actingAs($this->person)->get(route('client-area.index'))
                ->assertInertia(fn ($page) => $page->where('todo.documents.0.status_label', 'Da sostituire')->where('todo.documents.0.rejection_reason', $hasReason));
            $this->get(route('client-area.applications.show', $this->application->id))
                ->assertInertia(fn ($page) => $page->where('documents.0.needs_upload', true)->where('documents.0.rejection_reason', $hasReason));
            $this->get(route('client-area.documents.index'))
                ->assertInertia(fn ($page) => $page->where('documents.0.needs_replacement', true)->where('documents.0.rejection_reason', $hasReason));
        }
    }
}
