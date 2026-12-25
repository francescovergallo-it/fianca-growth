<?php

namespace Tests\Feature\ClientArea;

use App\Enums\ClientAreaTextKind;
use App\Enums\ClientNotificationType;
use App\Mail\ClientDigestMail;
use App\Models\AssistantConversation;
use App\Models\Client;
use App\Models\ClientAreaText;
use App\Models\ClientNotification;
use App\Models\User;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Una persona, due aziende.
 *
 * Quello che si difende è la separazione: una alla volta, e mai una cosa
 * dell'una scritta nell'altra.
 */
class MultipleCompaniesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $persona;

    private Client $fba;

    private Client $dbr;

    private Client $estranea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Mail::fake();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->fba = Client::create(['company_name' => 'FBA Costruzioni', 'company_size' => 'piccola']);
        $this->dbr = Client::create(['company_name' => 'DBR Appalti', 'company_size' => 'piccola']);
        $this->estranea = Client::create(['company_name' => 'Estranea', 'company_size' => 'piccola']);

        $this->persona = User::factory()->clientUser($this->fba->id)->create(['must_change_password' => false]);
        $this->persona->companies()->attach($this->dbr);
    }

    private function cambia(Client $azienda)
    {
        return $this->actingAs($this->persona)->post('/area-cliente/azienda', ['client_id' => $azienda->id]);
    }

    private function notifica(Client $azienda, string $chiave): void
    {
        app(ClientNotifier::class)->notify($azienda, ClientNotificationType::Messaggio, 'Titolo '.$chiave, 'Testo', $chiave);
    }

    public function test_si_passa_da_un_azienda_all_altra(): void
    {
        $this->actingAs($this->persona)->get('/area-cliente')->assertOk()
            ->assertInertia(fn ($page) => $page->has('companies', 2)->where('auth.user.client_id', $this->fba->id));

        $this->cambia($this->dbr)->assertRedirect('/area-cliente');

        $this->assertSame($this->dbr->id, $this->persona->fresh()->client_id);
        $this->assertCount(2, $this->persona->companyIds());
    }

    public function test_un_azienda_non_sua_non_esiste(): void
    {
        $this->cambia($this->estranea)->assertNotFound();
        $this->assertSame($this->fba->id, $this->persona->fresh()->client_id);
    }

    public function test_chi_ne_segue_una_non_vede_il_selettore_e_non_ha_bisogno_dell_intestazione(): void
    {
        $sola = User::factory()->clientUser($this->fba->id)->create(['must_change_password' => false]);

        $this->actingAs($sola)->get('/area-cliente')->assertInertia(fn ($page) => $page->has('companies', 0));
        $this->actingAs($sola)->post('/area-cliente/notifiche/segna-lette')->assertSessionMissing('error');
    }

    public function test_una_scheda_rimasta_sull_altra_azienda_non_scrive(): void
    {
        $invia = fn (Client $pagina) => $this->actingAs($this->persona->fresh())
            ->withHeader('X-Azienda', (string) $pagina->id)
            ->post('/area-cliente/documenti', [
                'title' => 'Visura', 'file' => UploadedFile::fake()->create('visura.pdf', 20, 'application/pdf'),
            ]);

        $this->cambia($this->dbr);

        // La pagina era di FBA, l'azienda attiva ora e' DBR.
        $invia($this->fba)->assertRedirect('/area-cliente')->assertSessionHas('error');
        $this->assertDatabaseCount('client_documents', 0);

        // Anche senza intestazione non si indovina.
        $this->flushHeaders();
        $this->actingAs($this->persona->fresh())->post('/area-cliente/notifiche/segna-lette')->assertSessionHas('error');
    }

    public function test_le_notifiche_arrivano_per_tutte_e_si_vedono_separate(): void
    {
        $this->notifica($this->fba, 'a');
        $this->notifica($this->dbr, 'b');
        $this->notifica($this->estranea, 'c');

        $this->assertSame(2, ClientNotification::query()->where('user_id', $this->persona->id)->count());

        $this->actingAs($this->persona)->get('/area-cliente/notifiche')->assertInertia(fn ($page) => $page
            ->has('notifications', 1)
            ->where('companies.0.name', 'DBR Appalti')
            ->where('companies.0.unread', 1));
    }

    public function test_aprire_la_notifica_dell_altra_azienda_ci_si_sposta(): void
    {
        $this->notifica($this->dbr, 'b');
        $notifica = ClientNotification::query()->firstOrFail();

        $this->actingAs($this->persona)->get("/area-cliente/notifiche/{$notifica->id}/apri")->assertRedirect();

        $this->assertSame($this->dbr->id, $this->persona->fresh()->client_id);
        $this->assertNotNull($notifica->fresh()->read_at);
    }

    public function test_il_riepilogo_e_uno_solo_e_conta_tutte_le_aziende_senza_nominarle(): void
    {
        $this->notifica($this->fba, 'a');
        $this->notifica($this->dbr, 'b');

        $this->artisan('fianca:send-client-digest')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(ClientDigestMail::class, function (ClientDigestMail $mail): bool {
            $html = $mail->render();

            return str_contains($html, '2 ') && ! str_contains($html, 'FBA Costruzioni') && ! str_contains($html, 'DBR Appalti');
        });
    }

    public function test_il_consenso_ai_vale_per_una_sola_azienda(): void
    {
        ClientAreaText::query()->create([
            'kind' => ClientAreaTextKind::ConsensoAi->value, 'slug' => 'consenso-ai', 'version' => 1,
            'title' => 'Consenso', 'body' => 'Testo', 'published_at' => now()->subDay(),
        ]);
        $decidi = fn (Client $a, bool $si) => $this->actingAs($this->persona->fresh())
            ->withHeader('X-Azienda', (string) $a->id)
            ->post('/area-cliente/privacy/consenso-ai', ['consent' => $si]);

        $decidi($this->fba, true)->assertSessionHas('success');
        $this->assertFalse((bool) $this->dbr->fresh()->ai_processing_consent);

        $this->cambia($this->dbr);
        $decidi($this->dbr, false);

        $this->assertTrue((bool) $this->fba->fresh()->ai_processing_consent);
        $this->assertDatabaseCount('client_area_text_acceptances', 2);
    }

    public function test_le_conversazioni_con_l_assistente_restano_separate(): void
    {
        $riga = AssistantConversation::query()->create([
            'user_id' => $this->persona->id, 'client_id' => $this->fba->id, 'title' => 'Di FBA', 'last_message_at' => now(),
        ]);

        $this->actingAs($this->persona)->get('/area-cliente/assistente')
            ->assertInertia(fn ($page) => $page->has('conversations', 1));
        $this->cambia($this->dbr);
        $this->actingAs($this->persona->fresh())->get('/area-cliente/assistente?conversazione='.$riga->id)
            ->assertInertia(fn ($page) => $page->has('conversations', 0)->where('conversation', null));
    }

    public function test_lo_studio_assegna_e_toglie_le_aziende(): void
    {
        $salva = fn (array $ids) => $this->actingAs($this->admin)->put("/users/{$this->persona->id}", [
            'name' => 'Francesco', 'email' => $this->persona->email, 'role' => 'client', 'client_ids' => $ids,
        ]);

        // Resta sull'azienda che aveva, se gli rimane.
        $salva([$this->dbr->id, $this->fba->id])->assertSessionHasNoErrors();
        $this->assertSame($this->fba->id, $this->persona->fresh()->client_id);

        $salva([$this->dbr->id])->assertSessionHasNoErrors();
        $this->assertSame($this->dbr->id, $this->persona->fresh()->client_id);
        $this->assertSame([$this->dbr->id], $this->persona->fresh()->companyIds());
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.clients_assigned']);

        $salva([])->assertSessionHasErrors('client_id');
    }

    public function test_aziende_di_studi_diversi_si_rifiutano(): void
    {
        \DB::table('tenants')->insertOrIgnore(['id' => 'altro', 'name' => 'Altro', 'created_at' => now(), 'updated_at' => now()]);
        \DB::table('clients')->where('id', $this->estranea->id)->update(['tenant_id' => 'altro']);
        $super = User::factory()->superadmin()->create(['must_change_password' => false]);

        $this->actingAs($super)->put("/users/{$this->persona->id}", [
            'name' => 'F', 'email' => $this->persona->email, 'role' => 'client',
            'client_ids' => [$this->fba->id, $this->estranea->id],
        ])->assertSessionHasErrors('client_id');
    }

    public function test_archiviata_l_azienda_attiva_si_passa_all_altra(): void
    {
        $this->fba->delete();

        $this->actingAs($this->persona->fresh())->get('/area-cliente')->assertOk();
        $this->assertSame($this->dbr->id, $this->persona->fresh()->client_id);
    }

    public function test_tornare_staff_toglie_le_aziende(): void
    {
        $this->actingAs($this->admin)->put("/users/{$this->persona->id}", [
            'name' => 'F', 'email' => $this->persona->email, 'role' => 'viewer',
        ])->assertSessionHasNoErrors();

        $this->assertSame([], $this->persona->fresh()->companyIds());
        $this->assertNull($this->persona->fresh()->client_id);
    }
}
