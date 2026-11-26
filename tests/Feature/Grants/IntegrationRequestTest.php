<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\IntegrationRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Le richieste d'integrazione dalla Regione.
 *
 * Il problema vero non è il software: la PEC arriva **al cliente**, e il
 * termine decorre da quel momento. Il tempo fra l'arrivo e il momento in cui lo
 * studio lo sa è tempo tolto alla risposta, e non lo si recupera lavorando più
 * in fretta.
 *
 * Quello che il codice può fare: distinguere la data di **ricezione** da quella
 * di registrazione, registrare da dove è entrata la richiesta — se arrivano
 * quasi tutte dal cliente a giorni di distanza, il problema è il canale — e
 * dire con precisione **che cosa manca e a chi**.
 */
class IntegrationRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private GrantProgram $programma;

    private IntegrationRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Carbon::setTestNow('2026-11-26');

        $this->admin = User::factory()->admin()->create();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);

        $this->service = app(IntegrationRequestService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function richiesta(array $extra = []): IntegrationRequest
    {
        return $this->service->create($this->pratica, array_merge([
            'received_at' => '2026-11-20',
            'due_date' => '2026-12-05',
            'subject' => 'Integrazione documentale',
            'items' => [
                [
                    'description' => 'Contratto di locazione aggiornato',
                    'responsible' => IntegrationRequestItem::RESPONSIBLE_COMPANY,
                ],
                [
                    'description' => 'Relazione tecnica rifirmata',
                    'responsible' => IntegrationRequestItem::RESPONSIBLE_STUDIO,
                ],
            ],
        ], $extra), $this->admin);
    }

    // ------------------------------------------------------------------
    // La registrazione
    // ------------------------------------------------------------------

    public function test_la_data_di_ricezione_e_obbligatoria(): void
    {
        /*
         * Il termine decorre da quando l'ente ha scritto, non da quando la
         * registriamo: usare la data di registrazione accorcerebbe il termine
         * reale senza dirlo.
         */
        $this->expectExceptionMessage('data di ricezione');

        $this->service->create($this->pratica, ['received_at' => null], $this->admin);
    }

    public function test_la_richiesta_nasce_ricevuta_con_i_suoi_elementi(): void
    {
        $richiesta = $this->richiesta();

        $this->assertSame(IntegrationRequest::STATUS_RECEIVED, $richiesta->status);
        $this->assertSame(2, $richiesta->items()->count());
        $this->assertSame('2026-11-20', $richiesta->received_at->toDateString());
    }

    public function test_un_elemento_senza_descrizione_non_si_registra(): void
    {
        $richiesta = $this->richiesta();

        $this->expectExceptionMessage('senza descrizione');

        $this->service->addItem($richiesta, ['description' => '  ']);
    }

    public function test_un_responsabile_inventato_viene_rifiutato(): void
    {
        $richiesta = $this->richiesta();

        $this->expectExceptionMessage('non riconosciuto');

        $this->service->addItem($richiesta, [
            'description' => 'Qualcosa',
            'responsible' => 'il_destino',
        ]);
    }

    public function test_la_richiesta_caricata_dal_cliente_si_distingue(): void
    {
        $richiesta = $this->service->create(
            $this->pratica,
            ['received_at' => '2026-11-20'],
            $this->admin,
            IntegrationRequest::ORIGIN_CLIENT
        );

        /*
         * Serve a misurare il canale, non le persone: se la PEC arriva quasi
         * sempre dal cliente, il problema è che l'ente scrive a un indirizzo
         * che nessuno guarda in giornata.
         */
        $this->assertTrue($richiesta->isFromClient());
        $this->assertSame(1, $this->service->summary($this->pratica)['from_client_count']);
    }

    // ------------------------------------------------------------------
    // Il termine
    // ------------------------------------------------------------------

    public function test_il_termine_si_propone_solo_se_il_bando_lo_dichiara(): void
    {
        $this->assertNull(
            $this->service->proposedDueDate($this->pratica, Carbon::parse('2026-11-20'))
        );

        $this->programma->update(['integration_response_days' => 15]);

        $proposto = $this->service->proposedDueDate(
            $this->pratica->fresh(),
            Carbon::parse('2026-11-20')
        );

        /*
         * Si propone, non si applica: un termine calcolato sbagliato fa
         * organizzare il lavoro su una data che l'ente non riconosce.
         */
        $this->assertSame('2026-12-05', $proposto?->toDateString());
    }

    public function test_senza_termine_i_giorni_restanti_sono_nulli_e_non_zero(): void
    {
        $richiesta = $this->richiesta(['due_date' => null]);

        /*
         * Zero significherebbe «scade oggi» e farebbe comparire la richiesta
         * in cima all'elenco delle urgenze: una richiesta senza termine non è
         * «senza fretta», è una richiesta di cui non sappiamo la scadenza.
         */
        $this->assertNull($richiesta->daysLeft());
        $this->assertFalse($richiesta->isOverdue());
        $this->assertTrue($this->service->summary($this->pratica)['requests'][0]['due_date_missing']);
    }

    public function test_una_richiesta_scaduta_si_dichiara(): void
    {
        $richiesta = $this->richiesta(['due_date' => '2026-11-20']);

        $this->assertSame(-6, $richiesta->daysLeft());
        $this->assertTrue($richiesta->isOverdue());
        $this->assertSame(1, $this->service->summary($this->pratica)['overdue_count']);
    }

    public function test_una_richiesta_chiusa_non_e_in_ritardo(): void
    {
        $richiesta = $this->richiesta(['due_date' => '2026-11-20']);

        foreach ($richiesta->items as $elemento) {
            $this->service->provideItem($elemento);
        }

        $this->service->markSent($richiesta->fresh());

        // Una richiesta già inviata non è «in ritardo»: il ritardo riguarda
        // le cose da fare, e segnalarlo dopo l'invio insegna a ignorare la
        // colonna.
        $this->assertFalse($richiesta->fresh()->isOverdue());
    }

    // ------------------------------------------------------------------
    // Lo stato segue gli elementi
    // ------------------------------------------------------------------

    public function test_se_manca_solo_roba_dell_impresa_si_attende_il_cliente(): void
    {
        $richiesta = $this->richiesta();

        $delloStudio = $richiesta->items
            ->firstWhere('responsible', IntegrationRequestItem::RESPONSIBLE_STUDIO);

        $this->service->provideItem($delloStudio);

        $this->assertSame(
            IntegrationRequest::STATUS_WAITING_CLIENT,
            $richiesta->fresh()->status
        );
    }

    public function test_se_manca_anche_roba_dello_studio_resta_in_lavorazione(): void
    {
        $richiesta = $this->richiesta();

        $dellImpresa = $richiesta->items
            ->firstWhere('responsible', IntegrationRequestItem::RESPONSIBLE_COMPANY);

        $this->service->provideItem($dellImpresa);

        /*
         * Dire «in attesa dell'impresa» mentre c'è del lavoro da fare qui
         * scaricherebbe l'attesa sul cliente, che lo scoprirebbe sollecitato
         * per un ritardo non suo.
         */
        $this->assertSame(
            IntegrationRequest::STATUS_IN_PROGRESS,
            $richiesta->fresh()->status
        );
    }

    public function test_quando_tutto_e_fornito_la_richiesta_e_pronta(): void
    {
        $richiesta = $this->richiesta();

        foreach ($richiesta->items as $elemento) {
            $this->service->provideItem($elemento);
        }

        $this->assertSame(IntegrationRequest::STATUS_READY, $richiesta->fresh()->status);
        $this->assertTrue($richiesta->fresh()->allItemsProvided());
    }

    public function test_un_elemento_non_applicabile_pretende_il_motivo(): void
    {
        $richiesta = $this->richiesta();

        $this->expectExceptionMessage('Serve il motivo');

        $this->service->dismissItem($richiesta->items->first(), '  ');
    }

    public function test_un_elemento_non_applicabile_conta_come_chiuso(): void
    {
        $richiesta = $this->richiesta();

        $elementi = $richiesta->items;

        $this->service->provideItem($elementi[0]);
        $this->service->dismissItem($elementi[1], 'la relazione non è richiesta per questo intervento');

        /*
         * È una risposta («questo non ci riguarda»), non un buco: contarlo
         * come mancante bloccherebbe l'invio su una riga già decisa.
         */
        $this->assertTrue($richiesta->fresh()->allItemsProvided());
        $this->assertSame(IntegrationRequest::STATUS_READY, $richiesta->fresh()->status);
    }

    // ------------------------------------------------------------------
    // L'invio
    // ------------------------------------------------------------------

    public function test_non_si_invia_con_elementi_ancora_da_fornire(): void
    {
        $richiesta = $this->richiesta();

        /*
         * La piattaforma non manda niente all'ente, ma marcarla «inviata»
         * mentre manca un documento farebbe chiudere la pratica su una
         * risposta incompleta — e l'incompletezza la contesterebbe l'ente.
         */
        $this->expectExceptionMessage('element');

        $this->service->markSent($richiesta);
    }

    public function test_l_invio_si_registra_con_la_data(): void
    {
        $richiesta = $this->richiesta();

        foreach ($richiesta->items as $elemento) {
            $this->service->provideItem($elemento);
        }

        $inviata = $this->service->markSent($richiesta->fresh());

        $this->assertSame(IntegrationRequest::STATUS_SENT, $inviata->status);
        $this->assertSame('2026-11-26', $inviata->answered_at?->toDateString());
    }

    public function test_dopo_l_invio_lo_stato_non_si_ricalcola(): void
    {
        $richiesta = $this->richiesta();

        foreach ($richiesta->items as $elemento) {
            $this->service->provideItem($elemento);
        }

        $this->service->markSent($richiesta->fresh());

        // Un elemento aggiunto dopo l'invio non riapre la richiesta: lo stato
        // dipende da un atto esterno, e ricalcolarlo lo cancellerebbe.
        $this->service->addItem($richiesta->fresh(), ['description' => 'Aggiunta tardiva']);

        $this->assertSame(IntegrationRequest::STATUS_SENT, $richiesta->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Cosa vede il cliente
    // ------------------------------------------------------------------

    public function test_il_cliente_vede_solo_quello_che_deve_fornire_lui(): void
    {
        $richiesta = $this->richiesta();

        $suoi = $richiesta->clientItems();

        /*
         * Senza il filtro il cliente vedrebbe anche le righe che non lo
         * riguardano, e chiederebbe conto di cose che non può fare.
         */
        $this->assertCount(1, $suoi);
        $this->assertSame('Contratto di locazione aggiornato', $suoi->first()->description);
    }

    // ------------------------------------------------------------------
    // Gli avvisi
    // ------------------------------------------------------------------

    public function test_una_richiesta_in_scadenza_genera_l_avviso(): void
    {
        // Termine fra 9 giorni: dentro la prima soglia di 10.
        $this->richiesta(['due_date' => '2026-12-05']);

        app(AlertEngine::class)->applicationAlerts($this->pratica->fresh());

        $avviso = Alert::query()
            ->where('type', AlertType::IntegrationRequestDue->value)
            ->first();

        $this->assertNotNull($avviso);
        $this->assertStringContainsString('05/12/2026', $avviso->staff_message);

        // Gli elementi mancanti compaiono nel messaggio: «manca qualcosa»
        // manda a riaprire la pratica per sapere cosa.
        $this->assertStringContainsString('Contratto di locazione', $avviso->staff_message);
    }

    public function test_una_richiesta_senza_termine_genera_comunque_l_avviso(): void
    {
        $this->richiesta(['due_date' => null]);

        app(AlertEngine::class)->applicationAlerts($this->pratica->fresh());

        $avviso = Alert::query()
            ->where('type', AlertType::IntegrationRequestDue->value)
            ->first();

        /*
         * Non e' eccesso di zelo: una richiesta di cui non sappiamo la
         * scadenza e' PIU' rischiosa di una con il termine fra un mese, perche'
         * il termine c'e' comunque - sta nella PEC che nessuno ha ancora letto
         * fino in fondo.
         */
        $this->assertNotNull($avviso);
        $this->assertStringContainsString('SENZA termine registrato', $avviso->staff_message);
    }

    public function test_al_cliente_si_scrive_solo_se_manca_qualcosa_di_suo(): void
    {
        $richiesta = $this->richiesta(['due_date' => '2026-12-05']);

        // Si fornisce quello dell'impresa: resta da fare solo roba dello
        // studio.
        $this->service->provideItem(
            $richiesta->items->firstWhere('responsible', IntegrationRequestItem::RESPONSIBLE_COMPANY)
        );

        app(AlertEngine::class)->applicationAlerts($this->pratica->fresh());

        $avviso = Alert::query()
            ->where('type', AlertType::IntegrationRequestDue->value)
            ->first();

        /*
         * Un sollecito su un ritardo non suo manda il cliente a cercare una
         * cosa che non ha.
         */
        $this->assertNotNull($avviso);
        $this->assertNull($avviso->client_message);
    }

    public function test_una_richiesta_lontana_non_genera_avvisi(): void
    {
        $this->richiesta(['due_date' => '2027-06-30']);

        app(AlertEngine::class)->applicationAlerts($this->pratica->fresh());

        $this->assertSame(
            0,
            Alert::query()
                ->where('type', AlertType::IntegrationRequestDue->value)
                ->count()
        );
    }

    public function test_un_elemento_fornito_senza_documento_si_distingue(): void
    {
        $richiesta = $this->richiesta();

        $elemento = $this->service->provideItem($richiesta->items->first());

        /*
         * Può essere giusto — alcune integrazioni si evadono con una
         * dichiarazione nel portale — ma va distinto da quello con il file,
         * perché in un controllo la seconda si dimostra e la prima no.
         */
        $this->assertTrue($elemento->providedWithoutDocument());

        $riga = collect($this->service->summary($this->pratica)['requests'][0]['items'])
            ->firstWhere('id', $elemento->id);

        $this->assertTrue($riga['provided_without_document']);
    }
}
