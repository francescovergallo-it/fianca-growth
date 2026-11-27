<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\Contracts\FileScanner;
use App\Services\Documents\Contracts\ScanVerdict;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Archivio documentale.
 *
 * Qui dentro ci sono documenti d'identità e bilanci di aziende che non sono
 * nostre. I test che contano sono quelli sull'accesso e sulla tracciabilità,
 * non quelli sul caricamento.
 */
class ClientDocumentArchiveTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    private DocumentType $visura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = $this->makeClient('Azienda di prova');

        $this->visura = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'default_validity_days' => 180,
            'is_base_document' => true,
        ]);
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    private function pdf(string $name = 'visura.pdf'): UploadedFile
    {
        // Un PDF minimo ma con l'intestazione giusta: il tipo MIME si verifica
        // sul contenuto, quindi un file di byte casuali verrebbe rifiutato.
        return UploadedFile::fake()->createWithContent(
            $name,
            "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
        );
    }

    private function upload(array $overrides = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->admin)->post(
            route('clients.documents.store', $this->client),
            array_merge([
                'document_type_id' => $this->visura->id,
                'file' => $this->pdf(),
                'document_date' => now()->subDays(5)->toDateString(),
            ], $overrides)
        );
    }

    public function test_un_documento_caricato_finisce_sul_disco_privato(): void
    {
        $this->upload()->assertSessionHasNoErrors();

        $document = ClientDocument::query()->firstOrFail();

        // Il percorso deve stare sotto `private/`: un documento d'identità
        // raggiungibile da URL pubblico è un incidente, non un disservizio.
        $this->assertStringStartsWith('private/clients/', $document->path);
        $this->assertStringNotContainsString('public', $document->path);

        Storage::disk('local')->assertExists($document->path);
    }

    /**
     * La scadenza si calcola dal tipo: è ciò che fa funzionare il riuso fra
     * pratiche senza che nessuno se lo ricordi a mano.
     */
    public function test_la_scadenza_si_calcola_dal_tipo_di_documento(): void
    {
        $data = now()->subDays(5);

        $this->upload(['document_date' => $data->toDateString()]);

        $document = ClientDocument::query()->firstOrFail();

        $this->assertSame(
            $data->copy()->addDays(180)->toDateString(),
            $document->expires_at?->toDateString()
        );
    }

    /**
     * Un tipo che scade senza data del documento non ha scadenza calcolabile:
     * il documento risulterebbe valido per sempre.
     */
    public function test_un_tipo_con_scadenza_pretende_la_data_del_documento(): void
    {
        $this->upload(['document_date' => null])
            ->assertSessionHasErrors('document_date');

        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_un_tipo_che_richiede_l_anno_pretende_l_anno(): void
    {
        $bilancio = DocumentType::query()->create([
            'code' => 'bilancio',
            'name' => 'Bilancio',
            'requires_year' => true,
            'is_base_document' => true,
        ]);

        $this->upload([
            'document_type_id' => $bilancio->id,
            'document_date' => null,
        ])->assertSessionHasErrors('reference_year');
    }

    /**
     * Nessun documento è verificato all'arrivo, nemmeno se lo carica lo
     * staff: la verifica è l'atto con cui lo studio si assume la
     * responsabilità che il documento sia quello giusto.
     */
    public function test_un_documento_nasce_da_verificare(): void
    {
        $this->upload();

        $document = ClientDocument::query()->firstOrFail();

        $this->assertSame(ClientDocument::VERIFICATION_PENDING, $document->verification_status);
        $this->assertFalse($document->isUsable());
    }

    /**
     * Le versioni non si sovrascrivono: una visura sostituita potrebbe essere
     * quella allegata a una domanda già presentata.
     */
    public function test_caricare_di_nuovo_crea_una_versione_senza_cancellare(): void
    {
        $this->upload();
        $prima = ClientDocument::query()->firstOrFail();

        $this->upload();

        $this->assertSame(2, ClientDocument::query()->count());

        $prima->refresh();
        $seconda = ClientDocument::query()->where('version', 2)->firstOrFail();

        $this->assertFalse($prima->is_current);
        $this->assertTrue($seconda->is_current);
        $this->assertSame($prima->id, $seconda->supersedes_id);

        // Il file della versione precedente resta sul disco.
        Storage::disk('local')->assertExists($prima->path);
    }

    /**
     * Dieci fatture sono dieci fatture, non dieci versioni della stessa.
     *
     * Fino al 27/11/2026 ogni documento nuovo rendeva «non corrente» il
     * precedente dello stesso tipo: l'archivio dell'Area Cliente, che mostra
     * solo i correnti, faceva vedere UNA fattura su dieci.
     */
    public function test_i_documenti_che_si_accumulano_restano_tutti_correnti(): void
    {
        $fattura = DocumentType::query()->create([
            'code' => 'fattura',
            'name' => 'Fattura',
            'expiry_source' => DocumentType::EXPIRY_NONE,
            'is_versioned' => false,
        ]);

        $this->upload(['document_type_id' => $fattura->id, 'file' => $this->pdf('fattura-1.pdf')]);
        $this->upload(['document_type_id' => $fattura->id, 'file' => $this->pdf('fattura-2.pdf')]);

        $this->assertSame(2, ClientDocument::query()->where('is_current', true)->count());
        $this->assertSame(0, ClientDocument::query()->whereNotNull('supersedes_id')->count());
    }

    public function test_il_cliente_vede_tutte_le_sue_fatture(): void
    {
        $fattura = DocumentType::query()->create([
            'code' => 'fattura',
            'name' => 'Fattura',
            'expiry_source' => DocumentType::EXPIRY_NONE,
            'is_versioned' => false,
        ]);

        $this->upload(['document_type_id' => $fattura->id, 'file' => $this->pdf('fattura-1.pdf')]);
        $this->upload(['document_type_id' => $fattura->id, 'file' => $this->pdf('fattura-2.pdf')]);

        $cliente = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);

        $this->actingAs($cliente)
            ->get(route('client-area.documents.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('documents', 2));
    }

    public function test_un_tipo_nuovo_si_sostituisce_come_prima(): void
    {
        /*
         * Il default è il comportamento di sempre: un tipo creato domani non
         * cambia comportamento finché qualcuno non lo decide.
         */
        $nuovo = DocumentType::query()->create(['code' => 'certificato_prova', 'name' => 'Certificato']);

        $this->assertTrue($nuovo->is_versioned);
    }

    public function test_il_catalogo_di_partenza_accumula_fatture_e_sostituisce_visure(): void
    {
        DocumentType::query()->delete();
        $this->seed(DocumentTypeSeeder::class);

        foreach (['fattura', 'ddt', 'contabile_bonifico', 'domanda_presentata', 'altro'] as $codice) {
            $this->assertFalse(
                DocumentType::query()->where('code', $codice)->value('is_versioned'),
                "«{$codice}» dovrebbe accumularsi"
            );
        }

        foreach (['visura_camerale', 'durc', 'statuto', 'bilancio'] as $codice) {
            $this->assertTrue(
                (bool) DocumentType::query()->where('code', $codice)->value('is_versioned'),
                "«{$codice}» dovrebbe sostituirsi"
            );
        }
    }

    /**
     * Bilanci di anni diversi non si sostituiscono a vicenda.
     */
    public function test_documenti_di_anni_diversi_convivono(): void
    {
        $bilancio = DocumentType::query()->create([
            'code' => 'bilancio',
            'name' => 'Bilancio',
            'requires_year' => true,
            'is_base_document' => true,
        ]);

        $this->upload(['document_type_id' => $bilancio->id, 'reference_year' => 2024]);
        $this->upload(['document_type_id' => $bilancio->id, 'reference_year' => 2025]);

        $correnti = ClientDocument::query()->current()->get();

        $this->assertCount(2, $correnti);
        $this->assertEqualsCanonicalizing(
            [2024, 2025],
            $correnti->pluck('reference_year')->all()
        );
    }

    /**
     * Il tipo MIME si verifica sul CONTENUTO: un eseguibile rinominato `.pdf`
     * resta un eseguibile, e qui i file li carica il cliente.
     *
     * NON si usa `UploadedFile::fake()`: il fake di Laravel dichiara il tipo
     * MIME in base all'estensione, quindi un finto PDF passerebbe per PDF e il
     * test sarebbe verde senza provare niente. Serve un file reale su disco,
     * così `getMimeType()` ne annusa il contenuto come in produzione.
     */
    public function test_un_file_di_tipo_non_ammesso_viene_rifiutato(): void
    {
        $percorso = (string) tempnam(sys_get_temp_dir(), 'fianca_test_');
        // Intestazione di un eseguibile Windows, con estensione .pdf.
        file_put_contents($percorso, "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00finto eseguibile");

        $finto = new UploadedFile($percorso, 'innocuo.pdf', null, null, true);

        // Controllo di sanità del test stesso: se il tipo annusato risultasse
        // già «application/pdf», non staremmo verificando nulla.
        $this->assertNotSame('application/pdf', $finto->getMimeType());

        $this->upload(['file' => $finto])->assertSessionHas('error');

        $this->assertSame(0, ClientDocument::query()->count());

        @unlink($percorso);
    }

    /**
     * Il limite di dimensione lo applica il SERVICE, non solo la validazione
     * del form: i caricamenti da Drive o da un connettore futuro non passano
     * da un form.
     */
    public function test_un_file_troppo_grande_viene_rifiutato_dal_service(): void
    {
        config(['finanza.documents.max_file_size_kb' => 1]);

        $percorso = (string) tempnam(sys_get_temp_dir(), 'fianca_test_');
        file_put_contents($percorso, "%PDF-1.4\n".str_repeat('x', 5000)."\n%%EOF\n");

        $grande = new UploadedFile($percorso, 'grande.pdf', null, null, true);

        $this->expectException(\RuntimeException::class);

        try {
            app(ClientDocumentService::class)->store(
                client: $this->client,
                type: $this->visura,
                file: $grande,
                data: ['document_date' => now()->subDay()->toDateString()],
                actor: $this->admin,
            );
        } finally {
            @unlink($percorso);
        }
    }

    public function test_il_documento_conserva_il_nome_originale_e_l_hash(): void
    {
        $this->upload(['file' => $this->pdf('Visura CCIAA 2026.pdf')]);

        $document = ClientDocument::query()->firstOrFail();

        $this->assertSame('Visura CCIAA 2026.pdf', $document->original_filename);
        // Il nome sul disco è normalizzato: non si riusa quello originale,
        // che contiene spazi e a volte percorsi.
        $this->assertStringNotContainsString(' ', $document->path);
        $this->assertSame(64, strlen((string) $document->file_hash));
    }

    /**
     * Ogni download resta registrato: in archivio ci sono documenti
     * d'identità, e sapere chi li ha scaricati è parte del servizio.
     */
    public function test_ogni_download_finisce_nel_registro(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->get(route('clients.documents.download', [$this->client, $document]))
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.downloaded',
            'user_id' => $this->admin->id,
            'client_id' => $this->client->id,
        ]);
    }

    public function test_il_caricamento_finisce_nel_registro(): void
    {
        $this->upload();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.uploaded',
            'client_id' => $this->client->id,
        ]);
    }

    /**
     * Il controllo più importante dell'archivio: i documenti di un'azienda
     * non escono verso chi non ha quell'azienda assegnata.
     */
    public function test_un_operatore_non_scarica_i_documenti_di_un_altro_cliente(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $altroCliente = $this->makeClient('Azienda B');
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $altroCliente->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($editor)
            ->get(route('clients.documents.download', [$this->client, $document]))
            ->assertForbidden();
    }

    public function test_un_utente_cliente_non_scarica_i_documenti_di_un_altra_azienda(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $altroCliente = $this->makeClient('Azienda B');
        $clientUser = User::factory()->clientUser($altroCliente->id)->create([
            'must_change_password' => false,
        ]);

        $this->actingAs($clientUser)
            ->get(route('clients.documents.download', [$this->client, $document]))
            ->assertForbidden();
    }

    /**
     * Queste sono rotte INTERNE: l'utente cliente non entra da qui, come per
     * ogni altra pagina interna della piattaforma. Il suo accesso
     * all'archivio arriva con l'Area Cliente, su rotte proprie.
     */
    public function test_un_utente_cliente_non_entra_dalle_rotte_interne(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $this->actingAs($clientUser)
            ->get(route('clients.documents.index', $this->client))
            ->assertForbidden();

        $this->actingAs($clientUser)
            ->get(route('clients.documents.download', [$this->client, $document]))
            ->assertForbidden();
    }

    /**
     * La policy riconosce già l'utente cliente sui PROPRI documenti: è ciò su
     * cui si appoggerà l'Area Cliente, che chiamerà lo stesso service.
     *
     * Carica e scarica, ma non verifica né elimina: la verifica è l'atto con
     * cui lo studio si assume la responsabilità che il documento sia quello
     * giusto, e non può essere un'autocertificazione.
     */
    public function test_la_policy_ammette_il_cliente_sui_propri_documenti(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $this->assertTrue($clientUser->can('view', $document));
        $this->assertTrue($clientUser->can('download', $document));

        $this->assertFalse($clientUser->can('verify', $document));
        $this->assertFalse($clientUser->can('delete', $document));
    }

    /**
     * La policy nega al cliente i documenti di un'altra azienda, anche
     * chiamata fuori dalle rotte: è su questo che si appoggerà l'Area Cliente.
     */
    public function test_la_policy_nega_al_cliente_i_documenti_altrui(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $altroCliente = $this->makeClient('Azienda B');
        $clientUser = User::factory()->clientUser($altroCliente->id)->create([
            'must_change_password' => false,
        ]);

        $this->assertFalse($clientUser->can('view', $document));
        $this->assertFalse($clientUser->can('download', $document));
    }

    /**
     * Un documento caricato dal cliente si distingue da uno caricato dallo
     * studio: serve a sapere di chi è la responsabilità se è quello sbagliato.
     */
    public function test_il_service_marca_l_origine_del_caricamento(): void
    {
        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->visura,
            file: $this->pdf(),
            data: ['document_date' => now()->subDay()->toDateString()],
            actor: $clientUser,
            source: ClientDocument::SOURCE_CLIENT,
        );

        $this->assertSame(
            ClientDocument::SOURCE_CLIENT,
            ClientDocument::query()->value('source')
        );
    }

    /**
     * Il viewer è sola lettura: scarica ma non carica. Il rifiuto deve essere
     * 403 e non un errore di validazione, che gli farebbe credere di poter
     * caricare.
     */
    public function test_il_viewer_non_carica_documenti(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->upload([], $viewer)->assertForbidden();

        $this->assertSame(0, ClientDocument::query()->count());
    }

    /**
     * Un documento rifiutato senza motivazione è un vicolo cieco: il cliente
     * ricaricherebbe lo stesso file.
     */
    public function test_il_rifiuto_pretende_una_motivazione(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('clients.documents.reject', [$this->client, $document]), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->admin)
            ->post(route('clients.documents.reject', [$this->client, $document]), [
                'reason' => 'La visura è di 8 mesi fa: serve una più recente.',
            ])
            ->assertSessionHas('success');

        $document->refresh();

        $this->assertSame(ClientDocument::VERIFICATION_REJECTED, $document->verification_status);
        $this->assertStringContainsString('8 mesi', (string) $document->verification_note);
    }

    public function test_la_verifica_resta_attribuita_a_chi_la_compie(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('clients.documents.verify', [$this->client, $document]))
            ->assertSessionHas('success');

        $document->refresh();

        $this->assertSame(ClientDocument::VERIFICATION_VERIFIED, $document->verification_status);
        $this->assertSame($this->admin->id, $document->verified_by);
        $this->assertNotNull($document->verified_at);
        $this->assertTrue($document->isUsable());
    }

    /**
     * Senza scanner configurato lo stato è «non eseguita», non «pulito»:
     * dichiarare pulito un file che nessuno ha esaminato è una bugia che
     * l'interfaccia poi ripete all'operatore.
     */
    public function test_senza_scanner_lo_stato_e_non_eseguita(): void
    {
        $this->upload();

        $this->assertSame(
            ClientDocument::SCAN_NOT_RUN,
            ClientDocument::query()->value('scan_status')
        );
    }

    /**
     * Un file segnalato come infetto non si verifica: sarebbe una conferma a
     * propagarlo sulle pratiche.
     */
    public function test_un_file_infetto_non_si_verifica(): void
    {
        $this->app->bind(FileScanner::class, fn (): FileScanner => new class implements FileScanner
        {
            public function scan(string $absolutePath): ScanVerdict
            {
                return ScanVerdict::infected('Firma di prova');
            }
        });

        $this->upload();

        $document = ClientDocument::query()->firstOrFail();
        $this->assertSame(ClientDocument::SCAN_INFECTED, $document->scan_status);

        $this->actingAs($this->admin)
            ->post(route('clients.documents.verify', [$this->client, $document]))
            ->assertSessionHas('error');

        $this->assertSame(
            ClientDocument::VERIFICATION_PENDING,
            $document->refresh()->verification_status
        );

        $this->assertFalse($document->isUsable());
    }

    /**
     * Un guasto dello scanner non è un «pulito»: trattarlo così sarebbe il
     * modo più diretto per far passare un file infetto.
     */
    public function test_un_guasto_dello_scanner_non_vale_come_pulito(): void
    {
        $this->app->bind(FileScanner::class, fn (): FileScanner => new class implements FileScanner
        {
            public function scan(string $absolutePath): ScanVerdict
            {
                return ScanVerdict::failed('Servizio non raggiungibile');
            }
        });

        $this->upload();

        $this->assertSame(
            ClientDocument::SCAN_FAILED,
            ClientDocument::query()->value('scan_status')
        );
    }

    /**
     * Eliminare un documento non cancella il file: potrebbe essere allegato a
     * una domanda presentata.
     */
    public function test_eliminare_un_documento_non_cancella_il_file(): void
    {
        $this->upload();
        $document = ClientDocument::query()->firstOrFail();
        $path = $document->path;

        $this->actingAs($this->admin)
            ->delete(route('clients.documents.destroy', [$this->client, $document]))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('client_documents', ['id' => $document->id]);
        Storage::disk('local')->assertExists($path);
    }

    /**
     * Eliminando la versione corrente torna corrente la precedente, altrimenti
     * il cliente si vedrebbe chiedere un documento che in archivio c'è.
     */
    public function test_eliminando_la_versione_corrente_torna_corrente_la_precedente(): void
    {
        $this->upload();
        $this->upload();

        $corrente = ClientDocument::query()->where('version', 2)->firstOrFail();
        $precedente = ClientDocument::query()->where('version', 1)->firstOrFail();

        app(ClientDocumentService::class)->delete($corrente, $this->admin);

        $this->assertTrue($precedente->refresh()->is_current);
    }

    /**
     * Il percorso sul disco non deve uscire verso il frontend: sapere dove
     * stanno i file è un'informazione in più per chi non dovrebbe averla.
     */
    public function test_il_percorso_sul_disco_non_arriva_al_frontend(): void
    {
        $this->upload();

        $response = $this->actingAs($this->admin)
            ->get(route('clients.documents.index', $this->client));

        $response->assertOk();

        $document = ClientDocument::query()->firstOrFail();

        $response->assertDontSee($document->path, escape: false);
        $response->assertDontSee('private/clients', escape: false);
    }

    public function test_i_documenti_in_scadenza_vengono_segnalati(): void
    {
        $this->upload(['document_date' => now()->subDays(175)->toDateString()]);

        $scadenti = app(ClientDocumentService::class)->expiringDocuments($this->client, 30);

        $this->assertCount(1, $scadenti);
    }

    public function test_un_documento_senza_scadenza_non_risulta_scaduto(): void
    {
        $statuto = DocumentType::query()->create([
            'code' => 'statuto',
            'name' => 'Statuto',
            'default_validity_days' => null,
            'is_base_document' => true,
        ]);

        $this->upload(['document_type_id' => $statuto->id, 'document_date' => null]);

        $document = ClientDocument::query()->firstOrFail();

        $this->assertNull($document->expires_at);
        $this->assertFalse($document->isExpired());
        $this->assertNull($document->daysToExpiry());
    }
}
