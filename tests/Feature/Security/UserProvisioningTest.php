<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Creazione utenti dal pannello admin, assegnazione dei clienti e cambio
 * password obbligatorio.
 */
class UserProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private Client $clientA;

    private Client $clientB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->clientA = $this->makeClient('Azienda A');
        $this->clientB = $this->makeClient('Azienda B');
        $this->admin = User::factory()->admin()->create();
    }

    public function test_l_admin_crea_un_editor_con_i_clienti_assegnati(): void
    {
        $this->actingAs($this->admin)
            ->post(route('users.store'), [
                'name' => 'Serena',
                'email' => 'serena@example.com',
                'password' => 'password-robusta-123',
                'role' => 'editor',
                'assigned_client_ids' => [$this->clientA->id],
            ])
            ->assertRedirect(route('users.index'));

        $editor = User::query()->where('email', 'serena@example.com')->firstOrFail();

        $this->assertSame(UserRole::Editor, $editor->role);
        $this->assertSame([$this->clientA->id], $editor->assignedClients()->pluck('clients.id')->all());
        $this->assertNull($editor->client_id);
    }

    public function test_modificare_le_assegnazioni_sostituisce_l_elenco(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'password' => '',
                'role' => 'editor',
                'assigned_client_ids' => [$this->clientB->id],
            ])
            ->assertRedirect(route('users.index'));

        $this->assertSame([$this->clientB->id], $editor->refresh()->assignedClients()->pluck('clients.id')->all());
    }

    public function test_cambiando_ruolo_ad_admin_le_assegnazioni_vengono_rimosse(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach([$this->clientA->id, $this->clientB->id]);

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'password' => '',
                'role' => 'admin',
            ])
            ->assertRedirect(route('users.index'));

        $editor->refresh();

        $this->assertSame(UserRole::Admin, $editor->role);
        $this->assertSame([], $editor->assignedClients()->pluck('clients.id')->all());
    }

    public function test_un_utente_cliente_richiede_l_azienda(): void
    {
        $this->actingAs($this->admin)
            ->post(route('users.store'), [
                'name' => 'Cliente senza azienda',
                'email' => 'orfano@example.com',
                'password' => 'password-robusta-123',
                'role' => 'client',
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertDatabaseMissing('users', ['email' => 'orfano@example.com']);
    }

    public function test_reimpostare_la_password_obbliga_l_utente_a_cambiarla(): void
    {
        $editor = User::factory()->editor()->create();
        $editor->assignedClients()->attach($this->clientA->id);

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'password' => 'password-temporanea-123',
                'role' => 'editor',
                'assigned_client_ids' => [$this->clientA->id],
            ])
            ->assertRedirect(route('users.index'));

        $this->assertTrue($editor->refresh()->must_change_password);
    }

    public function test_chi_deve_cambiare_password_non_naviga(): void
    {
        $user = User::factory()->editor()->create([
            'must_change_password' => true,
        ]);

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('password.change'));
        $this->actingAs($user)->get(route('projects.index'))->assertRedirect(route('password.change'));
        $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('password.change'));

        $this->actingAs($user)->get(route('password.change'))->assertOk();
    }

    public function test_dopo_il_cambio_password_si_torna_a_navigare(): void
    {
        $user = User::factory()->editor()->create([
            'password' => bcrypt('password-temporanea-123'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user)
            ->put(route('password.update'), [
                'current_password' => 'password-temporanea-123',
                'password' => 'password-definitiva-456',
                'password_confirmation' => 'password-definitiva-456',
            ])
            ->assertRedirect(route('dashboard'));

        $this->assertFalse($user->refresh()->must_change_password);

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_il_cambio_password_richiede_quella_attuale(): void
    {
        $user = User::factory()->editor()->create([
            'password' => bcrypt('password-temporanea-123'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user)
            ->put(route('password.update'), [
                'current_password' => 'sbagliata',
                'password' => 'password-definitiva-456',
                'password_confirmation' => 'password-definitiva-456',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue($user->refresh()->must_change_password);
    }

    public function test_un_editor_non_accede_al_pannello_utenti(): void
    {
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)->get(route('users.index'))->assertForbidden();
        $this->actingAs($editor)->get(route('users.create'))->assertForbidden();
        $this->actingAs($editor)
            ->put(route('users.update', $editor), [
                'name' => 'Promosso',
                'email' => $editor->email,
                'password' => '',
                'role' => 'admin',
            ])
            ->assertForbidden();

        $this->assertSame(UserRole::Editor, $editor->refresh()->role);
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }
}
