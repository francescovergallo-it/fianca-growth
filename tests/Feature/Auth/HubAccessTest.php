<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * L'accesso dall'hub FIANCA (contratto di integrazione, §5 e §6).
 *
 * L'hub si finge con Http::fake: si controlla quello che Growth manda
 * (intestazioni del modulo, ordine delle chiamate) e come traduce ogni
 * risposta. Le rotte si ricaricano con l'interruttore acceso, perché
 * `routes/auth.php` sceglie quali registrare all'avvio.
 */
class HubAccessTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.prova';

    /** @var array<string, mixed> */
    private array $io = [
        'id' => 7,
        'email' => 'serena@studio.it',
        'nome' => 'Serena Masini',
        'cliente_id' => 12,
        'staff' => false,
        'amministratore' => true,
        'cliente' => ['id' => 12, 'ragione_sociale' => 'Studio Masini Srl', 'partita_iva' => '01234567890'],
    ];

    /** @var array<string, mixed> */
    private array $verifica = [
        'autorizzato' => true, 'modulo' => 'growth', 'variante' => 'standard',
        'data_scadenza' => '2027-12-31', 'limite_aziende' => 40,
        'abilitato' => true, 'ruolo' => 'admin',
    ];

    /** @var array<string, mixed> */
    private array $login = ['access_token' => 'gettone-1', 'refresh_token' => 'rinnovo-1', 'expires_in' => 3600];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => self::HUB,
            'fianca.hub.modulo_codice' => 'growth',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
            // L'installazione sa di quale cliente è: senza, entra solo lo staff.
            'fianca.hub.cliente_id' => 12,
        ]);

        $router = $this->app['router'];
        $router->setRoutes(new RouteCollection);
        $router->middleware('web')->group(base_path('routes/web.php'));
        $router->getRoutes()->refreshNameLookups();
    }

    /** @var array{0: array<string, mixed>|null, 1: array<string, mixed>|null, 2: int, 3: int} */
    private array $finta = [null, null, 200, 200];

    private bool $fintoRegistrato = false;

    /**
     * Http::fake accumula le finte: una seconda chiamata non sostituisce la
     * prima. Si registra una volta sola e le risposte si leggono da qui.
     */
    private function fingiHub(?array $login = null, ?array $totp = null, int $loginStatus = 200, int $totpStatus = 200): void
    {
        $this->finta = [$login, $totp, $loginStatus, $totpStatus];

        if ($this->fintoRegistrato) {
            return;
        }
        $this->fintoRegistrato = true;

        Http::fake(function (HttpRequest $request) {
            [$login, $totp, $loginStatus, $totpStatus] = $this->finta;

            return match (true) {
                str_ends_with($request->url(), '/api/auth/login') => Http::response($login ?? $this->login, $loginStatus),
                str_ends_with($request->url(), '/api/auth/totp') => Http::response($totp ?? $this->login, $totpStatus),
                str_ends_with($request->url(), '/api/auth/io') => Http::response($this->io),
                str_ends_with($request->url(), '/api/licenza/verifica') => Http::response($this->verifica),
                str_ends_with($request->url(), '/api/auth/refresh') => Http::response(['access_token' => 'gettone-2', 'expires_in' => 3600]),
                str_ends_with($request->url(), '/api/auth/logout') => Http::response([], 204),
                default => Http::response(['errore' => 'rotta non prevista'], 404),
            };
        });
    }

    private function entra(): TestResponse
    {
        return $this->post('/login', ['email' => 'serena@studio.it', 'password' => 'la-sua-password']);
    }

    public function test_entra_crea_la_riga_locale_senza_password_e_lo_studio(): void
    {
        $this->fingiHub();

        $this->entra()->assertRedirect(route('dashboard', absolute: false));

        $user = User::withoutGlobalScopes()->where('hub_utente_id', 7)->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->password);
        $this->assertSame(UserRole::Admin, $user->role);

        $studio = Tenant::query()->where('hub_cliente_id', 12)->firstOrFail();
        $this->assertSame($studio->id, $user->tenant_id);
        $this->assertSame('Studio Masini Srl', $studio->name);

        // L'identità del modulo su ogni chiamata, e l'ordine del contratto.
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Modulo-Codice', 'growth')
            && $r->hasHeader('X-Modulo-Api-Key', 'chiave-di-prova'));
        $percorsi = collect(Http::recorded())->map(fn ($c) => parse_url($c[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame(['/api/auth/login', '/api/auth/io', '/api/licenza/verifica'], $percorsi);
    }

    public function test_la_password_non_finisce_da_nessuna_parte(): void
    {
        $this->fingiHub();
        $this->entra();

        $this->assertDatabaseMissing('users', ['password' => 'la-sua-password']);
        $this->assertNull(User::withoutGlobalScopes()->where('hub_utente_id', 7)->value('password'));
    }

    public function test_chi_c_era_prima_si_aggancia_e_porta_il_suo_studio(): void
    {
        $vecchio = User::factory()->admin()->create(['email' => 'serena@studio.it', 'tenant_id' => 'default']);
        $this->fingiHub();

        $this->entra()->assertRedirect();

        $this->assertSame(7, (int) $vecchio->refresh()->hub_utente_id);
        $this->assertSame(12, (int) Tenant::query()->find('default')->hub_cliente_id);
        $this->assertSame(1, User::withoutGlobalScopes()->where('email', 'serena@studio.it')->count());
    }

    public function test_chi_cambia_email_sull_hub_ritrova_la_sua_utenza(): void
    {
        $this->fingiHub();
        $this->entra();
        $id = User::withoutGlobalScopes()->where('hub_utente_id', 7)->value('id');
        Auth::logout();

        $this->io['email'] = 'serena.masini@studio.it';
        $this->fingiHub();
        $this->post('/login', ['email' => 'serena.masini@studio.it', 'password' => 'x'])->assertRedirect();

        $this->assertSame($id, User::withoutGlobalScopes()->where('hub_utente_id', 7)->value('id'));
        $this->assertSame('serena.masini@studio.it', User::withoutGlobalScopes()->find($id)->email);
    }

    public function test_il_secondo_fattore_passa_dall_hub(): void
    {
        $this->fingiHub(login: ['serve' => 'totp', 'sfida' => 'sfida-1', 'scade_fra_secondi' => 300]);

        $this->entra()->assertRedirect(route('hub.totp'));
        $this->assertGuest();

        $this->get(route('hub.totp'))->assertOk()->assertInertia(fn ($p) => $p->component('Auth/HubTotp'));

        $this->fingiHub(totp: ['esito' => 'codice_errato', 'tentativi_rimasti' => 4], totpStatus: 422);
        $this->post(route('hub.totp.verify'), ['codice' => '000000'])->assertSessionHasErrors('codice');
        $this->assertGuest();

        $this->fingiHub();
        $this->post(route('hub.totp.verify'), ['codice' => '123456'])->assertRedirect();
        $this->assertAuthenticated();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/auth/totp') && $r['sfida'] === 'sfida-1');
    }

    public function test_sfida_scaduta_si_ricomincia_dalla_password(): void
    {
        $this->fingiHub(login: ['serve' => 'totp', 'sfida' => 'sfida-1']);
        $this->entra();

        $this->fingiHub(totp: ['esito' => 'sfida_scaduta'], totpStatus: 422);
        $this->post(route('hub.totp.verify'), ['codice' => '123456'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->get(route('hub.totp'))->assertRedirect(route('login'));
    }

    public function test_i_rifiuti_hanno_ciascuno_la_sua_frase(): void
    {
        $this->fingiHub(login: ['esito' => 'totp_da_attivare', 'attiva_su' => self::HUB.'/cruscotto/sicurezza'], loginStatus: 403);
        $this->entra()->assertSessionHasErrors('email')->assertSessionHas('hub_attiva_su');
        $this->assertGuest();

        $this->fingiHub(login: ['messaggio' => 'no'], loginStatus: 401);
        $this->entra()->assertSessionHasErrors(['email' => 'Email o password non corrette.']);

        $this->verifica['autorizzato'] = false;
        $this->fingiHub();
        $this->entra()->assertSessionHasErrors('email');
        $this->assertStringContainsString('licenza', session('errors')->first('email'));

        $this->verifica['autorizzato'] = true;
        $this->verifica['abilitato'] = false;
        $this->fingiHub();
        $this->entra()->assertSessionHasErrors('email');
        $this->assertStringContainsString('non ti ha dato accesso', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_hub_fermo_non_e_password_sbagliata(): void
    {
        Http::fake(fn () => throw new ConnectionException('giù'));

        $this->entra()->assertSessionHasErrors('email');
        $this->assertStringContainsString('non risponde', session('errors')->first('email'));
    }

    public function test_un_ruolo_sconosciuto_non_ne_inventa_uno(): void
    {
        $this->verifica['ruolo'] = 'capocantiere';
        $this->fingiHub();
        $this->entra();

        $this->assertNull(User::withoutGlobalScopes()->where('hub_utente_id', 7)->first()->role);
    }

    public function test_dopo_cinque_minuti_l_accesso_tolto_sull_hub_chiude_la_sessione(): void
    {
        $this->fingiHub();
        $this->entra();
        $this->assertAuthenticated();

        $this->travel(6)->minutes();
        $this->verifica['abilitato'] = false;
        $this->fingiHub();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_un_gettone_scaduto_si_rinnova_senza_far_uscire(): void
    {
        $this->fingiHub();
        $this->entra();

        $this->travel(2)->hours();
        $this->fingiHub();

        $this->get(route('dashboard'))->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/auth/refresh') && $r['refresh_token'] === 'rinnovo-1');
        $this->assertSame('gettone-2', session('hub.access_token'));
    }

    public function test_con_l_hub_acceso_lo_staff_non_ha_strada_locale_per_la_password(): void
    {
        // Reset, password dimenticata e registrazione restano chiusi con l'hub
        // acceso: lo staff rimette la password sull'hub, e una seconda strada
        // verso la stessa password sarebbe la prima a divergere. Resta aperta
        // la sola accettazione dell'invito — la porta dei clienti locali, dove
        // scelgono la loro password di Growth.
        $this->get('/forgot-password')->assertNotFound();
        $this->get('/reset-password/qualcosa')->assertNotFound();
        $this->get('/register')->assertNotFound();

        $nomi = collect($this->app['router']->getRoutes()->getRoutesByName())->keys();
        $this->assertFalse($nomi->contains('password.request'));
        $this->assertFalse($nomi->contains('password.reset'));
        $this->assertTrue($nomi->contains('invitations.accept'));
    }

    public function test_una_sessione_locale_senza_gettone_dell_hub_si_chiude(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_uscire_restituisce_il_gettone_all_hub(): void
    {
        $this->fingiHub();
        $this->entra();

        $this->post(route('logout'))->assertRedirect('/');

        $this->assertGuest();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/auth/logout') && $r->hasHeader('Authorization', 'Bearer gettone-1'));
    }

    public function test_la_pagina_di_accesso_manda_la_password_dimenticata_sull_hub(): void
    {
        $this->get('/login')->assertInertia(fn ($p) => $p
            ->component('Auth/Login')
            ->where('hub.password_dimenticata', self::HUB.'/password/dimenticata'));
    }

    public function test_il_ruolo_staff_scritto_sull_hub_non_da_superamministratore(): void
    {
        // Un'azienda cliente scrive «staff» nel ruolo dell'abilitazione: non
        // deve diventare superadmin. Lo staff vero si riconosce solo dal flag.
        $this->fingiHub();
        $this->verifica['ruolo'] = 'staff';

        $this->entra()->assertRedirect();

        $user = User::withoutGlobalScopes()->where('hub_utente_id', 7)->firstOrFail();
        $this->assertFalse($user->isSuperadmin());
        $this->assertNull($user->role);
    }

    public function test_senza_cliente_configurato_entra_solo_lo_staff(): void
    {
        config(['fianca.hub.cliente_id' => null]);
        $this->fingiHub();

        // Persona di un'azienda cliente: respinta finché l'installazione non
        // sa di chi è.
        $this->entra()->assertSessionHasErrors('email');
        $this->assertGuest();

        // Lo staff FIANCA entra sempre: assiste tutti.
        $this->io = ['id' => 500, 'email' => 'staff@fianca.test', 'nome' => 'Staff', 'staff' => true, 'amministratore' => false, 'cliente_id' => null, 'cliente' => null];
        $this->fingiHub();
        $this->verifica['ruolo'] = 'staff';
        $this->post('/login', ['email' => 'staff@fianca.test', 'password' => 'x'])->assertRedirect();
        $this->assertTrue(User::withoutGlobalScopes()->where('hub_utente_id', 500)->firstOrFail()->isSuperadmin());
    }

    public function test_l_elenco_utenti_segna_solo_l_accesso_di_emergenza(): void
    {
        $emergenza = User::factory()->create(['role' => UserRole::Superadmin, 'hub_utente_id' => null]);
        $collega = User::factory()->create(['role' => UserRole::Admin, 'hub_utente_id' => null]);

        $this->io = ['id' => 500, 'email' => 'staff@fianca.test', 'nome' => 'Staff', 'staff' => true, 'amministratore' => false, 'cliente_id' => null, 'cliente' => null];
        $this->fingiHub();
        $this->post('/login', ['email' => 'staff@fianca.test', 'password' => 'x'])->assertRedirect();
        $staff = User::withoutGlobalScopes()->where('hub_utente_id', 500)->firstOrFail();

        $elenco = collect($this->get('/users')->assertOk()->viewData('page')['props']['users']['data'])
            ->pluck('emergency_access', 'id')->all();
        $this->assertTrue($elenco[$emergenza->id]);
        $this->assertFalse($elenco[$collega->id]);
        $this->assertFalse($elenco[$staff->id]);
    }
}
