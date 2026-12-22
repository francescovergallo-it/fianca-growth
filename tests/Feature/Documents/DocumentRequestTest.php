<?php

namespace Tests\Feature\Documents;

use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\DocumentRequestService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Il registro delle richieste di documenti.
 *
 * Obiettivo dichiarato: **nessun «non mi avete chiesto quel documento»**. I
 * test che contano sono tre, e tutti e tre riguardano cose che senza presidio
 * degradano in silenzio:
 *
 * - la richiesta **si chiude da sola** quando il documento arriva — altrimenti
 *   nessuno la chiude e il registro mostra arretrati inesistenti;
 * - **non si duplica** — due righe identiche fanno sembrare che il cliente sia
 *   stato sollecitato quando è stato solo riscritto lo stesso rigo;
 * - il **sollecito si registra solo quando parte davvero**.
 */
class DocumentRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private DocumentType $visura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->visura = DocumentType::factory()->create([
            'code' => 'visura_test',
            'name' => 'Visura camerale',
        ]);
    }

    private function service(): DocumentRequestService
    {
        return app(DocumentRequestService::class);
    }

    // ------------------------------------------------------------------
    // Registrazione
    // ------------------------------------------------------------------

    public function test_una_richiesta_si_registra_con_data_e_scadenza(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.requests.store', $this->client), [
                'document_type_id' => $this->visura->id,
                'due_at' => '2026-12-01',
            ])
            ->assertRedirect();

        $richiesta = DocumentRequest::query()->firstOrFail();

        $this->assertSame('Visura camerale', $richiesta->title);
        $this->assertSame('2026-12-01', $richiesta->due_at->toDateString());
        $this->assertSame($this->admin->id, $richiesta->requested_by);
        $this->assertNotNull($richiesta->requested_at);
        $this->assertSame(DocumentRequest::STATUS_PENDING, $richiesta->status);
    }

    public function test_senza_tipo_e_senza_titolo_non_si_registra_niente(): void
    {
        /*
         * Una riga senza né tipo né titolo sarebbe visibile al cliente e
         * incomprensibile: «ci serve un documento».
         */
        $this->actingAs($this->admin)
            ->post(route('clients.profile.requests.store', $this->client), [
                'due_at' => '2026-12-01',
            ])
            ->assertSessionHasErrors('title');

        $this->assertSame(0, DocumentRequest::query()->count());
    }

    public function test_chiedere_due_volte_non_crea_due_righe(): void
    {
        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => '2026-12-01',
        ], $this->admin);

        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => '2026-12-20',
        ], $this->admin);

        /*
         * Due righe identiche farebbero sembrare che il cliente sia stato
         * sollecitato, quando è stato solo riscritto lo stesso rigo.
         */
        $this->assertSame(1, DocumentRequest::query()->count());

        // La scadenza si sposta solo in avanti.
        $this->assertSame('2026-12-20', DocumentRequest::query()->firstOrFail()->due_at->toDateString());
    }

    public function test_la_scadenza_non_si_avvicina_riscrivendo_la_richiesta(): void
    {
        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => '2026-12-20',
        ], $this->admin);

        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => '2026-12-01',
        ], $this->admin);

        /*
         * Riallinearla a una data più vicina trasformerebbe in ritardo una
         * richiesta che non lo è — e il ritardo è il dato su cui si
         * solleciterà il cliente.
         */
        $this->assertSame('2026-12-20', DocumentRequest::query()->firstOrFail()->due_at->toDateString());
    }

    public function test_due_richieste_senza_tipo_restano_distinte(): void
    {
        $this->service()->request($this->client, ['title' => 'Planimetria del capannone'], $this->admin);
        $this->service()->request($this->client, ['title' => 'Contratto di affitto'], $this->admin);

        // Senza il confronto sul titolo si fonderebbero in una: due cose
        // diverse, una richiesta sola, e una delle due non arriva mai.
        $this->assertSame(2, DocumentRequest::query()->count());
    }

    // ------------------------------------------------------------------
    // Chiusura automatica
    // ------------------------------------------------------------------

    public function test_la_richiesta_si_chiude_quando_il_documento_arriva(): void
    {
        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
        ], $this->admin);

        $documento = app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->visura,
            file: UploadedFile::fake()->create('visura.pdf', 20, 'application/pdf'),
            data: ['title' => 'Visura 2026'],
            actor: $this->admin,
        );

        $richiesta->refresh();

        /*
         * Si chiude da sola, e questo è il punto.
         *
         * Una richiesta che si chiude a mano resta aperta per sempre: dopo un
         * mese il registro mostra arretrati che non esistono, ed è il modo più
         * rapido per smettere di guardarlo — e per sollecitare un cliente che
         * ha già risposto.
         */
        $this->assertSame(DocumentRequest::STATUS_RECEIVED, $richiesta->status);
        $this->assertSame($documento->id, $richiesta->fulfilled_document_id);
        $this->assertNotNull($richiesta->fulfilled_at);
    }

    public function test_un_documento_di_tipo_diverso_non_chiude_la_richiesta(): void
    {
        $altroTipo = DocumentType::factory()->create(['code' => 'durc_test', 'name' => 'DURC']);

        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
        ], $this->admin);

        app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $altroTipo,
            file: UploadedFile::fake()->create('durc.pdf', 10, 'application/pdf'),
            data: [],
            actor: $this->admin,
        );

        $this->assertSame(DocumentRequest::STATUS_PENDING, $richiesta->refresh()->status);
    }

    public function test_non_serve_piu_richiede_una_motivazione(): void
    {
        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
        ], $this->admin);

        $this->actingAs($this->admin)
            ->post(route('clients.profile.requests.waive', [$this->client, $richiesta]), [])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->admin)
            ->post(route('clients.profile.requests.waive', [$this->client, $richiesta]), [
                'reason' => 'Il bando non lo chiede più nella versione aggiornata.',
            ])
            ->assertRedirect();

        $richiesta->refresh();

        $this->assertSame(DocumentRequest::STATUS_WAIVED, $richiesta->status);
        $this->assertStringContainsString('bando', (string) $richiesta->resolution_note);
    }

    // ------------------------------------------------------------------
    // Scadenza e solleciti
    // ------------------------------------------------------------------

    public function test_una_richiesta_che_scade_oggi_non_e_in_ritardo(): void
    {
        $oggi = Carbon::parse('2026-11-19');

        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => $oggi->toDateString(),
        ], $this->admin);

        // Scade a fine giornata: segnalarla in ritardo la mattina stessa
        // sollecita un cliente che ha ancora tempo.
        $this->assertFalse($richiesta->isOverdue($oggi));
        $this->assertTrue($richiesta->isOverdue($oggi->copy()->addDay()));
    }

    public function test_il_sollecito_rispetta_l_intervallo_minimo(): void
    {
        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(10)->toDateString(),
        ], $this->admin);

        $this->assertCount(1, $this->service()->dueForReminder());

        $this->service()->recordReminder($richiesta);

        /*
         * Un sollecito al giorno non fa arrivare il documento prima: fa
         * spostare il mittente nella cartella che non si legge, e a quel punto
         * non arrivano più nemmeno le comunicazioni che contano.
         */
        $this->assertCount(0, $this->service()->dueForReminder());

        $richiesta->update([
            'last_reminder_at' => Carbon::now()->subDays(DocumentRequestService::REMINDER_INTERVAL_DAYS + 1),
        ]);

        $this->assertCount(1, $this->service()->dueForReminder());
    }

    public function test_il_comando_registra_i_solleciti(): void
    {
        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(5)->toDateString(),
        ], $this->admin);

        $this->artisan('fianca:send-document-reminders')->assertSuccessful();

        $richiesta->refresh();

        $this->assertSame(1, $richiesta->reminder_count);
        $this->assertNotNull($richiesta->last_reminder_at);
    }

    public function test_la_prova_a_vuoto_non_scrive_niente(): void
    {
        $richiesta = $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(5)->toDateString(),
        ], $this->admin);

        $this->artisan('fianca:send-document-reminders', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, $richiesta->refresh()->reminder_count);
    }

    // ------------------------------------------------------------------
    // Avviso
    // ------------------------------------------------------------------

    public function test_una_richiesta_scaduta_diventa_un_avviso_con_la_data(): void
    {
        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(3)->toDateString(),
        ], $this->admin);

        app(AlertEngine::class)->forClient($this->client->refresh());

        $avviso = Alert::query()
            ->where('type', 'document_request_overdue')
            ->firstOrFail();

        /*
         * Il messaggio porta la data della richiesta.
         *
         * «Manca la visura» si discute; «la visura ve l'abbiamo chiesta il 3
         * marzo» no — ed è tutta la ragione per cui questo registro esiste.
         */
        $this->assertStringContainsString('chiesto il', $avviso->staff_message ?? $avviso->message ?? '');
        $this->assertNotNull($avviso->client_message);
        $this->assertStringContainsString('Ci serve ancora', (string) $avviso->client_message);
    }

    public function test_l_avviso_si_chiude_quando_il_documento_arriva(): void
    {
        $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(3)->toDateString(),
        ], $this->admin);

        $engine = app(AlertEngine::class);
        $engine->refreshAll();

        $this->assertSame(1, Alert::query()->where('type', 'document_request_overdue')->open()->count());

        app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->visura,
            file: UploadedFile::fake()->create('visura.pdf', 20, 'application/pdf'),
            data: [],
            actor: $this->admin,
        );

        $engine->refreshAll();

        // L'avviso non va chiuso a mano: sparisce perché la condizione che lo
        // generava non c'è più.
        $this->assertSame(0, Alert::query()->where('type', 'document_request_overdue')->open()->count());
    }

    // ------------------------------------------------------------------
    // Richiesta in blocco dei documenti di una pratica
    // ------------------------------------------------------------------

    public function test_si_chiedono_solo_i_documenti_che_mancano(): void
    {
        $durc = DocumentType::factory()->create(['code' => 'durc_test', 'name' => 'DURC']);

        $programma = GrantProgram::query()->create(['name' => 'Bando con requisiti']);

        foreach ([$this->visura, $durc] as $tipo) {
            GrantDocumentRequirement::query()->create([
                'grant_program_id' => $programma->id,
                'document_type_id' => $tipo->id,
                'phase' => 'application',
                'is_mandatory' => true,
                'scope' => 'base',
                'is_active' => true,
            ]);
        }

        $pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
        ]);

        // La visura c'e' gia' in archivio.
        app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->visura,
            file: UploadedFile::fake()->create('visura.pdf', 10, 'application/pdf'),
            data: [],
            actor: $this->admin,
        );

        $this->actingAs($this->admin)
            ->post(route('grant-applications.request-documents', $pratica), [])
            ->assertRedirect();

        /*
         * Si chiede solo il DURC.
         *
         * Richiedere un documento che il cliente ha gia' mandato e' il modo
         * piu' diretto per fargli smettere di leggere le nostre richieste - e
         * a quel punto non risponde nemmeno a quelle che contano.
         */
        $richieste = DocumentRequest::query()->pending()->get();

        $this->assertCount(1, $richieste);
        $this->assertSame($durc->id, $richieste->first()->document_type_id);
        $this->assertSame($pratica->id, $richieste->first()->grant_application_id);
    }

    // ------------------------------------------------------------------
    // Perimetro
    // ------------------------------------------------------------------

    public function test_la_pratica_deve_essere_del_cliente(): void
    {
        $altro = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        $programma = GrantProgram::query()->create(['name' => 'Bando']);

        $praticaAltrui = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altro->id,
            'grant_program_id' => $programma->id,
            'code' => 'PRT-ALTRUI',
            'status' => 'in_preparazione',
        ]);

        $this->actingAs($this->admin)
            ->post(route('clients.profile.requests.store', $this->client), [
                'document_type_id' => $this->visura->id,
                'grant_application_id' => $praticaAltrui->id,
            ])
            ->assertSessionHasErrors('grant_application_id');
    }

    public function test_un_visualizzatore_non_chiede_documenti(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->actingAs($viewer)
            ->post(route('clients.profile.requests.store', $this->client), [
                'document_type_id' => $this->visura->id,
            ])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Il sollecito arriva davvero
    // ------------------------------------------------------------------

    private function richiestaScaduta(): DocumentRequest
    {
        return $this->service()->request($this->client, [
            'document_type_id' => $this->visura->id,
            'due_at' => Carbon::today()->subDays(5)->toDateString(),
        ], $this->admin);
    }

    public function test_ogni_sollecito_crea_una_notifica_nuova(): void
    {
        $utente = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $richiesta = $this->richiestaScaduta();

        app(AlertEngine::class)->forClient($this->client->refresh());
        app(ClientNotifier::class)->syncFromAlerts();

        // Il primo coincide con l'avviso della stessa mattina: non si doppia.
        $this->artisan('fianca:send-document-reminders')->assertSuccessful();
        $this->assertSame(1, ClientNotification::query()->forUser($utente)->count());

        ClientNotification::query()->update(['read_at' => now(), 'digested_at' => now()]);

        $this->travel(DocumentRequestService::REMINDER_INTERVAL_DAYS + 1)->days();
        $this->artisan('fianca:send-document-reminders')->assertSuccessful();

        $this->assertSame(2, $richiesta->refresh()->reminder_count);
        $this->assertSame(2, ClientNotification::query()->forUser($utente)->count());

        $nuova = ClientNotification::query()->forUser($utente)->unread()->sole();
        $this->assertStringContainsString('Visura camerale', $nuova->body);
        $this->assertNull($nuova->digested_at);

        // Lo stesso giorno non ne parte un altro.
        $this->artisan('fianca:send-document-reminders')->assertSuccessful();
        $this->assertSame(2, ClientNotification::query()->forUser($utente)->count());
    }

    public function test_il_sollecito_si_chiude_quando_il_documento_arriva(): void
    {
        $utente = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $richiesta = $this->richiestaScaduta();
        $this->service()->recordReminder($richiesta, Carbon::now()->subDays(8));

        app(AlertEngine::class)->forClient($this->client->refresh());
        $this->artisan('fianca:send-document-reminders')->assertSuccessful();
        $this->assertGreaterThan(0, ClientNotification::query()->forUser($utente)->unread()->count());

        $richiesta->update(['status' => DocumentRequest::STATUS_RECEIVED]);
        app(AlertEngine::class)->refreshAll();
        app(ClientNotifier::class)->syncFromAlerts();

        $this->assertSame(0, ClientNotification::query()->forUser($utente)->unread()->count());
    }
}
