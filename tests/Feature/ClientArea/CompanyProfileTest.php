<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\ClientPerson;
use App\Models\ClientProfileProposal;
use App\Models\User;
use App\Services\Clients\VisuraStructure;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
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

    private function visuraCompleta(): void
    {
        $this->letti = [...$this->letti,
            'altri_codici_ateco' => ['43.21.01', '41.20.00', '432201', '99.98.97'],
            'ambito_attivita' => 'Costruisce edifici e installa impianti fotovoltaici.',
            'persone_e_soci' => [
                ['nome' => 'ROSSI MARIO', 'tipo' => 'persona', 'ruoli' => ['amministratore', 'legale_rappresentante'], 'carica' => 'Amministratore unico', 'codice_fiscale' => 'RSSMRA80A01H501U'],
                ['nome' => 'Mario Rossi', 'tipo' => 'persona', 'ruoli' => ['socio'], 'percentuale' => '33,333%'],
                ['nome' => 'Verdi Anna', 'tipo' => 'persona', 'ruoli' => ['socio'], 'valore_quota' => '1.666,70', 'codice_fiscale' => 'VRDNNA80A41H501X'],
                ['nome' => 'Holding Alfa S.r.l.', 'tipo' => 'societa', 'ruoli' => ['socio'], 'percentuale' => 50, 'codice_fiscale' => '09876543210'],
                ['nome' => 'Beta spa', 'tipo' => 'societa', 'ruoli' => ['socio']],
            ],
        ];
    }

    public function test_dalla_visura_si_propongono_codici_settore_soci_e_attivita(): void
    {
        $this->visuraCompleta();
        $structure = $this->come($this->admin)->postJson('/clients/visura/leggi', ['file' => $this->pdf(), 'ai_processing_consent' => '1'])
            ->assertOk()->json('structure');

        $this->assertStringStartsWith('Costruzione di edifici', $structure['sector']);
        $this->assertSame(['43.21.01', '43.22.01'], array_column($structure['ateco'], 'code'));
        $this->assertNotNull($structure['ateco'][0]['title']);
        $this->assertSame(['99.98.97'], $structure['unknown_ateco']);
        $this->assertStringContainsString('fotovoltaici', $structure['activity_summary']);

        [$rossi, $verdi, $alfa, $beta] = $structure['owners'];
        $this->assertCount(4, $structure['owners'], 'Chi amministra e possiede sta in una riga sola.');
        $this->assertSame([true, true, 33.333, 'Amministratore unico'], [$rossi['is_administrator'], $rossi['is_shareholder'], $rossi['percent'], $rossi['role_title']]);
        $this->assertSame(['RSSMRA80A01H501U', null], [$rossi['fiscal_code'], $verdi['fiscal_code']], 'Un codice letto male non si propone.');
        $this->assertSame([16.667, true], [$verdi['percent'], $verdi['percent_computed']]);
        $this->assertEquals(['societa', 50, '09876543210'], [$alfa['kind'], $alfa['percent'], $alfa['vat_number']]);
        $this->assertNull($beta['percent'], 'Una quota che non c\'è non si inventa.');
        $this->assertSame(0, ClientPerson::query()->count());
    }

    public function test_gli_addetti_si_leggono_solo_se_sono_scritti(): void
    {
        $leggi = function (array $dati): array {
            $this->letti = [...array_diff_key($this->letti, ['addetti_totale' => 1, 'addetti_data' => 1]), ...$dati];
            $letta = $this->come($this->admin)->postJson('/clients/visura/leggi', ['file' => $this->pdf(uniqid()), 'ai_processing_consent' => '1'])->assertOk()->json('structure');

            return [$letta['employees_count'], $letta['employees_counted_on']];
        };

        $this->assertSame([35, '2026-03-31'], $leggi(['addetti_totale' => 35, 'addetti_data' => '2026-03-31']));
        $this->assertSame([1250, null], $leggi(['addetti_totale' => '1.250', 'addetti_data' => 'marzo 2026']));
        $this->assertSame([35, null], $leggi(['addetti_totale' => '35', 'addetti_data' => now()->addMonth()->toDateString()]));
        $this->assertSame([null, null], $leggi(['addetti_totale' => 'circa 35', 'addetti_data' => '2026-03-31']));
        $this->assertSame([null, null], $leggi(['addetti_totale' => 7.5]));
        $this->assertSame([null, null], $leggi([]));

        // Il cliente non li vede e non li fa leggere.
        $this->fba->grantAiConsent($this->admin);
        $this->letti['addetti_totale'] = 35;
        $this->carica()->assertOk()->assertJsonMissingPath('structure')->assertDontSee('addetti');
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->body(), 'addetti_totale'));
        $ultima = Http::recorded()->last()[0];
        $this->assertStringNotContainsString('addetti_totale', $ultima->body());
    }

    public function test_gli_addetti_si_salvano_con_data_e_fonte(): void
    {
        $salva = function (array $dati): Client {
            $this->come($this->admin)->put("/clients/{$this->fba->id}", ['company_name' => 'FBA', 'company_size' => 'micro', ...$dati])->assertSessionHasNoErrors();

            return $this->fba->refresh();
        };
        $letti = ['employees_count' => 35, 'employees_counted_on' => '2026-03-31', 'employees_source' => 'visura'];

        $this->assertSame('manuale', $salva($letti)->employees_source, 'Senza il file la fonte non è la visura.');
        $salva(['employees_count' => 34, ...array_slice($letti, 1), 'visura' => $this->pdf()]);
        $this->assertSame([34, '2026-03-31', 'visura'], [$this->fba->employees_count, $this->fba->employees_counted_on->toDateString(), $this->fba->employees_source]);

        // Un salvataggio che non li cambia, o che non li nomina, li lascia com'erano.
        $this->assertSame('visura', $salva(['employees_count' => 34, 'employees_counted_on' => '2026-03-31', 'employees_source' => 'manuale'])->employees_source);
        $this->assertSame(34, $salva([])->employees_count);

        $this->come($this->admin)->put("/clients/{$this->fba->id}", ['company_name' => 'FBA', 'company_size' => 'micro', 'employees_count' => 5, 'employees_counted_on' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('employees_counted_on');

        $vuota = $salva(['employees_count' => '', 'employees_counted_on' => '2026-03-31']);
        $this->assertSame([null, null, null], [$vuota->employees_count, $vuota->employees_counted_on, $vuota->employees_source]);
    }

    public function test_la_visura_da_drive_non_copre_gli_addetti_scritti_a_mano(): void
    {
        $leggi = function (int $addetti, ?string $data): ?int {
            app(VisuraStructure::class)->fillEmpty($this->fba, ['addetti_totale' => $addetti, 'addetti_data' => $data]);

            return $this->fba->refresh()->employees_count;
        };

        $this->fba->update(['employees_count' => 12, 'employees_source' => Client::HEADCOUNT_MANUAL]);
        $this->assertSame(12, $leggi(35, '2026-03-31'));

        $this->fba->update(['employees_count' => null, 'employees_source' => null]);
        $this->assertSame(35, $leggi(35, '2026-03-31'));
        $this->assertSame('visura', $this->fba->employees_source);
        $this->assertSame(35, $leggi(20, '2025-12-31'), 'Una visura più vecchia non cambia niente.');
        $this->assertSame(35, $leggi(20, null));
        $this->assertSame(40, $leggi(40, '2026-06-30'));
    }

    public function test_nell_area_cliente_soci_e_codici_non_escono(): void
    {
        $this->visuraCompleta();
        $this->fba->grantAiConsent($this->admin);

        $this->carica()->assertOk()->assertJsonMissingPath('structure')->assertDontSee('Verdi');
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->body(), 'persone_e_soci'));
    }

    public function test_quello_che_resta_spuntato_si_salva_senza_togliere_niente(): void
    {
        $holding = Client::create(['company_name' => 'Holding Alfa', 'company_size' => 'media', 'vat_number' => '09876543210']);
        $rossi = $this->fba->people()->create(['tenant_id' => $this->fba->tenant_id, 'full_name' => 'Mario Rossi', 'email' => 'rossi@prova.test', 'is_administrator' => true]);
        $this->fba->people()->create(['tenant_id' => $this->fba->tenant_id, 'full_name' => 'Vecchio Socio', 'is_shareholder' => true]);
        $this->fba->atecoCodes()->create(['code' => '62.01.00']);
        $scheda = ['company_name' => 'FBA', 'company_size' => 'piccola', 'ateco_code' => '41.20.00', 'activity_summary' => 'Edilizia.'];
        $salva = fn (array $dati) => $this->come($this->admin)->put("/clients/{$this->fba->id}", [...$scheda, ...$dati]);

        $salva(['secondary_ateco' => '43.21.01, 432201, 41.20.00', 'owners' => [
            ['kind' => 'persona', 'name' => 'ROSSI MARIO', 'percent' => '33,333', 'is_shareholder' => true, 'fiscal_code' => 'RSSMRA80A01H501U', 'role_title' => 'Amministratore unico'],
            ['kind' => 'societa', 'name' => 'Holding Alfa S.r.l.', 'percent' => '50', 'is_shareholder' => true, 'vat_number' => '09876543210'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['43.21.01', '43.22.01'], $this->fba->atecoCodes()->orderBy('code')->pluck('code')->all());
        $rossi->refresh();
        $this->assertSame([33.333, true, true, 'rossi@prova.test'], [$rossi->ownership_percent, $rossi->is_administrator, $rossi->is_shareholder, $rossi->email]);
        $this->assertSame('RSSMRA80A01H501U', $rossi->fiscal_code);
        $this->assertSame(2, $this->fba->people()->count(), 'Chi non è in visura resta.');
        $socia = $this->fba->participations()->sole();
        $this->assertSame(['in', 50.0, $holding->id], [$socia->direction, $socia->ownership_percent, $socia->participated_client_id]);
        $this->assertSame('Edilizia.', $this->fba->refresh()->activity_summary);

        // Salvare di nuovo non raddoppia, e senza il campo i codici restano.
        $salva(['owners' => [['kind' => 'societa', 'name' => 'Holding Alfa srl', 'percent' => '40', 'is_shareholder' => true]]])->assertSessionHasNoErrors();
        $this->assertSame(40.0, $this->fba->participations()->sole()->ownership_percent);
        $this->assertSame(2, $this->fba->atecoCodes()->count());

        $salva(['secondary_ateco' => '99.98.97'])->assertSessionHasErrors('secondary_ateco');
        $salva(['owners' => [['kind' => 'societa', 'name' => 'Beta spa', 'percent' => '']]])->assertSessionHasErrors('owners.0.percent');

        $this->come($this->admin)->get("/clients/{$this->fba->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('structure.people', 3)->has('structure.secondary_ateco', 2)->has('structure.ownership', 2)->where('structure.sector', fn (string $sector): bool => str_starts_with($sector, 'Costruzione di edifici')));
        $this->come($this->admin)->get("/clients/{$this->fba->id}/edit")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('secondaryAteco', 2));
    }

    public function test_la_visura_da_drive_riempie_solo_i_vuoti(): void
    {
        $this->visuraCompleta();
        $this->fba->update(['sector' => 'Edilizia', 'activity_summary' => null]);
        $this->fba->people()->create(['tenant_id' => $this->fba->tenant_id, 'full_name' => 'Scritta a mano', 'is_shareholder' => true]);

        app(VisuraStructure::class)->fillEmpty($this->fba, $this->letti);
        app(VisuraStructure::class)->fillEmpty($this->altra, $this->letti);

        $this->assertSame('Edilizia', $this->fba->refresh()->sector);
        $this->assertStringContainsString('fotovoltaici', $this->fba->activity_summary);
        $this->assertSame(1, $this->fba->people()->count());
        $this->assertSame([2, 1, 2], [$this->altra->people()->count(), $this->altra->participations()->count(), $this->altra->atecoCodes()->count()]);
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
