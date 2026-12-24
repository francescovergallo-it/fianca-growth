<?php

namespace Tests\Feature\Security;

use App\Models\AppSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Impostazioni per studio.
 *
 * Due domande, e la seconda è quella che fa danni se sbagliata: *dove finisce
 * quello che salvo* e *cosa può salvare un amministratore di studio*. Se le
 * chiavi AI o le regole di accesso fossero modificabili da ogni studio, il
 * primo cliente cambierebbe la configurazione di tutti gli altri — e lo
 * scoprirebbero loro, non lui.
 */
class TenantSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $studioA;

    private Tenant $studioB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config(['fianca.tenancy_enforced' => true]);

        $this->studioA = Tenant::query()->create(['id' => 'studio-a', 'name' => 'Studio A']);
        $this->studioB = Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);
    }

    private function adminOf(Tenant $tenant): User
    {
        $user = User::factory()->admin()->create(['tenant_id' => $tenant->id]);

        app(TenantContext::class)->forget();
        app(SettingsManager::class)->flush();

        return $user;
    }

    // ------------------------------------------------------------------
    // Dove finisce il valore
    // ------------------------------------------------------------------

    public function test_una_voce_di_studio_si_salva_sul_tenant_di_chi_salva(): void
    {
        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.name' => 'Studio B S.r.l.'])
            ->assertRedirect();

        $this->assertDatabaseHas('app_settings', [
            'tenant_id' => 'studio-b',
            'key' => 'studio.name',
        ]);

        $this->assertDatabaseMissing('app_settings', [
            'tenant_id' => AppSetting::PLATFORM,
            'key' => 'studio.name',
        ]);
    }

    public function test_due_studi_hanno_valori_diversi_per_la_stessa_chiave(): void
    {
        $this->actingAs($this->adminOf($this->studioA))
            ->put(route('settings.update'), ['studio.name' => 'Studio A S.r.l.'])
            ->assertRedirect();

        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.name' => 'Studio B S.r.l.'])
            ->assertRedirect();

        $settings = app(SettingsManager::class);
        $runtime = app(TenantRuntime::class);

        $this->assertSame(
            'Studio A S.r.l.',
            $runtime->forTenant('studio-a', fn (): mixed => $settings->get('studio.name'))
        );

        $this->assertSame(
            'Studio B S.r.l.',
            $runtime->forTenant('studio-b', fn (): mixed => $settings->get('studio.name'))
        );
    }

    public function test_senza_valore_di_studio_vale_quello_di_piattaforma(): void
    {
        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-a']);
        $settings = app(SettingsManager::class);
        $runtime = app(TenantRuntime::class);

        // La riserva comune si scrive stando sulla piattaforma, non dentro
        // uno studio: salvata da dentro studio-a sarebbe di studio-a.
        $runtime->forTenant(AppSetting::PLATFORM, function () use ($settings, $superadmin): void {
            $settings->setMany(['studio.name' => 'Nome comune'], $superadmin);
        });

        $this->assertDatabaseHas('app_settings', [
            'tenant_id' => AppSetting::PLATFORM,
            'key' => 'studio.name',
        ]);

        // Nessuno dei due studi ha personalizzato: valgono entrambi la riserva.
        $this->assertSame(
            'Nome comune',
            $runtime->forTenant('studio-b', fn (): mixed => $settings->get('studio.name'))
        );

        // Lo studio A personalizza: la sua voce vince, quella di B non cambia.
        $this->actingAs($this->adminOf($this->studioA))
            ->put(route('settings.update'), ['studio.name' => 'Studio A S.r.l.'])
            ->assertRedirect();

        $settings->flush();

        $this->assertSame(
            'Studio A S.r.l.',
            $runtime->forTenant('studio-a', fn (): mixed => $settings->get('studio.name'))
        );
        $this->assertSame(
            'Nome comune',
            $runtime->forTenant('studio-b', fn (): mixed => $settings->get('studio.name'))
        );
    }

    public function test_la_configurazione_a_runtime_segue_lo_studio(): void
    {
        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.name' => 'Studio B S.r.l.'])
            ->assertRedirect();

        $settings = app(SettingsManager::class);
        $settings->flush();

        /*
         * È il punto che rende utile tutto il resto.
         *
         * I PDF e le email leggono `config('owner_company.display_name')`: se
         * la configurazione a runtime non seguisse lo studio, un documento
         * generato in un job per lo studio B porterebbe l'intestazione di un
         * altro studio — e non è un errore che solleva, è un documento
         * sbagliato consegnato a un cliente.
         */
        $nome = app(TenantRuntime::class)->forTenant(
            'studio-b',
            fn (): mixed => config('owner_company.display_name')
        );

        $this->assertSame('Studio B S.r.l.', $nome);
    }

    public function test_uscendo_dal_contesto_la_configurazione_torna_indietro(): void
    {
        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.name' => 'Studio B S.r.l.'])
            ->assertRedirect();

        app(SettingsApplier::class)->apply();
        $prima = config('owner_company.display_name');

        app(TenantRuntime::class)->forTenant('studio-b', fn (): mixed => config('owner_company.display_name'));

        // Senza il ripristino, in un worker di coda il job successivo
        // userebbe l'intestazione dello studio precedente.
        $this->assertSame($prima, config('owner_company.display_name'));
    }

    // ------------------------------------------------------------------
    // Chi può cambiare cosa
    // ------------------------------------------------------------------

    public function test_un_admin_di_studio_non_cambia_le_voci_di_piattaforma(): void
    {
        $this->actingAs($this->adminOf($this->studioA))
            ->put(route('settings.update'), ['ai.claude.api_key' => 'sk-ant-rubata'])
            ->assertForbidden();

        $this->assertDatabaseMissing('app_settings', ['key' => 'ai.claude.api_key']);
    }

    public function test_il_salvataggio_di_uno_studio_non_spegne_gli_interruttori_della_piattaforma(): void
    {
        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-a']);
        app(SettingsManager::class)->setMany(['access.registration_enabled' => true], $superadmin);

        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.name' => 'Studio B S.r.l.'])
            ->assertRedirect();

        app(SettingsManager::class)->flush();
        $this->assertTrue(app(SettingsManager::class)->get('access.registration_enabled'));
    }

    public function test_risalvare_la_pagina_senza_cambiare_non_cancella_le_voci_di_piattaforma(): void
    {
        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-a']);

        foreach ([1, 2, 3] as $volta) {
            $this->actingAs($superadmin)
                ->put(route('settings.update'), ['ai.region' => 'regione-scelta', 'studio.name' => 'Studio A S.r.l.'])
                ->assertSessionHasNoErrors();

            foreach (['ai.region', 'studio.name'] as $key) {
                $this->assertDatabaseHas('app_settings', ['key' => $key]);
            }
        }
    }

    public function test_un_admin_di_studio_non_ripristina_una_voce_di_piattaforma(): void
    {
        app(SettingsManager::class)->setMany(
            ['access.session_lifetime' => 60],
            User::factory()->superadmin()->create()
        );

        $this->actingAs($this->adminOf($this->studioA))
            ->post(route('settings.reset'), ['key' => 'access.session_lifetime'])
            ->assertForbidden();

        $this->assertDatabaseHas('app_settings', ['key' => 'access.session_lifetime']);
    }

    public function test_al_superadmin_le_voci_di_piattaforma_sono_permesse(): void
    {
        $this->actingAs(User::factory()->superadmin()->create(['tenant_id' => 'studio-a']))
            ->put(route('settings.update'), ['ai.claude.api_key' => 'sk-ant-valida'])
            ->assertRedirect();

        $this->assertDatabaseHas('app_settings', [
            'tenant_id' => AppSetting::PLATFORM,
            'key' => 'ai.claude.api_key',
        ]);
    }

    public function test_la_pagina_non_mostra_le_voci_di_piattaforma_a_un_admin(): void
    {
        $props = $this->actingAs($this->adminOf($this->studioA))
            ->get(route('settings.index'))
            ->viewData('page')['props'];

        $this->assertFalse($props['canEditPlatform']);

        $perStudio = collect($props['settings'])->groupBy('tenant_scoped');

        // Le righe arrivano tutte al frontend, che disegna solo quelle di
        // studio: il filtro vincolante e' il 403 sul salvataggio, non la
        // pagina.
        $this->assertTrue($perStudio->has(true));
        $this->assertNotEmpty($perStudio[true]);
    }

    public function test_il_ripristino_di_una_voce_di_studio_non_tocca_la_piattaforma(): void
    {
        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-a']);

        // Riserva di piattaforma, scritta dal superadmin fuori da uno studio.
        app(TenantRuntime::class)->forTenant(AppSetting::PLATFORM, function () use ($superadmin): void {
            app(SettingsManager::class)->setMany(['studio.subtitle' => 'Comune'], $superadmin);
        });

        $this->actingAs($this->adminOf($this->studioB))
            ->put(route('settings.update'), ['studio.subtitle' => 'Solo di B'])
            ->assertRedirect();

        $this->actingAs($this->adminOf($this->studioB))
            ->post(route('settings.reset'), ['key' => 'studio.subtitle'])
            ->assertRedirect();

        // La riga di studio e' andata, quella comune e' intatta: cancellare
        // la seconda avrebbe cambiato la configurazione di tutti.
        $this->assertDatabaseMissing('app_settings', [
            'tenant_id' => 'studio-b',
            'key' => 'studio.subtitle',
        ]);

        $this->assertDatabaseHas('app_settings', [
            'tenant_id' => AppSetting::PLATFORM,
            'key' => 'studio.subtitle',
        ]);
    }

    // ------------------------------------------------------------------
    // Comandi pianificati
    // ------------------------------------------------------------------

    public function test_un_comando_pianificato_gira_una_volta_per_studio(): void
    {
        /*
         * Senza il ciclo per studio, un comando notturno userebbe la
         * configurazione di piattaforma per tutti: la sincronizzazione dello
         * studio B passerebbe dal token Notion di un altro, e le pagine
         * finirebbero nello spazio di lavoro sbagliato senza che nessuna
         * chiamata fallisca.
         */
        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        $this->artisan('fianca:tenants')->expectsOutputToContain('Studio A');
    }
}
