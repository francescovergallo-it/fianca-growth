<?php

namespace Tests\Feature\Integrations;

use App\Enums\AuditAction;
use App\Jobs\ImportFromNotionJob;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\ClientUserAssignment;
use App\Models\NotionImportLog;
use App\Models\NotionSyncLink;
use App\Models\User;
use App\Services\Integrations\Notion\NotionImportService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Import da Notion: note di riunione e anagrafiche.
 *
 * **Nessuna chiamata reale**: si intercetta il livello HTTP.
 *
 * Le tre proprietà difese qui:
 *
 * 1. **non si indovina a chi appartiene una nota.** Appenderla al cliente
 *    sbagliato è peggio che non importarla: il verbale di una riunione
 *    finirebbe nella scheda di un'altra azienda e chi lo legge lo prende per
 *    buono;
 * 2. **l'anagrafica non si sovrascrive mai.** FIANCA Growth è la fonte di
 *    verità. L'import crea ciò che manca e *segnala* le differenze: un import
 *    che sostituisce una partita IVA corretta con una sbagliata scritta di
 *    fretta in Notion fa un danno che nessuno nota per mesi;
 * 3. **niente si scarta in silenzio.** Una riga non importata lo dice, con il
 *    motivo e cosa fare. Scartarla senza dirlo significa che chi l'ha scritta
 *    crede che sia arrivata.
 */
class NotionImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    /** @var array<int, array<string, mixed>> */
    private array $fakeNotes = [];

    /** @var array<int, array<string, mixed>> */
    private array $fakeCrm = [];

    private string $fakeBody = 'Contenuto della riunione.';

    private bool $notionFaked = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'notion.enabled' => true,
            'notion.token' => 'ntn_di_prova',
            'notion.databases.meeting_notes' => 'db-note',
            'notion.databases.crm' => 'db-crm',
            'notion.requests_per_second' => 1000,
            'notion.max_retries' => 1,
        ]);

        Cache::flush();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi S.r.l.',
            'company_size' => 'micro',
            'province' => 'TA',
            'ateco_code' => '25.62.00',
            'vat_number' => '01234567890',
        ]);
    }

    private function import(): NotionImportService
    {
        return app(NotionImportService::class);
    }

    // ------------------------------------------------------------------
    // Costruzione delle risposte finte
    // ------------------------------------------------------------------

    /**
     * Una riga di database Notion.
     *
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    private function row(string $id, array $properties): array
    {
        return [
            'id' => $id,
            'url' => 'https://notion.so/'.$id,
            'properties' => $properties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function title(string $value): array
    {
        return ['type' => 'title', 'title' => [['plain_text' => $value]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $value): array
    {
        return ['type' => 'rich_text', 'rich_text' => [['plain_text' => $value]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function select(string $value): array
    {
        return ['type' => 'select', 'select' => ['name' => $value]];
    }

    /**
     * @return array<string, mixed>
     */
    private function date(string $value): array
    {
        return ['type' => 'date', 'date' => ['start' => $value]];
    }

    /**
     * @return array<string, mixed>
     */
    private function relation(string ...$pageIds): array
    {
        return [
            'type' => 'relation',
            'relation' => array_map(fn (string $id): array => ['id' => $id], $pageIds),
        ];
    }

    /**
     * Una riga di CRM con il minimo per creare una scheda.
     *
     * La dimensione c'e' sempre perche' senza non si crea niente: decide
     * l'intensita' di aiuto e non viene scelta per difetto.
     *
     * @return array<string, mixed>
     */
    private function crmRow(string $id, string $name, string $size = 'piccola'): array
    {
        return $this->row($id, [
            'Azienda' => $this->title($name),
            'Dimensione' => $this->select($size),
        ]);
    }

    /**
     * Intercetta Notion.
     *
     * Gli stub si registrano **una volta sola** e leggono queste proprietà:
     * `Http::fake()` chiamato due volte aggiunge gli stub in coda e vince il
     * primo che corrisponde, quindi rifarlo per cambiare una risposta non
     * cambia niente — e il test passerebbe o fallirebbe per il motivo
     * sbagliato.
     *
     * @param  array<int, array<string, mixed>>  $notes
     * @param  array<int, array<string, mixed>>  $crm
     */
    private function fakeNotion(array $notes = [], array $crm = [], ?string $body = null): void
    {
        $this->fakeNotes = $notes;
        $this->fakeCrm = $crm;

        if ($body !== null) {
            $this->fakeBody = $body;
        }

        if ($this->notionFaked) {
            return;
        }

        $this->notionFaked = true;

        Http::fake([
            'api.notion.com/v1/databases/db-note/query' => fn () => Http::response([
                'results' => $this->fakeNotes,
                'has_more' => false,
                'next_cursor' => null,
            ]),
            'api.notion.com/v1/databases/db-crm/query' => fn () => Http::response([
                'results' => $this->fakeCrm,
                'has_more' => false,
                'next_cursor' => null,
            ]),
            'api.notion.com/v1/blocks/*' => fn () => Http::response([
                'results' => [[
                    'type' => 'paragraph',
                    'paragraph' => ['rich_text' => [['plain_text' => $this->fakeBody]]],
                ]],
            ]),
            'api.notion.com/*' => Http::response(['results' => [], 'has_more' => false]),
        ]);
    }

    // ------------------------------------------------------------------
    // Note di riunione: a chi appartengono
    // ------------------------------------------------------------------

    /**
     * Una nota diventa una nota interna sul cliente giusto.
     */
    public function test_una_nota_diventa_una_nota_interna(): void
    {
        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione del 10'),
                'Cliente' => $this->text('Rossi S.r.l.'),
                'Data' => $this->date('2026-11-10'),
                'Autore' => $this->text('Francesco'),
            ]),
        ]);

        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(1, $esiti['created']);

        $nota = ClientNote::query()->firstOrFail();

        $this->assertSame($this->client->id, $nota->client_id);
        $this->assertSame('Riunione del 10', $nota->title);
        $this->assertSame('Contenuto della riunione.', $nota->body);
        $this->assertSame('2026-11-10', $nota->occurred_on?->toDateString());
        $this->assertSame('Francesco', $nota->author_name);
        $this->assertSame(ClientNote::SOURCE_NOTION, $nota->source);
        // Il link alla pagina d'origine: la nota si modifica dove è nata.
        $this->assertSame('https://notion.so/pag-1', $nota->external_url);
    }

    /**
     * La ragione sociale si riconosce anche scritta in un altro modo.
     *
     * «Rossi S.r.l.» e «ROSSI SRL» sono la stessa azienda scritta da due
     * persone diverse. Confrontare le stringhe grezze non ne troverebbe
     * nessuna, e tutte le note resterebbero fuori.
     */
    public function test_la_ragione_sociale_si_riconosce_scritta_in_un_altro_modo(): void
    {
        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->select('ROSSI SRL'),
            ]),
        ]);

        $this->assertSame(1, $this->import()->importMeetingNotes()['created']);

        $this->assertSame(
            $this->client->id,
            ClientNote::query()->firstOrFail()->client_id
        );
    }

    /**
     * Una relazione verso la nostra pagina identifica il cliente esatto.
     *
     * È l'unico modo senza ambiguità: se il cliente è già uscito verso Notion,
     * `notion_sync_links` riconduce quella pagina al record.
     */
    public function test_una_relazione_verso_la_nostra_pagina_identifica_il_cliente(): void
    {
        NotionSyncLink::query()->create([
            'tenant_id' => 'default',
            'syncable_type' => $this->client->getMorphClass(),
            'syncable_id' => $this->client->id,
            'target' => NotionSyncLink::TARGET_CLIENTS,
            'notion_page_id' => 'pagina-del-cliente',
        ]);

        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                // Nessun testo: solo la relazione.
                'Cliente' => $this->relation('pagina-del-cliente'),
            ]),
        ]);

        $this->assertSame(1, $this->import()->importMeetingNotes()['created']);

        $this->assertSame(
            $this->client->id,
            ClientNote::query()->firstOrFail()->client_id
        );
    }

    /**
     * Senza azienda la nota NON si importa, e lo dice.
     */
    public function test_senza_azienda_la_nota_non_si_importa(): void
    {
        $this->fakeNotion(notes: [
            $this->row('pag-1', ['Titolo' => $this->title('Riunione senza cliente')]),
        ]);

        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(1, $esiti['skipped']);
        $this->assertSame(0, ClientNote::query()->count());

        $log = NotionImportLog::query()->firstOrFail();

        $this->assertSame(NotionImportLog::OUTCOME_SKIPPED, $log->outcome);
        $this->assertSame('Riunione senza cliente', $log->subject);
        // Il motivo dice cosa fare.
        $this->assertStringContainsString('compila la proprietà', (string) $log->detail);
    }

    /**
     * Un'azienda che non esiste in FIANCA non diventa una nota orfana.
     */
    public function test_un_azienda_sconosciuta_non_si_importa(): void
    {
        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Bianchi Spa'),
            ]),
        ]);

        $this->assertSame(1, $this->import()->importMeetingNotes()['skipped']);
        $this->assertSame(0, ClientNote::query()->count());

        $this->assertStringContainsString(
            'Bianchi Spa',
            (string) NotionImportLog::query()->firstOrFail()->detail
        );
    }

    /**
     * Con due aziende che si chiamano allo stesso modo non si scegli.
     *
     * Indovinare qui metterebbe un verbale nella scheda sbagliata, che è il
     * danno peggiore di tutto l'import: nessuno se ne accorge.
     */
    public function test_con_due_aziende_omonime_non_si_importa(): void
    {
        Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi SRL',
            'company_size' => 'piccola',
        ]);

        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi Srl'),
            ]),
        ]);

        $this->assertSame(1, $this->import()->importMeetingNotes()['skipped']);
        $this->assertSame(0, ClientNote::query()->count());
    }

    // ------------------------------------------------------------------
    // Note di riunione: idempotenza
    // ------------------------------------------------------------------

    /**
     * Due import non creano due note.
     *
     * Senza, dopo una settimana di import notturni ogni verbale comparirebbe
     * sette volte sulla scheda.
     */
    public function test_due_import_non_creano_due_note(): void
    {
        $righe = [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ]),
        ];

        $this->fakeNotion(notes: $righe);

        $this->assertSame(1, $this->import()->importMeetingNotes()['created']);

        $this->fakeNotion(notes: $righe);

        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(0, $esiti['created']);
        $this->assertSame(1, $esiti['unchanged']);
        $this->assertSame(1, ClientNote::query()->count());
    }

    /**
     * Se il contenuto cambia, la nota si AGGIORNA.
     */
    public function test_se_il_contenuto_cambia_la_nota_si_aggiorna(): void
    {
        $righe = [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ]),
        ];

        $this->fakeNotion(notes: $righe, body: 'Prima stesura.');
        $this->import()->importMeetingNotes();

        $this->fakeNotion(notes: $righe, body: 'Verbale rivisto.');
        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(1, $esiti['updated']);
        $this->assertSame(1, ClientNote::query()->count());
        $this->assertSame('Verbale rivisto.', ClientNote::query()->firstOrFail()->body);
    }

    /**
     * Il vincolo unico impedisce due note sulla stessa pagina anche a
     * database.
     */
    public function test_il_vincolo_a_database_impedisce_due_note_sulla_stessa_pagina(): void
    {
        $this->fakeNotion(notes: [
            $this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ]),
        ]);

        $this->import()->importMeetingNotes();

        $this->expectException(UniqueConstraintViolationException::class);

        ClientNote::query()->create([
            'client_id' => $this->client->id,
            'title' => 'Duplicata',
            'source' => ClientNote::SOURCE_NOTION,
            'external_id' => 'pag-1',
        ]);
    }

    /**
     * Le note scritte in FIANCA convivono: il vincolo vale solo per le
     * importate.
     */
    public function test_le_note_scritte_in_fianca_non_sono_vincolate(): void
    {
        foreach (['Primo appunto', 'Secondo appunto'] as $titolo) {
            ClientNote::query()->create([
                'client_id' => $this->client->id,
                'title' => $titolo,
                'source' => ClientNote::SOURCE_MANUAL,
            ]);
        }

        $this->assertSame(2, ClientNote::query()->count());
    }

    // ------------------------------------------------------------------
    // Anagrafiche: creare
    // ------------------------------------------------------------------

    public function test_un_azienda_nuova_si_crea(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Verdi Snc'),
                'Partita IVA' => $this->text('09876543210'),
                'Provincia' => $this->select('BA'),
                'ATECO' => $this->text('10.71.20'),
                'Dimensione' => $this->select('piccola'),
                'Referente' => $this->text('Anna Verdi'),
            ]),
        ]);

        $esiti = $this->import()->importCrm();

        $this->assertSame(1, $esiti['created']);

        $creato = Client::query()->where('company_name', 'Verdi Snc')->firstOrFail();

        $this->assertSame('09876543210', $creato->vat_number);
        $this->assertSame('BA', $creato->province);
        $this->assertSame('10.71.20', $creato->ateco_code);
        $this->assertSame('Anna Verdi', $creato->contact_name);
    }

    /**
     * Un'azienda importata NON è autorizzata a tornare su Notion.
     *
     * Averla importata da Notion non è il consenso a mandarle i dati verso
     * Notion: sono due decisioni diverse, e la seconda si prende dalla scheda.
     */
    public function test_un_azienda_importata_non_esce_verso_notion(): void
    {
        $this->fakeNotion(crm: [
            $this->crmRow('crm-1', 'Verdi Snc'),
        ]);

        $this->import()->importCrm();

        $creato = Client::query()->where('company_name', 'Verdi Snc')->firstOrFail();

        $this->assertFalse($creato->notion_sync_enabled);
        // Nessun consenso AI, nessun collaboratore assegnato: l'import non sa
        // chi segue l'azienda, e assegnare a caso darebbe accesso a chi non
        // deve averlo.
        $this->assertFalse((bool) $creato->ai_processing_consent);
        $this->assertSame(
            0,
            ClientUserAssignment::query()->where('client_id', $creato->id)->count()
        );
        $this->assertNull($creato->created_by);
    }

    /**
     * La creazione resta in registro: una scheda che compare dal nulla non si
     * deve poter spiegare solo con «l'avrà creata qualcuno».
     */
    public function test_la_creazione_finisce_nel_registro_degli_accessi(): void
    {
        $this->fakeNotion(crm: [
            $this->crmRow('crm-1', 'Verdi Snc'),
        ]);

        $this->import()->importCrm();

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::ClientImportedFromNotion->value)
                ->exists()
        );
    }

    /**
     * Senza dimensione la scheda NON si crea.
     *
     * `company_size` non è un'etichetta: decide l'intensità di aiuto e
     * l'ammissibilità al bando. Scriverne una per difetto significherebbe che
     * una media impresa importata da Notion si presenta con l'intensità
     * sbagliata, e nessuno lo nota finché non arriva il diniego.
     */
    public function test_senza_dimensione_la_scheda_non_si_crea(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', ['Azienda' => $this->title('Verdi Snc')]),
        ]);

        $esiti = $this->import()->importCrm();

        $this->assertSame(1, $esiti['skipped']);
        $this->assertSame(0, $esiti['created']);
        $this->assertSame(1, Client::query()->count());

        $this->assertStringContainsString(
            'intensità di aiuto',
            (string) NotionImportLog::query()->firstOrFail()->detail
        );
    }

    /**
     * Una dimensione non riconosciuta si segnala con il valore trovato.
     *
     * «Dimensione non riconosciuta («PMI»)» si risolve in dieci secondi;
     * «riga scartata» no.
     */
    public function test_una_dimensione_non_riconosciuta_si_segnala(): void
    {
        $this->fakeNotion(crm: [$this->crmRow('crm-1', 'Verdi Snc', 'PMI')]);

        $this->assertSame(1, $this->import()->importCrm()['skipped']);

        $this->assertStringContainsString(
            '«PMI»',
            (string) NotionImportLog::query()->firstOrFail()->detail
        );
    }

    /**
     * Le etichette per esteso si accettano.
     *
     * Su Notion quella colonna la compila una persona, e pretendere il valore
     * tecnico farebbe scartare righe corrette.
     */
    public function test_le_etichette_per_esteso_della_dimensione_si_accettano(): void
    {
        $this->fakeNotion(crm: [$this->crmRow('crm-1', 'Verdi Snc', 'Piccola impresa')]);

        $this->assertSame(1, $this->import()->importCrm()['created']);

        $this->assertSame(
            'piccola',
            Client::query()->where('company_name', 'Verdi Snc')->firstOrFail()->company_size
        );
    }

    public function test_una_riga_senza_ragione_sociale_non_si_importa(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', ['Partita IVA' => $this->text('09876543210')]),
        ]);

        $this->assertSame(1, $this->import()->importCrm()['skipped']);
        $this->assertSame(1, Client::query()->count());
    }

    // ------------------------------------------------------------------
    // Anagrafiche: non sovrascrivere
    // ------------------------------------------------------------------

    /**
     * Un'azienda che esiste NON si modifica: le differenze si segnalano.
     *
     * È la regola decisa. Un import che sostituisce una partita IVA corretta
     * con una sbagliata scritta di fretta in Notion fa un danno che nessuno
     * nota per mesi.
     */
    public function test_un_azienda_esistente_non_si_modifica(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Rossi S.r.l.'),
                'Partita IVA' => $this->text('99999999999'),
                'Provincia' => $this->select('MI'),
                'Referente' => $this->text('Un altro referente'),
            ]),
        ]);

        $esiti = $this->import()->importCrm();

        $this->assertSame(1, $esiti['differences']);
        $this->assertSame(0, $esiti['created']);

        // Niente è stato toccato.
        $this->client->refresh();
        $this->assertSame('01234567890', $this->client->vat_number);
        $this->assertSame('TA', $this->client->province);

        $log = NotionImportLog::query()->firstOrFail();

        $this->assertSame(NotionImportLog::OUTCOME_DIFFERENCES, $log->outcome);
        $this->assertSame($this->client->id, $log->client_id);

        // Le differenze si leggono, con il nome del campo in italiano.
        $this->assertStringContainsString('NON applicate', (string) $log->detail);
        $this->assertStringContainsString('Partita IVA', (string) $log->detail);
        $this->assertStringContainsString('99999999999', (string) $log->detail);
        $this->assertStringContainsString('Provincia', (string) $log->detail);
    }

    /**
     * La partita IVA riconosce l'azienda anche con un altro nome.
     *
     * La ragione sociale si scrive in dieci modi, la partita IVA in uno. Senza
     * questo, «Rossi Srl Unipersonale» creerebbe una seconda scheda della
     * stessa azienda.
     */
    public function test_la_partita_iva_riconosce_l_azienda_con_un_altro_nome(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Rossi Srl Unipersonale'),
                // La stessa, scritta con spazi e punti.
                'Partita IVA' => $this->text('IT 01234567890'),
            ]),
        ]);

        $esiti = $this->import()->importCrm();

        $this->assertSame(0, $esiti['created']);
        $this->assertSame(1, Client::query()->count());
    }

    /**
     * Una colonna vuota su Notion non è una differenza.
     *
     * Non è un dato in conflitto, è un dato che là non c'è: segnalarlo
     * riempirebbe la pagina di avvisi su campi mai compilati, e fra quelli le
     * differenze vere non si vedrebbero più.
     */
    public function test_una_colonna_vuota_su_notion_non_e_una_differenza(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Rossi S.r.l.'),
                'Partita IVA' => $this->text(''),
                'Provincia' => $this->text(''),
            ]),
        ]);

        $esiti = $this->import()->importCrm();

        $this->assertSame(1, $esiti['unchanged']);
        $this->assertSame(0, $esiti['differences']);
    }

    /**
     * L'import dell'anagrafica non tocca stati, importi o date.
     *
     * Non c'è nemmeno la mappatura per leggerli: una colonna «Stato» su Notion
     * non può diventare lo stato di una pratica.
     */
    public function test_l_import_non_legge_stati_importi_o_date(): void
    {
        $mappa = (array) config('notion.properties.crm');

        foreach (['status', 'stato', 'amount', 'importo', 'due_date', 'scadenza'] as $vietato) {
            $this->assertArrayNotHasKey($vietato, $mappa);
        }
    }

    // ------------------------------------------------------------------
    // Limiti e robustezza
    // ------------------------------------------------------------------

    /**
     * Il tetto alle righe si DICHIARA.
     *
     * Un troncamento silenzioso si legge come «importato tutto», e le righe
     * perse nessuno le cerca.
     */
    public function test_il_tetto_alle_righe_si_dichiara(): void
    {
        config(['notion.import.max_pages' => 2]);

        $this->fakeNotion(crm: [
            $this->crmRow('crm-1', 'Alfa Srl'),
            $this->crmRow('crm-2', 'Beta Srl'),
            $this->crmRow('crm-3', 'Gamma Srl'),
        ]);

        $this->import()->importCrm();

        $this->assertSame(2, Client::query()->where('company_name', 'like', '%Srl')->count());

        $avviso = NotionImportLog::query()
            ->where('outcome', NotionImportLog::OUTCOME_SKIPPED)
            ->firstOrFail();

        $this->assertStringContainsString('più di 2 righe', (string) $avviso->detail);
    }

    /**
     * Un errore di Notion non fa cadere l'import: si registra.
     */
    public function test_un_errore_di_notion_si_registra(): void
    {
        Http::fake([
            'api.notion.com/*' => Http::response(['code' => 'object_not_found'], 404),
        ]);

        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(0, $esiti['created']);

        $this->assertStringContainsString(
            'condiviso con l\'integrazione',
            (string) NotionImportLog::query()->firstOrFail()->detail
        );
    }

    /**
     * Una pagina illeggibile non blocca le altre.
     */
    public function test_una_pagina_illeggibile_non_blocca_le_altre(): void
    {
        Http::fake([
            'api.notion.com/v1/databases/db-note/query' => Http::response([
                'results' => [
                    $this->row('pag-rotta', [
                        'Titolo' => $this->title('Rotta'),
                        'Cliente' => $this->text('Rossi S.r.l.'),
                    ]),
                    $this->row('pag-buona', [
                        'Titolo' => $this->title('Buona'),
                        'Cliente' => $this->text('Rossi S.r.l.'),
                    ]),
                ],
                'has_more' => false,
            ]),
            'api.notion.com/v1/blocks/pag-rotta/*' => Http::response(['code' => 'validation_error'], 400),
            'api.notion.com/v1/blocks/*' => Http::response([
                'results' => [[
                    'type' => 'paragraph',
                    'paragraph' => ['rich_text' => [['plain_text' => 'Testo.']]],
                ]],
            ]),
        ]);

        $esiti = $this->import()->importMeetingNotes();

        $this->assertSame(1, $esiti['created']);
        $this->assertSame(1, $esiti['skipped']);
        $this->assertSame('Buona', ClientNote::query()->firstOrFail()->title);
    }

    /**
     * L'import non SCRIVE su Notion.
     *
     * La direzione in entrata legge. Se un giorno scrivesse, il flusso
     * diventerebbe bidirezionale senza che nessuno l'abbia deciso, e «FIANCA
     * resta la fonte di verità» smetterebbe di essere vero.
     */
    public function test_l_import_non_scrive_su_notion(): void
    {
        $this->fakeNotion(
            notes: [$this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ])],
            crm: [$this->crmRow('crm-1', 'Verdi Snc')]
        );

        $this->import()->importMeetingNotes();
        $this->import()->importCrm();

        Http::assertNotSent(fn ($request): bool => in_array($request->method(), ['PATCH', 'PUT', 'DELETE'], true));
        Http::assertNotSent(
            fn ($request): bool => $request->method() === 'POST'
                && str_contains($request->url(), '/pages')
        );
    }

    public function test_con_l_integrazione_spenta_non_si_legge_niente(): void
    {
        config(['notion.enabled' => false]);
        $this->fakeNotion(notes: [$this->row('pag-1', ['Titolo' => $this->title('X')])]);

        $this->import()->importMeetingNotes();
        $this->import()->importCrm();

        Http::assertNothingSent();
    }

    public function test_un_database_non_configurato_salta_quella_direzione(): void
    {
        config(['notion.databases.meeting_notes' => null]);
        $this->fakeNotion();

        $this->import()->importMeetingNotes();

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Registro
    // ------------------------------------------------------------------

    /**
     * La pulizia conserva ciò che chiede una decisione.
     *
     * Le righe «già allineato» si possono buttare: quelle sono rumore. Le
     * differenze non applicate no — il registro è l'unico posto in cui quella
     * segnalazione esiste.
     */
    public function test_la_pulizia_conserva_cio_che_chiede_una_decisione(): void
    {
        config(['notion.import.log_retention_days' => 30]);

        $vecchie = [
            NotionImportLog::OUTCOME_UNCHANGED,
            NotionImportLog::OUTCOME_CREATED,
            NotionImportLog::OUTCOME_DIFFERENCES,
            NotionImportLog::OUTCOME_SKIPPED,
        ];

        foreach ($vecchie as $esito) {
            NotionImportLog::query()->create([
                'target' => NotionImportLog::TARGET_CRM,
                'outcome' => $esito,
                'subject' => $esito,
                'imported_at' => now()->subDays(90),
            ]);
        }

        $this->assertSame(2, $this->import()->pruneLogs());

        $restanti = NotionImportLog::query()->pluck('outcome')->sort()->values()->all();

        $this->assertSame(
            [NotionImportLog::OUTCOME_DIFFERENCES, NotionImportLog::OUTCOME_SKIPPED],
            $restanti
        );
    }

    // ------------------------------------------------------------------
    // Comando
    // ------------------------------------------------------------------

    public function test_il_comando_importa_entrambe_le_direzioni(): void
    {
        $this->fakeNotion(
            notes: [$this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ])],
            crm: [$this->crmRow('crm-1', 'Verdi Snc')]
        );

        $this->artisan('fianca:import-notion')->assertExitCode(0);

        $this->assertSame(1, ClientNote::query()->count());
        $this->assertSame(2, Client::query()->count());
    }

    public function test_il_comando_accetta_una_sola_direzione(): void
    {
        $this->fakeNotion(
            notes: [$this->row('pag-1', [
                'Titolo' => $this->title('Riunione'),
                'Cliente' => $this->text('Rossi S.r.l.'),
            ])],
            crm: [$this->crmRow('crm-1', 'Verdi Snc')]
        );

        $this->artisan('fianca:import-notion', ['--target' => 'meeting_notes'])
            ->assertExitCode(0);

        $this->assertSame(1, ClientNote::query()->count());
        // Il CRM non è stato toccato.
        $this->assertSame(1, Client::query()->count());
    }

    public function test_una_direzione_inesistente_fallisce(): void
    {
        $this->fakeNotion();

        $this->artisan('fianca:import-notion', ['--target' => 'fatture'])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    /**
     * Il comando DICE quante righe chiedono una decisione.
     */
    public function test_il_comando_segnala_le_righe_da_decidere(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Rossi S.r.l.'),
                'Provincia' => $this->select('MI'),
            ]),
        ]);

        $this->artisan('fianca:import-notion')
            ->expectsOutputToContain('chiedono una decisione')
            ->assertExitCode(0);
    }

    public function test_con_l_integrazione_spenta_il_comando_non_fa_niente(): void
    {
        config(['notion.enabled' => false]);
        $this->fakeNotion();

        $this->artisan('fianca:import-notion')
            ->expectsOutputToContain('non attiva')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Pagina e permessi
    // ------------------------------------------------------------------

    public function test_la_pagina_mostra_le_righe_da_decidere(): void
    {
        $this->fakeNotion(crm: [
            $this->row('crm-1', [
                'Azienda' => $this->title('Rossi S.r.l.'),
                'Provincia' => $this->select('MI'),
            ]),
        ]);

        $this->import()->importCrm();

        $props = $this->actingAs($this->admin)
            ->get(route('settings.integrations.index'))
            ->viewData('page')['props'];

        $this->assertSame(1, $props['inbound']['counts']['attention']);
        $this->assertSame('Anagrafiche', $props['inbound']['attention'][0]['target']);
        $this->assertTrue($props['inbound']['attention'][0]['is_difference']);
        $this->assertSame('Rossi S.r.l.', $props['inbound']['attention'][0]['client_name']);
    }

    public function test_il_pulsante_importa_accoda_il_lavoro(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->post(route('settings.integrations.import'))
            ->assertRedirect();

        Queue::assertPushed(ImportFromNotionJob::class);
    }

    public function test_senza_database_in_entrata_il_pulsante_lo_dice(): void
    {
        config([
            'notion.databases.meeting_notes' => null,
            'notion.databases.crm' => null,
        ]);

        Queue::fake();

        $this->actingAs($this->admin)
            ->post(route('settings.integrations.import'))
            ->assertSessionHas('error');

        Queue::assertNotPushed(ImportFromNotionJob::class);
    }

    public function test_solo_l_admin_avvia_l_import(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->post(route('settings.integrations.import'))
            ->assertForbidden();
    }

    /**
     * Le note interne compaiono sulla scheda dell'azienda.
     */
    public function test_le_note_compaiono_sulla_scheda_dell_azienda(): void
    {
        ClientNote::query()->create([
            'client_id' => $this->client->id,
            'title' => 'Riunione del 10',
            'body' => 'Contenuto.',
            'source' => ClientNote::SOURCE_NOTION,
            'external_id' => 'pag-1',
            'external_url' => 'https://notion.so/pag-1',
            'occurred_on' => '2026-11-10',
        ]);

        $props = $this->actingAs($this->admin)
            ->get(route('clients.show', $this->client->id))
            ->viewData('page')['props'];

        $this->assertSame('Riunione del 10', $props['internal_notes'][0]['title']);
        $this->assertSame(
            'https://notion.so/pag-1',
            $props['internal_notes'][0]['external_url']
        );
        $this->assertTrue($props['notion']['can_toggle']);
    }

    /**
     * Un editor non assegnato non vede la scheda, quindi nemmeno le note.
     *
     * È la stessa barriera di tutto il resto: le note di riunione non
     * introducono una porta laterale.
     */
    public function test_un_editor_non_assegnato_non_vede_le_note(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientNote::query()->create([
            'client_id' => $this->client->id,
            'title' => 'Riunione riservata',
            'source' => ClientNote::SOURCE_NOTION,
            'external_id' => 'pag-1',
        ]);

        $this->actingAs($editor)
            ->get(route('clients.show', $this->client->id))
            ->assertForbidden();
    }
}
