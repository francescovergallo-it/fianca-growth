<?php

namespace Tests\Feature\ClientArea;

use App\Enums\ClientAreaTextKind;
use App\Http\Middleware\EnsurePrivacyAcknowledged;
use App\Models\Client;
use App\Models\ClientAreaText;
use App\Models\ClientAreaTextAcceptance;
use App\Models\User;
use App\Services\ClientArea\ClientAreaTextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Testi dell'Area Cliente: guida, informativa privacy, consenso AI.
 *
 * Tre proprietà, e tutte e tre hanno conseguenze fuori dal software.
 *
 * **Niente informativa pubblicata, niente gate.** È il caso normale finché il
 * titolare non ha scritto la sua. Un testo segnaposto mostrato come
 * informativa sarebbe peggio di nessuna informativa, perché farebbe credere
 * che ci sia.
 *
 * **Una versione pubblicata non si modifica.** Fra due anni la domanda non
 * sarà «il cliente ha accettato», sarà «cosa aveva accettato». Se il testo
 * della v1 è stato riscritto sul posto, l'accettazione registrata non prova
 * niente.
 *
 * **Il consenso AI non blocca.** Un consenso necessario per usare il servizio
 * non è liberamente prestato e quindi non è valido. Chi dice no usa l'area
 * esattamente come prima.
 */
class ClientAreaTextTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private User $clientUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);
    }

    private function texts(): ClientAreaTextService
    {
        return app(ClientAreaTextService::class);
    }

    private function makeText(
        ClientAreaTextKind $kind,
        string $title = 'Informativa privacy',
        string $body = 'Il titolare del trattamento è...',
        bool $publish = true,
    ): ClientAreaText {
        $text = $this->texts()->create([
            'kind' => $kind->value,
            'title' => $title,
            'body' => $body,
        ], $this->admin);

        return $publish ? $this->texts()->publish($text, $this->admin) : $text;
    }

    // ------------------------------------------------------------------
    // Il gate dell'informativa
    // ------------------------------------------------------------------

    /**
     * Senza informativa pubblicata non si blocca nulla.
     *
     * È il comportamento con cui la piattaforma va in produzione: il
     * committente è il DPO e scriverà il testo dall'Area Configurazioni.
     */
    public function test_senza_informativa_pubblicata_l_area_cliente_funziona(): void
    {
        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertOk();

        $this->actingAs($this->clientUser)
            ->get(route('client-area.documents.index'))
            ->assertOk();
    }

    /**
     * Una bozza non blocca: può ancora cambiare.
     */
    public function test_una_bozza_non_blocca(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy, publish: false);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertOk();
    }

    public function test_con_l_informativa_pubblicata_il_cliente_passa_dalla_presa_d_atto(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertRedirect(route('client-area.privacy.show'));

        $this->actingAs($this->clientUser)
            ->get(route('client-area.documents.index'))
            ->assertRedirect(route('client-area.privacy.show'));
    }

    /**
     * La pagina dell'informativa è sempre raggiungibile.
     *
     * Senza questa eccezione il reindirizzamento girerebbe su se stesso e il
     * cliente resterebbe chiuso fuori senza modo di rientrare.
     */
    public function test_la_pagina_dell_informativa_e_sempre_raggiungibile(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.privacy.show'))
            ->assertOk();
    }

    /**
     * E si può sempre uscire.
     *
     * Restare chiusi dentro senza poter fare logout non è accettabile,
     * nemmeno per una pagina legale.
     */
    public function test_si_puo_sempre_uscire(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->clientUser)
            ->post(route('logout'))
            ->assertRedirect();

        $this->assertGuest();
    }

    public function test_dopo_la_presa_d_atto_si_naviga(): void
    {
        $privacy = $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.privacy.acknowledge'))
            ->assertRedirect(route('client-area.index'));

        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertOk();

        // I tre dati chiesti dal committente: quando, quale versione, chi.
        $acceptance = ClientAreaTextAcceptance::query()
            ->where('client_area_text_id', $privacy->id)
            ->where('user_id', $this->clientUser->id)
            ->firstOrFail();

        $this->assertSame(ClientAreaTextAcceptance::ACCEPTED, $acceptance->decision);
        $this->assertNotNull($acceptance->decided_at);
        $this->assertSame($this->client->id, $acceptance->client_id);
        // La versione è implicita nel riferimento alla riga: non può essere
        // riscritta sotto l'accettazione.
        $this->assertSame('1', $acceptance->text->version);
    }

    /**
     * Pubblicare una versione nuova riapre la presa d'atto.
     *
     * Le accettazioni sono legate alla riga della versione, quindi una
     * versione nuova è semplicemente non ancora accettata da nessuno. È
     * esattamente il comportamento che serve quando il testo cambia in modo
     * sostanziale.
     */
    public function test_una_versione_nuova_riapre_la_presa_d_atto(): void
    {
        $v1 = $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->clientUser)->post(route('client-area.privacy.acknowledge'));
        $this->actingAs($this->clientUser)->get(route('client-area.index'))->assertOk();

        $v2 = $this->texts()->newVersionFrom($v1, $this->admin);
        $this->texts()->update($v2, ['body' => 'Testo aggiornato.'], $this->admin);
        $this->texts()->publish($v2, $this->admin);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertRedirect(route('client-area.privacy.show'));

        // L'accettazione della v1 resta: riguarda un testo che è stato
        // davvero mostrato.
        $this->assertDatabaseHas('client_area_text_acceptances', [
            'client_area_text_id' => $v1->id,
            'user_id' => $this->clientUser->id,
        ]);
    }

    /**
     * Il gate non tocca gli operatori.
     */
    public function test_il_gate_non_riguarda_gli_operatori(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk();
    }

    /**
     * Le rotte sempre ammesse sono una costante, non stringhe sparse.
     *
     * Un'omissione in quell'elenco produce un giro infinito di redirect, che
     * è il tipo di guasto che si scopre in produzione.
     */
    public function test_le_rotte_sempre_ammesse_esistono_tutte(): void
    {
        foreach (EnsurePrivacyAcknowledged::ALWAYS_ALLOWED as $name) {
            $this->assertTrue(
                app('router')->has($name),
                sprintf('La rotta «%s» nell\'elenco delle sempre ammesse non esiste.', $name)
            );
        }
    }

    // ------------------------------------------------------------------
    // Versioni
    // ------------------------------------------------------------------

    public function test_una_versione_pubblicata_non_si_modifica(): void
    {
        $text = $this->makeText(ClientAreaTextKind::Privacy);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/versione nuova/');

        $this->texts()->update($text, ['body' => 'Riscritto di nascosto.'], $this->admin);
    }

    public function test_la_versione_nuova_ritira_la_precedente(): void
    {
        $v1 = $this->makeText(ClientAreaTextKind::Privacy);

        $v2 = $this->texts()->newVersionFrom($v1, $this->admin);
        $this->texts()->publish($v2, $this->admin);

        $this->assertSame('2', $v2->refresh()->version);
        // Una sola versione pubblicata: averne due vorrebbe dire non sapere
        // quale il cliente deve accettare.
        $this->assertFalse($v1->refresh()->isPublished());
        $this->assertTrue($v2->refresh()->isPublished());

        $this->assertSame($v2->id, $this->texts()->currentVersion(ClientAreaTextKind::Privacy)->id);
    }

    public function test_non_si_pubblica_un_testo_vuoto(): void
    {
        $text = ClientAreaText::query()->create([
            'tenant_id' => 'default',
            'kind' => ClientAreaTextKind::Guida->value,
            'slug' => 'vuota',
            'version' => '1',
            'title' => 'Sezione vuota',
            'body' => '   ',
        ]);

        $this->expectException(RuntimeException::class);

        $this->texts()->publish($text, $this->admin);
    }

    /**
     * La guida ammette più sezioni pubblicate; l'informativa no.
     */
    public function test_la_guida_ammette_piu_sezioni_pubblicate(): void
    {
        $this->makeText(ClientAreaTextKind::Guida, 'Come carico un documento', 'Si fa cosi.');
        $this->makeText(ClientAreaTextKind::Guida, 'Quanto ci vuole', 'Dipende.');

        $this->assertCount(2, $this->texts()->publishedGuide());
    }

    // ------------------------------------------------------------------
    // La guida, lato cliente
    // ------------------------------------------------------------------

    public function test_la_guida_mostra_solo_le_sezioni_pubblicate_in_ordine(): void
    {
        $prima = $this->texts()->create([
            'kind' => ClientAreaTextKind::Guida->value,
            'title' => 'Seconda',
            'body' => 'B',
            'sort_order' => 2,
        ], $this->admin);

        $seconda = $this->texts()->create([
            'kind' => ClientAreaTextKind::Guida->value,
            'title' => 'Prima',
            'body' => 'A',
            'sort_order' => 1,
        ], $this->admin);

        $this->texts()->publish($prima, $this->admin);
        $this->texts()->publish($seconda, $this->admin);

        // Una bozza non si vede.
        $this->texts()->create([
            'kind' => ClientAreaTextKind::Guida->value,
            'title' => 'Bozza',
            'body' => 'Non pronta',
        ], $this->admin);

        $response = $this->actingAs($this->clientUser)->get(route('client-area.guide.index'));

        $sections = $response->viewData('page')['props']['sections'];

        $this->assertCount(2, $sections);
        $this->assertSame('Prima', $sections[0]['title']);
        $this->assertSame('Seconda', $sections[1]['title']);
    }

    /**
     * Senza sezioni pubblicate la pagina resta utile.
     *
     * Una pagina «Come funziona» vuota è peggio di nessuna pagina: la Vue
     * mostra l'essenziale e i contatti dello studio.
     */
    public function test_la_guida_funziona_anche_senza_sezioni(): void
    {
        $response = $this->actingAs($this->clientUser)->get(route('client-area.guide.index'));

        $response->assertOk();
        $this->assertSame([], $response->viewData('page')['props']['sections']);
    }

    // ------------------------------------------------------------------
    // Consenso al trattamento tramite AI
    // ------------------------------------------------------------------

    /**
     * Il consenso AI non blocca l'accesso.
     *
     * È la proprietà che lo rende un consenso valido: se fosse necessario per
     * usare il servizio non sarebbe liberamente prestato.
     */
    public function test_il_consenso_ai_non_blocca_l_accesso(): void
    {
        $this->makeText(ClientAreaTextKind::ConsensoAi, 'Trattamento con AI', 'Usiamo Gemini per...');

        $this->actingAs($this->clientUser)
            ->get(route('client-area.index'))
            ->assertOk();

        $this->assertFalse(ClientAreaTextKind::ConsensoAi->canBlockAccess());
        $this->assertTrue(ClientAreaTextKind::Privacy->canBlockAccess());
    }

    public function test_il_cliente_presta_il_consenso_e_il_flag_sull_azienda_si_accende(): void
    {
        $text = $this->makeText(ClientAreaTextKind::ConsensoAi, 'Trattamento con AI', 'Usiamo Gemini per...');

        $this->assertFalse((bool) $this->client->refresh()->ai_processing_consent);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.privacy.ai-consent'), ['consent' => true])
            ->assertRedirect();

        $client = $this->client->refresh();

        $this->assertTrue((bool) $client->ai_processing_consent);
        /*
         * L'autore del consenso è l'UTENTE CLIENTE.
         *
         * Fino a oggi quel campo conteneva sempre un operatore dello studio, e
         * la differenza fra «lo studio ha registrato il consenso» e «il
         * cliente lo ha dato» è esattamente quello che serve dimostrare.
         */
        $this->assertSame($this->clientUser->id, $client->ai_processing_consent_by);
        $this->assertStringContainsString('Area Cliente', (string) $client->ai_processing_consent_note);

        $this->assertDatabaseHas('client_area_text_acceptances', [
            'client_area_text_id' => $text->id,
            'user_id' => $this->clientUser->id,
            'decision' => ClientAreaTextAcceptance::ACCEPTED,
        ]);
    }

    public function test_il_cliente_revoca_il_consenso(): void
    {
        $text = $this->makeText(ClientAreaTextKind::ConsensoAi, 'Trattamento con AI', 'Usiamo Gemini per...');

        $this->actingAs($this->clientUser)
            ->post(route('client-area.privacy.ai-consent'), ['consent' => true]);

        $this->actingAs($this->clientUser)
            ->post(route('client-area.privacy.ai-consent'), ['consent' => false])
            ->assertRedirect();

        $this->assertFalse((bool) $this->client->refresh()->ai_processing_consent);

        // La decisione si aggiorna, non si accumula: una cronologia di ogni
        // ripensamento sarebbe un registro del comportamento di una persona.
        $this->assertSame(
            1,
            ClientAreaTextAcceptance::query()
                ->where('client_area_text_id', $text->id)
                ->where('user_id', $this->clientUser->id)
                ->count()
        );

        $this->assertSame(
            ClientAreaTextAcceptance::DECLINED,
            ClientAreaTextAcceptance::query()
                ->where('client_area_text_id', $text->id)
                ->value('decision')
        );
    }

    /**
     * Senza testo pubblicato non si raccoglie una decisione.
     */
    public function test_non_si_raccoglie_un_consenso_su_un_testo_che_non_esiste(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.privacy.ai-consent'), ['consent' => true])
            ->assertSessionHas('error');

        $this->assertFalse((bool) $this->client->refresh()->ai_processing_consent);
    }

    public function test_non_si_registra_una_decisione_su_una_bozza(): void
    {
        $bozza = $this->makeText(
            ClientAreaTextKind::ConsensoAi,
            'Trattamento con AI',
            'Bozza',
            publish: false
        );

        $this->expectException(RuntimeException::class);

        $this->texts()->recordDecision($bozza, $this->clientUser, true);
    }

    // ------------------------------------------------------------------
    // Chi può gestire i testi
    // ------------------------------------------------------------------

    public function test_solo_l_admin_gestisce_i_testi(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        foreach ([$editor, $viewer, $this->clientUser] as $user) {
            $this->actingAs($user)
                ->get(route('settings.client-area-texts.index'))
                ->assertForbidden();

            $this->actingAs($user)
                ->post(route('settings.client-area-texts.store'), [
                    'kind' => ClientAreaTextKind::Guida->value,
                    'title' => 'Abusivo',
                    'body' => 'Testo',
                ])
                ->assertForbidden();
        }

        $this->actingAs($this->admin)
            ->get(route('settings.client-area-texts.index'))
            ->assertOk();
    }

    public function test_l_admin_crea_pubblica_e_versiona_dall_interfaccia(): void
    {
        $this->actingAs($this->admin)
            ->post(route('settings.client-area-texts.store'), [
                'kind' => ClientAreaTextKind::Privacy->value,
                'title' => 'Informativa privacy',
                'body' => 'Il titolare del trattamento è lo studio.',
            ])
            ->assertRedirect();

        $text = ClientAreaText::query()->firstOrFail();

        $this->assertFalse($text->isPublished());

        $this->actingAs($this->admin)
            ->post(route('settings.client-area-texts.publish', $text->id))
            ->assertRedirect();

        $this->assertTrue($text->refresh()->isPublished());

        // Modificarla ora non si può: l'interfaccia offre «Nuova versione».
        $this->actingAs($this->admin)
            ->put(route('settings.client-area-texts.update', $text->id), [
                'title' => 'Riscritta',
                'body' => 'Di nascosto',
            ])
            ->assertSessionHas('error');

        $this->assertSame('Informativa privacy', $text->refresh()->title);

        $this->actingAs($this->admin)
            ->post(route('settings.client-area-texts.new-version', $text->id))
            ->assertRedirect();

        $this->assertSame(2, ClientAreaText::query()->count());
    }

    /**
     * Una versione pubblicata non si elimina.
     *
     * Cancellarla porterebbe via il testo a cui puntano le accettazioni dei
     * clienti.
     */
    public function test_una_versione_pubblicata_non_si_elimina(): void
    {
        $text = $this->makeText(ClientAreaTextKind::Privacy);

        $this->actingAs($this->admin)
            ->delete(route('settings.client-area-texts.destroy', $text->id))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('client_area_texts', ['id' => $text->id]);
    }

    public function test_una_bozza_si_elimina(): void
    {
        $text = $this->makeText(ClientAreaTextKind::Guida, 'Bozza', 'Testo', publish: false);

        $this->actingAs($this->admin)
            ->delete(route('settings.client-area-texts.destroy', $text->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('client_area_texts', ['id' => $text->id]);
    }

    /**
     * L'obbligo di accettazione dipende dal tipo, non dall'operatore.
     *
     * Lasciarlo modificabile permetterebbe di rendere obbligatorio il
     * consenso AI, e un consenso obbligatorio non è un consenso.
     */
    public function test_l_obbligo_di_accettazione_non_e_una_scelta_dell_operatore(): void
    {
        $this->actingAs($this->admin)->post(route('settings.client-area-texts.store'), [
            'kind' => ClientAreaTextKind::Guida->value,
            'title' => 'Sezione',
            'body' => 'Testo',
            // Un tentativo di forzare il campo dal form.
            'requires_acceptance' => true,
        ]);

        $guida = ClientAreaText::query()->where('kind', ClientAreaTextKind::Guida->value)->firstOrFail();

        $this->assertFalse($guida->requires_acceptance);
    }

    /**
     * La pagina dell'admin dice se il gate è attivo.
     *
     * Senza informativa pubblicata non lo è, e non saperlo porterebbe a
     * credere che i clienti l'abbiano accettata.
     */
    public function test_la_pagina_dell_admin_mostra_se_il_gate_e_attivo(): void
    {
        $response = $this->actingAs($this->admin)->get(route('settings.client-area-texts.index'));

        $this->assertFalse($response->viewData('page')['props']['status']['privacy_published']);

        $this->makeText(ClientAreaTextKind::Privacy);

        $response = $this->actingAs($this->admin)->get(route('settings.client-area-texts.index'));

        $this->assertTrue($response->viewData('page')['props']['status']['privacy_published']);
    }

    /**
     * Il testo completo arriva all'admin solo per le bozze.
     */
    public function test_il_testo_completo_arriva_solo_per_le_bozze(): void
    {
        $this->makeText(ClientAreaTextKind::Privacy, 'Pubblicata', 'Testo pubblicato.');
        $this->makeText(ClientAreaTextKind::Guida, 'Bozza', 'Testo in bozza.', publish: false);

        $texts = collect(
            $this->actingAs($this->admin)
                ->get(route('settings.client-area-texts.index'))
                ->viewData('page')['props']['texts']
        )->keyBy('title');

        $this->assertNull($texts['Pubblicata']['body']);
        $this->assertSame('Testo in bozza.', $texts['Bozza']['body']);
    }
}
