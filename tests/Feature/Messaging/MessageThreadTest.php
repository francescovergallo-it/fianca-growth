<?php

namespace Tests\Feature\Messaging;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Models\User;
use App\Services\Messaging\Contracts\InboundMail;
use App\Services\Messaging\InboundMailImporter;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Le conversazioni con il cliente.
 *
 * Prima di questa fase la richiesta del cliente diventava un avviso e lì
 * finiva: **non esisteva una risposta dentro la piattaforma**. L'operatore
 * richiamava, e da quel momento la conversazione viveva in una casella
 * personale.
 *
 * Le proprietà difese qui:
 *
 * - **lo stato dice di chi è la palla.** Non aperto/chiuso: con due soli
 *   stati, un filo in cui abbiamo già risposto e uno che aspetta da una
 *   settimana si somigliano, e il secondo si perde;
 * - **tutto quello che sta in un filo il cliente lo vede.** Non esistono
 *   messaggi interni: niente flag da impostare male;
 * - **il filo di un'altra azienda non esiste**, invece di esistere ed essere
 *   negato;
 * - **chiude lo studio**, non il cliente;
 * - un'email con mittente sconosciuto **non apre niente** e resta in casella.
 */
class MessageThreadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operatore;

    private User $visualizzatore;

    private Client $mia;

    private Client $altra;

    private User $clienteMio;

    private User $clienteAltro;

    private GrantApplication $miaPratica;

    private GrantApplication $praticaAltrui;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->operatore = User::factory()->editor()->create(['must_change_password' => false]);
        $this->visualizzatore = User::factory()->viewer()->create(['must_change_password' => false]);

        $this->mia = $this->azienda('Mia S.r.l.');
        $this->altra = $this->azienda('Altra S.p.A.');

        $this->operatore->assignedClients()->attach($this->mia->id);
        $this->visualizzatore->assignedClients()->attach($this->mia->id);

        $this->clienteMio = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->mia->id,
            'must_change_password' => false,
        ]);

        $this->clienteAltro = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->altra->id,
            'must_change_password' => false,
        ]);

        $programma = GrantProgram::query()->create(['name' => 'Bando di prova']);

        $this->miaPratica = $this->pratica($this->mia, $programma, 'PRT-MIA');
        $this->praticaAltrui = $this->pratica($this->altra, $programma, 'PRT-ALTRUI');
    }

    private function service(): MessageThreadService
    {
        return app(MessageThreadService::class);
    }

    // ------------------------------------------------------------------
    // Aprire e rispondere
    // ------------------------------------------------------------------

    public function test_il_cliente_apre_un_filo_e_la_palla_passa_allo_studio(): void
    {
        $this->actingAs($this->clienteMio)
            ->post(route('client-area.threads.store'), [
                'subject' => 'Fattura del fornitore',
                'body' => 'Vi ho mandato la fattura la settimana scorsa, è arrivata?',
                'application_id' => $this->miaPratica->id,
            ])
            ->assertRedirect();

        $filo = MessageThread::query()->firstOrFail();

        $this->assertSame(MessageThread::STATUS_WAITING_STUDIO, $filo->status);
        $this->assertSame($this->mia->id, $filo->client_id);
        $this->assertSame($this->miaPratica->id, $filo->grant_application_id);
        $this->assertSame(MessageThread::SIDE_CLIENT, $filo->opened_side);

        // Il messaggio c'è: un filo senza il testo di chi l'ha aperto
        // sarebbe una riga vuota.
        $this->assertSame(1, $filo->messages()->count());
    }

    public function test_la_risposta_dello_studio_passa_la_palla_al_cliente(): void
    {
        $filo = $this->filoDelCliente();

        $this->actingAs($this->operatore)
            ->post(route('threads.reply', $filo), ['body' => 'Sì, è arrivata: la stiamo verificando.'])
            ->assertRedirect();

        $filo->refresh();

        $this->assertSame(MessageThread::STATUS_WAITING_CLIENT, $filo->status);

        /*
         * Chi risponde se lo prende, se non era di nessuno: un filo con dieci
         * risposte e nessun assegnatario è un filo che tutti credono stia
         * seguendo qualcun altro.
         */
        $this->assertSame($this->operatore->id, $filo->assigned_to);
    }

    public function test_la_risposta_del_cliente_riporta_la_palla_allo_studio(): void
    {
        $filo = $this->filoDelCliente();

        $this->service()->reply($filo, $this->operatore, 'Ci serve anche la quietanza.');

        $this->actingAs($this->clienteMio)
            ->post(route('client-area.threads.reply', $filo->id), ['body' => 'Eccola, allegata.'])
            ->assertRedirect();

        $this->assertSame(
            MessageThread::STATUS_WAITING_STUDIO,
            $filo->refresh()->status
        );
    }

    public function test_lo_studio_apre_un_filo_e_aspetta_il_cliente(): void
    {
        $this->actingAs($this->operatore)
            ->post(route('threads.store'), [
                'client_id' => $this->mia->id,
                'subject' => 'Visura aggiornata',
                'body' => 'Ci serve la visura camerale aggiornata per procedere.',
            ])
            ->assertRedirect();

        $filo = MessageThread::query()->firstOrFail();

        // Aperto da noi: la palla è del cliente dal primo messaggio.
        $this->assertSame(MessageThread::STATUS_WAITING_CLIENT, $filo->status);
        $this->assertSame(MessageThread::SIDE_STUDIO, $filo->opened_side);
    }

    public function test_un_visualizzatore_legge_ma_non_risponde(): void
    {
        $filo = $this->filoDelCliente();

        $this->actingAs($this->visualizzatore)
            ->get(route('threads.show', $filo))
            ->assertOk();

        /*
         * Legge di proposito: un collega che non sa cosa il cliente ha chiesto
         * risponde al telefono cose diverse da quelle scritte. Ma non scrive.
         */
        $this->actingAs($this->visualizzatore)
            ->post(route('threads.reply', $filo), ['body' => 'Provo a rispondere.'])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Isolamento
    // ------------------------------------------------------------------

    public function test_il_filo_di_un_altra_azienda_non_esiste_per_il_cliente(): void
    {
        $altrui = $this->service()->openByClient(
            $this->clienteAltro,
            'Cosa loro',
            'Messaggio che non deve uscire.'
        );

        $this->actingAs($this->clienteMio)
            ->get(route('client-area.threads.show', $altrui->id))
            ->assertNotFound();

        $this->actingAs($this->clienteMio)
            ->post(route('client-area.threads.reply', $altrui->id), ['body' => 'Mi intrometto.'])
            ->assertNotFound();
    }

    public function test_il_filo_di_un_cliente_non_assegnato_da_404_all_operatore(): void
    {
        $altrui = $this->service()->openByClient(
            $this->clienteAltro,
            'Cosa loro',
            'Messaggio che non deve uscire.'
        );

        // L'operatore è assegnato solo alla «mia» azienda: quel filo non
        // esiste, invece di esistere ed essere negato.
        $this->actingAs($this->operatore)
            ->get(route('threads.show', $altrui))
            ->assertNotFound();
    }

    public function test_l_elenco_dello_studio_mostra_solo_i_clienti_visibili(): void
    {
        $this->service()->openByClient($this->clienteMio, 'Mia', 'Primo messaggio della mia azienda.');
        $this->service()->openByClient($this->clienteAltro, 'Altra', 'SENTINELLA-ALTRUI');

        $risposta = $this->actingAs($this->operatore)->get(route('threads.index'));

        $risposta->assertOk();
        $risposta->assertDontSee('SENTINELLA-ALTRUI');
        $risposta->assertDontSee('Altra S.p.A.');
    }

    public function test_una_pratica_di_un_altra_azienda_non_si_aggancia(): void
    {
        $this->expectException(RuntimeException::class);

        $this->service()->openByClient(
            $this->clienteMio,
            'Prova',
            'Messaggio di prova con la pratica sbagliata.',
            $this->praticaAltrui
        );
    }

    public function test_il_cliente_non_entra_nelle_pagine_dello_studio(): void
    {
        $filo = $this->filoDelCliente();

        $this->actingAs($this->clienteMio)
            ->get(route('threads.index'))
            ->assertForbidden();

        $this->actingAs($this->clienteMio)
            ->get(route('threads.show', $filo))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Chiudere
    // ------------------------------------------------------------------

    public function test_il_cliente_non_chiude_una_conversazione(): void
    {
        $filo = $this->filoDelCliente();

        try {
            $this->service()->close($filo, $this->clienteMio);

            $this->fail('Il cliente ha chiuso una conversazione.');
        } catch (RuntimeException $exception) {
            /*
             * Non è gerarchia: un filo chiuso dal cliente perché «mi hanno
             * risposto al telefono» toglie allo studio la riga che gli
             * ricordava di verificare che la cosa fosse davvero risolta.
             */
            $this->assertStringContainsString('lo studio', $exception->getMessage());
        }

        $this->assertFalse($filo->refresh()->isClosed());
    }

    public function test_su_un_filo_chiuso_non_si_risponde(): void
    {
        $filo = $this->filoDelCliente();

        $this->service()->close($filo, $this->admin);

        $this->actingAs($this->clienteMio)
            ->post(route('client-area.threads.reply', $filo->id), ['body' => 'Un altro messaggio.'])
            ->assertSessionHas('error');

        $this->assertSame(1, $filo->messages()->count());
    }

    public function test_un_filo_riaperto_torna_a_aspettare_lo_studio(): void
    {
        $filo = $this->filoDelCliente();

        $this->service()->close($filo, $this->admin);
        $this->service()->reopen($filo, $this->admin);

        $this->assertSame(MessageThread::STATUS_WAITING_STUDIO, $filo->refresh()->status);
    }

    public function test_non_si_assegna_a_chi_non_puo_scrivere(): void
    {
        $filo = $this->filoDelCliente();

        $this->expectException(RuntimeException::class);

        // Un visualizzatore non potrebbe rispondere: il filo gli resterebbe
        // in mano senza che possa farci niente.
        $this->service()->assign($filo, $this->visualizzatore, $this->admin);
    }

    // ------------------------------------------------------------------
    // Letto e non letto
    // ------------------------------------------------------------------

    public function test_il_proprio_messaggio_non_risulta_da_leggere(): void
    {
        $filo = $this->filoDelCliente();

        /*
         * Chi scrive non vede il pallino sul proprio messaggio: un pallino che
         * non si riesce a spegnere si impara a ignorare.
         */
        $this->assertFalse($filo->hasUnreadFor(MessageThread::SIDE_CLIENT));
        $this->assertTrue($filo->hasUnreadFor(MessageThread::SIDE_STUDIO));
    }

    public function test_aprire_il_filo_lo_segna_letto(): void
    {
        $filo = $this->filoDelCliente();

        $this->actingAs($this->operatore)->get(route('threads.show', $filo))->assertOk();

        $this->assertFalse($filo->refresh()->hasUnreadFor(MessageThread::SIDE_STUDIO));
    }

    // ------------------------------------------------------------------
    // Limiti e quadro
    // ------------------------------------------------------------------

    public function test_oltre_il_limite_di_fili_aperti_si_dice_di_chiamare(): void
    {
        for ($i = 0; $i < MessageThreadService::MAX_OPEN_PER_CLIENT; $i++) {
            $this->service()->openByClient($this->clienteMio, 'Filo '.$i, 'Messaggio numero '.$i.'.');
        }

        $this->actingAs($this->clienteMio)
            ->post(route('client-area.threads.store'), [
                'body' => 'Un altro messaggio ancora, il numero undici.',
            ])
            ->assertSessionHas('error');

        $this->assertSame(
            MessageThreadService::MAX_OPEN_PER_CLIENT,
            MessageThread::query()->count()
        );
    }

    public function test_il_quadro_mette_in_testa_quello_che_aspetta_lo_studio(): void
    {
        $risposto = $this->service()->openByClient($this->clienteMio, 'Già risposto', 'Primo messaggio.');
        $this->service()->reply($risposto, $this->admin, 'Risposto subito.');

        $daRispondere = $this->service()->openByClient($this->clienteMio, 'Da rispondere', 'Secondo messaggio.');

        $quadro = $this->service()->board($this->admin);

        $this->assertSame(1, $quadro['waiting_studio']);
        $this->assertSame(1, $quadro['waiting_client']);

        // In testa quello che aspetta noi, non il più recente.
        $this->assertSame($daRispondere->id, $quadro['threads'][0]['id']);
    }

    // ------------------------------------------------------------------
    // La vecchia richiesta ora apre un filo
    // ------------------------------------------------------------------

    public function test_la_richiesta_di_approfondimento_apre_un_filo(): void
    {
        /*
         * Il form che c'era creava un avviso e lì finiva: la risposta usciva
         * dalla piattaforma. Ora apre anche il filo, e l'avviso resta —
         * togliendolo, una richiesta sarebbe visibile solo a chi apre la
         * pagina delle conversazioni, e il lavoro dello studio si organizza
         * sugli avvisi.
         */
        $this->actingAs($this->clienteMio)
            ->post(route('client-area.requests.store'), [
                'message' => 'Vorrei sapere se la fattura di ottobre è utilizzabile.',
                'application_id' => $this->miaPratica->id,
            ])
            ->assertRedirect();

        $filo = MessageThread::query()->firstOrFail();

        $this->assertSame($this->miaPratica->id, $filo->grant_application_id);
        $this->assertSame(1, $filo->messages()->count());

        // L'avviso c'è ancora, e dice dove si risponde.
        $avviso = Alert::query()
            ->where('type', AlertType::ClientRequest)
            ->firstOrFail();

        $this->assertSame($filo->id, $avviso->context['thread_id'] ?? null);
    }

    // ------------------------------------------------------------------
    // L'innesto della posta
    // ------------------------------------------------------------------

    public function test_senza_sorgente_collegata_il_comando_lo_dice_e_non_fallisce(): void
    {
        $this->artisan('fianca:fetch-inbound-mail')
            ->expectsOutputToContain('Nessuna sorgente di posta collegata')
            ->assertSuccessful();
    }

    public function test_un_email_di_un_mittente_sconosciuto_non_apre_niente(): void
    {
        $esito = app(InboundMailImporter::class)->importOne(new InboundMail(
            externalId: 'msg-1',
            fromAddress: 'sconosciuto@example.com',
            subject: 'Buongiorno',
            body: 'Vorrei informazioni.',
        ));

        /*
         * Creare un filo da un indirizzo sconosciuto vorrebbe dire che
         * chiunque, scrivendo a quella casella, mette una riga nella
         * piattaforma di uno studio — e la riga sembrerebbe di un cliente.
         */
        $this->assertNull($esito);
        $this->assertSame(0, MessageThread::query()->count());
    }

    public function test_un_email_di_un_cliente_apre_un_filo_con_la_sua_provenienza(): void
    {
        $messaggio = app(InboundMailImporter::class)->importOne(new InboundMail(
            externalId: 'msg-2',
            fromAddress: strtoupper($this->clienteMio->email),
            subject: 'Documenti',
            body: 'Vi ho mandato i documenti per posta.',
        ));

        $this->assertNotNull($messaggio);

        // Il primo messaggio porta «email», non «platform»: altrimenti
        // sembrerebbe che il cliente sia entrato nell'area.
        $this->assertSame(ThreadMessage::SOURCE_EMAIL, $messaggio->source);
        $this->assertSame(1, MessageThread::query()->count());

        // E non viene scritto due volte.
        $this->assertSame(1, ThreadMessage::query()->count());
    }

    public function test_un_email_con_il_riferimento_al_filo_entra_in_quel_filo(): void
    {
        $filo = $this->filoDelCliente();

        app(InboundMailImporter::class)->importOne(new InboundMail(
            externalId: 'msg-3',
            fromAddress: $this->clienteMio->email,
            subject: 'Re: richiesta',
            body: 'Rispondo alla vostra email.',
            threadId: $filo->id,
        ));

        $this->assertSame(2, $filo->refresh()->messages()->count());
        $this->assertSame(1, MessageThread::query()->count());
    }

    public function test_il_riferimento_a_un_filo_di_un_altra_azienda_non_vale(): void
    {
        $altrui = $this->service()->openByClient($this->clienteAltro, 'Cosa loro', 'Primo messaggio.');

        app(InboundMailImporter::class)->importOne(new InboundMail(
            externalId: 'msg-4',
            fromAddress: $this->clienteMio->email,
            subject: 'Mi intrometto',
            body: 'Scrivo nel filo di un altro.',
            threadId: $altrui->id,
        ));

        /*
         * Un marcatore copiato in una email non fa scrivere nel filo di
         * un'altra azienda: si apre un filo nuovo, sul cliente giusto.
         */
        $this->assertSame(1, $altrui->refresh()->messages()->count());
        $this->assertSame(2, MessageThread::query()->count());
    }

    // ------------------------------------------------------------------
    // Aiuti
    // ------------------------------------------------------------------

    private function azienda(string $nome): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
        ]);
    }

    private function pratica(Client $client, GrantProgram $program, string $codice): GrantApplication
    {
        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $program->id,
            'code' => $codice,
            'status' => 'in_realizzazione',
        ]);
    }

    private function filoDelCliente(): MessageThread
    {
        return $this->service()->openByClient(
            $this->clienteMio,
            'Richiesta del cliente',
            'Vi ho mandato la fattura la settimana scorsa, è arrivata?'
        );
    }
}
