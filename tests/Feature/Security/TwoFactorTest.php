<?php

namespace Tests\Feature\Security;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureTwoFactor;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\User;
use App\Services\Users\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * Autenticazione a due fattori.
 *
 * Obbligatoria per admin ed editor, codice a ogni nuovo accesso, sblocco dal
 * pannello più comando artisan: scelte del committente.
 *
 * I test più importanti sono quelli sui modi di **restare chiusi fuori** e su
 * quelli di **entrare senza il secondo fattore**. Un 2FA che si può aggirare
 * è teatro; un 2FA che blocca chi ha diritto di entrare è un guasto, e si
 * scopre il sabato mattina con un cliente che aspetta.
 */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    /*
     * Qui NON si assume il secondo fattore completato: e' il test che
     * verifica proprio il percorso di configurazione e di verifica, e
     * l'assunzione del TestCase lo renderebbe cieco.
     */
    protected bool $assumeTwoFactorCompleted = false;

    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->google2fa = app(Google2FA::class);
    }

    private function service(): TwoFactorService
    {
        return app(TwoFactorService::class);
    }

    private function makeUser(UserRole $role = UserRole::Editor): User
    {
        $user = match ($role) {
            UserRole::Admin => User::factory()->admin(),
            UserRole::Editor => User::factory()->editor(),
            UserRole::Viewer => User::factory()->viewer(),
            UserRole::Client => User::factory()->clientUser(
                Client::query()->create([
                    'tenant_id' => 'default',
                    'company_name' => 'Azienda',
                    'company_size' => 'micro',
                ])->id
            ),
        };

        $user = $user->create(['must_change_password' => false]);

        RateLimiter::clear('2fa:'.$user->id);

        return $user;
    }

    /**
     * Attiva il 2FA e restituisce l'utente con il segreto in chiaro.
     *
     * @return array{0: User, 1: string}
     */
    private function enable(User $user): array
    {
        $secret = $this->service()->startEnrollment($user);
        $user->refresh();

        $this->service()->confirm($user, $this->google2fa->getCurrentOtp($secret));

        return [$user->refresh(), $secret];
    }

    // ------------------------------------------------------------------
    // Obbligatorietà
    // ------------------------------------------------------------------

    public function test_e_obbligatorio_per_admin_ed_editor_e_non_per_gli_altri(): void
    {
        $this->assertTrue(UserRole::Admin->requiresTwoFactor());
        $this->assertTrue(UserRole::Editor->requiresTwoFactor());
        $this->assertFalse(UserRole::Viewer->requiresTwoFactor());
        $this->assertFalse(UserRole::Client->requiresTwoFactor());
    }

    public function test_un_editor_senza_secondo_fattore_viene_dirottato_sulla_configurazione(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->actingAs($editor)
            ->get(route('dashboard'))
            ->assertRedirect(route('two-factor.enroll'));
    }

    public function test_un_viewer_senza_secondo_fattore_lavora_normalmente(): void
    {
        $viewer = $this->makeUser(UserRole::Viewer);

        $this->actingAs($viewer)
            ->get(route('dashboard'))
            ->assertOk();
    }

    /**
     * Il cliente non viene dirottato: per lui è facoltativo.
     */
    public function test_il_cliente_non_viene_dirottato(): void
    {
        $cliente = $this->makeUser(UserRole::Client);

        $this->actingAs($cliente)
            ->get(route('client-area.index'))
            ->assertOk();
    }

    /**
     * Il cambio password obbligatorio viene prima.
     *
     * Se intervenissero entrambi, l'utente rimbalzerebbe fra due pagine.
     */
    public function test_il_cambio_password_obbligatorio_viene_prima(): void
    {
        $editor = $this->makeUser(UserRole::Editor);
        $editor->update(['must_change_password' => true]);

        // Dirottato dal cambio password, NON dalla configurazione del 2FA.
        $this->actingAs($editor)
            ->get(route('dashboard'))
            ->assertRedirect(route('password.change'));
    }

    // ------------------------------------------------------------------
    // Configurazione
    // ------------------------------------------------------------------

    public function test_la_pagina_di_configurazione_mostra_qr_e_segreto(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $props = $this->actingAs($editor)
            ->get(route('two-factor.enroll'))
            ->viewData('page')['props'];

        $this->assertFalse($props['alreadyEnabled']);
        $this->assertTrue($props['isRequired']);
        $this->assertStringContainsString('<svg', $props['qrCode']);
        $this->assertNotSame('', $props['secret']);

        /*
         * Il QR e' generato sul server, non da un servizio esterno.
         *
         * Mandare il segreto TOTP all'API di qualcun altro per farsi
         * disegnare un quadrato vanificherebbe l'intera misura. Si verifica
         * che non ci siano URL di generatori noti: lo SVG contiene
         * legittimamente il namespace http://www.w3.org.
         */
        foreach (['chart.googleapis.com', 'api.qrserver.com', 'quickchart.io', '<img'] as $esterno) {
            $this->assertStringNotContainsString($esterno, $props['qrCode']);
        }
    }

    /**
     * Ricaricare la pagina non rigenera il segreto.
     *
     * Rigenerarlo invaliderebbe il QR che l'utente ha appena inquadrato, e
     * il codice dell'app non funzionerebbe più senza una ragione visibile.
     */
    public function test_ricaricare_la_pagina_non_invalida_il_qr_appena_inquadrato(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->actingAs($editor)->get(route('two-factor.enroll'));
        $primo = $editor->refresh()->two_factor_secret;

        $this->actingAs($editor)->get(route('two-factor.enroll'));
        $secondo = $editor->refresh()->two_factor_secret;

        $this->assertSame($primo, $secondo);
    }

    /**
     * Un segreto generato e non confermato NON attiva il 2FA.
     *
     * Chi chiude la pagina a metà configurazione non deve restare chiuso
     * fuori al login successivo.
     */
    public function test_un_segreto_non_confermato_non_attiva_il_secondo_fattore(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->service()->startEnrollment($editor);
        $editor->refresh();

        $this->assertFalse($editor->hasTwoFactorEnabled());
        $this->assertTrue($editor->needsTwoFactorEnrollment());

        // E non gli si chiede un codice che non può produrre: lo si rimanda
        // alla configurazione.
        $this->actingAs($editor)
            ->get(route('dashboard'))
            ->assertRedirect(route('two-factor.enroll'));
    }

    public function test_la_conferma_attiva_il_secondo_fattore_e_mostra_i_codici(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $secret = $this->service()->startEnrollment($editor);
        $editor->refresh();

        $this->actingAs($editor)
            ->post(route('two-factor.confirm'), [
                'code' => $this->google2fa->getCurrentOtp($secret),
            ])
            ->assertRedirect(route('two-factor.enroll'))
            ->assertSessionHas('two_factor_recovery_codes');

        $editor->refresh();

        $this->assertTrue($editor->hasTwoFactorEnabled());
        $this->assertSame(
            TwoFactorService::RECOVERY_CODES,
            $this->service()->remainingRecoveryCodes($editor)
        );

        // Da qui si lavora, senza che venga richiesto subito un altro codice.
        $this->actingAs($editor)->get(route('dashboard'))->assertOk();
    }

    public function test_un_codice_sbagliato_non_attiva_niente(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->service()->startEnrollment($editor);

        $this->actingAs($editor)
            ->post(route('two-factor.confirm'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertFalse($editor->refresh()->hasTwoFactorEnabled());
    }

    /**
     * I codici di recupero non si generano prima della conferma.
     *
     * Averne di validi per un 2FA che non esiste è una via d'accesso in più
     * senza nessuna protezione in cambio.
     */
    public function test_i_codici_di_recupero_non_esistono_prima_della_conferma(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->service()->startEnrollment($editor);

        $this->assertSame(0, $this->service()->remainingRecoveryCodes($editor->refresh()));
    }

    // ------------------------------------------------------------------
    // Verifica al login
    // ------------------------------------------------------------------

    public function test_con_il_secondo_fattore_attivo_si_passa_dal_codice(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        // Sessione nuova: la conferma della configurazione non vale.
        $this->actingAs($editor)
            ->withSession([])
            ->get(route('dashboard'))
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_il_codice_corretto_apre_la_sessione(): void
    {
        [$editor, $secret] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($editor)
            ->withSession([])
            ->post(route('two-factor.verify'), [
                'code' => $this->google2fa->getCurrentOtp($secret),
            ])
            ->assertRedirect();

        $this->assertNotNull(session(EnsureTwoFactor::SESSION_KEY));
    }

    /**
     * Lo STESSO codice non passa due volte.
     *
     * Un codice TOTP vale 30 secondi: senza questo controllo, un codice
     * intercettato resta utilizzabile fino alla scadenza.
     */
    public function test_lo_stesso_codice_non_si_puo_riusare(): void
    {
        [$editor, $secret] = $this->enable($this->makeUser(UserRole::Editor));

        $code = $this->google2fa->getCurrentOtp($secret);

        $this->assertTrue($this->service()->verify($editor->refresh(), $code));
        $this->assertFalse($this->service()->verify($editor->refresh(), $code));
    }

    public function test_un_codice_sbagliato_viene_registrato_nel_registro_azioni(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($editor)
            ->withSession([])
            ->post(route('two-factor.verify'), ['code' => '123456'])
            ->assertSessionHasErrors('code');

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::TwoFactorChallengeFailed->value,
        ]);

        // Ed è marcata come sensibile: dieci di seguito sono un attacco su
        // una password già in mano a qualcuno.
        $this->assertTrue(AuditAction::TwoFactorChallengeFailed->isSecuritySensitive());
    }

    public function test_dopo_cinque_tentativi_si_attende(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($editor)
                ->withSession([])
                ->post(route('two-factor.verify'), ['code' => '123456']);
        }

        $this->actingAs($editor)
            ->withSession([])
            ->post(route('two-factor.verify'), ['code' => '123456'])
            ->assertSessionHasErrors('code');

        $errors = session('errors')->get('code');

        $this->assertStringContainsString('Troppi tentativi', $errors[0]);
    }

    /**
     * Il limite è per utente e non per IP.
     *
     * L'attacco che conta è su un account preciso, e un limite per IP si
     * aggira con una rete di uscita diversa.
     */
    public function test_il_limite_e_per_utente(): void
    {
        [$primo] = $this->enable($this->makeUser(UserRole::Editor));
        [$secondo] = $this->enable($this->makeUser(UserRole::Admin));

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($primo)->withSession([])
                ->post(route('two-factor.verify'), ['code' => '123456']);
        }

        // Il secondo utente non è toccato.
        $this->actingAs($secondo)
            ->withSession([])
            ->post(route('two-factor.verify'), ['code' => '999999'])
            ->assertSessionHasErrors('code');

        $this->assertStringNotContainsString(
            'Troppi tentativi',
            session('errors')->get('code')[0]
        );
    }

    // ------------------------------------------------------------------
    // Codici di recupero
    // ------------------------------------------------------------------

    public function test_un_codice_di_recupero_funziona_ed_e_monouso(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $secret = $this->service()->startEnrollment($editor);
        $editor->refresh();

        $codes = $this->service()->confirm($editor, $this->google2fa->getCurrentOtp($secret));
        $editor->refresh();

        $primo = $codes[0];

        $this->assertTrue($this->service()->verify($editor, $primo));
        $this->assertSame(
            TwoFactorService::RECOVERY_CODES - 1,
            $this->service()->remainingRecoveryCodes($editor->refresh())
        );

        // Monouso: un codice riusabile è una password permanente su un foglio.
        $this->assertFalse($this->service()->verify($editor->refresh(), $primo));
    }

    /**
     * I codici si accettano anche scritti male.
     *
     * Chi li trascrive da un foglio lo fa in minuscolo, con spazi o senza
     * trattino, e rifiutarli per questo sarebbe crudele in un momento in cui
     * sono l'unica via d'accesso.
     */
    public function test_un_codice_di_recupero_si_accetta_anche_scritto_male(): void
    {
        $editor = $this->makeUser(UserRole::Editor);
        $secret = $this->service()->startEnrollment($editor);
        $editor->refresh();
        $codes = $this->service()->confirm($editor, $this->google2fa->getCurrentOtp($secret));

        $sporco = ' '.strtolower(str_replace('-', ' ', $codes[1])).' ';

        $this->assertTrue($this->service()->verify($editor->refresh(), $sporco));
    }

    /**
     * I codici sono conservati in forma non reversibile.
     *
     * Un codice di recupero vale una password: cifrato con una chiave che sta
     * sullo stesso server, in un database rubato è utilizzabile.
     */
    public function test_i_codici_di_recupero_sono_hashati_e_non_leggibili(): void
    {
        $editor = $this->makeUser(UserRole::Editor);
        $secret = $this->service()->startEnrollment($editor);
        $editor->refresh();
        $codes = $this->service()->confirm($editor, $this->google2fa->getCurrentOtp($secret));

        $salvati = $editor->refresh()->two_factor_recovery_codes;

        foreach ($codes as $plain) {
            $this->assertNotContains($plain, $salvati);
        }

        // Ma uno di essi corrisponde a un hash.
        $this->assertTrue(
            collect($salvati)->contains(fn (string $hash): bool => Hash::check($codes[0], $hash))
        );
    }

    public function test_rigenerare_i_codici_invalida_i_precedenti(): void
    {
        $editor = $this->makeUser(UserRole::Editor);
        $secret = $this->service()->startEnrollment($editor);
        $editor->refresh();
        $vecchi = $this->service()->confirm($editor, $this->google2fa->getCurrentOtp($secret));

        $nuovi = $this->service()->regenerateRecoveryCodes($editor->refresh());

        $this->assertNotSame($vecchi, $nuovi);
        $this->assertFalse($this->service()->verify($editor->refresh(), $vecchi[0]));
        $this->assertTrue($this->service()->verify($editor->refresh(), $nuovi[0]));
    }

    // ------------------------------------------------------------------
    // Disattivazione e sblocco
    // ------------------------------------------------------------------

    /**
     * Chi lo ha obbligatorio non lo disattiva.
     */
    public function test_chi_lo_ha_obbligatorio_non_lo_puo_disattivare(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($editor)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('two-factor.destroy'), ['password' => 'password'])
            ->assertSessionHas('error');

        $this->assertTrue($editor->refresh()->hasTwoFactorEnabled());
    }

    public function test_un_viewer_lo_disattiva_confermando_la_password(): void
    {
        [$viewer] = $this->enable($this->makeUser(UserRole::Viewer));

        // Senza la password non si disattiva: chi si siede davanti a un
        // computer lasciato aperto non deve poterlo fare con un clic.
        $this->actingAs($viewer)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('two-factor.destroy'), ['password' => 'sbagliata'])
            ->assertSessionHasErrors('password');

        $this->assertTrue($viewer->refresh()->hasTwoFactorEnabled());

        $this->actingAs($viewer)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('two-factor.destroy'), ['password' => 'password'])
            ->assertRedirect();

        $this->assertFalse($viewer->refresh()->hasTwoFactorEnabled());
    }

    public function test_l_admin_sblocca_un_collega_dal_pannello(): void
    {
        [$admin] = $this->enable($this->makeUser(UserRole::Admin));
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($admin)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('users.two-factor.destroy', $editor->id))
            ->assertRedirect();

        $this->assertFalse($editor->refresh()->hasTwoFactorEnabled());

        // Lo sblocco fatto da qualcun altro è il dato che conta.
        $log = AuditLog::query()
            ->where('action', AuditAction::TwoFactorDisabled->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertFalse($log->meta['da_se_stesso']);
        $this->assertTrue(AuditAction::TwoFactorDisabled->isSecuritySensitive());
    }

    /**
     * L'admin non sblocca se stesso dal pannello.
     *
     * Non servirebbe: per arrivare al pannello serve il secondo fattore, e se
     * lo ha perso non ci arriva. Quel caso lo risolve il comando artisan.
     */
    public function test_l_admin_non_sblocca_se_stesso_dal_pannello(): void
    {
        [$admin] = $this->enable($this->makeUser(UserRole::Admin));

        $this->actingAs($admin)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('users.two-factor.destroy', $admin->id))
            ->assertSessionHas('error');

        $this->assertTrue($admin->refresh()->hasTwoFactorEnabled());
    }

    public function test_un_editor_non_sblocca_nessuno(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));
        [$altro] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($editor)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->delete(route('users.two-factor.destroy', $altro->id))
            ->assertForbidden();

        $this->assertTrue($altro->refresh()->hasTwoFactorEnabled());
    }

    /**
     * Il comando artisan: la via per l'admin che si è chiuso fuori.
     *
     * Senza, il secondo fattore obbligatorio ha un modo concreto di chiudere
     * fuori l'unico admin — perso il telefono e finiti i codici, nessuno può
     * sbloccarlo dall'interfaccia, perché per entrare serve il secondo
     * fattore.
     */
    public function test_il_comando_artisan_sblocca_l_admin(): void
    {
        [$admin] = $this->enable($this->makeUser(UserRole::Admin));

        $this->artisan('fianca:disable-2fa', ['email' => $admin->email])
            ->expectsConfirmation('Procedo?', 'yes')
            ->assertExitCode(0);

        $this->assertFalse($admin->refresh()->hasTwoFactorEnabled());

        // Registrato come fatto da riga di comando, non dall'utente stesso:
        // attribuirlo a lui falserebbe il registro sull'informazione che
        // conta, cioè chi ha abbassato la difesa.
        $log = AuditLog::query()
            ->where('action', AuditAction::TwoFactorDisabled->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertTrue($log->meta['da_riga_di_comando']);
    }

    public function test_il_comando_chiede_conferma_e_si_puo_annullare(): void
    {
        [$admin] = $this->enable($this->makeUser(UserRole::Admin));

        $this->artisan('fianca:disable-2fa', ['email' => $admin->email])
            ->expectsConfirmation('Procedo?', 'no')
            ->assertExitCode(0);

        $this->assertTrue($admin->refresh()->hasTwoFactorEnabled());
    }

    public function test_il_comando_su_un_email_inesistente_fallisce(): void
    {
        $this->artisan('fianca:disable-2fa', ['email' => 'nessuno@example.test'])
            ->assertExitCode(1);
    }

    // ------------------------------------------------------------------
    // Non si aggira, e non si resta chiusi fuori
    // ------------------------------------------------------------------

    /**
     * Le rotte sempre ammesse esistono tutte.
     *
     * Un'omissione in quell'elenco produce un giro infinito di redirect: è il
     * tipo di guasto che si scopre in produzione.
     */
    public function test_le_rotte_sempre_ammesse_esistono_tutte(): void
    {
        foreach (EnsureTwoFactor::ALWAYS_ALLOWED as $name) {
            $this->assertTrue(
                app('router')->has($name),
                sprintf('La rotta «%s» nell\'elenco delle sempre ammesse non esiste.', $name)
            );
        }
    }

    /**
     * Si può sempre uscire.
     */
    public function test_si_puo_sempre_uscire(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        $this->actingAs($editor)
            ->withSession([])
            ->post(route('logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    /**
     * Senza il codice non si arriva a nessuna pagina interna.
     *
     * Non basta verificare la dashboard: il dirottamento deve valere su tutto,
     * altrimenti basta conoscere un URL per aggirarlo.
     */
    public function test_senza_codice_nessuna_pagina_interna_e_raggiungibile(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        foreach ([
            route('dashboard'),
            route('clients.index'),
            route('grant-applications.index'),
            route('grants.dashboard'),
            route('assistant.index'),
            route('alerts.index'),
        ] as $url) {
            $this->actingAs($editor)
                ->withSession([])
                ->get($url)
                ->assertRedirect(route('two-factor.challenge'));
        }
    }

    /**
     * Il segreto non esce mai dal modello serializzato.
     */
    public function test_il_segreto_non_arriva_al_frontend(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        $serializzato = $editor->toArray();

        $this->assertArrayNotHasKey('two_factor_secret', $serializzato);
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $serializzato);

        // E nemmeno dalle props condivise di Inertia.
        $props = $this->actingAs($editor)
            ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
            ->get(route('dashboard'))
            ->viewData('page')['props'];

        $this->assertArrayNotHasKey('two_factor_secret', $props['auth']['user']);
    }

    /**
     * Il segreto non è `fillable`: un update di massa da un form non lo tocca.
     */
    public function test_il_segreto_non_si_scrive_con_un_update_di_massa(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $editor->update([
            'name' => 'Nome Nuovo',
            'two_factor_secret' => 'SEGRETOINIETTATO',
            'two_factor_confirmed_at' => now(),
        ]);

        $editor->refresh();

        $this->assertSame('Nome Nuovo', $editor->name);
        $this->assertNull($editor->two_factor_secret);
        $this->assertFalse($editor->hasTwoFactorEnabled());
    }

    /**
     * Un segreto illeggibile non fa esplodere il login.
     *
     * Capita dopo una rotazione della `APP_KEY`: il segreto non si decifra.
     * Si rifiuta il codice invece di propagare un'eccezione, così l'utente
     * vede «codice non valido» e un admin può sbloccarlo.
     */
    public function test_un_segreto_illeggibile_non_fa_esplodere_il_login(): void
    {
        [$editor] = $this->enable($this->makeUser(UserRole::Editor));

        // Si scrive un valore non decifrabile direttamente in tabella.
        DB::table('users')
            ->where('id', $editor->id)
            ->update(['two_factor_secret' => 'non-e-un-payload-cifrato']);

        $this->assertFalse($this->service()->verify($editor->fresh(), '123456'));
    }

    public function test_il_pannello_utenti_mostra_chi_deve_ancora_configurarlo(): void
    {
        [$admin] = $this->enable($this->makeUser(UserRole::Admin));
        $editor = $this->makeUser(UserRole::Editor);

        $rows = collect(
            $this->actingAs($admin)
                ->withSession([EnsureTwoFactor::SESSION_KEY => now()->toDateTimeString()])
                ->get(route('users.index'))
                ->viewData('page')['props']['users']['data']
        )->keyBy('id');

        $this->assertTrue($rows[$admin->id]['two_factor_enabled']);
        $this->assertFalse($rows[$admin->id]['two_factor_pending']);

        $this->assertFalse($rows[$editor->id]['two_factor_enabled']);
        $this->assertTrue($rows[$editor->id]['two_factor_pending']);
    }

    public function test_il_service_elenca_chi_deve_ancora_configurarlo(): void
    {
        $this->enable($this->makeUser(UserRole::Admin));
        $editor = $this->makeUser(UserRole::Editor);
        $this->makeUser(UserRole::Viewer);

        $pending = $this->service()->pendingEnrollment();

        $this->assertCount(1, $pending);
        $this->assertSame($editor->id, $pending->first()->id);
    }

    public function test_non_si_rigenerano_i_codici_senza_secondo_fattore_attivo(): void
    {
        $editor = $this->makeUser(UserRole::Editor);

        $this->expectException(RuntimeException::class);

        $this->service()->regenerateRecoveryCodes($editor);
    }
}
