<?php

namespace Tests\Feature\Security;

use App\Mail\SettingsTestMail;
use App\Models\AppSetting;
use App\Models\Client;
use App\Models\User;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
use App\Support\Settings\SettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Area Configurazioni: SMTP, chiavi API di Claude e Gemini, accessi utenti.
 *
 * Il punto delicato è che i segreti non escano mai in chiaro e che il
 * pannello non azzeri la configurazione del file .env quando è vuoto.
 */
class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /**
     * Le voci di PIATTAFORMA (chiavi AI, regole di accesso) le cambia solo il
     * superadmin: un amministratore di studio riceve 403. I test che le
     * toccano agiscono quindi come superadmin, e il limite ha i suoi test.
     */
    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->superadmin = User::factory()->superadmin()->create();
    }

    public function test_solo_l_admin_entra_nelle_configurazioni(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get(route('settings.index'))
            ->assertForbidden();

        $this->actingAs(User::factory()->viewer()->create())
            ->get(route('settings.index'))
            ->assertForbidden();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda',
            'company_size' => 'micro',
        ]);

        $this->actingAs(User::factory()->clientUser($client->id)->create())
            ->get(route('settings.index'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('settings.index'))
            ->assertOk();
    }

    public function test_solo_l_admin_puo_salvare(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->put(route('settings.update'), ['mail.host' => 'smtp.example.com'])
            ->assertForbidden();

        $this->assertDatabaseMissing('app_settings', ['key' => 'mail.host']);
    }

    public function test_salvataggio_delle_impostazioni_smtp(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.update'), [
                'mail.mailer' => 'smtp',
                'mail.host' => 'smtps.example.com',
                'mail.port' => '465',
                'mail.scheme' => 'smtps',
                'mail.username' => 'noreply@example.com',
                'mail.password' => 'password-smtp-segreta',
                'mail.from_address' => 'noreply@example.com',
                'mail.from_name' => 'FIANCA Growth',
            ])
            ->assertRedirect();

        $settings = app(SettingsManager::class);
        $settings->flush();

        $this->assertSame('smtps.example.com', $settings->get('mail.host'));
        $this->assertSame(465, $settings->get('mail.port'));
        $this->assertSame('password-smtp-segreta', $settings->get('mail.password'));
    }

    public function test_i_segreti_sono_cifrati_a_database(): void
    {
        $this->actingAs($this->superadmin)
            ->put(route('settings.update'), [
                'ai.claude.api_key' => 'sk-ant-chiave-di-prova-123',
            ])
            ->assertRedirect();

        $row = AppSetting::query()->where('key', 'ai.claude.api_key')->firstOrFail();

        $this->assertTrue($row->is_encrypted);
        $this->assertNotSame('sk-ant-chiave-di-prova-123', $row->getRawOriginal('value'));
        $this->assertStringNotContainsString('sk-ant', (string) $row->getRawOriginal('value'));
        $this->assertSame('sk-ant-chiave-di-prova-123', Crypt::decryptString($row->getRawOriginal('value')));
    }

    public function test_i_segreti_non_arrivano_mai_al_frontend(): void
    {
        app(SettingsManager::class)->setMany([
            'ai.claude.api_key' => 'sk-ant-segretissima-9999',
            'ai.gemini.api_key' => 'gemini-segretissima-8888',
            'mail.password' => 'password-smtp-7777',
        ], $this->admin);

        $response = $this->actingAs($this->admin)->get(route('settings.index'));

        $response->assertOk();
        $response->assertDontSee('sk-ant-segretissima-9999');
        $response->assertDontSee('gemini-segretissima-8888');
        $response->assertDontSee('password-smtp-7777');

        $rows = collect($response->viewData('page')['props']['settings']);
        $claude = $rows->firstWhere('key', 'ai.claude.api_key');

        $this->assertNull($claude['value']);
        $this->assertTrue($claude['configured']);
        // La maschera mostra solo le ultime quattro cifre.
        $this->assertSame(str_repeat('•', 12).'9999', $claude['masked']);
    }

    public function test_un_segreto_vuoto_non_cancella_la_chiave_esistente(): void
    {
        $settings = app(SettingsManager::class);
        $settings->setMany(['ai.claude.api_key' => 'sk-ant-originale-1111'], $this->admin);

        // È il caso del form rispedito senza toccare il campo password.
        $this->actingAs($this->superadmin)
            ->put(route('settings.update'), [
                'ai.claude.api_key' => '',
                'ai.claude.model' => 'claude-sonnet-5',
            ])
            ->assertRedirect();

        $settings->flush();

        $this->assertSame('sk-ant-originale-1111', $settings->get('ai.claude.api_key'));
        $this->assertSame('claude-sonnet-5', $settings->get('ai.claude.model'));
    }

    public function test_senza_impostazioni_salvate_vale_la_configurazione_di_ambiente(): void
    {
        config(['services.claude.api_key' => 'chiave-dal-file-env']);

        $settings = app(SettingsManager::class);
        $settings->flush();

        $this->assertSame('chiave-dal-file-env', $settings->get('ai.claude.api_key'));
        $this->assertSame('env', $settings->source('ai.claude.api_key'));
        $this->assertFalse($settings->has('ai.claude.api_key'));
    }

    public function test_le_impostazioni_salvate_entrano_nella_configurazione_a_runtime(): void
    {
        config([
            'mail.mailers.smtp.host' => 'host-del-file-env',
            'services.claude.model' => 'claude-opus-5',
        ]);

        app(SettingsManager::class)->setMany([
            'mail.host' => 'host-dal-pannello',
            'ai.claude.model' => 'claude-sonnet-5',
        ], $this->admin);

        app(SettingsApplier::class)->apply();

        $this->assertSame('host-dal-pannello', config('mail.mailers.smtp.host'));
        $this->assertSame('claude-sonnet-5', config('services.claude.model'));
    }

    public function test_il_ripristino_riporta_al_valore_di_ambiente(): void
    {
        config(['mail.mailers.smtp.host' => 'host-del-file-env']);

        $settings = app(SettingsManager::class);
        /*
         * Autenticato prima di scrivere, e la scrittura NON passa dal
         * controller.
         *
         * L'autenticazione serve perche' `mail.host` e' un'impostazione di
         * studio: scritta senza utente finirebbe sullo scope di piattaforma, e
         * il ripristino - che agisce sullo studio - non troverebbe niente da
         * cancellare. Il controller invece riverserebbe il valore in
         * `config()`, e da quel momento il «valore di ambiente» di questo
         * processo sarebbe quello del pannello: il test non proverebbe piu'
         * niente.
         */
        $this->actingAs($this->admin);
        $settings->setMany(['mail.host' => 'host-dal-pannello'], $this->admin);

        $settings->flush();
        $this->assertSame('host-dal-pannello', $settings->get('mail.host'));

        $this->actingAs($this->admin)
            ->post(route('settings.reset'), ['key' => 'mail.host'])
            ->assertRedirect();

        $settings->flush();

        $this->assertSame('host-del-file-env', $settings->get('mail.host'));
        $this->assertDatabaseMissing('app_settings', ['key' => 'mail.host']);
    }

    public function test_i_booleani_si_disattivano_quando_la_casella_non_e_spuntata(): void
    {
        $settings = app(SettingsManager::class);

        $this->actingAs($this->superadmin)
            ->put(route('settings.update'), ['access.registration_enabled' => '1'])
            ->assertRedirect();

        $settings->flush();
        $this->assertTrue($settings->get('access.registration_enabled'));

        // Una checkbox non spuntata non viene spedita dal browser.
        $this->actingAs($this->superadmin)
            ->put(route('settings.update'), [])
            ->assertRedirect();

        $settings->flush();
        $this->assertFalse($settings->get('access.registration_enabled'));
    }

    public function test_validazione_dei_valori(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.update'), [
                'mail.port' => 'non-un-numero',
                'mail.from_address' => 'non-una-email',
                'ai.provider' => 'provider-inesistente',
            ])
            ->assertSessionHasErrors(['mail.port', 'mail.from_address', 'ai.provider']);

        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_una_chiave_non_prevista_viene_ignorata(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.update'), [
                'app.key' => 'tentativo-di-sovrascrivere-la-app-key',
                'database.default' => 'mysql',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('app_settings', ['key' => 'app.key']);
        $this->assertDatabaseMissing('app_settings', ['key' => 'database.default']);
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_prova_di_invio_email(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);

        $this->actingAs($this->admin)
            ->post(route('settings.test-mail'))
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(
            SettingsTestMail::class,
            fn (SettingsTestMail $mail): bool => $mail->hasTo($this->admin->email)
        );
    }

    public function test_verifica_chiave_claude_riuscita(): void
    {
        Http::fake([
            'api.anthropic.com/v1/models' => Http::response([
                'data' => [
                    ['id' => 'claude-opus-5'],
                    ['id' => 'claude-sonnet-5'],
                ],
            ]),
        ]);

        app(SettingsManager::class)->setMany(['ai.claude.api_key' => 'sk-ant-valida'], $this->admin);

        $this->actingAs($this->admin)
            ->post(route('settings.test-ai'), ['provider' => 'claude'])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', 'sk-ant-valida')
            && $request->hasHeader('anthropic-version', '2023-06-01')
        );
    }

    public function test_verifica_chiave_claude_rifiutata(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(['error' => 'invalid'], 401),
        ]);

        app(SettingsManager::class)->setMany(['ai.claude.api_key' => 'sk-ant-sbagliata'], $this->admin);

        $this->actingAs($this->admin)
            ->post(route('settings.test-ai'), ['provider' => 'claude'])
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_verifica_senza_chiave_configurata(): void
    {
        config(['services.gemini.api_key' => null]);

        $this->actingAs($this->admin)
            ->post(route('settings.test-ai'), ['provider' => 'gemini'])
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_il_registro_e_coerente(): void
    {
        $keys = [];

        foreach (SettingsRegistry::definitions() as $definition) {
            $this->assertNotContains($definition->key, $keys, "Chiave duplicata: {$definition->key}");
            $keys[] = $definition->key;

            $this->assertNotSame('', $definition->label, "Etichetta mancante per {$definition->key}");

            $groups = array_column(SettingsRegistry::groups(), 'key');
            $this->assertContains(
                $definition->group,
                $groups,
                "Gruppo sconosciuto '{$definition->group}' per {$definition->key}"
            );

            if ($definition->type === 'select') {
                $this->assertNotSame([], $definition->options, "Select senza opzioni: {$definition->key}");
            }
        }

        $this->assertGreaterThan(15, count($keys));
    }

    public function test_ogni_impostazione_punta_a_una_configurazione_esistente(): void
    {
        foreach (SettingsRegistry::definitions() as $definition) {
            if ($definition->configPath === null) {
                continue;
            }

            $root = explode('.', $definition->configPath)[0];

            $this->assertNotNull(
                config($root),
                "Il file di configurazione '{$root}' non esiste (impostazione {$definition->key})."
            );
        }
    }
}
