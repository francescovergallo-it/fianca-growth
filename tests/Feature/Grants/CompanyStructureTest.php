<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Grants\CompanyStructureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Soggetti e partecipazioni.
 *
 * Due cose vanno presidiate più delle altre:
 *
 * - la **scadenza del documento d'identità**, che è il motivo per cui la
 *   tabella delle persone esiste: scaduto quello di un amministratore, la
 *   domanda si ferma il giorno della presentazione;
 * - il fatto che una partecipazione registrata **non entri in nessun
 *   calcolo**. Una riga in pagina fa credere che se ne sia tenuto conto, e
 *   questa è la convinzione sbagliata più costosa di tutta la sezione.
 */
class CompanyStructureTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    private function structure(): CompanyStructureService
    {
        return app(CompanyStructureService::class);
    }

    // ------------------------------------------------------------------
    // Persone
    // ------------------------------------------------------------------

    public function test_un_soggetto_si_crea_dalla_scheda(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.people.store', $this->client), [
                'full_name' => 'Mario Rossi',
                'fiscal_code' => 'rssmra80a01l049p',
                'is_administrator' => true,
                'is_shareholder' => true,
                'ownership_percent' => '51,5',
                'identity_document_type' => 'carta_identita',
                'identity_document_expires_at' => '2027-03-15',
            ])
            ->assertRedirect();

        $person = ClientPerson::query()->firstOrFail();

        $this->assertSame('Mario Rossi', $person->full_name);

        // Il codice fiscale si normalizza: due righe con lo stesso codice
        // scritto in modi diversi sarebbero due persone diverse.
        $this->assertSame('RSSMRA80A01L049P', $person->fiscal_code);

        // «51,5» con la virgola: è come lo scrive chi legge una visura.
        $this->assertSame(51.5, $person->ownership_percent);
        $this->assertSame($this->client->tenant_id, $person->tenant_id);
    }

    public function test_la_quota_si_registra_solo_per_i_soci(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.people.store', $this->client), [
                'full_name' => 'Amministratore non socio',
                'is_administrator' => true,
                'is_shareholder' => false,
                'ownership_percent' => '30',
            ])
            ->assertRedirect();

        /*
         * Una quota su chi non è socio non somma con le altre, e il totale
         * delle quote è il controllo più immediato che si ha su questi dati.
         */
        $this->assertNull(ClientPerson::query()->firstOrFail()->ownership_percent);
    }

    public function test_il_documento_di_un_altra_azienda_viene_rifiutato(): void
    {
        $altra = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        $tipo = DocumentType::factory()->create(['code' => 'identita_test']);

        $documentoAltrui = $altra->clientDocuments()->create([
            'tenant_id' => 'default',
            'document_type_id' => $tipo->id,
            'title' => 'Carta d\'identità di un altro',
            'disk' => 'local',
            'path' => 'x/y.pdf',
            'original_filename' => 'y.pdf',
        ]);

        /*
         * Senza il vincolo sul client_id la riga si creerebbe e il link in
         * pagina aprirebbe il documento di un'altra impresa: nessun errore a
         * video, file sbagliato allegato alla domanda.
         */
        $this->actingAs($this->admin)
            ->post(route('clients.profile.people.store', $this->client), [
                'full_name' => 'Mario Rossi',
                'is_administrator' => true,
                'identity_document_id' => $documentoAltrui->id,
            ])
            ->assertSessionHasErrors('identity_document_id');

        $this->assertSame(0, ClientPerson::query()->count());
    }

    // ------------------------------------------------------------------
    // Scadenze dei documenti d'identità
    // ------------------------------------------------------------------

    public function test_scaduto_in_scadenza_e_mancante_sono_tre_stati_diversi(): void
    {
        $oggi = Carbon::parse('2026-11-18');

        $this->makePerson('Scaduto', $oggi->copy()->subDay());
        $this->makePerson('In scadenza', $oggi->copy()->addDays(30));
        $this->makePerson('Valido', $oggi->copy()->addYears(2));
        $this->makePerson('Senza scadenza', null);

        $stato = $this->structure()->summary($this->client, $oggi)['identity'];

        $this->assertSame(['Scaduto'], $stato['expired']);
        $this->assertSame(['In scadenza'], $stato['expiring']);

        /*
         * «Manca la scadenza» è una segnalazione a parte da «è scaduto».
         *
         * Confonderle produce il peggiore dei due errori: un documento di cui
         * non sappiamo niente trattato come valido.
         */
        $this->assertSame(['Senza scadenza'], $stato['missing']);
        $this->assertSame(4, $stato['required_count']);
    }

    public function test_un_documento_che_scade_oggi_non_e_ancora_scaduto(): void
    {
        $oggi = Carbon::parse('2026-11-18');

        $this->makePerson('Scade oggi', $oggi->copy());

        $stato = $this->structure()->summary($this->client, $oggi)['identity'];

        // Scade *alla fine* del giorno: segnalarlo come scaduto manderebbe a
        // rifare un documento ancora valido.
        $this->assertSame([], $stato['expired']);
        $this->assertSame(['Scade oggi'], $stato['expiring']);
    }

    public function test_chi_non_ha_ruoli_non_entra_nel_conteggio(): void
    {
        ClientPerson::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'full_name' => 'Contatto senza ruolo',
        ]);

        $stato = $this->structure()->summary($this->client)['identity'];

        // Il documento d'identità serve per amministratori, legali
        // rappresentanti e soci: chiederlo a un contatto è rumore.
        $this->assertSame(0, $stato['required_count']);
        $this->assertSame([], $stato['missing']);
    }

    // ------------------------------------------------------------------
    // Partecipazioni
    // ------------------------------------------------------------------

    public function test_una_partecipazione_si_registra_con_o_senza_anagrafica(): void
    {
        $beta = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'piccola',
        ]);

        $this->actingAs($this->admin)
            ->post(route('clients.profile.participations.store', $this->client), [
                'participated_name' => 'Beta S.r.l.',
                'participated_client_id' => $beta->id,
                'ownership_percent' => '60',
            ])->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('clients.profile.participations.store', $this->client), [
                'participated_name' => 'Gamma S.p.A.',
                'ownership_percent' => '30',
            ])->assertRedirect();

        $riepilogo = $this->structure()->summary($this->client)['aggregation'];

        $this->assertSame(2, $riepilogo['participations_count']);

        /*
         * La riga non collegata è il punto.
         *
         * Documenta il legame ma non alimenta nessun calcolo: di quella
         * società non abbiamo i bilanci. La differenza fra «lo sappiamo» e
         * «lo possiamo calcolare» deve arrivare in pagina.
         */
        $this->assertSame(1, $riepilogo['unlinked_count']);
        $this->assertSame(['Gamma S.p.A.'], $riepilogo['unlinked_names']);
    }

    public function test_un_azienda_non_partecipa_se_stessa(): void
    {
        /*
         * Senza il controllo, il giorno in cui il calcolo aggregato esisterà
         * sommerebbe l'azienda a se stessa: fatturato doppio, classe
         * dimensionale sbagliata, nessun errore a video.
         */
        $this->actingAs($this->admin)
            ->post(route('clients.profile.participations.store', $this->client), [
                'participated_name' => 'Alfa S.r.l.',
                'participated_client_id' => $this->client->id,
                'ownership_percent' => '10',
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, ClientParticipation::query()->count());
    }

    public function test_la_partecipazione_si_vede_dai_due_lati(): void
    {
        $beta = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'piccola',
        ]);

        $this->actingAs($this->admin)
            ->post(route('clients.profile.participations.store', $this->client), [
                'participated_name' => 'Beta S.r.l.',
                'participated_client_id' => $beta->id,
                'ownership_percent' => '60',
            ])->assertRedirect();

        // Il dimensionamento aggregato guarda in entrambe le direzioni: chi
        // possiede chi cambia il conto.
        $daSotto = $this->structure()->summary($beta)['participated_by'];

        $this->assertCount(1, $daSotto);
        $this->assertSame('Alfa S.r.l.', $daSotto[0]['owner_name']);
        $this->assertSame(60.0, $daSotto[0]['ownership_percent']);
    }

    public function test_il_rapporto_non_viene_dedotto_dalla_percentuale(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.participations.store', $this->client), [
                'participated_name' => 'Delta S.r.l.',
                'ownership_percent' => '70',
            ])->assertRedirect();

        /*
         * 70% «sembra» collegata. Il sistema non lo scrive: le soglie sono in
         * corso di validazione e il controllo non dipende solo dalla quota —
         * esistono controllo di fatto, patti parasociali, diritti di voto
         * diversi dalle quote. Lo decide una persona.
         */
        $this->assertNull(ClientParticipation::query()->firstOrFail()->relation_type);

        $riepilogo = $this->structure()->summary($this->client)['aggregation'];
        $this->assertSame(1, $riepilogo['unclassified_count']);
        $this->assertStringContainsString('NON vengono aggregati', $riepilogo['notice']);
    }

    public function test_la_scheda_mostra_soggetti_e_partecipazioni(): void
    {
        $this->makePerson('Mario Rossi', Carbon::today()->addYear());

        $props = $this->actingAs($this->admin)
            ->get(route('clients.profile.show', $this->client))
            ->viewData('page')['props'];

        $this->assertArrayHasKey('structure', $props);
        $this->assertCount(1, $props['structure']['people']);
        $this->assertSame('Mario Rossi', $props['structure']['people'][0]['full_name']);
    }

    // ------------------------------------------------------------------
    // Perimetro
    // ------------------------------------------------------------------

    public function test_un_operatore_non_assegnato_non_tocca_i_soggetti(): void
    {
        $operatore = User::factory()->editor()->create();

        $this->actingAs($operatore)
            ->post(route('clients.profile.people.store', $this->client), [
                'full_name' => 'Intruso',
                'is_administrator' => true,
            ])
            ->assertForbidden();

        $this->assertSame(0, ClientPerson::query()->count());
    }

    public function test_il_soggetto_di_un_altra_azienda_da_404(): void
    {
        $altra = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        $personaAltrui = ClientPerson::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altra->id,
            'full_name' => 'Socio di Beta',
            'is_shareholder' => true,
        ]);

        // `scopeBindings()`: il soggetto deve appartenere all'azienda
        // nell'URL, e la verifica avviene prima del controller.
        $this->actingAs($this->admin)
            ->delete(route('clients.profile.people.destroy', [$this->client, $personaAltrui]))
            ->assertNotFound();

        $this->assertDatabaseHas('client_people', ['id' => $personaAltrui->id]);
    }

    private function makePerson(string $name, ?Carbon $expiry): ClientPerson
    {
        return ClientPerson::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'full_name' => $name,
            'is_administrator' => true,
            'identity_document_type' => 'carta_identita',
            'identity_document_expires_at' => $expiry,
        ]);
    }
}
