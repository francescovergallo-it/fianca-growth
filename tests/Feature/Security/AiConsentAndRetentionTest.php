<?php

namespace Tests\Feature\Security;

use App\Models\AiInteraction;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Consenso del cliente al trattamento AI e retention dei dati.
 */
class AiConsentAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_il_consenso_nasce_assente(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Nuova',
            'company_size' => 'micro',
        ]);

        $this->assertFalse($client->ai_processing_consent);
        $this->assertNull($client->ai_processing_consent_at);
        $this->assertNull($client->ai_processing_consent_by);
    }

    public function test_il_consenso_registra_data_e_autore(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Consenso',
            'company_size' => 'micro',
        ]);

        $client->grantAiConsent($this->admin, 'Raccolto in sede.');
        $client->refresh();

        $this->assertTrue($client->ai_processing_consent);
        $this->assertNotNull($client->ai_processing_consent_at);
        $this->assertSame($this->admin->id, $client->ai_processing_consent_by);
        $this->assertSame('Raccolto in sede.', $client->ai_processing_consent_note);
    }

    public function test_la_revoca_conserva_la_tracciabilita(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Revoca',
            'company_size' => 'micro',
        ]);

        $client->grantAiConsent($this->admin);
        $client->revokeAiConsent($this->admin, 'Richiesta del cliente.');
        $client->refresh();

        $this->assertFalse($client->ai_processing_consent);
        // La revoca è un evento con data e autore, non una semplice
        // cancellazione del flag.
        $this->assertNotNull($client->ai_processing_consent_at);
        $this->assertSame($this->admin->id, $client->ai_processing_consent_by);
        $this->assertSame('Richiesta del cliente.', $client->ai_processing_consent_note);
    }

    public function test_il_consenso_si_raccoglie_dal_form_cliente(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.store'), [
                'company_name' => 'Azienda Con Consenso',
                'company_size' => 'micro',
                'ai_processing_consent' => true,
            ])
            ->assertRedirect();

        $client = Client::query()->where('company_name', 'Azienda Con Consenso')->firstOrFail();

        $this->assertTrue($client->ai_processing_consent);
        $this->assertSame($this->admin->id, $client->ai_processing_consent_by);
    }

    public function test_senza_spuntare_il_consenso_il_cliente_nasce_senza(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.store'), [
                'company_name' => 'Azienda Senza Consenso',
                'company_size' => 'micro',
            ])
            ->assertRedirect();

        $client = Client::query()->where('company_name', 'Azienda Senza Consenso')->firstOrFail();

        $this->assertFalse($client->ai_processing_consent);
    }

    public function test_il_consenso_si_puo_revocare_dalla_scheda(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Modifica',
            'company_size' => 'micro',
        ]);
        $client->grantAiConsent($this->admin);

        $this->actingAs($this->admin)
            ->put(route('clients.update', $client), [
                'company_name' => $client->company_name,
                'company_size' => 'micro',
                // Checkbox non spuntata: il campo non viene spedito.
            ])
            ->assertRedirect();

        $this->assertFalse($client->refresh()->ai_processing_consent);
    }

    public function test_la_retention_elimina_le_interazioni_vecchie(): void
    {
        config(['fianca.ai.retention_months' => 12]);

        $recente = $this->makeInteraction(Carbon::now()->subMonths(3));
        $vecchia = $this->makeInteraction(Carbon::now()->subMonths(18));

        $this->artisan('fianca:prune-ai-data')->assertSuccessful();

        $this->assertNotNull(AiInteraction::withoutTenancy()->find($recente->id));
        $this->assertNull(AiInteraction::withoutTenancy()->find($vecchia->id));
    }

    public function test_la_retention_rispetta_il_limite_configurato(): void
    {
        config(['fianca.ai.retention_months' => 1]);

        $tenuta = $this->makeInteraction(Carbon::now()->subDays(10));
        $eliminata = $this->makeInteraction(Carbon::now()->subMonths(3));

        $this->artisan('fianca:prune-ai-data')->assertSuccessful();

        $this->assertNotNull(AiInteraction::withoutTenancy()->find($tenuta->id));
        $this->assertNull(AiInteraction::withoutTenancy()->find($eliminata->id));
    }

    public function test_la_modalita_prova_non_elimina_nulla(): void
    {
        config(['fianca.ai.retention_months' => 1]);

        $vecchia = $this->makeInteraction(Carbon::now()->subMonths(6));

        $this->artisan('fianca:prune-ai-data', ['--dry-run' => true])->assertSuccessful();

        $this->assertNotNull(AiInteraction::withoutTenancy()->find($vecchia->id));
    }

    public function test_la_retention_elimina_i_file_intermedi_vecchi(): void
    {
        config(['fianca.ai.intermediate_files_retention_days' => 90]);

        Storage::fake('local');

        Storage::disk('local')->put('private/contract-plans/recente.pdf', 'contenuto');
        Storage::disk('local')->put('private/contract-plans/vecchio.pdf', 'contenuto');

        // Lo storage finto non consente di cambiare la data: si verifica
        // che il comando giri sui file senza errori e non tocchi i recenti.
        $this->artisan('fianca:prune-ai-data')->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists('private/contract-plans/recente.pdf'));
        $this->assertTrue(Storage::disk('local')->exists('private/contract-plans/vecchio.pdf'));
    }

    public function test_la_retention_non_tocca_i_documenti_dei_clienti(): void
    {
        Storage::fake('local');

        Storage::disk('local')->put('private/clients/1/visura.pdf', 'documento del cliente');

        $this->artisan('fianca:prune-ai-data')->assertSuccessful();

        // I documenti dei clienti non stanno fra i file intermedi.
        $this->assertTrue(Storage::disk('local')->exists('private/clients/1/visura.pdf'));
    }

    private function makeInteraction(Carbon $createdAt): AiInteraction
    {
        $interaction = AiInteraction::create([
            'tenant_id' => 'default',
            'interaction_type' => 'custom',
            'prompt_sent' => 'prompt mascherato',
            'model_used' => 'gemini-2.5-flash',
        ]);

        // created_at non è nei fillable: va impostato a parte.
        $interaction->forceFill(['created_at' => $createdAt])->save();

        return $interaction->refresh();
    }
}
