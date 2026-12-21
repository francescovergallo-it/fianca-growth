<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureHubSession;
use App\Mail\UserInvitationMail;
use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Clienti locali: la porta d'ingresso dei clienti finali dentro Growth, con
 * l'hub FIANCA acceso.
 *
 * Decisione del 21/12/2026: i clienti finali non fanno parte
 * dell'organizzazione, non stanno sull'hub, e si invitano e accedono da
 * Growth con una password locale. Lo staff resta sull'hub. Il confine è
 * `User::isLocalClient()` (ruolo client + nessuna identità hub + password),
 * verificato a ogni passaggio: questi test difendono proprio quel confine.
 */
class ClientiLocaliTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.prova';

    private User $admin;

    private Client $azienda;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => self::HUB,
            'fianca.hub.modulo_codice' => 'growth',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
            'fianca.hub.cliente_id' => 12,
        ]);

        // `routes/auth.php` sceglie le rotte all'avvio: si ricaricano con
        // l'interruttore acceso.
        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection);
        $router->middleware('web')->group(base_path('routes/web.php'));
        $router->getRoutes()->refreshNameLookups();

        Mail::fake();

        $this->admin = User::factory()->admin()->create(['hub_utente_id' => 7, 'tenant_id' => 'default']);
        $this->azienda = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Cliente Srl',
            'company_size' => 'micro',
            'province' => 'TA',
        ]);
    }

    private function comeAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['hub' => [
            'access_token' => 'gettone-admin',
            'scade_at' => now()->addHour()->getTimestamp(),
            'verificato_at' => now()->getTimestamp(),
            'acceso_at' => now()->getTimestamp(),
            'amministratore' => true,
        ]]);
    }

    private function clienteLocale(string $email = 'cliente@azienda.it', string $password = 'password-cliente'): User
    {
        return User::factory()->create([
            'email' => $email,
            'role' => UserRole::Client,
            'hub_utente_id' => null,
            'password' => Hash::make($password),
            'must_change_password' => false,
            'client_id' => $this->azienda->id,
            'tenant_id' => 'default',
        ]);
    }

    // ------------------------------------------------------------------
    // Invito e accettazione
    // ------------------------------------------------------------------

    public function test_il_cliente_si_invita_da_growth_con_l_hub_acceso(): void
    {
        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'nuovo@azienda.it',
            'role' => 'client',
            'client_id' => $this->azienda->id,
        ])->assertSessionHas('success', fn (string $m) => str_contains($m, 'Invito inviato'));

        $this->assertDatabaseHas('user_invitations', [
            'email' => 'nuovo@azienda.it',
            'role' => 'client',
            'client_id' => $this->azienda->id,
        ]);
        Mail::assertSent(UserInvitationMail::class);
    }

    public function test_un_invito_con_azienda_di_un_altro_studio_e_rifiutato(): void
    {
        $altroStudio = Tenant::query()->create(['id' => 'altro', 'name' => 'Altro Studio']);
        $aziendaAltrui = Client::query()->create([
            'tenant_id' => 'altro',
            'company_name' => 'Non Mia Srl',
            'company_size' => 'micro',
            'province' => 'BA',
        ]);

        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'tizio@azienda.it',
            'role' => 'client',
            'client_id' => $aziendaAltrui->id,
        ])->assertSessionHasErrors('client_id');

        $this->assertDatabaseMissing('user_invitations', ['email' => 'tizio@azienda.it']);
    }

    public function test_il_cliente_accetta_imposta_la_password_ed_entra(): void
    {
        $token = 'token-in-chiaro';
        $invito = UserInvitation::query()->create([
            'email' => 'cliente@azienda.it',
            'role' => UserRole::Client,
            'client_id' => $this->azienda->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
            'invited_by' => $this->admin->id,
        ]);

        $url = URL::temporarySignedRoute('invitations.accept', $invito->expires_at, [
            'invitation' => $invito->id, 'token' => $token,
        ]);

        $this->post($url, [
            'password' => 'Password-Cliente-1',
            'password_confirmation' => 'Password-Cliente-1',
        ])->assertRedirect(route('client-area.index'));

        $utente = User::query()->where('email', 'cliente@azienda.it')->firstOrFail();
        $this->assertTrue($utente->isLocalClient());
        $this->assertSame($this->azienda->id, (int) $utente->client_id);
        $this->assertAuthenticatedAs($utente);
    }

    public function test_un_invito_dello_staff_e_rifiutato_anche_in_accettazione(): void
    {
        // Un invito con ruolo di staff non deve poter aprire la porta locale,
        // nemmeno se la riga dell'invito esistesse già a database.
        $token = 'token-staff';
        $invito = UserInvitation::query()->create([
            'email' => 'operatore@studio.it',
            'role' => UserRole::Editor,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDay(),
            'invited_by' => $this->admin->id,
        ]);

        $url = URL::temporarySignedRoute('invitations.accept', $invito->expires_at, [
            'invitation' => $invito->id, 'token' => $token,
        ]);

        $this->post($url, [
            'password' => 'Password-Staff-1',
            'password_confirmation' => 'Password-Staff-1',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'operatore@studio.it']);
    }

    public function test_non_si_rispedisce_un_invito_dello_staff(): void
    {
        $invito = UserInvitation::query()->create([
            'email' => 'operatore@studio.it',
            'role' => UserRole::Editor,
            'token_hash' => hash('sha256', 'x'),
            'expires_at' => now()->addDay(),
            'invited_by' => $this->admin->id,
        ]);

        $this->comeAdmin()->post(route('users.invitations.resend', $invito))->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Accesso
    // ------------------------------------------------------------------

    public function test_il_cliente_locale_entra_con_la_password_locale(): void
    {
        $cliente = $this->clienteLocale();

        $this->post('/login', ['email' => $cliente->email, 'password' => 'password-cliente'])
            ->assertRedirect(route('client-area.index', absolute: false));

        $this->assertAuthenticatedAs($cliente);
        // L'accesso locale non deve toccare l'hub.
        Http::assertNothingSent();
    }

    public function test_il_cliente_locale_resta_dentro_e_non_passa_dall_hub(): void
    {
        $cliente = $this->clienteLocale();

        $this->actingAs($cliente)
            ->withSession([EnsureHubSession::ACCESSO_LOCALE_AT => now()->getTimestamp()])
            ->get(route('client-area.index'))
            ->assertOk();

        Http::assertNothingSent();
    }

    public function test_una_revoca_chiude_la_sessione_del_cliente_locale(): void
    {
        $cliente = $this->clienteLocale();
        $cliente->forceFill(['sessioni_valide_da' => now()->addMinute()])->save();

        $this->actingAs($cliente)
            ->withSession([EnsureHubSession::ACCESSO_LOCALE_AT => now()->subMinute()->getTimestamp()])
            ->get(route('client-area.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_l_accesso_di_emergenza_non_e_un_cliente_e_resta_soggetto_all_hub(): void
    {
        // L'utente id 1 in produzione: superadmin locale, hub_utente_id nullo,
        // password locale. NON è un cliente locale, quindi con l'hub acceso
        // resta soggetto a EnsureHubSession (e al secondo fattore): senza
        // gettone, la sua sessione si chiude. È il buco che il confine stretto
        // di isLocalClient() tiene chiuso.
        $emergenza = User::factory()->create([
            'role' => UserRole::Superadmin,
            'hub_utente_id' => null,
            'password' => Hash::make('x'),
        ]);

        $this->assertFalse($emergenza->isLocalClient());

        $this->actingAs($emergenza)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_un_utente_hub_non_entra_dalla_porta_locale(): void
    {
        // Utente dell'hub (hub_utente_id valorizzato, password nulla): non è un
        // cliente locale e non può autenticarsi in locale.
        $hub = User::factory()->create([
            'role' => UserRole::Client,
            'hub_utente_id' => 5,
            'password' => null,
            'client_id' => $this->azienda->id,
        ]);

        $this->assertFalse($hub->isLocalClient());
        $this->assertFalse(Auth::guard('web')->attempt([
            'email' => $hub->email,
            'password' => 'qualunque',
            'role' => UserRole::Client->value,
            'hub_utente_id' => null,
        ]));
    }

    // ------------------------------------------------------------------
    // Nessuna promozione a staff
    // ------------------------------------------------------------------

    public function test_un_cliente_locale_non_diventa_staff_da_utenti(): void
    {
        $cliente = $this->clienteLocale();

        $this->comeAdmin()->put(route('users.update', $cliente), [
            'name' => $cliente->name,
            'email' => $cliente->email,
            'role' => 'editor',
        ])->assertSessionHasErrors('role');

        $this->assertSame(UserRole::Client, $cliente->refresh()->role);
    }

    // ------------------------------------------------------------------
    // Aggancio all'hub
    // ------------------------------------------------------------------

    public function test_chi_c_era_prima_dell_hub_si_aggancia_e_perde_la_password_locale(): void
    {
        // L'aggancio per email (migrazione pre-hub) vale per chi NON è un
        // cliente locale: un cliente locale resta locale (lo smistamento del
        // login lo tiene sulla porta locale). Qui un vecchio admin con
        // password locale entra la prima volta dall'hub: la riga si aggancia,
        // la password locale si azzera e le sessioni locali si chiudono.
        $vecchio = User::factory()->create([
            'email' => 'serena@azienda.it',
            'role' => UserRole::Admin,
            'hub_utente_id' => null,
            'password' => Hash::make('vecchia'),
            'tenant_id' => 'default',
        ]);

        Http::fake(function (HttpRequest $r) {
            return match (true) {
                str_ends_with($r->url(), '/api/auth/login') => Http::response(['access_token' => 'g', 'refresh_token' => 'r', 'expires_in' => 3600]),
                str_ends_with($r->url(), '/api/auth/io') => Http::response([
                    'id' => 77, 'email' => 'serena@azienda.it', 'nome' => 'Serena',
                    'staff' => false, 'amministratore' => false,
                    'cliente_id' => 12, 'cliente' => ['id' => 12, 'ragione_sociale' => 'Studio Masini Srl'],
                ]),
                str_ends_with($r->url(), '/api/licenza/verifica') => Http::response(['autorizzato' => true, 'abilitato' => true, 'ruolo' => 'admin']),
                default => Http::response(['errore' => 'non prevista'], 404),
            };
        });

        $this->post('/login', ['email' => 'serena@azienda.it', 'password' => 'x'])->assertRedirect();

        $agganciato = User::withoutGlobalScopes()->where('hub_utente_id', 77)->firstOrFail();
        $this->assertSame($vecchio->id, $agganciato->id);
        $this->assertNull($agganciato->password);
        $this->assertNotNull($agganciato->sessioni_valide_da);
    }

    // ------------------------------------------------------------------
    // Recupero password (nuovo invito)
    // ------------------------------------------------------------------

    public function test_il_cliente_recupera_la_password_con_un_nuovo_invito(): void
    {
        $cliente = $this->clienteLocale('mario@azienda.it', 'vecchia-password');

        // Una seconda azienda seguita (p.es. FBA/DBR): il recupero password non
        // deve farla sparire.
        $altra = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Seconda Srl',
            'company_size' => 'micro',
            'province' => 'LE',
        ]);
        $cliente->companies()->sync([$this->azienda->id, $altra->id]);
        $aziendePrima = $cliente->companyIds();

        // Re-invito a chi ha già un accesso: il messaggio dice che serve solo a
        // rifare la password, non ad aggiungere un'azienda.
        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'mario@azienda.it',
            'role' => 'client',
            'client_id' => $this->azienda->id,
        ])->assertSessionHas('success', fn (string $m) => str_contains($m, 'rifargli la password'));

        $acceptUrl = null;
        Mail::assertSent(UserInvitationMail::class, function (UserInvitationMail $mail) use (&$acceptUrl) {
            $acceptUrl = $mail->acceptUrl;

            return true;
        });

        // L'accettazione è una richiesta guest (il cliente arriva dal link via
        // email, non da admin): si azzera l'autenticazione lasciata da comeAdmin.
        Auth::logout();
        $this->app['auth']->forgetGuards();

        $this->post($acceptUrl, [
            'password' => 'Nuova-Password-1',
            'password_confirmation' => 'Nuova-Password-1',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($cliente->fresh());

        // Nessun duplicato della stessa email: la riga esistente è stata
        // riattivata, non ne è nata una nuova.
        $this->assertSame(1, User::withoutGlobalScopes()->where('email', 'mario@azienda.it')->count());

        $cliente->refresh();
        // Sessioni vecchie chiuse, aziende conservate, azienda principale ferma.
        $this->assertNotNull($cliente->sessioni_valide_da);
        $this->assertEqualsCanonicalizing($aziendePrima, $cliente->companyIds());
        $this->assertSame($this->azienda->id, (int) $cliente->client_id);

        // La nuova password entra, la vecchia no.
        Auth::logout();
        $this->post('/login', ['email' => 'mario@azienda.it', 'password' => 'vecchia-password'])
            ->assertSessionHasErrors('email');
        Auth::logout();
        $this->post('/login', ['email' => 'mario@azienda.it', 'password' => 'Nuova-Password-1'])
            ->assertRedirect(route('client-area.index', absolute: false));
    }

    public function test_con_la_posta_in_solo_log_l_invito_si_rifiuta(): void
    {
        config(['mail.default' => 'log']);

        $this->comeAdmin()->post(route('users.invitations.store'), [
            'email' => 'nuovo@azienda.it',
            'role' => 'client',
            'client_id' => $this->azienda->id,
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('user_invitations', ['email' => 'nuovo@azienda.it']);
        Mail::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Eliminazione
    // ------------------------------------------------------------------

    public function test_l_admin_elimina_un_cliente_locale_ma_non_un_utente_hub(): void
    {
        $cliente = $this->clienteLocale('c@azienda.it');
        $invito = UserInvitation::query()->create([
            'email' => 'c@azienda.it',
            'role' => UserRole::Client,
            'client_id' => $this->azienda->id,
            'token_hash' => hash('sha256', 'z'),
            'expires_at' => now()->addDay(),
            'invited_by' => $this->admin->id,
        ]);

        $this->comeAdmin()->delete(route('users.destroy', $cliente))
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $cliente->id]);
        // L'invito pendente per la sua email è revocato: niente rientro.
        $this->assertNotNull($invito->refresh()->revoked_at);

        // Un utente dell'hub non si elimina da Growth.
        $hub = User::factory()->create([
            'role' => UserRole::Client,
            'hub_utente_id' => 9,
            'password' => null,
            'client_id' => $this->azienda->id,
        ]);
        $this->comeAdmin()->delete(route('users.destroy', $hub))->assertSessionHas('error');
        $this->assertDatabaseHas('users', ['id' => $hub->id]);
    }

    // ------------------------------------------------------------------
    // Cambio password locale
    // ------------------------------------------------------------------

    public function test_il_cliente_locale_cambia_la_password_e_chiude_le_altre_sessioni(): void
    {
        $cliente = $this->clienteLocale('p@azienda.it', 'vecchia-password');

        $this->actingAs($cliente)
            ->withSession([EnsureHubSession::ACCESSO_LOCALE_AT => now()->subHour()->getTimestamp()])
            ->put(route('password.update'), [
                'current_password' => 'vecchia-password',
                'password' => 'Nuova-Password-1',
                'password_confirmation' => 'Nuova-Password-1',
            ])->assertSessionHasNoErrors();

        // Le altre sessioni cadono: sessioni_valide_da è stata mossa.
        $this->assertNotNull($cliente->refresh()->sessioni_valide_da);
    }

    public function test_un_utente_hub_non_cambia_la_password_in_locale(): void
    {
        // Utente dell'hub (ruolo client, così il 2FA non interferisce) con una
        // sessione hub valida: supera EnsureHubSession ma la rotta locale di
        // cambio password lo respinge con 403.
        $hub = User::factory()->create([
            'role' => UserRole::Client,
            'hub_utente_id' => 5,
            'password' => null,
            'client_id' => $this->azienda->id,
        ]);

        $this->actingAs($hub)->withSession(['hub' => [
            'access_token' => 'g',
            'scade_at' => now()->addHour()->getTimestamp(),
            'verificato_at' => now()->getTimestamp(),
            'acceso_at' => now()->getTimestamp(),
        ]])->put(route('password.update'), [
            'current_password' => 'x',
            'password' => 'Nuova-Password-1',
            'password_confirmation' => 'Nuova-Password-1',
        ])->assertForbidden();
    }

    public function test_l_accesso_di_emergenza_non_cambia_la_password_in_locale(): void
    {
        // Il superadmin locale non supera nemmeno EnsureHubSession (niente
        // gettone): torna al login, non raggiunge la rotta. In nessun caso
        // cambia la password da questa porta.
        $sa = User::factory()->create([
            'role' => UserRole::Superadmin,
            'hub_utente_id' => null,
            'password' => Hash::make('vecchia'),
        ]);

        $this->actingAs($sa)->put(route('password.update'), [
            'current_password' => 'vecchia',
            'password' => 'Nuova-Password-1',
            'password_confirmation' => 'Nuova-Password-1',
        ])->assertRedirect(route('login'));
    }

    // ------------------------------------------------------------------
    // Accesso d'emergenza e login
    // ------------------------------------------------------------------

    public function test_il_login_dell_accesso_di_emergenza_va_all_hub_e_non_entra(): void
    {
        // L'id 1 (superadmin locale) NON è un cliente: il login non lo manda
        // alla porta locale ma all'hub, che qui lo respinge. Non entra.
        User::factory()->create([
            'email' => 'emergenza@studio.it',
            'role' => UserRole::Superadmin,
            'hub_utente_id' => null,
            'password' => Hash::make('la-sua-password'),
        ]);

        Http::fake(fn () => Http::response(['messaggio' => 'no'], 401));

        $this->post('/login', ['email' => 'emergenza@studio.it', 'password' => 'la-sua-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        // È passato dall'hub, non dalla porta locale.
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/auth/login'));
    }

    public function test_la_password_sbagliata_in_locale_ha_lo_stesso_testo_dell_hub(): void
    {
        $this->clienteLocale('x@azienda.it', 'giusta');

        $this->post('/login', ['email' => 'x@azienda.it', 'password' => 'sbagliata'])
            ->assertSessionHasErrors(['email' => 'Email o password non corrette.']);
        $this->assertGuest();
    }

    public function test_la_via_locale_si_blocca_dopo_cinque_tentativi(): void
    {
        $this->clienteLocale('y@azienda.it', 'giusta');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'y@azienda.it', 'password' => 'no'])
                ->assertSessionHasErrors(['email' => 'Email o password non corrette.']);
        }

        // Bloccato: ora anche la password giusta è respinta, con il messaggio
        // del troppi-tentativi, non quello delle credenziali.
        $this->post('/login', ['email' => 'y@azienda.it', 'password' => 'giusta'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $errori = session('errors');
        $messaggio = is_object($errori) ? $errori->first('email') : ($errori['email'][0] ?? '');
        $this->assertStringContainsString('Troppi tentativi', $messaggio);
    }
}
