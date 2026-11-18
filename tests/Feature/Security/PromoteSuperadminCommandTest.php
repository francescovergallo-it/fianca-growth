<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Il primo superadmin, e l'ultimo.
 */
class PromoteSuperadminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_promuove_un_admin_a_superadmin(): void
    {
        $user = User::factory()->admin()->create(['email' => 'capo@example.test']);

        $this->artisan('fianca:promote-superadmin', ['email' => 'capo@example.test'])
            ->expectsConfirmation('Procedo?', 'yes')
            ->assertSuccessful();

        $this->assertSame(UserRole::Superadmin, $user->refresh()->role);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_changed']);
    }

    public function test_senza_conferma_non_cambia_niente(): void
    {
        $user = User::factory()->admin()->create(['email' => 'capo@example.test']);

        $this->artisan('fianca:promote-superadmin', ['email' => 'capo@example.test'])
            ->expectsConfirmation('Procedo?', 'no')
            ->assertSuccessful();

        $this->assertSame(UserRole::Admin, $user->refresh()->role);
    }

    public function test_un_email_sconosciuta_fallisce(): void
    {
        $this->artisan('fianca:promote-superadmin', ['email' => 'nessuno@example.test'])
            ->assertFailed();
    }

    public function test_l_ultimo_superadmin_non_si_revoca(): void
    {
        /*
         * Il caso che il comando esiste per evitare.
         *
         * Revocare l'ultimo superadmin lascerebbe la piattaforma senza
         * nessuno che possa nominarne un altro dall'interfaccia: si
         * rientrerebbe solo da riga di comando, e chi scopre il problema
         * potrebbe non avere accesso al server.
         */
        $unico = User::factory()->superadmin()->create(['email' => 'unico@example.test']);

        $this->artisan('fianca:promote-superadmin', ['email' => 'unico@example.test', '--revoke' => true])
            ->assertFailed();

        $this->assertSame(UserRole::Superadmin, $unico->refresh()->role);
    }

    public function test_con_due_superadmin_la_revoca_passa(): void
    {
        $primo = User::factory()->superadmin()->create(['email' => 'primo@example.test']);
        User::factory()->superadmin()->create(['email' => 'secondo@example.test']);

        $this->artisan('fianca:promote-superadmin', ['email' => 'primo@example.test', '--revoke' => true])
            ->expectsConfirmation('Procedo?', 'yes')
            ->assertSuccessful();

        $this->assertSame(UserRole::Admin, $primo->refresh()->role);
    }

    public function test_un_ruolo_gia_corretto_non_fa_niente(): void
    {
        User::factory()->superadmin()->create(['email' => 'capo@example.test']);

        // Nessuna conferma attesa: il comando esce prima di chiederla.
        $this->artisan('fianca:promote-superadmin', ['email' => 'capo@example.test'])
            ->assertSuccessful();
    }
}
