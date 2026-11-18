<?php

namespace Tests\Feature\Integrations;

use App\Enums\AlertType;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\RuleSeverity;
use App\Jobs\SyncToNotion;
use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\NotionSyncLink;
use App\Models\Project;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use App\Services\Integrations\Notion\NotionSyncService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Sincronizzazione verso Notion.
 *
 * **Nessuna chiamata reale**: si intercetta il livello HTTP, come chiesto
 * dalla specifica.
 *
 * Le tre proprietà difese qui, in ordine di importanza:
 *
 * 1. **niente esce senza il consenso del cliente.** `notion_sync_enabled` è
 *    spento per default: attivare l'integrazione non deve mandare su Notion i
 *    dati di tutte le aziende in un colpo solo;
 * 2. **niente documenti, bilanci o dati personali.** Su Notion vanno
 *    metadati e un link. Notion è un servizio di terze parti su cui non
 *    abbiamo controllo di accesso per cliente;
 * 3. **idempotenza.** Due esecuzioni non creano due pagine, e il
 *    riallineamento notturno non riscrive ciò che non è cambiato — Notion
 *    accetta circa 3 richieste al secondo.
 */
class NotionSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $attivo;

    private Client $spento;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'notion.enabled' => true,
            'notion.token' => 'ntn_di_prova',
            'notion.databases.applications' => 'db-pratiche',
            'notion.databases.deadlines' => 'db-scadenze',
            'notion.databases.actions' => 'db-azioni',
            'notion.databases.clients' => 'db-clienti',
            // Nei test non si aspetta: la pausa fra le richieste è verificata
            // a parte, e qui renderebbe la suite lenta senza aggiungere nulla.
            'notion.requests_per_second' => 1000,
            'notion.max_retries' => 1,
        ]);

        Cache::flush();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->attivo = $this->makeClient('Azienda Sincronizzata', true);
        $this->spento = $this->makeClient('Azienda Non Sincronizzata', false);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);
    }

    private function makeClient(string $name, bool $sync): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
            'province' => 'TA',
            'ateco_code' => '25.62.00',
            'vat_number' => '01234567890',
            'notion_sync_enabled' => $sync,
        ]);
    }

    private function makeApplication(Client $client, string $code): GrantApplication
    {
        $application = app(GrantApplicationService::class)->create([
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
            'planned_investment_amount' => 100000,
            'internal_notes' => 'SENTINELLA-NOTA-INTERNA',
        ], $this->admin)->refresh();

        $application->forceFill([
            'status' => Status::InRealizzazione->value,
            'granted_aid_amount' => 40000,
            'interim_report_due_date' => now()->addDays(20)->toDateString(),
            'final_reporting_due_date' => now()->addMonths(10)->toDateString(),
        ])->save();

        return $application->refresh();
    }

    private function sync(): NotionSyncService
    {
        return app(NotionSyncService::class);
    }

    /**
     * Notion finto: ogni creazione restituisce un id prevedibile.
     */
    private function fakeNotion(): void
    {
        $counter = 0;

        Http::fake([
            'api.notion.com/v1/pages/*' => Http::response(['id' => 'pagina-esistente']),
            'api.notion.com/v1/pages' => function () use (&$counter) {
                $counter++;

                return Http::response(['id' => 'pagina-'.$counter]);
            },
            'api.notion.com/v1/users/me' => Http::response(['name' => 'Integrazione FIANCA']),
            'api.notion.com/v1/databases/*' => Http::response([
                'title' => [['plain_text' => 'Pratiche']],
            ]),
            'api.notion.com/*' => Http::response(['results' => [], 'has_more' => false]),
        ]);
    }

    /**
     * Il corpo di tutte le richieste mandate, come testo.
     */
    private function sentBodies(): string
    {
        $bodies = [];

        foreach (Http::recorded() as [$request]) {
            $bodies[] = (string) json_encode(
                $request->data(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        return implode("\n", $bodies);
    }

    // ------------------------------------------------------------------
    // Il consenso per cliente
    // ------------------------------------------------------------------

    /**
     * Senza il consenso del cliente non esce niente.
     *
     * È la proprietà più importante: attivare l'integrazione non deve
     * mandare su Notion i dati di tutte le aziende in un colpo solo.
     */
    public function test_senza_consenso_del_cliente_non_esce_niente(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->spento, 'PRA-SPENTA');

        $this->assertFalse($this->sync()->syncApplication($application));

        Http::assertNothingSent();
        $this->assertSame(0, NotionSyncLink::query()->count());
    }

    public function test_con_il_consenso_la_pratica_esce(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->assertTrue($this->sync()->syncApplication($application));

        $link = NotionSyncLink::query()
            ->where('syncable_id', $application->id)
            ->forTarget(NotionSyncLink::TARGET_APPLICATIONS)
            ->firstOrFail();

        $this->assertSame('pagina-1', $link->notion_page_id);
        $this->assertNotNull($link->content_hash);
        $this->assertNotNull($link->last_synced_at);
        $this->assertNull($link->last_error);
    }

    /**
     * Spegnendo l'interruttore generale non esce niente, anche con il
     * consenso del cliente.
     */
    public function test_con_l_integrazione_spenta_non_esce_niente(): void
    {
        config(['notion.enabled' => false]);
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->assertFalse($this->sync()->syncApplication($application));

        Http::assertNothingSent();
    }

    public function test_senza_token_non_esce_niente(): void
    {
        config(['notion.token' => '']);
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->assertFalse($this->sync()->syncApplication($application));

        Http::assertNothingSent();
    }

    /**
     * Un database non configurato non è un errore: è il modo di
     * sincronizzare solo ciò che serve.
     */
    public function test_un_database_non_configurato_salta_quella_destinazione(): void
    {
        config(['notion.databases.applications' => null]);
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->assertFalse($this->sync()->syncApplication($application));
        $this->assertNull($this->sync()->databaseFor('applications'));

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Cosa NON esce
    // ------------------------------------------------------------------

    /**
     * Note interne, partita IVA e importi di bilancio non escono.
     *
     * Notion è un servizio di terze parti su cui non abbiamo controllo di
     * accesso per cliente, e il consenso che i clienti hanno dato riguarda il
     * trattamento nello studio.
     */
    public function test_le_note_interne_e_i_dati_sensibili_non_escono(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->sync()->syncApplication($application);
        $this->sync()->syncClient($this->attivo);

        $bodies = $this->sentBodies();

        // La nota interna della pratica.
        $this->assertStringNotContainsString('SENTINELLA-NOTA-INTERNA', $bodies);
        // La partita IVA del cliente.
        $this->assertStringNotContainsString('01234567890', $bodies);
    }

    /**
     * Quello che esce è un riepilogo più un link.
     *
     * Il link è la parte più utile di tutta l'integrazione: su Notion si
     * guarda il riepilogo, e da lì si apre il dato vero dove l'accesso è
     * registrato.
     */
    public function test_quello_che_esce_e_un_riepilogo_piu_un_link(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->sync()->syncApplication($application);

        $bodies = $this->sentBodies();

        $this->assertStringContainsString('Bando macchinari', $bodies);
        $this->assertStringContainsString('Azienda Sincronizzata', $bodies);
        $this->assertStringContainsString('/pratiche/'.$application->id, $bodies);
    }

    /**
     * La prossima scadenza è la più vicina fra le tre, non il rendiconto.
     *
     * Mandare su Notion il solo rendiconto finale nasconderebbe un SAL fra
     * venti giorni, che è la scadenza su cui si deve agire.
     */
    public function test_la_prossima_scadenza_e_la_piu_vicina_fra_le_tre(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->sync()->syncApplication($application);

        // Il SAL fra 20 giorni, non il rendiconto fra 10 mesi.
        $this->assertStringContainsString(
            now()->addDays(20)->toDateString(),
            $this->sentBodies()
        );
    }

    // ------------------------------------------------------------------
    // Idempotenza
    // ------------------------------------------------------------------

    /**
     * Due esecuzioni non creano due pagine.
     *
     * Senza, dopo una settimana di riallineamenti notturni il database Notion
     * conterrebbe sette copie di ogni pratica.
     */
    public function test_due_esecuzioni_non_creano_due_pagine(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->assertTrue($this->sync()->syncApplication($application));

        // Seconda volta: niente è cambiato, non si riscrive.
        $this->assertFalse($this->sync()->syncApplication($application->refresh()));

        $this->assertSame(
            1,
            NotionSyncLink::query()->forTarget(NotionSyncLink::TARGET_APPLICATIONS)->count()
        );

        // Una sola richiesta: la creazione.
        Http::assertSentCount(1);
    }

    /**
     * Quando qualcosa cambia si AGGIORNA la pagina, non si crea un'altra.
     */
    public function test_quando_cambia_qualcosa_si_aggiorna_la_pagina_esistente(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        $application->forceFill(['granted_aid_amount' => 55000])->save();

        $this->assertTrue($this->sync()->syncApplication($application->refresh()));

        // Ancora un solo collegamento, con la stessa pagina.
        $link = NotionSyncLink::query()
            ->forTarget(NotionSyncLink::TARGET_APPLICATIONS)
            ->firstOrFail();

        $this->assertSame('pagina-1', $link->notion_page_id);

        // E la seconda chiamata è un PATCH sulla pagina, non un POST.
        Http::assertSent(
            fn ($request): bool => $request->method() === 'PATCH'
                && str_contains($request->url(), '/pages/pagina-1')
        );
    }

    /**
     * Il vincolo unico impedisce due pagine anche a database.
     */
    public function test_il_vincolo_a_database_impedisce_due_collegamenti(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        $this->expectException(UniqueConstraintViolationException::class);

        NotionSyncLink::query()->create([
            'tenant_id' => 'default',
            'syncable_type' => $application->getMorphClass(),
            'syncable_id' => $application->id,
            'target' => NotionSyncLink::TARGET_APPLICATIONS,
        ]);
    }

    // ------------------------------------------------------------------
    // Errori
    // ------------------------------------------------------------------

    /**
     * Un errore si SCRIVE e non si propaga.
     *
     * Un job che solleva viene ritentato dalla coda, e un errore di
     * configurazione verrebbe ritentato per sempre.
     */
    public function test_un_errore_si_registra_invece_di_propagarsi(): void
    {
        Http::fake([
            'api.notion.com/*' => Http::response([
                'code' => 'object_not_found',
                'message' => 'Could not find database',
            ], 404),
        ]);

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        // Non solleva.
        $this->assertFalse($this->sync()->syncApplication($application));

        $link = NotionSyncLink::query()->firstOrFail();

        $this->assertSame(1, $link->failures);
        // Il messaggio dice cosa fare, non «object_not_found».
        $this->assertStringContainsString('condiviso con l\'integrazione', (string) $link->last_error);
        $this->assertNull($link->notion_page_id);
    }

    /**
     * Dopo cinque errori non si riprova da solo.
     *
     * Serve a non far ripartire ogni notte una sincronizzazione che falla per
     * un motivo che non si risolve da sé — un database rinominato, una
     * proprietà cancellata.
     */
    public function test_dopo_cinque_errori_non_si_riprova_da_solo(): void
    {
        Http::fake(['api.notion.com/*' => Http::response(['code' => 'validation_error'], 400)]);

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        for ($i = 0; $i < NotionSyncLink::MAX_FAILURES; $i++) {
            $this->sync()->syncApplication($application->refresh());

            // Si cambia qualcosa, così l'hash non blocca il tentativo.
            $application->forceFill(['granted_aid_amount' => 1000 + $i])->save();
        }

        $link = NotionSyncLink::query()->firstOrFail();

        $this->assertTrue($link->isBlocked());

        $richiesteFinora = count(Http::recorded());

        // Un altro tentativo non manda niente.
        $this->sync()->syncApplication($application->refresh());

        $this->assertCount($richiesteFinora, Http::recorded());
    }

    /**
     * Un 4xx che non è 429 non si ritenta.
     *
     * Un token sbagliato o una proprietà inesistente non migliorano
     * riprovando, e ritentarli maschera l'errore vero dietro tre tentativi.
     */
    public function test_un_errore_di_configurazione_non_si_ritenta(): void
    {
        config(['notion.max_retries' => 3]);

        Http::fake(['api.notion.com/*' => Http::response(['code' => 'unauthorized'], 401)]);

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        $this->sync()->syncApplication($application);

        // Una sola richiesta, non tre.
        Http::assertSentCount(1);

        $this->assertStringContainsString(
            'Token non valido',
            (string) NotionSyncLink::query()->firstOrFail()->last_error
        );
    }

    // ------------------------------------------------------------------
    // Spegnere il consenso
    // ------------------------------------------------------------------

    /**
     * Spegnendo il consenso le pagine si ARCHIVIANO.
     *
     * Lasciarle là significherebbe che spegnere il consenso non fa niente di
     * visibile, e chi lo spegne crede che i dati siano stati ritirati.
     *
     * Si archiviano e non si eliminano: una pagina cancellata porta via i
     * commenti e i collegamenti che qualcuno ci ha messo dentro.
     */
    public function test_spegnendo_il_consenso_le_pagine_si_archiviano(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);
        $this->sync()->syncClient($this->attivo);

        $this->assertSame(2, NotionSyncLink::query()->count());

        $this->actingAs($this->admin)
            ->post(route('clients.notion.toggle', $this->attivo->id), ['enabled' => false])
            ->assertRedirect();

        $this->assertFalse($this->attivo->refresh()->notion_sync_enabled);

        // I collegamenti sono stati rimossi e le pagine archiviate.
        $this->assertSame(0, NotionSyncLink::query()->count());

        Http::assertSent(
            fn ($request): bool => $request->method() === 'PATCH'
                && ($request->data()['archived'] ?? null) === true
        );
    }

    public function test_accendendo_il_consenso_si_accoda_la_sincronizzazione(): void
    {
        Queue::fake();

        $this->makeApplication($this->spento, 'PRA-SPENTA');

        $this->actingAs($this->admin)
            ->post(route('clients.notion.toggle', $this->spento->id), ['enabled' => true])
            ->assertRedirect();

        $this->assertTrue($this->spento->refresh()->notion_sync_enabled);

        Queue::assertPushed(SyncToNotion::class);
    }

    // ------------------------------------------------------------------
    // Eventi e job
    // ------------------------------------------------------------------

    /**
     * Un cambio di stato della pratica accoda la sincronizzazione.
     */
    public function test_un_cambio_di_stato_accoda_la_sincronizzazione(): void
    {
        Queue::fake();

        $application = app(GrantApplicationService::class)->create([
            'client_id' => $this->attivo->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-EVENTO',
            'planned_investment_amount' => 50000,
        ], $this->admin)->refresh();

        app(GrantApplicationService::class)
            ->transition($application, Status::ValutazionePreliminare, $this->admin);

        Queue::assertPushed(
            SyncToNotion::class,
            fn (SyncToNotion $job): bool => $job->target === NotionSyncLink::TARGET_APPLICATIONS
                && $job->modelId === $application->id
        );
    }

    public function test_un_avviso_nuovo_accoda_la_scadenza(): void
    {
        Queue::fake();

        app(AlertEngine::class)->raise(
            type: AlertType::MissingMandatoryDocuments,
            dedupeKey: 'notion:1',
            clientId: $this->attivo->id,
            staffMessage: 'Manca il preventivo',
            attributes: ['severity' => RuleSeverity::Blocking->value],
        );

        Queue::assertPushed(
            SyncToNotion::class,
            fn (SyncToNotion $job): bool => $job->target === NotionSyncLink::TARGET_DEADLINES
        );
    }

    /**
     * Con l'integrazione spenta non si accoda nulla.
     *
     * Una coda piena di job che non fanno niente è lavoro sprecato che
     * nasconde quello vero.
     */
    public function test_con_l_integrazione_spenta_non_si_accoda_nulla(): void
    {
        config(['notion.enabled' => false]);
        Queue::fake();

        $application = $this->makeApplication($this->attivo, 'PRA-001');

        app(GrantApplicationService::class)
            ->transition($application, Status::SalInCorso, $this->admin);

        Queue::assertNotPushed(SyncToNotion::class);
    }

    /**
     * Il job su un record cancellato non solleva.
     */
    public function test_il_job_su_un_record_cancellato_non_solleva(): void
    {
        $this->fakeNotion();

        (new SyncToNotion(NotionSyncLink::TARGET_APPLICATIONS, 999999))
            ->handle($this->sync());

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Il riallineamento notturno
    // ------------------------------------------------------------------

    public function test_il_comando_riallinea_solo_i_clienti_attivi(): void
    {
        $this->fakeNotion();

        $this->makeApplication($this->attivo, 'PRA-ATTIVA');
        $this->makeApplication($this->spento, 'PRA-SPENTA');

        $this->artisan('fianca:sync-notion')->assertExitCode(0);

        $bodies = $this->sentBodies();

        $this->assertStringContainsString('Azienda Sincronizzata', $bodies);
        $this->assertStringNotContainsString('Azienda Non Sincronizzata', $bodies);
    }

    /**
     * Il comando non riscrive quello che non è cambiato.
     *
     * Su cento pratiche identiche farebbe cento richieste consumando il
     * limite di frequenza di Notion.
     */
    public function test_il_comando_non_riscrive_quello_che_non_e_cambiato(): void
    {
        $this->fakeNotion();

        $this->makeApplication($this->attivo, 'PRA-001');

        $this->artisan('fianca:sync-notion');
        $prima = count(Http::recorded());

        $this->artisan('fianca:sync-notion');

        $this->assertCount($prima, Http::recorded());
    }

    /**
     * `--force` riscrive tutto.
     *
     * Serve dopo un cambio nella mappatura delle proprietà: il contenuto in
     * FIANCA non è cambiato, ma quello che va scritto su Notion sì.
     */
    public function test_force_riscrive_tutto(): void
    {
        $this->fakeNotion();

        $this->makeApplication($this->attivo, 'PRA-001');

        $this->artisan('fianca:sync-notion');
        $prima = count(Http::recorded());

        $this->artisan('fianca:sync-notion', ['--force' => true]);

        $this->assertGreaterThan($prima, count(Http::recorded()));
    }

    public function test_con_l_integrazione_spenta_il_comando_non_fa_niente(): void
    {
        config(['notion.enabled' => false]);
        $this->fakeNotion();

        $this->artisan('fianca:sync-notion')
            ->expectsOutputToContain('non attiva')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    /**
     * Le azioni annullate non si mandano.
     */
    public function test_le_azioni_annullate_non_si_mandano(): void
    {
        $this->fakeNotion();

        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->attivo->id,
            'name' => 'Commessa',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);

        $project->actionPlans()->create([
            'title' => 'AZIONE-VIVA',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'medium',
        ]);

        $project->actionPlans()->create([
            'title' => 'AZIONE-ANNULLATA',
            'status' => ActionPlan::STATUS_CANCELLED,
            'priority' => 'medium',
        ]);

        $this->artisan('fianca:sync-notion', ['--target' => 'actions']);

        $bodies = $this->sentBodies();

        $this->assertStringContainsString('AZIONE-VIVA', $bodies);
        $this->assertStringNotContainsString('AZIONE-ANNULLATA', $bodies);
    }

    // ------------------------------------------------------------------
    // La pagina Integrazioni
    // ------------------------------------------------------------------

    public function test_la_pagina_mostra_stato_e_clienti_attivi(): void
    {
        $this->fakeNotion();

        $props = $this->actingAs($this->admin)
            ->get(route('settings.integrations.index'))
            ->viewData('page')['props'];

        $this->assertTrue($props['notion']['enabled']);
        $this->assertTrue($props['notion']['configured']);

        $this->assertSame(
            ['Azienda Sincronizzata'],
            array_column($props['syncedClients'], 'company_name')
        );
    }

    /**
     * Gli errori si vedono con il nome del record.
     *
     * «Pratica PRA-012» dice dove guardare, «syncable_id 47» no.
     */
    public function test_gli_errori_si_vedono_con_il_nome_del_record(): void
    {
        Http::fake(['api.notion.com/*' => Http::response(['code' => 'validation_error'], 400)]);

        $application = $this->makeApplication($this->attivo, 'PRA-012');
        $this->sync()->syncApplication($application);

        $props = $this->actingAs($this->admin)
            ->get(route('settings.integrations.index'))
            ->viewData('page')['props'];

        $this->assertSame(1, $props['stats']['failing']);
        $this->assertSame('Pratica PRA-012', $props['errors'][0]['subject']);
    }

    public function test_il_pulsante_riprova_sblocca_i_collegamenti(): void
    {
        Http::fake(['api.notion.com/*' => Http::response(['code' => 'validation_error'], 400)]);

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        $this->actingAs($this->admin)
            ->post(route('settings.integrations.retry'))
            ->assertRedirect();

        $link = NotionSyncLink::query()->firstOrFail();

        $this->assertSame(0, $link->failures);
        $this->assertNull($link->last_error);
        // L'hash si azzera: senza, risulterebbe già sincronizzato.
        $this->assertNull($link->content_hash);
    }

    public function test_la_prova_della_connessione_riporta_l_esito(): void
    {
        $this->fakeNotion();

        $this->actingAs($this->admin)
            ->post(route('settings.integrations.test'))
            ->assertRedirect()
            ->assertSessionHas('notion_test', fn (array $esito): bool => $esito['ok'] === true);
    }

    /**
     * Il messaggio del database non condiviso dice cosa fare.
     *
     * È l'errore più comune in assoluto: in Notion un'integrazione vede solo
     * le pagine che le sono state condivise esplicitamente.
     */
    public function test_la_prova_di_un_database_non_condiviso_spiega_cosa_fare(): void
    {
        Http::fake([
            'api.notion.com/v1/databases/*' => Http::response(['code' => 'object_not_found'], 404),
        ]);

        $this->actingAs($this->admin)
            ->post(route('settings.integrations.test-database'), ['target' => 'applications'])
            ->assertSessionHas('notion_test', fn (array $esito): bool => $esito['ok'] === false
                && str_contains($esito['message'], 'Connections'));
    }

    public function test_solo_l_admin_apre_le_integrazioni(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('settings.integrations.index'))
            ->assertForbidden();

        $this->actingAs($editor)
            ->post(route('settings.integrations.sync'))
            ->assertForbidden();
    }

    /**
     * Il cliente non tocca l'integrazione.
     */
    public function test_il_cliente_non_tocca_l_integrazione(): void
    {
        $clientUser = User::factory()->clientUser($this->attivo->id)->create([
            'must_change_password' => false,
        ]);

        $this->actingAs($clientUser)
            ->get(route('settings.integrations.index'))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->post(route('clients.notion.toggle', $this->attivo->id), ['enabled' => false])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Formato delle proprietà
    // ------------------------------------------------------------------

    /**
     * Le virgole nei `select` si sostituiscono.
     *
     * Notion le rifiuta nei nomi delle opzioni, con un `validation_error` che
     * non nomina il campo: un'etichetta come «Ammessa, in attesa» farebbe
     * fallire la richiesta e sarebbe difficile capire perché.
     */
    public function test_le_virgole_nei_select_si_sostituiscono(): void
    {
        $this->fakeNotion();

        $client = $this->makeClient('Azienda, con virgola', true);

        $this->sync()->syncClient($client);

        $bodies = $this->sentBodies();

        // Il titolo (rich text) mantiene la virgola…
        $this->assertStringContainsString('Azienda, con virgola', $bodies);

        // …ma nessun `select` la contiene.
        foreach (Http::recorded() as [$request]) {
            foreach (($request->data()['properties'] ?? []) as $property) {
                if (isset($property['select']['name'])) {
                    $this->assertStringNotContainsString(',', $property['select']['name']);
                }
            }
        }
    }

    /**
     * Una proprietà non mappata non si manda.
     *
     * Notion rifiuta l'intera richiesta se una proprietà non esiste nel
     * database: un campo in più farebbe fallire la sincronizzazione di tutto
     * il resto.
     */
    public function test_una_proprieta_non_mappata_non_si_manda(): void
    {
        config(['notion.properties.applications.granted_amount' => '']);

        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        $properties = Http::recorded()[0][0]->data()['properties'];

        $this->assertArrayNotHasKey('Contributo concesso', $properties);
        // Le altre ci sono.
        $this->assertArrayHasKey('Cliente', $properties);
    }

    /**
     * I nomi delle proprietà arrivano dalla configurazione.
     *
     * I nomi delle colonne di un database Notion li decide chi lo ha creato,
     * e imporre i nostri obbligherebbe a rifare il database esistente.
     */
    public function test_i_nomi_delle_proprieta_sono_configurabili(): void
    {
        config(['notion.properties.applications.client' => 'Societa']);

        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        $properties = Http::recorded()[0][0]->data()['properties'];

        $this->assertArrayHasKey('Societa', $properties);
        $this->assertArrayNotHasKey('Cliente', $properties);
    }

    /**
     * La versione dell'API va in ogni richiesta.
     *
     * Notion cambia il formato delle proprietà fra versioni: senza l'header
     * userebbe la più vecchia supportata, e il formato che mandiamo non
     * corrisponderebbe.
     */
    public function test_la_versione_dell_api_va_in_ogni_richiesta(): void
    {
        $this->fakeNotion();

        $application = $this->makeApplication($this->attivo, 'PRA-001');
        $this->sync()->syncApplication($application);

        Http::assertSent(
            fn ($request): bool => $request->hasHeader('Notion-Version', config('notion.version'))
        );
    }
}
