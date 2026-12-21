<?php

namespace Tests\Feature\Security;

use App\Console\Commands\HubRevocations;
use App\Console\Commands\HubSyncRegistry;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Growth agganciato all'hub con la logica di Contract: un'installazione per
 * cliente con la credenziale nel .env, le persone create sul cruscotto
 * FIANCA, qui solo ruolo e azienda.
 */
class HubInstallationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, array{0: int, 1: array<string, mixed>}> */
    private array $risposte = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => 'https://hub.prova',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
            'fianca.hub.installazione' => 'fianca_ins_prova',
        ]);

        // `routes/auth.php` sceglie le rotte all'avvio: si ricaricano con
        // l'interruttore acceso.
        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection);
        $router->middleware('web')->group(base_path('routes/web.php'));
        $router->getRoutes()->refreshNameLookups();

        $this->admin = User::factory()->admin()->create(['hub_utente_id' => 7]);

        Http::fake(function (HttpRequest $r) {
            foreach ($this->risposte as $percorso => [$stato, $corpo]) {
                if (str_contains($r->url(), $percorso)) {
                    return Http::response($corpo, $stato);
                }
            }

            return Http::response(['errore' => 'non prevista'], 404);
        });
        Mail::fake();
    }

    private function comeAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['hub' => [
            'access_token' => 'gettone-admin',
            'refresh_token' => 'r',
            'scade_at' => now()->addHour()->getTimestamp(),
            'verificato_at' => now()->getTimestamp(),
            'acceso_at' => now()->getTimestamp(),
            'amministratore' => true,
        ]]);
    }

    // ------------------------------------------------------------------
    // Le persone si creano sul cruscotto FIANCA
    // ------------------------------------------------------------------

    public function test_lo_staff_non_si_crea_da_growth(): void
    {
        // Lo staff vive sull'hub: creazione diretta e invito con un ruolo di
        // staff restano bloccati da Growth, anche con l'hub acceso. (I clienti
        // finali invece ora si invitano da Growth: vedi ClientiLocaliTest.)
        $this->comeAdmin()->get(route('users.create'))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('error');

        $this->comeAdmin()->post(route('users.store'), [
            'name' => 'Mario', 'email' => 'mario@studio.it', 'role' => 'editor',
        ])->assertRedirect(route('users.index'));

        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'mario@studio.it', 'role' => 'editor',
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('users', ['email' => 'mario@studio.it']);
        $this->assertDatabaseMissing('user_invitations', ['email' => 'mario@studio.it']);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_da_growth_si_assegnano_ruolo_e_azienda_senza_chiamare_l_hub(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);

        $this->comeAdmin()->put(route('users.update', $mario), [
            'name' => $mario->name,
            'email' => $mario->email,
            'role' => 'supervisor',
        ])->assertRedirect(route('users.index'));

        $this->assertSame(UserRole::Supervisor, $mario->refresh()->role);
        Http::assertNothingSent();
    }

    public function test_togliere_l_accesso_si_fa_su_fianca(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);

        $this->comeAdmin()->delete(route('users.destroy', $mario))->assertSessionHas('error');

        $this->assertNotNull(User::query()->find($mario->id));
    }

    public function test_la_pagina_utenti_manda_alle_persone_su_fianca(): void
    {
        $this->comeAdmin()->get(route('users.index'))
            ->assertInertia(fn ($p) => $p->where('hubAccesso.persone', 'https://hub.prova/cruscotto/persone'));
    }

    // ------------------------------------------------------------------
    // Revoche
    // ------------------------------------------------------------------

    public function test_le_revoche_chiudono_le_sessioni_e_spostano_il_segnalibro(): void
    {
        $mario = User::factory()->editor()->create(['hub_utente_id' => 42]);
        $this->risposte['/api/revoche'] = [200, ['utenti' => [42, 999], 'adesso' => '2026-11-29T12:00:00Z', 'finestra_giorni' => 30]];

        $this->artisan('fianca:hub-revoche')->assertSuccessful();

        $this->assertNotNull($mario->refresh()->sessioni_valide_da);
        $this->assertNull($this->admin->refresh()->sessioni_valide_da);
        $this->assertSame('2026-11-29T12:00:00Z', Cache::get(HubRevocations::SEGNALIBRO));
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Installazione-Token', 'fianca_ins_prova')
            && ! $r->hasHeader('Authorization'));

        $this->artisan('fianca:hub-revoche')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'dopo=2026-11-29T12'));
    }

    public function test_una_sessione_revocata_torna_al_login(): void
    {
        $this->admin->forceFill(['sessioni_valide_da' => now()->addSecond()])->save();

        $this->comeAdmin()->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_senza_credenziale_le_revoche_non_si_leggono(): void
    {
        config(['fianca.hub.installazione' => null]);

        $this->artisan('fianca:hub-revoche')->assertSuccessful();
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Anagrafica e cliente dell'installazione
    // ------------------------------------------------------------------

    public function test_l_anagrafica_lega_lo_studio_e_dice_di_chi_e_l_installazione(): void
    {
        $this->risposte['/api/cliente/anagrafica'] = [200, [
            'id' => 12, 'ragione_sociale' => 'Studio Masini Srl', 'partita_iva' => '01234567890',
        ]];

        $this->artisan('fianca:hub-sincronizza')->assertSuccessful();

        $studio = Tenant::query()->find('default');
        $this->assertSame(12, (int) $studio->hub_cliente_id);
        $this->assertSame('Studio Masini Srl', $studio->name);
        $this->assertSame(12, Cache::get(HubSyncRegistry::CLIENTE));
    }

    public function test_entra_solo_chi_lavora_per_il_cliente_dell_installazione(): void
    {
        config(['fianca.hub.cliente_id' => 12]);
        auth()->logout();

        $this->risposte['/api/auth/login'] = [200, ['access_token' => 'g', 'refresh_token' => 'r', 'expires_in' => 3600]];
        $this->risposte['/api/auth/io'] = [200, ['id' => 99, 'email' => 'altro@concorrente.it', 'nome' => 'Altro',
            'staff' => false, 'amministratore' => false, 'cliente_id' => 55, 'cliente' => ['id' => 55, 'ragione_sociale' => 'Altra Srl']]];
        $this->risposte['/api/licenza/verifica'] = [200, ['autorizzato' => true, 'abilitato' => true, 'ruolo' => 'admin']];

        $this->post('/login', ['email' => 'altro@concorrente.it', 'password' => 'x'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'altro@concorrente.it']);
        $this->assertStringContainsString('altra azienda', session('errors')->first('email'));
    }
}
