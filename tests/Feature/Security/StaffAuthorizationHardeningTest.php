<?php

namespace Tests\Feature\Security;

use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\GrantProgram;
use App\Models\MessageThread;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Permessi dello staff irrobustiti dopo il test di sicurezza del 20/12/2026:
 * un operatore non deve agire oltre i clienti assegnati né riscrivere il
 * catalogo bandi (che è gestito dagli amministratori).
 */
class StaffAuthorizationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(string $nome): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
        ]);
    }

    public function test_l_operatore_non_riscrive_un_bando_dal_modulo_progetto(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $assegnato = $this->cliente('Assegnata');
        $editor->assignedClients()->attach($assegnato->id);

        $bando = GrantProgram::query()->create([
            'name' => 'Bando ufficiale',
            'slug' => 'bando-ufficiale',
            'description' => 'descrizione originale',
            'is_active' => true,
        ]);
        $progetto = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $assegnato->id,
            'name' => 'Commessa',
        ]);

        $this->actingAs($editor)->patch(route('projects.update', $progetto), [
            'client_id' => $assegnato->id,
            'name' => 'Commessa',
            'grant_reference_id' => $bando->id,
            'new_grant_description' => 'DIROTTATO',
            'new_grant_drive_folder_id' => 'CARTELLA-OPERATORE',
        ])->assertRedirect();

        $bando->refresh();
        $this->assertSame('descrizione originale', $bando->description);
        $this->assertNull($bando->google_drive_folder_id);
    }

    public function test_l_amministratore_invece_aggiorna_il_bando(): void
    {
        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $cliente = $this->cliente('Cliente');
        $bando = GrantProgram::query()->create(['name' => 'B', 'slug' => 'b', 'description' => 'prima', 'is_active' => true]);
        $progetto = Project::query()->create(['tenant_id' => 'default', 'client_id' => $cliente->id, 'name' => 'C']);

        $this->actingAs($admin)->patch(route('projects.update', $progetto), [
            'client_id' => $cliente->id,
            'name' => 'C',
            'grant_reference_id' => $bando->id,
            'new_grant_description' => 'dopo',
        ])->assertRedirect();

        $this->assertSame('dopo', $bando->refresh()->description);
    }

    public function test_l_operatore_non_apre_conversazioni_con_un_cliente_non_assegnato(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $assegnato = $this->cliente('Assegnata');
        $editor->assignedClients()->attach($assegnato->id);
        $altro = $this->cliente('Non assegnata');

        $this->actingAs($editor)->post(route('threads.store'), [
            'client_id' => $altro->id,
            'body' => 'Cambiate IBAN in IT00...',
        ])->assertForbidden();

        $this->assertSame(0, MessageThread::withoutGlobalScopes()->where('client_id', $altro->id)->count());
    }

    public function test_la_partecipazione_verso_un_cliente_non_assegnato_non_viene_collegata(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $assegnato = $this->cliente('Assegnata');
        $editor->assignedClients()->attach($assegnato->id);
        $altro = $this->cliente('Non assegnata');

        $this->actingAs($editor)->post("/clients/{$assegnato->id}/scheda/partecipazioni", [
            'participated_name' => 'Spiata',
            'participated_client_id' => $altro->id,
            'ownership_percent' => 100,
            'has_control' => 1,
            'direction' => 'out',
        ])->assertRedirect();

        // La proprietà di sicurezza: nessun collegamento verso il cliente non
        // assegnato (il cui bilancio aggregato sarebbe altrimenti leggibile).
        $this->assertSame(0, ClientParticipation::withoutGlobalScopes()
            ->where('participated_client_id', $altro->id)->count());
    }
}
