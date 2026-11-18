<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * I sei ruoli e i gruppi che li raccolgono.
 *
 * Il test che conta più degli altri è `nessuna_rotta_elenca_i_ruoli_a_mano`:
 * finché le rotte dichiarano un gruppo, aggiungere un ruolo è una riga
 * nell'enum. Il giorno in cui qualcuno riscrive `role:admin,editor` quel test
 * fallisce — ed è l'unico modo di accorgersene, perché una lista dimenticata
 * non dà errore: cambia soltanto chi entra.
 */
class RoleGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function makeClient(string $name = 'Azienda'): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    // ------------------------------------------------------------------
    // I gruppi
    // ------------------------------------------------------------------

    public function test_i_gruppi_contengono_i_ruoli_attesi(): void
    {
        $this->assertSame(
            ['superadmin', 'admin', 'supervisor', 'editor', 'viewer'],
            UserRole::group('staff')
        );

        $this->assertSame(
            ['superadmin', 'admin', 'supervisor', 'editor'],
            UserRole::group('write')
        );

        $this->assertSame(['superadmin', 'admin'], UserRole::group('admin'));
        $this->assertSame(['client'], UserRole::group('client'));
    }

    public function test_un_gruppo_inesistente_solleva_invece_di_negare_in_silenzio(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // Il nome di un ruolo non è il nome di un gruppo: se passasse, la
        // rotta sarebbe protetta da un elenco di uno, e nessuno lo saprebbe.
        UserRole::group('editor');
    }

    public function test_nessuna_rotta_elenca_i_ruoli_a_mano(): void
    {
        $ammessi = ['staff', 'write', 'admin', 'client'];
        $colpevoli = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'role:')) {
                    continue;
                }

                foreach (explode(',', substr($middleware, 5)) as $token) {
                    if (! in_array($token, $ammessi, true)) {
                        $colpevoli[] = sprintf('%s -> role:%s', $route->uri(), $token);
                    }
                }
            }
        }

        $this->assertSame([], $colpevoli, implode("\n", [
            'Queste rotte elencano ruoli invece di dichiarare un gruppo.',
            'Usa role:staff, role:write, role:admin o role:client — i ruoli',
            'di ogni gruppo stanno in App\Enums\UserRole.',
            ...$colpevoli,
        ]));
    }

    // ------------------------------------------------------------------
    // Il supervisore
    // ------------------------------------------------------------------

    public function test_il_supervisore_vede_tutto_il_portafoglio_senza_assegnazioni(): void
    {
        $this->makeClient('Prima');
        $this->makeClient('Seconda');

        $supervisore = User::factory()->supervisor()->create();

        // null = nessun limite. È la differenza che conta: un array vuoto
        // vorrebbe dire «nessun cliente», e per il ruolo che verifica il
        // lavoro degli altri sarebbe il contrario di quello che serve.
        $this->assertNull($supervisore->visibleClientIds());
        $this->assertTrue($supervisore->canWrite());
        $this->assertTrue($supervisore->isStaff());
    }

    public function test_il_supervisore_entra_nelle_pagine_di_lavoro(): void
    {
        $supervisore = User::factory()->supervisor()->create();

        $this->actingAs($supervisore)
            ->get(route('clients.index'))
            ->assertOk();
    }

    public function test_il_supervisore_non_gestisce_gli_utenti(): void
    {
        $supervisore = User::factory()->supervisor()->create();

        // Vede e corregge le pratiche, non distribuisce gli accessi: sono due
        // poteri diversi e il secondo resta all'amministratore.
        $this->actingAs($supervisore)
            ->get(route('users.index'))
            ->assertForbidden();

        $this->assertFalse($supervisore->canAdminister());
    }

    public function test_il_supervisore_deve_usare_il_secondo_fattore(): void
    {
        // La regola è «chi scrive sui dati dei clienti»: il supervisore
        // scrive, quindi ci rientra.
        $this->assertTrue(UserRole::Supervisor->requiresTwoFactor());
        $this->assertFalse(UserRole::Viewer->requiresTwoFactor());
        $this->assertFalse(UserRole::Client->requiresTwoFactor());
    }

    // ------------------------------------------------------------------
    // Il superadmin
    // ------------------------------------------------------------------

    public function test_il_superadmin_entra_dove_entra_l_admin(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->get(route('users.index'))
            ->assertOk();

        $this->assertTrue($superadmin->canAdminister());

        // `isAdmin()` è la verifica di UN ruolo, non di «può tutto»: se
        // tornasse true qui, chiunque la usasse per distinguere i due ruoli
        // non li distinguerebbe più.
        $this->assertFalse($superadmin->isAdmin());
    }

    public function test_un_admin_non_puo_creare_un_superadmin(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertNotContains('superadmin', UserRole::assignableValuesFor(UserRole::Admin));
        $this->assertContains('superadmin', UserRole::assignableValuesFor(UserRole::Superadmin));

        // Il limite sta nella convalida, non nella tendina: una richiesta
        // scritta a mano salta l'interfaccia.
        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'Nuovo',
                'email' => 'nuovo@example.test',
                'password' => 'Password-molto-lunga-1',
                'role' => 'superadmin',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'nuovo@example.test']);
    }

    public function test_un_admin_non_puo_creare_un_superadmin_per_invito(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('users.invitations.store'), [
                'email' => 'invitato@example.test',
                'role' => 'superadmin',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('user_invitations', ['email' => 'invitato@example.test']);
    }

    public function test_un_admin_non_mette_le_mani_sull_utente_superadmin(): void
    {
        $admin = User::factory()->admin()->create();
        $superadmin = User::factory()->superadmin()->create(['email' => 'super@example.test']);

        /*
         * È la porta sul retro che questa fase chiude.
         *
         * L'admin non può assegnarsi il ruolo superadmin, ma senza questo
         * controllo potrebbe modificare l'utente superadmin che esiste già —
         * cambiargli l'email, reimpostargli la password — ed entrare da lì.
         */
        $this->actingAs($admin)
            ->put(route('users.update', $superadmin), [
                'name' => 'Dirottato',
                'email' => 'admin-cattivo@example.test',
                'role' => 'superadmin',
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->delete(route('users.destroy', $superadmin))
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['email' => 'super@example.test']);
    }

    public function test_il_superadmin_modifica_un_altro_superadmin(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $collega = User::factory()->superadmin()->create(['email' => 'collega@example.test']);

        $this->actingAs($superadmin)
            ->put(route('users.update', $collega), [
                'name' => 'Collega aggiornato',
                'email' => 'collega@example.test',
                'role' => 'superadmin',
            ])
            ->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', ['name' => 'Collega aggiornato']);
    }

    // ------------------------------------------------------------------
    // Perimetri che non cambiano
    // ------------------------------------------------------------------

    public function test_operatore_e_visualizzatore_restano_legati_alle_assegnazioni(): void
    {
        $visibile = $this->makeClient('Assegnata');
        $this->makeClient('Non assegnata');

        $operatore = User::factory()->editor()->create();
        $operatore->assignedClients()->attach($visibile->id);

        $this->assertSame([$visibile->id], $operatore->visibleClientIds());
        $this->assertTrue(UserRole::Editor->isScopedToAssignments());
        $this->assertTrue(UserRole::Viewer->isScopedToAssignments());
        $this->assertFalse(UserRole::Supervisor->isScopedToAssignments());
    }

    public function test_il_cliente_non_entra_nelle_pagine_interne(): void
    {
        $client = $this->makeClient();
        $utente = User::factory()->clientUser($client->id)->create();

        $this->actingAs($utente)
            ->get(route('clients.index'))
            ->assertForbidden();
    }

    public function test_le_etichette_sono_in_italiano_e_i_valori_in_inglese(): void
    {
        // Rinominare i valori avrebbe voluto dire riscrivere le stringhe
        // `role:` in tutte le rotte: il nome visibile cambia, il valore no.
        $this->assertSame('editor', UserRole::Editor->value);
        $this->assertSame('Operatore', UserRole::Editor->label());
        $this->assertSame('viewer', UserRole::Viewer->value);
        $this->assertSame('Visualizzatore', UserRole::Viewer->label());
        $this->assertSame('Supervisore', UserRole::Supervisor->label());
        $this->assertSame('Superamministratore', UserRole::Superadmin->label());
    }
}
