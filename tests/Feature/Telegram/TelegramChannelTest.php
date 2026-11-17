<?php

namespace Tests\Feature\Telegram;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Il canale Telegram: identità e perimetro.
 *
 * **Nessuna chiamata reale**: si intercetta il livello HTTP.
 *
 * Il canale esiste perché l'assistente risponde già alle domande che servono
 * in mobilità. Il rischio non è l'AI, è l'identità: tutto l'isolamento della
 * piattaforma poggia su `$user`, e su Telegram non c'è sessione — c'è un
 * `chat_id`, cioè un numero legato a una SIM, con i messaggi in chiaro sui
 * server di un terzo.
 *
 * Quindi quello che si difende qui è, in ordine:
 *
 * 1. **una chat sconosciuta non ottiene niente.** Nessun livello di permessi
 *    minimo per uno sconosciuto: ogni risposta del bot riguarda aziende di
 *    qualcuno;
 * 2. **il collegamento deriva da un accesso forte.** Il codice si genera da
 *    dentro FIANCA, con il secondo fattore già superato: il canale non è un
 *    modo di aggirare il 2FA;
 * 3. **il webhook non si può falsificare.** Senza il segreto, l'endpoint
 *    sarebbe pubblico e un messaggio da un `chat_id` autorizzato si potrebbe
 *    inventare.
 */
class TelegramChannelTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segreto-di-prova';

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'telegram.enabled' => true,
            'telegram.bot_token' => 'token-di-prova',
            'telegram.webhook_secret' => self::SECRET,
        ]);

        Cache::flush();

        $this->staff = $this->makeStaff('admin');

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    private function makeStaff(string $role, bool $withTwoFactor = true): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'must_change_password' => false,
        ]);

        if ($withTwoFactor) {
            // Il secondo fattore è il presupposto del canale: senza, il
            // codice non si genera nemmeno.
            $user->forceFill([
                'two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }

        return $user->refresh();
    }

    private function links(): TelegramLinkService
    {
        return app(TelegramLinkService::class);
    }

    /**
     * Un aggiornamento di Telegram, come arriva al webhook.
     *
     * @return array<string, mixed>
     */
    private function update(string $text, string $chatId = '555', string $username = 'francesco'): array
    {
        return [
            'update_id' => 1,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => (int) $chatId, 'type' => 'private'],
                'from' => ['id' => (int) $chatId, 'username' => $username],
                'text' => $text,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function hit(array $update, ?string $secret = self::SECRET): TestResponse
    {
        $headers = $secret === null
            ? []
            : ['X-Telegram-Bot-Api-Secret-Token' => $secret];

        return $this->postJson(route('telegram.webhook'), $update, $headers);
    }

    /**
     * Il testo di tutti i messaggi mandati al bot.
     */
    private function sent(): string
    {
        $testi = [];

        foreach (Http::recorded() as [$request]) {
            $testi[] = (string) ($request->data()['text'] ?? '');
        }

        return implode("\n", $testi);
    }

    /**
     * Collega una chat senza passare dal webhook.
     */
    private function linkChat(User $user, string $chatId = '555'): TelegramLink
    {
        $codice = $this->links()->startEnrolment($user);
        $this->links()->confirm($codice, $chatId, '@francesco');

        return TelegramLink::query()->where('user_id', $user->id)->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Il webhook
    // ------------------------------------------------------------------

    /**
     * Senza il segreto giusto il webhook rifiuta.
     *
     * È il controllo che tiene in piedi tutto il resto: l'autorizzazione del
     * canale si basa su un `chat_id`, e senza questo chiunque conosca l'URL
     * potrebbe mandare un messaggio a nome di una chat collegata.
     */
    public function test_il_webhook_rifiuta_un_segreto_sbagliato(): void
    {
        $this->linkChat($this->staff);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->hit($this->update('cosa scade?'), 'segreto-sbagliato')
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_il_webhook_rifiuta_senza_header(): void
    {
        $this->hit($this->update('cosa scade?'), null)->assertForbidden();
    }

    /**
     * Un segreto non configurato non vale «qualunque segreto».
     *
     * Senza questo ramo, dimenticare la variabile in produzione aprirebbe
     * l'endpoint a tutti — e sembrerebbe funzionare.
     */
    public function test_senza_segreto_configurato_il_webhook_e_chiuso(): void
    {
        config(['telegram.webhook_secret' => '']);

        $this->hit($this->update('ciao'))->assertForbidden();
    }

    /**
     * Con il canale spento il webhook non fa niente, e non è un errore.
     *
     * Rispondere un errore farebbe ritentare Telegram in loop su un canale
     * che è stato spento di proposito.
     */
    public function test_con_il_canale_spento_il_webhook_tace(): void
    {
        config(['telegram.enabled' => false]);

        $this->hit($this->update('ciao'))->assertOk();

        Http::assertNothingSent();
    }

    /**
     * Il webhook risponde sempre 200 a Telegram.
     *
     * Su un errore Telegram ritenta lo stesso aggiornamento: una domanda
     * rielaborata è una chiamata al modello in più ogni volta.
     */
    public function test_il_webhook_risponde_sempre_duecento(): void
    {
        $this->hit(['update_id' => 1])->assertOk();
        $this->hit(['message' => ['chat' => ['id' => 1]]])->assertOk();
        $this->hit($this->update(''))->assertOk();
    }

    // ------------------------------------------------------------------
    // Chi non è collegato
    // ------------------------------------------------------------------

    /**
     * Una chat sconosciuta riceve una riga e nient'altro.
     */
    public function test_una_chat_sconosciuta_non_ottiene_dati(): void
    {
        $this->hit($this->update('a che punto è la pratica di Rossi?'))->assertOk();

        $testo = $this->sent();

        $this->assertStringContainsString('non è collegata', $testo);
        $this->assertStringContainsString('/collega', $testo);
        // Niente sulle aziende: nemmeno i nomi.
        $this->assertStringNotContainsString('Rossi', $testo);
    }

    /**
     * Il tentativo di una chat sconosciuta resta nel registro.
     *
     * È il fatto che si vuole vedere: può essere una chat revocata che
     * riprova, o qualcuno che ha trovato il bot.
     */
    public function test_il_tentativo_di_una_chat_sconosciuta_resta_in_registro(): void
    {
        $this->hit($this->update('ciao'))->assertOk();

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::TelegramUnknownChat->value)
                ->exists()
        );
    }

    /**
     * Un canale scaduto non risponde, ma lo dice.
     *
     * Il messaggio è diverso da «chat non collegata» di proposito: chi ha un
     * canale che tace senza spiegazione pensa a un guasto.
     */
    public function test_un_canale_scaduto_non_risponde_ma_lo_dice(): void
    {
        $link = $this->linkChat($this->staff);
        $link->update(['confirmed_until' => now()->subDay()]);

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->hit($this->update('cosa scade?'))->assertOk();

        $this->assertStringContainsString('scaduto', $this->sent());
    }

    // ------------------------------------------------------------------
    // L'abbinamento
    // ------------------------------------------------------------------

    /**
     * Il codice si genera da dentro FIANCA e si vede una volta sola.
     */
    public function test_il_codice_si_genera_da_dentro_fianca(): void
    {
        $this->actingAs($this->staff)
            ->post(route('telegram.code'))
            ->assertRedirect()
            ->assertSessionHas('telegram_code');

        $link = TelegramLink::query()->where('user_id', $this->staff->id)->firstOrFail();

        $this->assertTrue($link->hasPendingCode());
        // A database resta solo l'hash.
        $this->assertNotSame(
            session('telegram_code'),
            $link->getAttributes()['code_hash']
        );
    }

    public function test_un_codice_valido_collega_la_chat(): void
    {
        $codice = $this->links()->startEnrolment($this->staff);

        $this->hit($this->update('/collega '.$codice))->assertOk();

        $link = TelegramLink::query()->where('user_id', $this->staff->id)->firstOrFail();

        $this->assertTrue($link->isActive());
        $this->assertSame('555', $link->chat_id);
        $this->assertSame('@francesco', $link->chat_username);
        // Il codice è stato consumato.
        $this->assertNull($link->code_hash);

        $this->assertStringContainsString('Collegato come', $this->sent());
    }

    /**
     * Il codice scaduto non collega.
     */
    public function test_un_codice_scaduto_non_collega(): void
    {
        $codice = $this->links()->startEnrolment($this->staff);

        TelegramLink::query()->where('user_id', $this->staff->id)
            ->update(['code_expires_at' => now()->subMinute()]);

        $this->hit($this->update('/collega '.$codice))->assertOk();

        $this->assertFalse(
            TelegramLink::query()->where('user_id', $this->staff->id)->firstOrFail()->isActive()
        );

        $this->assertStringContainsString('non valido o scaduto', $this->sent());
    }

    /**
     * Il codice si usa una volta sola.
     *
     * Un codice riusabile, intercettato una volta, resterebbe una chiave
     * valida a tempo indeterminato.
     */
    public function test_un_codice_si_usa_una_volta_sola(): void
    {
        $codice = $this->links()->startEnrolment($this->staff);

        $this->assertNotNull($this->links()->confirm($codice, '555'));
        $this->assertNull($this->links()->confirm($codice, '999'));
    }

    /**
     * Il codice si accetta anche scritto con spazi o trattini.
     *
     * Si ridigita su un telefono: «abcd-1234» non deve risultare sbagliato
     * pur essendo giusto.
     */
    public function test_il_codice_si_accetta_con_spazi_e_trattini(): void
    {
        $codice = $this->links()->startEnrolment($this->staff);
        $sporco = strtolower(substr($codice, 0, 4).'-'.substr($codice, 4));

        $this->assertNotNull($this->links()->confirm($sporco, '555'));
    }

    /**
     * Una chat già collegata a un altro utente non si riassegna.
     *
     * Succede se due persone usano lo stesso telefono. Riassegnarla farebbe
     * uscire i dati del primo verso il secondo senza che nessuno se ne
     * accorga.
     */
    public function test_una_chat_di_un_altro_utente_non_si_riassegna(): void
    {
        $this->linkChat($this->staff, '555');

        $altro = $this->makeStaff('editor');
        $codice = $this->links()->startEnrolment($altro);

        $this->assertNull($this->links()->confirm($codice, '555'));

        $this->assertNull(
            TelegramLink::query()->where('user_id', $altro->id)->firstOrFail()->chat_id
        );
    }

    /**
     * Troppi tentativi di codice bloccano la chat.
     */
    public function test_troppi_tentativi_bloccano_la_chat(): void
    {
        config(['telegram.enrolment.max_code_attempts' => 2]);

        for ($i = 0; $i < 4; $i++) {
            $this->hit($this->update('/collega SBAGLIATO'))->assertOk();
        }

        $this->assertStringContainsString('Troppi tentativi', $this->sent());
    }

    /**
     * Il collegamento resta nel registro degli accessi.
     *
     * Aprire un canale su un servizio di terze parti è un atto di sicurezza:
     * deve essere ricostruibile chi lo ha aperto e da quale telefono.
     */
    public function test_il_collegamento_resta_in_registro(): void
    {
        $codice = $this->links()->startEnrolment($this->staff);
        $this->hit($this->update('/collega '.$codice));

        foreach ([AuditAction::TelegramLinkCodeIssued, AuditAction::TelegramLinkConfirmed] as $azione) {
            $this->assertTrue(
                AuditLog::query()->where('action', $azione->value)->exists(),
                'Manca in registro: '.$azione->value
            );
        }
    }

    // ------------------------------------------------------------------
    // Chi può avere un canale
    // ------------------------------------------------------------------

    /**
     * Senza secondo fattore il canale non si apre.
     *
     * Altrimenti il canale varrebbe quanto la sola password, e il 2FA
     * diventerebbe aggirabile passando da Telegram.
     */
    public function test_senza_secondo_fattore_il_canale_non_si_apre(): void
    {
        $editor = $this->makeStaff('editor', withTwoFactor: false);

        $this->assertFalse($this->links()->mayUseChannel($editor));

        /*
         * Il caso che si vede davvero nell'interfaccia e' il viewer.
         *
         * Per admin ed editor il secondo fattore e' obbligatorio, quindi
         * senza non arrivano nemmeno a questa pagina: il middleware li manda
         * a configurarlo. Il viewer invece naviga senza, e deve leggere
         * perche' il canale non gli e' disponibile.
         */
        $viewer = $this->makeStaff('viewer', withTwoFactor: false);

        $this->assertFalse($this->links()->mayUseChannel($viewer));

        $props = $this->actingAs($viewer)
            ->get(route('telegram.index'))
            ->viewData('page')['props'];

        $this->assertFalse($props['channel']['allowed']);
        $this->assertStringContainsString('secondo fattore', (string) $props['channel']['reason']);
    }

    /**
     * Il codice non si genera senza secondo fattore, nemmeno chiamando la
     * rotta.
     *
     * La pagina lo dice, ma la pagina non e' il controllo: il controllo e'
     * nel service.
     */
    public function test_il_codice_non_si_genera_senza_secondo_fattore(): void
    {
        $viewer = $this->makeStaff('viewer', withTwoFactor: false);

        $this->actingAs($viewer)
            ->post(route('telegram.code'))
            ->assertRedirect()
            ->assertSessionHas('error')
            ->assertSessionMissing('telegram_code');

        $this->assertSame(0, TelegramLink::query()->count());
    }

    /**
     * Un utente cliente non ha il canale.
     *
     * Sarebbe una seconda porta sull'Area Cliente con autenticazione più
     * debole della prima, e l'Area Cliente è il perimetro su cui ci sono più
     * difese. Non si indebolisce da un lato.
     */
    public function test_un_utente_cliente_non_ha_il_canale(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi Srl',
            'company_size' => 'micro',
        ]);

        $clientUser = User::factory()->clientUser($client->id)->create([
            'must_change_password' => false,
        ]);

        $clientUser->forceFill([
            'two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->assertFalse($this->links()->mayUseChannel($clientUser->refresh()));

        // La rotta è fuori dal suo perimetro.
        $this->actingAs($clientUser)->get(route('telegram.index'))->assertForbidden();
    }

    /**
     * Un ruolo revocato chiude il canale subito.
     *
     * Non alla prossima riconferma: il permesso si ricontrolla a ogni
     * messaggio.
     */
    public function test_un_ruolo_revocato_chiude_il_canale_subito(): void
    {
        $this->linkChat($this->staff);

        $this->staff->forceFill(['role' => null])->save();

        $this->assertNull($this->links()->resolve('555'));
    }

    /**
     * Disattivare il secondo fattore chiude il canale subito.
     */
    public function test_disattivare_il_secondo_fattore_chiude_il_canale(): void
    {
        $this->linkChat($this->staff);

        $this->staff->forceFill(['two_factor_confirmed_at' => null])->save();

        $this->assertNull($this->links()->resolve('555'));
    }

    // ------------------------------------------------------------------
    // Revoca
    // ------------------------------------------------------------------

    public function test_l_utente_scollega_il_proprio_canale(): void
    {
        $this->linkChat($this->staff);

        $this->actingAs($this->staff)
            ->delete(route('telegram.destroy'))
            ->assertRedirect();

        $this->assertSame(0, TelegramLink::query()->count());
        $this->assertNull($this->links()->resolve('555'));
    }

    public function test_il_comando_scollega_dalla_chat(): void
    {
        $this->linkChat($this->staff);

        $this->hit($this->update('/scollega'))->assertOk();

        $this->assertSame(0, TelegramLink::query()->count());
    }

    /**
     * L'admin revoca il canale di un collega dal pannello Utenti.
     *
     * È il gesto da fare quando qualcuno perde il telefono e non può farlo da
     * sé: come lo sblocco del secondo fattore, sta dove si guarda in quel
     * momento.
     */
    public function test_l_admin_revoca_il_canale_di_un_collega(): void
    {
        $collega = $this->makeStaff('editor');
        $this->linkChat($collega, '777');

        $this->actingAs($this->staff)
            ->delete(route('users.telegram.destroy', $collega->id))
            ->assertRedirect();

        $this->assertSame(0, TelegramLink::query()->count());

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::TelegramLinkRevoked->value)
                ->exists()
        );
    }

    public function test_un_editor_non_revoca_il_canale_di_un_altro(): void
    {
        $editor = $this->makeStaff('editor');
        $vittima = $this->makeStaff('editor');
        $this->linkChat($vittima, '777');

        $this->actingAs($editor)
            ->delete(route('users.telegram.destroy', $vittima->id))
            ->assertForbidden();

        $this->assertSame(1, TelegramLink::query()->count());
    }

    /**
     * Il canale revocato si ELIMINA, non si marca.
     *
     * Una riga revocata che resta a database è un `chat_id` autorizzato in
     * attesa di un errore di query.
     */
    public function test_il_canale_revocato_si_elimina(): void
    {
        $this->linkChat($this->staff);

        $this->links()->revoke($this->staff);

        $this->assertSame(0, TelegramLink::query()->withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------
    // Riconferma a 90 giorni
    // ------------------------------------------------------------------

    public function test_il_collegamento_scade_dopo_i_giorni_configurati(): void
    {
        config(['telegram.enrolment.reconfirm_days' => 90]);

        $link = $this->linkChat($this->staff);

        $this->assertSame(90, $link->daysLeft());
        $this->assertTrue($link->isActive());

        $this->travel(91)->days();

        $this->assertFalse($link->refresh()->isActive());
        $this->assertTrue($link->isExpired());
    }

    public function test_la_riconferma_riapre_il_canale(): void
    {
        $link = $this->linkChat($this->staff);
        $link->update(['confirmed_until' => now()->subDay()]);

        $this->actingAs($this->staff)
            ->post(route('telegram.reconfirm'))
            ->assertRedirect();

        $this->assertTrue($link->refresh()->isActive());
    }

    // ------------------------------------------------------------------
    // Comandi del bot
    // ------------------------------------------------------------------

    public function test_l_aiuto_dice_cosa_non_esce(): void
    {
        $this->linkChat($this->staff);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->hit($this->update('/aiuto'))->assertOk();

        $testo = $this->sent();

        $this->assertStringContainsString('importi in euro', $testo);
        $this->assertStringContainsString('percentuali', $testo);
    }

    /**
     * Un comando inesistente non diventa una domanda.
     *
     * «/fatture» interrogherebbe il modello su una parola sola, consumando
     * una chiamata per niente.
     */
    public function test_un_comando_inesistente_non_diventa_una_domanda(): void
    {
        $this->linkChat($this->staff);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->hit($this->update('/fatture'))->assertOk();

        $this->assertStringContainsString('Comando sconosciuto', $this->sent());
    }

    public function test_lo_stato_dice_quando_riconfermare(): void
    {
        $this->linkChat($this->staff);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->hit($this->update('/stato'))->assertOk();

        $this->assertStringContainsString('Riconferma entro', $this->sent());
    }

    // ------------------------------------------------------------------
    // Freni
    // ------------------------------------------------------------------

    /**
     * Il limite di frequenza per chat ferma le domande a raffica.
     *
     * Serve anche come freno se un canale viene compromesso: una chat rubata
     * non può scaricare il portafoglio a forza di domande.
     */
    public function test_il_limite_di_frequenza_ferma_le_domande_a_raffica(): void
    {
        config(['telegram.rate_limit.per_minute' => 1]);

        $this->linkChat($this->staff);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        // La prima passa (e finisce sul gateway AI, non configurato nei test:
        // qui interessa solo che la seconda venga fermata prima).
        $this->hit($this->update('/stato'))->assertOk();
        $this->hit($this->update('/stato'))->assertOk();

        $this->assertStringContainsString('Troppe domande', $this->sent());
    }

    // ------------------------------------------------------------------
    // Comando artisan
    // ------------------------------------------------------------------

    public function test_il_comando_artisan_elenca_i_canali(): void
    {
        $this->linkChat($this->staff);

        $this->artisan('fianca:telegram', ['--list' => true])
            ->expectsOutputToContain($this->staff->email)
            ->assertExitCode(0);
    }

    public function test_il_comando_artisan_revoca_per_email(): void
    {
        $this->linkChat($this->staff);

        $this->artisan('fianca:telegram', ['--revoke' => $this->staff->email])
            ->assertExitCode(0);

        $this->assertSame(0, TelegramLink::query()->count());
    }

    public function test_il_comando_artisan_senza_opzioni_non_fa_niente(): void
    {
        $this->artisan('fianca:telegram')->assertExitCode(2);
    }

    /**
     * Il webhook non si registra senza segreto.
     *
     * Registrarlo senza lascerebbe un endpoint pubblico che però *sembra*
     * configurato.
     */
    public function test_il_webhook_non_si_registra_senza_segreto(): void
    {
        config([
            'telegram.webhook_secret' => '',
            'app.url' => 'https://fianca.example.com',
        ]);

        $this->artisan('fianca:telegram', ['--set-webhook' => true])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_il_webhook_non_si_registra_in_http(): void
    {
        config(['app.url' => 'http://localhost']);

        $this->artisan('fianca:telegram', ['--set-webhook' => true])
            ->expectsOutputToContain('https')
            ->assertExitCode(1);
    }
}
