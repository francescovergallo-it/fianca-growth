<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Mail\AccountSetupMail;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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

    public function test_l_utente_creato_riceve_il_link_e_sceglie_la_password_da_solo(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('users.store'), [
                'name' => 'Serena',
                'email' => 'serena@example.com',
                // Una password mandata dal modulo non deve contare.
                'password' => 'password-scelta-dall-admin',
                'role' => 'admin',
            ])
            ->assertRedirect(route('users.index'));

        $serena = User::query()->where('email', 'serena@example.com')->firstOrFail();
        $this->assertFalse(Hash::check('password-scelta-dall-admin', $serena->password));

        $url = null;
        Mail::assertSent(AccountSetupMail::class, function (AccountSetupMail $mail) use (&$url): bool {
            $url = $mail->url;

            return $mail->hasTo('serena@example.com') && $mail->welcome;
        });

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->assertSame('1', $query['attivazione']);

        auth()->logout();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Auth/ResetPassword')
            ->where('setup', true));

        $this->post(route('password.store'), [
            'token' => $token,
            'email' => 'serena@example.com',
            'setup' => true,
            'password' => 'La-mia-password-123',
            'password_confirmation' => 'La-mia-password-123',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('La-mia-password-123', $serena->refresh()->password));
    }

    public function test_il_link_dello_studio_non_vale_come_reimpostazione_normale(): void
    {
        Mail::fake();
        $editor = User::factory()->editor()->create();

        $this->actingAs($this->admin)
            ->post(route('users.password-link', $editor))
            ->assertRedirect();

        $url = null;
        Mail::assertSent(AccountSetupMail::class, function (AccountSetupMail $mail) use (&$url): bool {
            $url = $mail->url;

            return ! $mail->welcome;
        });
        $token = basename((string) parse_url($url, PHP_URL_PATH));

        auth()->logout();

        // Senza il segno del link dello studio il token va cercato fra le
        // reimpostazioni normali, e lì non c'è.
        $this->post(route('password.store'), [
            'token' => $token,
            'email' => $editor->email,
            'password' => 'Nuova-password-456',
            'password_confirmation' => 'Nuova-password-456',
        ])->assertSessionHasErrors('email');
    }

    public function test_modificare_un_utente_non_cambia_la_password(): void
    {
        $editor = User::factory()->editor()->create(['password' => Hash::make('quella-di-prima-123')]);

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'password' => 'password-temporanea-123',
                'role' => 'editor',
                'assigned_client_ids' => [$this->clientA->id],
            ])
            ->assertRedirect(route('users.index'));

        $this->assertTrue(Hash::check('quella-di-prima-123', $editor->refresh()->password));
        $this->assertFalse((bool) $editor->must_change_password);
    }

    public function test_solo_l_amministratore_manda_il_link(): void
    {
        Mail::fake();
        $editor = User::factory()->editor()->create();
        $altro = User::factory()->editor()->create();

        $this->actingAs($editor)
            ->post(route('users.password-link', $altro))
            ->assertForbidden();

        Mail::assertNothingSent();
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
