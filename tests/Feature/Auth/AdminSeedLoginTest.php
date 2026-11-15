<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminSeedLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_l_admin_seminato_con_password_configurata_accede(): void
    {
        config([
            'fianca.admin.email' => 'admin.seed@example.com',
            'fianca.admin.password' => 'password-configurata-123',
        ]);

        $this->seed(AdminUserSeeder::class);

        $response = $this->post('/login', [
            'email' => 'admin.seed@example.com',
            'password' => 'password-configurata-123',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));

        $admin = User::query()->where('email', 'admin.seed@example.com')->firstOrFail();
        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertFalse($admin->must_change_password);
    }

    public function test_senza_password_configurata_ne_genera_una_e_obbliga_il_cambio(): void
    {
        config([
            'fianca.admin.email' => 'admin.generato@example.com',
            'fianca.admin.password' => null,
        ]);

        $this->seed(AdminUserSeeder::class);

        $admin = User::query()->where('email', 'admin.generato@example.com')->firstOrFail();

        $this->assertTrue($admin->must_change_password);

        // La vecchia password di default non deve funzionare piu.
        $this->assertFalse(Hash::check('Pan4aAdmin!2026', $admin->password));
    }

    public function test_la_vecchia_password_di_default_non_esiste_piu_nel_codice(): void
    {
        $seeder = file_get_contents(base_path('database/seeders/AdminUserSeeder.php'));

        $this->assertStringNotContainsString('Pan4aAdmin', $seeder);
        $this->assertStringNotContainsString('@pan4a.it', $seeder);
    }

    public function test_il_seeder_non_sovrascrive_la_password_di_un_admin_esistente(): void
    {
        config([
            'fianca.admin.email' => 'admin.esistente@example.com',
            'fianca.admin.password' => 'password-nuova-dal-env-123',
        ]);

        $esistente = User::factory()->admin()->create([
            'email' => 'admin.esistente@example.com',
            'password' => Hash::make('password-scelta-dall-utente-999'),
        ]);

        $this->seed(AdminUserSeeder::class);

        $esistente->refresh();

        $this->assertTrue(Hash::check('password-scelta-dall-utente-999', $esistente->password));
        $this->assertFalse(Hash::check('password-nuova-dal-env-123', $esistente->password));
        $this->assertSame(1, User::query()->where('email', 'admin.esistente@example.com')->count());
    }

    public function test_il_seeder_ripristina_il_ruolo_admin_se_e_stato_perso(): void
    {
        config([
            'fianca.admin.email' => 'admin.senza.ruolo@example.com',
            'fianca.admin.password' => 'password-configurata-123',
        ]);

        $utente = User::factory()->withoutRole()->create([
            'email' => 'admin.senza.ruolo@example.com',
        ]);

        $this->seed(AdminUserSeeder::class);

        $this->assertSame(UserRole::Admin, $utente->refresh()->role);
    }

    public function test_senza_email_configurata_non_crea_nessun_utente(): void
    {
        config([
            'fianca.admin.email' => null,
            'fianca.admin.password' => 'password-configurata-123',
        ]);

        $this->seed(AdminUserSeeder::class);

        $this->assertSame(0, User::query()->count());
    }
}
