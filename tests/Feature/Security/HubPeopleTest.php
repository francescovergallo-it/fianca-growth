<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Le persone con l'accesso dall'hub: l'invito lo manda l'hub, il ruolo
 * resta di Growth ma si scrive anche sull'abilitazione, togliere qualcuno
 * spegne l'abilitazione al modulo.
 */
class HubPeopleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array{0: int, 1: array<string, mixed>} */
    private array $risposta = [201, ['id' => 42, 'gia_esisteva' => false, 'invito_inviato' => true, 'gia_attiva' => false]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => 'https://hub.prova',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
        ]);

        $this->admin = User::factory()->admin()->create(['hub_utente_id' => 7]);

        Http::fake(fn () => Http::response($this->risposta[1], $this->risposta[0]));
        Mail::fake();
    }

    private function comeAdmin(bool $amministratoreHub = true): static
    {
        return $this->actingAs($this->admin)->withSession(['hub' => [
            'access_token' => 'gettone-admin',
            'refresh_token' => 'r',
            'scade_at' => now()->addHour()->getTimestamp(),
            'verificato_at' => now()->getTimestamp(),
            'amministratore' => $amministratoreHub,
        ]]);
    }

    public function test_creare_un_utente_lo_invita_sull_hub_senza_password(): void
    {
        $this->comeAdmin()->post(route('users.store'), [
            'name' => 'Mario Rossi',
            'email' => 'mario@studio.it',
            'role' => 'editor',
        ])->assertRedirect(route('users.index'));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/cliente/utenti')
            && $r['nome'] === 'Mario Rossi' && $r['email'] === 'mario@studio.it' && $r['ruolo'] === 'editor'
            && $r->hasHeader('Authorization', 'Bearer gettone-admin'));

        $mario = User::withoutGlobalScopes()->where('hub_utente_id', 42)->firstOrFail();
        $this->assertNull($mario->password);
        $this->assertSame(UserRole::Editor, $mario->role);
        // L'email con il link la manda l'hub, non Growth.
        Mail::assertNothingSent();
    }

    public function test_l_invito_di_un_cliente_porta_la_sua_azienda(): void
    {
        $azienda = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Rossi Srl', 'company_size' => 'micro']);

        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'titolare@rossi.it',
            'role' => 'client',
            'client_id' => $azienda->id,
        ])->assertRedirect();

        $cliente = User::withoutGlobalScopes()->where('hub_utente_id', 42)->firstOrFail();
        $this->assertSame(UserRole::Client, $cliente->role);
        $this->assertSame($azienda->id, (int) $cliente->client_id);
    }

    public function test_chi_non_gestisce_le_persone_sull_hub_riceve_la_frase_giusta(): void
    {
        $this->risposta = [403, ['esito' => 'non_amministratore']];

        $this->comeAdmin(false)->post(route('users.store'), [
            'name' => 'Mario Rossi',
            'email' => 'mario@studio.it',
            'role' => 'editor',
        ])->assertSessionHasErrors('email');

        $this->assertStringContainsString('gestisce le persone', session('errors')->first('email'));
        $this->assertDatabaseMissing('users', ['email' => 'mario@studio.it']);
    }

    public function test_cambiare_ruolo_lo_scrive_sull_abilitazione(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);
        $this->risposta = [200, ['ok' => true]];

        $this->comeAdmin()->put(route('users.update', $mario), [
            'name' => $mario->name,
            'email' => $mario->email,
            'role' => 'supervisor',
        ])->assertRedirect(route('users.index'));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/cliente/utenti/42/abilitazione')
            && $r['ruolo'] === 'supervisor');
        $this->assertSame(UserRole::Supervisor, $mario->refresh()->role);
    }

    public function test_togliere_qualcuno_spegne_la_sua_abilitazione(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);
        $this->risposta = [200, ['ok' => true]];

        $this->comeAdmin()->delete(route('users.destroy', $mario))->assertRedirect(route('users.index'));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE'
            && str_ends_with($r->url(), '/api/cliente/utenti/42/abilitazione'));
    }

    public function test_il_link_per_la_password_rimanda_all_hub(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);

        $this->comeAdmin()->post(route('users.password-link', $mario))->assertSessionHasErrors('email');

        $this->assertStringContainsString('hub.prova/password/dimenticata', session('errors')->first('email'));
        Mail::assertNothingSent();
    }
}
