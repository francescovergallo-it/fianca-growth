<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\ClientProfileProposal;
use App\Models\User;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * La visura letta dall'AI e «La mia azienda».
 *
 * Si difendono tre cose: senza consenso non esce niente, il cliente propone
 * e non scrive, e lo studio conferma quello che ha visto.
 */
class CompanyProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $persona;

    private Client $fba;

    private Client $altra;

    /** @var array<string, mixed> */
    private array $letti = [
        'company_name' => 'FBA COSTRUZIONI SRL',
        'vat_number' => 'IT01234567890',
        'fiscal_code' => '01234567890',
        'rea_number' => 'TA-123456',
        'share_capital' => '10.000,00',
        'ateco_code' => '41.20.00',
        'registered_office_city' => 'Taranto',
        'registered_office_province' => 'ta',
        'pec' => 'non una pec',
    ];

    private int $statoHub = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DocumentTypeSeeder::class);
        Storage::fake('local');

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => 'https://hub.prova',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
        ]);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->fba = Client::create(['company_name' => 'FBA', 'company_size' => 'piccola', 'notes' => 'NOTA-INTERNA']);
        $this->altra = Client::create(['company_name' => 'Altra', 'company_size' => 'piccola']);
        $this->persona = User::factory()->clientUser($this->fba->id)->create(['must_change_password' => false]);

        RateLimiter::clear('visura-cliente:'.$this->fba->id);

        Http::fake(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/esegui')
            ? Http::response(['esito' => 'ok', 'testo' => json_encode($this->letti)], $this->statoHub)
            : Http::response([], 404));
    }

    private function come(User $user): static
    {
        return $this->actingAs($user)->withSession(['hub' => [
            'access_token' => 'gettone', 'refresh_token' => 'r', 'scade_at' => now()->addHour()->getTimestamp(),
            'verificato_at' => now()->getTimestamp(), 'acceso_at' => now()->getTimestamp(), 'amministratore' => false,
        ]]);
    }

    private function pdf(string $contenuto = 'visura'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('visura.pdf', "%PDF-1.4\n".$contenuto);
    }

    private function carica(string $contenuto = 'visura'): TestResponse
    {
        return $this->come($this->persona)->postJson('/area-cliente/la-mia-azienda/visura', ['file' => $this->pdf($contenuto)]);
    }

    private function invia(array $dati): TestResponse
    {
        return $this->come($this->persona)->post('/area-cliente/la-mia-azienda', ['company_name' => 'FBA', ...$dati]);
    }

    private function decidi(array $accettati, int $revisione = 1, ?string $nota = null): TestResponse
    {
        $proposta = ClientProfileProposal::query()->latest('id')->firstOrFail();

        return $this->come($this->admin)->post("/clients/{$this->fba->id}/dati-proposti/{$proposta->id}", [
            'accepted' => $accettati, 'revision' => $revisione, 'note' => $nota,
        ]);
    }

    public function test_senza_consenso_la_visura_si_archivia_ma_non_esce(): void
    {
        $this->carica()->assertOk()->assertJson(['fields' => []]);

        Http::assertNothingSent();
        $this->assertSame(1, ClientDocument::query()->where('client_id', $this->fba->id)->count());
    }

    public function test_con_il_consenso_si_leggono_i_dati_e_non_si_salva_niente(): void
    {
        $this->fba->grantAiConsent($this->admin);

        $this->carica()->assertOk()
            ->assertJsonPath('fields.vat_number', '01234567890')
            ->assertJsonPath('fields.share_capital', '10000.00')
            ->assertJsonPath('fields.registered_office_province', 'TA')
            // La forma sbagliata non si propone: si dice che manca.
            ->assertJsonMissingPath('fields.pec')
            ->assertJsonFragment(['PEC']);

        $this->assertNull($this->fba->fresh()->vat_number);

        // Rileggere lo stesso file non crea una seconda versione.
        $this->carica()->assertOk();
        $this->assertSame(1, ClientDocument::query()->where('client_id', $this->fba->id)->count());
    }

    public function test_spenta_dall_interruttore_non_esce_niente(): void
    {
        config(['fianca.client_visura.enabled' => false]);
        $this->fba->grantAiConsent($this->admin);

        $this->carica()->assertOk()->assertJson(['fields' => []]);
        Http::assertNothingSent();
    }

    public function test_il_credito_finito_non_si_racconta_al_cliente(): void
    {
        $this->fba->grantAiConsent($this->admin);
        $this->statoHub = 402;

        $messaggio = $this->carica()->assertStatus(422)->json('message');

        $this->assertStringContainsString('a mano', $messaggio);
        $this->assertStringNotContainsString('credito', $messaggio);
    }

    public function test_c_e_un_tetto_di_letture_al_giorno(): void
    {
        config(['fianca.client_visura.max_per_day' => 1]);
        $this->fba->grantAiConsent($this->admin);

        $this->carica('a')->assertOk();
        $this->carica('b')->assertStatus(429);
        Http::assertSentCount(1);
    }

    public function test_il_cliente_propone_e_non_scrive_sulla_scheda(): void
    {
        $this->invia(['vat_number' => 'IT 01234567890', 'contact_phone' => '099 000000', 'notes' => 'X', 'company_size' => 'micro'])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->fba->fresh()->vat_number);
        $proposta = ClientProfileProposal::query()->sole();
        $this->assertSame(['vat_number' => '01234567890', 'contact_phone' => '099 000000'], $proposta->proposed_changes);

        $avviso = Alert::query()->where('type', AlertType::ClientProfileProposed->value)->sole();
        $this->assertNull($avviso->client_message);

        // Correggendola si aggiorna la stessa, e resta un avviso solo.
        $this->invia(['vat_number' => '01234567891']);
        $this->assertSame(2, ClientProfileProposal::query()->sole()->revision);
        $this->assertSame(1, Alert::query()->where('type', AlertType::ClientProfileProposed->value)->count());

        // Tornando ai dati di prima si ritira.
        $this->invia([]);
        $this->assertSame(0, ClientProfileProposal::query()->count());
        $this->assertFalse($avviso->fresh()->isOpen());
    }

    public function test_un_dato_sbagliato_si_ferma_uno_vecchio_no(): void
    {
        $this->fba->update(['vat_number' => 'VECCHIO-FORMATO']);

        $this->invia(['vat_number' => 'VECCHIO-FORMATO', 'contact_phone' => '1'])->assertSessionHasNoErrors();
        $this->invia(['vat_number' => '123', 'company_name' => ''])->assertSessionHasErrors(['vat_number', 'company_name']);
    }

    public function test_lo_studio_conferma_solo_quello_che_va_bene(): void
    {
        $this->invia(['vat_number' => '01234567890', 'ateco_code' => '41.20.00']);

        $this->come($this->admin)->get("/clients/{$this->fba->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->has('profile_proposal.rows', 2)->where('can_review_profile', true));

        // Rifiutare senza dire perché lascia il cliente davanti a un muro.
        $this->decidi(['vat_number'])->assertSessionHas('error');
        $this->assertNull($this->fba->fresh()->vat_number);

        $this->decidi(['vat_number', 'company_size'], nota: 'ATECO secondario')->assertSessionHas('success');

        $fba = $this->fba->fresh();
        $this->assertSame('01234567890', $fba->vat_number);
        $this->assertNull($fba->ateco_code);
        $this->assertSame(0, Alert::query()->where('type', AlertType::ClientProfileProposed->value)->open()->count());

        $notifica = ClientNotification::query()->where('user_id', $this->persona->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString('ATECO secondario', $notifica->body);
        $this->assertStringEndsWith('/area-cliente/la-mia-azienda', (string) $notifica->actionUrl());

        $this->come($this->persona)->get('/area-cliente/la-mia-azienda')
            ->assertInertia(fn ($page) => $page->where('lastReview.refused', ['ateco_code']));
    }

    public function test_non_si_conferma_una_proposta_cambiata_nel_frattempo(): void
    {
        $this->invia(['vat_number' => '01234567890']);
        $this->invia(['vat_number' => '99999999999']);

        $this->decidi(['vat_number'], revisione: 1)->assertSessionHas('error');
        $this->assertNull($this->fba->fresh()->vat_number);

        $this->decidi(['vat_number'], revisione: 2)->assertSessionHas('success');
        $this->assertSame('99999999999', $this->fba->fresh()->vat_number);
    }

    public function test_chi_puo_decidere(): void
    {
        $this->invia(['vat_number' => '01234567890']);
        $id = ClientProfileProposal::query()->sole()->id;
        $corpo = ['accepted' => ['vat_number'], 'revision' => 1];

        $this->come($this->persona)->post("/clients/{$this->fba->id}/dati-proposti/{$id}", $corpo)->assertForbidden();
        $this->come($this->admin)->post("/clients/{$this->altra->id}/dati-proposti/{$id}", $corpo)->assertNotFound();

        $operatore = User::factory()->editor()->create(['must_change_password' => false]);
        $risposta = $this->come($operatore)->post("/clients/{$this->fba->id}/dati-proposti/{$id}", $corpo);
        $this->assertContains($risposta->status(), [403, 404]);

        $this->assertNull($this->fba->fresh()->vat_number);
    }

    public function test_la_pagina_non_mostra_le_note_interne(): void
    {
        $this->come($this->persona)->get('/area-cliente/la-mia-azienda')->assertOk()
            ->assertInertia(fn ($page) => $page->component('ClientArea/Company')->where('current.company_name', 'FBA'))
            ->assertDontSee('NOTA-INTERNA');
    }

    public function test_una_pagina_di_un_altra_azienda_si_ferma_con_un_messaggio_json(): void
    {
        $this->persona->companies()->attach($this->altra);

        $this->come($this->persona)
            ->postJson('/area-cliente/la-mia-azienda/visura', ['file' => $this->pdf()], ['X-Azienda' => (string) $this->altra->id])
            ->assertStatus(409)->assertJsonStructure(['message']);

        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_lo_studio_legge_la_visura_prima_di_creare_il_cliente(): void
    {
        $this->come($this->admin)->postJson('/clients/visura/leggi', ['file' => $this->pdf()])
            ->assertStatus(422)->assertJsonValidationErrors('ai_processing_consent');
        Http::assertNothingSent();

        $this->come($this->admin)->postJson('/clients/visura/leggi', ['file' => $this->pdf(), 'ai_processing_consent' => '1'])
            ->assertOk()->assertJsonPath('fields.company_name', 'FBA COSTRUZIONI SRL');
        $this->assertSame(2, Client::query()->count());

        $this->come($this->admin)->post('/clients', [
            'company_name' => 'Nuova srl', 'company_size' => 'micro', 'share_capital' => '10.000,00',
            'ateco_code' => '41.20.00', 'ai_processing_consent' => '1', 'visura' => $this->pdf(),
        ])->assertSessionHasNoErrors();

        $nuova = Client::query()->where('company_name', 'Nuova srl')->sole();
        $this->assertSame('10000.00', $nuova->share_capital);
        $this->assertSame('41.20.00', $nuova->ateco_code);
        $this->assertTrue($nuova->ai_processing_consent);
        $this->assertSame(1, ClientDocument::query()->where('client_id', $nuova->id)->count());
    }

    public function test_in_modifica_vale_il_consenso_registrato(): void
    {
        $corpo = fn () => ['file' => $this->pdf(), 'client_id' => $this->fba->id, 'ai_processing_consent' => '1'];

        $this->come($this->admin)->postJson('/clients/visura/leggi', $corpo())->assertStatus(422);
        Http::assertNothingSent();

        $this->fba->grantAiConsent($this->admin);
        $this->come($this->admin)->postJson('/clients/visura/leggi', $corpo())->assertOk();

        // Un operatore non legge per conto di un cliente che non segue.
        $operatore = User::factory()->editor()->create(['must_change_password' => false]);
        $risposta = $this->come($operatore)->postJson('/clients/visura/leggi', $corpo());
        $this->assertContains($risposta->status(), [403, 404]);

        $this->come($this->admin)->post("/clients/{$this->fba->id}", [
            '_method' => 'put', 'company_name' => 'FBA', 'company_size' => 'piccola',
            'ai_processing_consent' => '1', 'visura' => $this->pdf(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, ClientDocument::query()->where('client_id', $this->fba->id)->count());
    }

    public function test_il_cliente_non_usa_la_lettura_dello_studio(): void
    {
        $this->come($this->persona)->postJson('/clients/visura/leggi', ['file' => $this->pdf(), 'ai_processing_consent' => '1'])
            ->assertForbidden();
        Http::assertNothingSent();
    }
}
