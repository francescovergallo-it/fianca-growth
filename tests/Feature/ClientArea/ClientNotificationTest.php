<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Enums\ClientNotificationType;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Enums\OpportunityStatus;
use App\Enums\RuleSeverity;
use App\Mail\ClientDigestMail;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\OpportunityService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Notifiche dell'Area Cliente e riepilogo giornaliero.
 *
 * Le due proprietà che questi test difendono sono le stesse che rendono
 * credibile il mittente, e si perdono entrambe nello stesso modo: mandando
 * troppo.
 *
 * **Niente duplicati.** Il comando degli avvisi gira ogni mattina. Senza
 * deduplica, dopo un mese la campanella mostrerebbe trenta volte «manca la
 * visura» e il cliente smetterebbe di aprirla.
 *
 * **Niente rumore.** Solo gli avvisi con un messaggio scritto per il cliente
 * diventano notifiche, e solo i passaggi di stato che il cliente riconosce.
 * Notificare «valutazione preliminare» insegna a ignorare le notifiche
 * proprio quando una conta.
 */
class ClientNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private User $clientUser;

    private User $secondClientUser;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
            'email' => 'titolare@azienda.test',
        ]);

        // Due utenti della stessa azienda: il fan-out e `read_at` per persona
        // sono la metà del senso di questa tabella.
        $this->secondClientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
            'email' => 'ufficio@azienda.test',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);
    }

    private function notifier(): ClientNotifier
    {
        return app(ClientNotifier::class);
    }

    private function makeApplication(string $code = 'PRA-001'): GrantApplication
    {
        return app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
            'planned_investment_amount' => 100000,
        ], $this->admin)->refresh();
    }

    private function raiseAlert(?string $clientMessage, string $key = 'test:1'): Alert
    {
        return app(AlertEngine::class)->raise(
            type: AlertType::MissingMandatoryDocuments,
            dedupeKey: $key,
            clientId: $this->client->id,
            staffMessage: 'SOLO-PER-LO-STUDIO',
            attributes: [
                'client_message' => $clientMessage,
                'severity' => RuleSeverity::Blocking->value,
            ],
        );
    }

    // ------------------------------------------------------------------
    // Da avvisi a notifiche
    // ------------------------------------------------------------------

    public function test_un_avviso_con_messaggio_cliente_diventa_una_notifica_per_ogni_utente(): void
    {
        $this->raiseAlert('Ci serve la visura camerale aggiornata.');

        $result = $this->notifier()->syncFromAlerts();

        // Una per utente: `read_at` è un fatto della persona, non
        // dell'azienda.
        $this->assertSame(2, $result['created']);
        $this->assertSame(2, ClientNotification::query()->count());

        $notification = ClientNotification::query()
            ->forUser($this->clientUser)
            ->firstOrFail();

        $this->assertSame('Ci serve la visura camerale aggiornata.', $notification->body);
        $this->assertSame(ClientNotificationType::AzioneRichiesta, $notification->type);
        $this->assertTrue($notification->isUnread());
    }

    /**
     * Il messaggio interno non diventa una notifica, in nessuna forma.
     */
    public function test_un_avviso_senza_messaggio_cliente_non_genera_notifiche(): void
    {
        $this->raiseAlert(null);

        $this->notifier()->syncFromAlerts();

        $this->assertSame(0, ClientNotification::query()->count());
    }

    public function test_il_testo_dello_staff_non_entra_mai_in_una_notifica(): void
    {
        $this->raiseAlert('Ci serve la visura.');

        $this->notifier()->syncFromAlerts();

        foreach (ClientNotification::query()->get() as $notification) {
            $this->assertStringNotContainsString('SOLO-PER-LO-STUDIO', $notification->title);
            $this->assertStringNotContainsString('SOLO-PER-LO-STUDIO', $notification->body);
        }
    }

    /**
     * Il comando gira ogni mattina: alla seconda esecuzione non deve nascere
     * nulla.
     */
    public function test_il_riallineamento_e_idempotente(): void
    {
        $this->raiseAlert('Ci serve la visura.');

        $this->notifier()->syncFromAlerts();
        $secondo = $this->notifier()->syncFromAlerts();

        $this->assertSame(0, $secondo['created']);
        $this->assertSame(2, ClientNotification::query()->count());
    }

    /**
     * Risolto l'avviso, la notifica si chiude.
     *
     * Un cliente che ha mandato la visura non deve trovare ancora «manca la
     * visura»: è il modo più rapido per fargli perdere fiducia nella pagina.
     */
    public function test_la_notifica_si_chiude_quando_l_avviso_rientra(): void
    {
        $alert = $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        app(AlertEngine::class)->resolve($alert->refresh(), $this->admin, 'Arrivata.');

        $result = $this->notifier()->syncFromAlerts();

        $this->assertSame(2, $result['closed']);
        $this->assertSame(0, ClientNotification::query()->unread()->count());
    }

    /**
     * Il comando schedulato fa entrambe le cose.
     */
    public function test_il_comando_degli_avvisi_allinea_anche_le_notifiche(): void
    {
        /*
         * Lo scenario passa dal motore vero, non da un avviso piantato a
         * mano: `refreshAll()` chiude gli avvisi che non ricalcola, quindi un
         * avviso finto verrebbe chiuso nello stesso giro e il test
         * verificherebbe il contrario di quello che dice.
         */
        $document = $this->makeDocument();
        $document->forceFill(['expires_at' => now()->subDay()->toDateString()])->save();

        $this->artisan('fianca:refresh-grant-alerts')
            ->assertExitCode(0);

        $notification = ClientNotification::query()
            ->forUser($this->clientUser)
            ->where('type', ClientNotificationType::AzioneRichiesta->value)
            ->first();

        $this->assertNotNull(
            $notification,
            'Il comando degli avvisi non ha generato la notifica per il documento scaduto.'
        );
        $this->assertStringContainsString('scaduto', $notification->body);
    }

    // ------------------------------------------------------------------
    // Notifiche a evento
    // ------------------------------------------------------------------

    public function test_i_passaggi_che_il_cliente_riconosce_generano_una_notifica(): void
    {
        $application = $this->makeApplication();
        $service = app(GrantApplicationService::class);

        $service->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $service->transition($application->refresh(), Status::InPreparazione, $this->admin);

        // Movimento interno: nessuna notifica.
        $this->assertSame(0, ClientNotification::query()->count());

        $service->transition($application->refresh(), Status::Presentata, $this->admin);

        // «Domanda presentata» invece sì.
        $notifications = ClientNotification::query()
            ->where('type', ClientNotificationType::PraticaAggiornata->value)
            ->get();

        $this->assertCount(2, $notifications);
        $this->assertSame(
            Status::Presentata->clientLabel(),
            $notifications->first()->title
        );
    }

    /**
     * Anche la brutta notizia si notifica.
     *
     * Un «non ammessa» che arriva per telefono tre settimane dopo è peggio
     * della notizia.
     */
    public function test_anche_il_diniego_si_notifica(): void
    {
        $this->assertTrue(Status::NonAmmessa->isClientFacingMilestone());
        $this->assertFalse(Status::ValutazionePreliminare->isClientFacingMilestone());
        $this->assertFalse(Status::InIstruttoria->isClientFacingMilestone());
    }

    public function test_un_bando_inviato_al_cliente_genera_una_notifica(): void
    {
        $opportunity = GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'status' => OpportunityStatus::PropostaSistema->value,
            'score' => 7.0,
            'reasons' => ['MOTIVO-INTERNO-DEL-MATCHER'],
        ]);

        $service = app(OpportunityService::class);
        $service->approve($opportunity, $this->admin);
        $service->sendToClient($opportunity->refresh(), $this->admin, 'Questo copre il tornio.');

        $notification = ClientNotification::query()
            ->where('type', ClientNotificationType::Opportunita->value)
            ->forUser($this->clientUser)
            ->firstOrFail();

        $this->assertStringContainsString('Bando macchinari', $notification->body);
        // Il punteggio e le motivazioni interne non entrano nel testo.
        $this->assertStringNotContainsString('MOTIVO-INTERNO-DEL-MATCHER', $notification->body);
        $this->assertStringNotContainsString('7', $notification->title);
    }

    /**
     * Il rifiuto di un documento porta il motivo.
     *
     * Senza, il cliente ricarica lo stesso file e nessuno dei due capisce
     * perché.
     */
    public function test_il_rifiuto_di_un_documento_notifica_il_motivo(): void
    {
        $document = $this->makeDocument();

        app(ClientDocumentService::class)->reject(
            $document,
            'La visura è di due anni fa: ce ne serve una degli ultimi sei mesi.',
            $this->admin
        );

        $notification = ClientNotification::query()
            ->where('type', ClientNotificationType::EsitoDocumento->value)
            ->forUser($this->clientUser)
            ->firstOrFail();

        $this->assertStringContainsString('va sostituito', $notification->body);
        $this->assertStringContainsString('ultimi sei mesi', $notification->body);
    }

    public function test_la_verifica_di_un_documento_notifica_che_e_a_posto(): void
    {
        $document = $this->makeDocument();

        app(ClientDocumentService::class)->verify($document, $this->admin);

        $notification = ClientNotification::query()
            ->where('type', ClientNotificationType::EsitoDocumento->value)
            ->forUser($this->clientUser)
            ->firstOrFail();

        $this->assertStringContainsString('è a posto', $notification->body);
    }

    private function makeDocument(): ClientDocument
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => 'visura_camerale'],
            ['name' => 'Visura camerale']
        );

        return app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $type,
            file: UploadedFile::fake()->create('visura.pdf', 10, 'application/pdf'),
            data: ['title' => 'Visura camerale'],
            actor: $this->admin,
        );
    }

    // ------------------------------------------------------------------
    // Il centro notifiche
    // ------------------------------------------------------------------

    public function test_il_conteggio_non_letto_arriva_al_frontend(): void
    {
        $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        $response = $this->actingAs($this->clientUser)->get(route('client-area.index'));

        $this->assertSame(1, $response->viewData('page')['props']['unreadNotifications']);
    }

    /**
     * Il conteggio non costa una query agli operatori.
     */
    public function test_per_un_operatore_il_conteggio_e_zero(): void
    {
        $this->assertSame(0, $this->notifier()->unreadCountFor($this->admin));
    }

    /**
     * Letta da un utente, resta non letta per l'altro.
     */
    public function test_la_lettura_e_un_fatto_della_singola_persona(): void
    {
        $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        $mia = ClientNotification::query()->forUser($this->clientUser)->firstOrFail();

        $this->actingAs($this->clientUser)
            ->get(route('client-area.notifications.open', $mia->id))
            ->assertRedirect();

        $this->assertFalse($mia->refresh()->isUnread());

        $altra = ClientNotification::query()->forUser($this->secondClientUser)->firstOrFail();

        $this->assertTrue($altra->isUnread());
    }

    public function test_aprire_una_notifica_porta_dove_serve(): void
    {
        $application = $this->makeApplication();

        $alert = app(AlertEngine::class)->raise(
            type: AlertType::ApplicationDeadline,
            dedupeKey: 'scadenza:1',
            clientId: $this->client->id,
            staffMessage: 'interno',
            attributes: [
                'client_message' => 'La domanda scade fra una settimana.',
                'grant_application_id' => $application->id,
            ],
        );

        $this->notifier()->syncFromAlerts();

        $notification = ClientNotification::query()->forUser($this->clientUser)->firstOrFail();

        $this->assertSame($alert->id, $notification->alert_id);

        $this->actingAs($this->clientUser)
            ->get(route('client-area.notifications.open', $notification->id))
            ->assertRedirect(route('client-area.applications.show', $application->id));
    }

    public function test_si_segnano_tutte_come_lette(): void
    {
        $this->raiseAlert('Visura.', 'a');
        $this->raiseAlert('Bilancio.', 'b');
        $this->notifier()->syncFromAlerts();

        $this->actingAs($this->clientUser)
            ->post(route('client-area.notifications.read-all'))
            ->assertRedirect();

        $this->assertSame(0, ClientNotification::query()->forUser($this->clientUser)->unread()->count());
        // L'altro utente non è stato toccato.
        $this->assertSame(2, ClientNotification::query()->forUser($this->secondClientUser)->unread()->count());
    }

    /**
     * Una notifica non si cancella.
     *
     * Non esiste la rotta: una notifica eliminata porta via la traccia di
     * quando il cliente è stato avvisato, e «non me l'avete mai detto» è la
     * discussione che il centro notifiche deve poter chiudere.
     */
    public function test_non_esiste_una_rotta_per_cancellare_una_notifica(): void
    {
        $nomi = collect(app('router')->getRoutes())
            ->map(fn ($route) => $route->getName())
            ->filter(fn (?string $name): bool => $name !== null
                && str_starts_with($name, 'client-area.notifications.'))
            ->values()
            ->all();

        $this->assertNotContains('client-area.notifications.destroy', $nomi);
        $this->assertNotEmpty($nomi);
    }

    // ------------------------------------------------------------------
    // Riepilogo giornaliero
    // ------------------------------------------------------------------

    public function test_il_riepilogo_arriva_a_chi_ha_notifiche_non_lette(): void
    {
        Mail::fake();

        $this->raiseAlert('Ci serve la visura camerale.');
        $this->notifier()->syncFromAlerts();

        $this->artisan('fianca:send-client-digest')->assertExitCode(0);

        // Una mail per utente dell'azienda, non una per notifica.
        Mail::assertSent(ClientDigestMail::class, 2);
        Mail::assertSent(
            ClientDigestMail::class,
            fn (ClientDigestMail $mail): bool => $mail->hasTo('titolare@azienda.test')
        );
    }

    /**
     * Chi non ha niente non riceve niente.
     *
     * Una mail «nessun aggiornamento» ogni mattina insegna a ignorare il
     * mittente proprio nei giorni in cui conta.
     */
    public function test_chi_non_ha_notifiche_non_riceve_nulla(): void
    {
        Mail::fake();

        $this->artisan('fianca:send-client-digest')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    /**
     * Una notifica entra in un riepilogo una volta sola.
     */
    public function test_il_riepilogo_non_ripete_le_notifiche_del_giorno_prima(): void
    {
        Mail::fake();

        $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        $this->artisan('fianca:send-client-digest');
        Mail::assertSent(ClientDigestMail::class, 2);

        // Secondo giro: le notifiche sono ancora NON LETTE, ma già riassunte.
        $this->artisan('fianca:send-client-digest');

        Mail::assertSent(ClientDigestMail::class, 2);

        // E restano non lette: riassunta non vuol dire letta.
        $this->assertSame(
            2,
            ClientNotification::query()->unread()->count()
        );
    }

    public function test_chi_ha_disattivato_il_riepilogo_non_lo_riceve(): void
    {
        Mail::fake();

        $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        $this->clientUser->update(['email_digest_enabled' => false]);

        $this->artisan('fianca:send-client-digest');

        Mail::assertSent(ClientDigestMail::class, 1);
        Mail::assertNotSent(
            ClientDigestMail::class,
            fn (ClientDigestMail $mail): bool => $mail->hasTo('titolare@azienda.test')
        );
    }

    public function test_il_cliente_disattiva_il_riepilogo_dalla_sua_pagina(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.notifications.digest'), ['email_digest_enabled' => false])
            ->assertRedirect();

        $this->assertFalse((bool) $this->clientUser->refresh()->email_digest_enabled);
    }

    /**
     * Il riepilogo è attivo per default.
     *
     * Un cliente che non riceve nulla non torna in piattaforma, e una
     * notifica che nessuno guarda non è una notifica. Disattivarlo è un gesto
     * esplicito.
     */
    public function test_il_riepilogo_e_attivo_per_default(): void
    {
        $nuovo = User::factory()->clientUser($this->client->id)->create();

        // Sull'istanza appena creata, non solo sulla riga a database: il
        // comando legge il modello, e un default che vale solo in SQL
        // lascerebbe l'attributo a null in memoria.
        $this->assertTrue((bool) $nuovo->email_digest_enabled);
        $this->assertTrue((bool) $nuovo->refresh()->email_digest_enabled);
    }

    /**
     * La mail dice quante cose ci sono, non quali: si leggono dopo l'accesso.
     */
    public function test_la_mail_dice_quante_cose_ci_sono_e_non_quali(): void
    {
        $this->raiseAlert('Ci serve la visura camerale aggiornata.');
        $this->notifier()->syncFromAlerts();
        $this->notifier()->message($this->client, 'Titolo riservato', 'Testo riservato', 'prova:1');

        $notifications = ClientNotification::query()->forUser($this->clientUser)->get();
        $mail = new ClientDigestMail($notifications);
        $html = $mail->render();

        $this->assertStringContainsString('una cosa da fare', $html);
        $this->assertStringContainsString('un aggiornamento', $html);
        $this->assertStringContainsString(route('client-area.notifications.index'), $html);
        $this->assertSame([], $mail->attachments);

        foreach (['visura', 'Titolo riservato', 'Testo riservato', 'SOLO-PER-LO-STUDIO', $this->client->company_name, $this->clientUser->name] as $riservato) {
            $this->assertStringNotContainsString($riservato, $html);
        }
    }

    /**
     * L'oggetto dice se c'è qualcosa da fare.
     *
     * «Hai 4 notifiche» non fa aprire niente.
     */
    public function test_l_oggetto_distingue_le_azioni_dagli_aggiornamenti(): void
    {
        $this->raiseAlert('Ci serve la visura.');
        $this->notifier()->syncFromAlerts();

        $azione = ClientNotification::query()->forUser($this->clientUser)->get();

        $this->assertStringContainsString(
            'una cosa da fare per voi',
            (new ClientDigestMail($azione))->envelope()->subject
        );

        $this->notifier()->markAllRead($this->clientUser);
        $this->notifier()->applicationStatusChanged(
            tap($this->makeApplication('PRA-002'), fn ($a) => $a->forceFill(['status' => Status::Erogata->value])->save())->refresh()
        );

        $aggiornamento = ClientNotification::query()
            ->forUser($this->clientUser)
            ->where('type', ClientNotificationType::PraticaAggiornata->value)
            ->get();

        $this->assertStringContainsString(
            'Ci sono novità per voi',
            (new ClientDigestMail($aggiornamento))->envelope()->subject
        );
    }

    // ------------------------------------------------------------------
    // Il percorso completo
    // ------------------------------------------------------------------

    /**
     * Dal documento mancante alla notifica chiusa, passando dal caricamento
     * del cliente.
     *
     * È il giro che il cliente fa davvero, e l'unico modo di accorgersi se un
     * pezzo in mezzo non si incastra.
     */
    public function test_il_giro_completo_documento_mancante_caricamento_notifica_chiusa(): void
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => 'preventivo'],
            ['name' => 'Preventivo']
        );

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'client_instructions' => 'Chiedete il preventivo al fornitore.',
            'is_active' => true,
        ]);

        $application = $this->makeApplication('PRA-GIRO');

        // L'avviso con il messaggio per il cliente, e la notifica.
        app(AlertEngine::class)->raise(
            type: AlertType::MissingMandatoryDocuments,
            dedupeKey: 'giro:1',
            clientId: $this->client->id,
            staffMessage: 'interno',
            attributes: [
                'client_message' => 'Ci serve il preventivo del fornitore.',
                'grant_application_id' => $application->id,
            ],
        );

        $this->notifier()->syncFromAlerts();

        $notification = ClientNotification::query()->forUser($this->clientUser)->firstOrFail();

        // Il cliente apre la notifica: arriva sulla pratica.
        $this->actingAs($this->clientUser)
            ->get(route('client-area.notifications.open', $notification->id))
            ->assertRedirect(route('client-area.applications.show', $application->id));

        // Carica il documento dal requisito.
        $requirement = $application->documents()->firstOrFail();

        $this->actingAs($this->clientUser)
            ->post(route('client-area.documents.store'), [
                'document_type_id' => $type->id,
                'file' => UploadedFile::fake()->create('preventivo.pdf', 10, 'application/pdf'),
                'requirement_id' => $requirement->id,
            ])
            ->assertRedirect();

        // Il requisito è soddisfatto ma NON verificato: la verifica è un atto
        // dello studio.
        $this->assertSame(
            GrantApplicationDocument::STATUS_PROVIDED,
            $requirement->refresh()->status
        );

        // Lo studio verifica: al cliente arriva l'esito.
        $uploaded = ClientDocument::query()->findOrFail($requirement->client_document_id);

        app(ClientDocumentService::class)->verify($uploaded, $this->admin);

        $esito = ClientNotification::query()
            ->forUser($this->clientUser)
            ->where('type', ClientNotificationType::EsitoDocumento->value)
            ->firstOrFail();

        $this->assertStringContainsString('è a posto', $esito->body);
    }
}
