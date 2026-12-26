<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use App\Enums\UserRole;
use App\Enums\ValidationState;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\Intake\DocumentRecognizer;
use App\Services\Documents\PracticeDocuments;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\PracticeSheet;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Settings\SettingsManager;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Le pratiche già avviate fuori da Growth: registrate insieme, compilate dai
 * documenti, con le fatture dell'archivio che diventano spese.
 */
class ExistingPracticesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantProgram $program;

    /** @var array<string, mixed> */
    private array $answer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        config([
            'services.gemini.api_key' => 'chiave-di-prova',
            'services.gemini.model' => 'gemini-2.5-flash',
            'fianca.ai.provider' => 'gemini_api',
            'fianca.ai.rate_limit_per_minute' => 60,
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => (string) json_encode($this->answer)]]]]],
            'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
        ])]);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        RateLimiter::clear('ai:'.$this->admin->id);
        $this->client = $this->company('Alfa S.r.l.', '01234567890');
        $this->client->grantAiConsent($this->admin, 'Consenso per i test.');
        $this->program = $this->grant('Bando Uno');
    }

    private function company(string $name, ?string $vat = null): Client
    {
        return Client::query()->create(['tenant_id' => 'default', 'company_name' => $name, 'vat_number' => $vat, 'company_size' => 'micro']);
    }

    private function grant(string $name): GrantProgram
    {
        $program = GrantProgram::factory()->create(['name' => $name, 'is_active' => true, 'has_interim_reports' => true]);
        $program->documentRequirements()->create([
            'document_type_id' => $this->type('dichiarazione_requisiti'),
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'is_active' => true,
        ]);

        return $program;
    }

    private function type(string $code): int
    {
        return (int) DocumentType::query()->where('code', $code)->value('id');
    }

    private function practice(GrantApplicationStatus $status = GrantApplicationStatus::InRealizzazione, ?GrantProgram $program = null, array $data = []): GrantApplication
    {
        return app(GrantApplicationService::class)->registerExisting(
            ['client_id' => $this->client->id, 'grant_program_id' => ($program ?? $this->program)->id, 'code' => 'PR-1', ...$data],
            $status,
            $this->admin
        );
    }

    private function row(array $data = []): array
    {
        return ['client_id' => $this->client->id, 'grant_program_id' => $this->program->id, 'status' => 'in_istruttoria', ...$data];
    }

    private function register(array $rows, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin)->post(route('grant-applications.imports.store'), ['rows' => $rows]);
    }

    private function document(string $code, string $name, string $content, ?GrantApplication $practice = null): ClientDocument
    {
        Storage::disk('local')->put("prova/{$name}", $content);
        $batch = $practice === null ? null : ImportBatch::query()->create([
            'tenant_id' => 'default', 'grant_application_id' => $practice->id, 'source' => ImportBatch::SOURCE_FOLDER,
            'source_label' => $name, 'status' => ImportBatch::STATUS_CONFIRMED, 'created_by' => $this->admin->id,
        ]);

        return ClientDocument::query()->create([
            'tenant_id' => 'default', 'client_id' => $this->client->id, 'document_type_id' => $this->type($code),
            'title' => pathinfo($name, PATHINFO_FILENAME), 'version' => 1, 'is_current' => true,
            'disk' => 'local', 'path' => "prova/{$name}", 'original_filename' => $name,
            'mime_type' => str_ends_with($name, '.pdf') ? 'application/pdf' : 'application/xml',
            'file_hash' => hash('sha256', $content), 'import_batch_id' => $batch?->id,
            'source' => ClientDocument::SOURCE_STAFF, 'verification_status' => ClientDocument::VERIFICATION_PENDING,
        ]);
    }

    private function invoice(string $number): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<p:FatturaElettronica versione="FPR12" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2">
<FatturaElettronicaHeader><CedentePrestatore><DatiAnagrafici><IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>03288020732</IdCodice></IdFiscaleIVA>
<Anagrafica><Denominazione>Fornitore di prova</Denominazione></Anagrafica></DatiAnagrafici></CedentePrestatore></FatturaElettronicaHeader>
<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Data>2026-03-10</Data><Numero>{$number}</Numero>
<ImportoTotaleDocumento>1220.00</ImportoTotaleDocumento></DatiGeneraliDocumento></DatiGenerali>
<DatiBeniServizi><DettaglioLinee><NumeroLinea>1</NumeroLinea><Descrizione>Macchinario</Descrizione><PrezzoUnitario>1000.00</PrezzoUnitario>
<PrezzoTotale>1000.00</PrezzoTotale><AliquotaIVA>22.00</AliquotaIVA></DettaglioLinee>
<DatiRiepilogo><AliquotaIVA>22.00</AliquotaIVA><ImponibileImporto>1000.00</ImponibileImporto><Imposta>220.00</Imposta></DatiRiepilogo></DatiBeniServizi>
</FatturaElettronicaBody></p:FatturaElettronica>
XML;
    }

    // ---------------------------------------------------------------- elenco

    public function test_piu_pratiche_nascono_insieme_nello_stato_in_cui_sono(): void
    {
        $second = $this->grant('Bando Due');

        $this->register([
            $this->row(['submitted_at' => '2025-05-10', 'requested_aid_amount' => '180.000,50']),
            $this->row(['grant_program_id' => $second->id, 'status' => 'sal_in_corso', 'submitted_at' => '2024-01-10', 'granted_at' => '2024-06-01']),
        ])->assertSessionHasNoErrors()->assertRedirect(route('grant-applications.imports.overview'));

        [$waiting, $running] = GrantApplication::query()->orderBy('id')->get()->all();

        $this->assertSame(GrantApplicationStatus::InIstruttoria, $waiting->status);
        $this->assertSame(180000.5, $waiting->requested_aid_amount);
        // La richiesta non può essere di oggi, se la domanda è del 2025.
        $this->assertSame('2025-05-10', $waiting->requested_at->toDateString());
        $this->assertNotNull($waiting->import_started_at);

        $this->assertSame(GrantApplicationStatus::SalInCorso, $running->status);
        $this->assertSame(
            [GrantPhase::Application->value.':1', GrantPhase::InterimReport->value.':1'],
            $running->phases()->orderBy('id')->get()->map(fn ($p): string => $p->phase->value.':'.$p->number)->all()
        );
        // Le date che nessuno ha scritto restano vuote: non si inventa «oggi».
        $this->assertNull($running->investment_start_date);
    }

    public function test_dopo_la_registrazione_si_passa_ai_documenti(): void
    {
        $this->register([$this->row()])->assertRedirect(route('grant-applications.dossier.index', [
            'grantApplication' => GrantApplication::query()->sole()->id, 'scheda' => 'import',
        ]));

        $practice = GrantApplication::query()->sole();
        $first = fn (bool $started) => fn (Assert $page) => $page->where('applications.0.started', $started)->where('applications.0.can_update', true);
        $this->get(route('grant-applications.imports.overview'))->assertInertia($first(false));
        $this->get(route('grant-applications.index'))->assertInertia(fn (Assert $page) => $page->where('toComplete', 1));
        $this->get(route('grant-applications.show', $practice))->assertInertia(fn (Assert $page) => $page->where('application.being_imported', true));

        $intake = $this->postJson(route('document-intakes.store'), ['grant_application_id' => $practice->id])->json('id');
        $this->post(route('document-intakes.upload', $intake), ['file' => UploadedFile::fake()->createWithContent('domanda.pdf', '%PDF-1.4 x')])->assertOk();
        $this->post(route('document-intakes.start', $intake))->assertSessionHas('success');
        $this->get(route('grant-applications.imports.overview'))->assertInertia($first(true));
        $this->get(route('grant-applications.dossier.index', $practice))
            ->assertInertia(fn (Assert $page) => $page->where('waitingFiles.0.files', 1)->has('upload.extensions'));

        // Chi legge soltanto vede l'elenco, ma non può caricare.
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $viewer->assignedClients()->attach($this->client->id);
        $this->actingAs($viewer)->get(route('grant-applications.imports.overview'))
            ->assertInertia(fn (Assert $page) => $page->where('applications.0.can_update', false)->where('can_create', false));

        $practice->forceFill(['import_completed_at' => now()])->save();
        $this->actingAs($this->admin)->get(route('grant-applications.index'))->assertInertia(fn (Assert $page) => $page->where('toComplete', 0));
    }

    public function test_la_rendicontazione_finale_ha_la_sua_fase_aperta(): void
    {
        $phases = $this->practice(GrantApplicationStatus::RendicontazioneFinale)->phases()->get()->map(fn ($p): string => $p->phase->value);

        $this->assertTrue($phases->contains(GrantPhase::FinalReport->value));
    }

    public function test_un_errore_in_una_riga_non_ne_registra_nessuna(): void
    {
        $this->register([$this->row(), $this->row(['grant_program_id' => 9999])])
            ->assertSessionHasErrors('rows.1.grant_program_id');
        $this->register([$this->row(['submitted_at' => '2025-05-10', 'granted_at' => '2025-01-01'])])
            ->assertSessionHasErrors('rows.0.granted_at');
        $this->register([$this->row(['status' => 'chiusa'])])->assertSessionHasErrors('rows.0.status');

        $this->assertSame(0, GrantApplication::query()->count());
    }

    public function test_un_doppione_si_registra_solo_se_e_voluto(): void
    {
        $this->register([$this->row(), $this->row()])->assertSessionHasErrors('rows.1.another');
        $this->register([$this->row(['code' => 'A'])])->assertSessionHasNoErrors();
        $this->register([$this->row(['code' => 'B'])])->assertSessionHasErrors('rows.0.another');
        $this->register([$this->row(['code' => 'B', 'another' => true])])->assertSessionHasNoErrors();

        $this->assertSame(2, GrantApplication::query()->count());
    }

    public function test_solo_le_aziende_che_si_seguono_e_mai_quelle_di_un_altro_studio(): void
    {
        $operator = User::factory()->create(['role' => UserRole::Editor, 'must_change_password' => false]);
        $this->register([$this->row()], $operator)->assertSessionHasErrors('rows.0.client_id');

        $other = Client::withoutTenancy()->create(['tenant_id' => 'altro', 'company_name' => 'Altrove', 'company_size' => 'micro']);
        $this->register([$this->row(['client_id' => $other->id])])->assertSessionHasErrors('rows.0.client_id');

        $guest = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $this->register([$this->row()], $guest)->assertForbidden();
        $this->assertSame(0, GrantApplication::query()->count());
    }

    public function test_un_bando_da_validare_ferma_la_riga_se_lo_studio_lo_chiede(): void
    {
        $this->program->update(['validation_state' => ValidationState::DaValidare]);
        app(SettingsManager::class)->setMany([GrantValidationService::SETTING => true], $this->admin);

        $this->register([$this->row()])->assertSessionHasErrors('rows.0.grant_program_id');
        $this->assertSame(0, GrantApplication::query()->count());
    }

    // ---------------------------------------------------------------- foglio

    private function sheet(array $lines): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($lines);
        $path = (string) tempnam(sys_get_temp_dir(), 'prova-');
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'pratiche.xlsx', null, null, true);
    }

    public function test_il_foglio_riempie_le_righe_e_non_salva_niente(): void
    {
        $this->company('Beta spa', '00000000123');

        $rows = $this->actingAs($this->admin)->post(route('grant-applications.imports.sheet'), ['file' => $this->sheet([
            ['Elenco 2026'],
            ['Azienda', 'P.IVA', 'Bando', 'Stato', 'Data concessione', 'Agevolazione concessa'],
            ['ALFA SRL', '', 'bando uno', 'In realizzazione', '05/02/2025', '12.500,00'],
            // Excel toglie gli zeri davanti alla partita IVA.
            ['un nome diverso', 123, 'Bando Uno', 'ammessa', 45678, 1000.5],
            ['Sconosciuta', '', 'Bando Tre', 'boh', '31/02/2025', 'circa mille'],
        ])])->assertOk()->json('rows');

        $this->assertCount(3, $rows);
        $this->assertSame([$this->client->id, $this->program->id, 'in_realizzazione', '2025-02-05', []],
            [$rows[0]['client_id'], $rows[0]['grant_program_id'], $rows[0]['status'], $rows[0]['granted_at'], $rows[0]['unread']]);
        $this->assertEqualsWithDelta(12500, $rows[0]['granted_aid_amount'], 0.001);
        $this->assertSame('Beta spa', Client::query()->find($rows[1]['client_id'])?->company_name);
        $this->assertSame('2025-01-21', $rows[1]['granted_at']);
        $this->assertNull($rows[2]['client_id']);
        $this->assertCount(5, $rows[2]['unread']);
        $this->assertSame(0, GrantApplication::query()->count());
    }

    public function test_fra_due_bandi_con_lo_stesso_nome_sceglie_la_persona(): void
    {
        $this->grant('Bando Uno');

        $rows = $this->actingAs($this->admin)->post(route('grant-applications.imports.sheet'), ['file' => $this->sheet([
            ['Azienda', 'Bando'], ['Alfa srl', 'Bando Uno'],
        ])])->json('rows');

        $this->assertNull($rows[0]['grant_program_id']);
        $this->assertSame(['Bando: «Bando Uno»'], $rows[0]['unread']);
    }

    public function test_il_modello_si_ricarica_e_mostra_solo_le_aziende_visibili(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'prova-');
        $sheet = app(PracticeSheet::class);
        $sheet->writeTemplate($path, User::factory()->create(['role' => UserRole::Editor]));
        $book = IOFactory::load($path);

        $this->assertSame('Pratiche', $book->getActiveSheet()->getTitle());
        $this->assertSame(1, $book->getSheetByName('Aziende')?->getHighestDataRow());

        $sheet->writeTemplate($path, $this->admin);
        $this->assertSame('01234567890', IOFactory::load($path)->getSheetByName('Aziende')?->getCell('B2')->getValue());

        $this->actingAs($this->admin)->get(route('grant-applications.imports.template'))->assertOk();
        $this->actingAs($this->admin)->get(route('grant-applications.imports.register'))
            ->assertInertia(fn (Assert $page) => $page->component('Grants/Imports/Register')->has('clients', 1)->has('statuses', 7));
        $this->actingAs($this->admin)->post(route('grant-applications.imports.sheet'), ['file' => $this->sheet([['Nome', 'Età'], ['x', 1]])])
            ->assertStatus(422);
    }

    // ---------------------------------------------------------------- cliente

    public function test_al_cliente_non_si_chiede_la_domanda_gia_presentata_e_non_parte_niente(): void
    {
        $guest = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $practice = $this->practice(GrantApplicationStatus::Ammessa);

        // Il requisito esiste per lo studio, che ci collega il file.
        $this->assertSame(1, $practice->documents()->count());
        $this->assertSame(0, $practice->openDocuments()->count());
        $this->assertCount(1, app(DocumentRecognizer::class)->openRows($this->client->id));
        $this->assertSame(0, ClientNotification::query()->count());

        $this->actingAs($guest)->get(route('client-area.applications.show', $practice->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('documents', [])
                ->where('phases', fn ($phases): bool => collect($phases)->doesntContain('label', GrantPhase::Application->label())));
    }

    public function test_una_pratica_ancora_in_preparazione_chiede_i_documenti_come_le_altre(): void
    {
        $practice = $this->practice(GrantApplicationStatus::InPreparazione);

        $this->assertNull($practice->import_started_at);
        $this->assertSame(1, $practice->openDocuments()->count());
    }

    public function test_l_elenco_dice_che_cosa_manca(): void
    {
        $this->practice(GrantApplicationStatus::Ammessa, data: ['submitted_at' => '2025-01-10', 'cup' => 'B11B21000000001']);

        $this->actingAs($this->admin)->get(route('grant-applications.imports.overview'))
            ->assertInertia(fn (Assert $page) => $page->where('applications.0.missing', ['data di concessione', 'agevolazione concessa']));
    }

    // ---------------------------------------------------------------- dati

    private function readFacts(GrantApplication $practice, ClientDocument $document, bool $consent = true)
    {
        return $this->actingAs($this->admin)->postJson(
            route('grant-applications.dossier.import.facts.read', $practice), ['document_id' => $document->id, 'consent' => $consent]
        );
    }

    private function fact(mixed $value, string $quote = 'frase del documento'): array
    {
        return ['value' => $value, 'page' => 2, 'quote' => $quote];
    }

    public function test_i_dati_letti_sono_proposte_e_si_riportano_solo_quelli_scelti(): void
    {
        $practice = $this->practice(GrantApplicationStatus::Ammessa);
        $grant = $this->document('provvedimento_concessione', 'concessione.pdf', '%PDF-1.4 prova', $practice);
        $this->answer = [
            'cup' => $this->fact('B11 B21 000000001'),
            'granted_at' => $this->fact('2025-06-01'),
            'granted_aid_amount' => $this->fact(90000),
            // Non plausibili, o non richiesti a una concessione.
            'admitted_investment_amount' => $this->fact('centomila'),
            'final_reporting_due_date' => $this->fact('entro 12 mesi'),
            'planned_investment_amount' => $this->fact(5),
        ];

        $this->readFacts($practice, $grant)->assertOk()->assertJson(['found' => 3]);
        $this->assertNull($practice->refresh()->cup);
        $this->assertNull($practice->granted_at);

        $this->actingAs($this->admin)->post(route('grant-applications.dossier.import.facts.apply', $practice), [
            'choices' => ['cup' => $grant->id, 'granted_at' => $grant->id],
        ])->assertSessionHasNoErrors();

        $practice->refresh();
        $this->assertSame('B11B21000000001', $practice->cup);
        $this->assertSame('2025-06-01', $practice->granted_at->toDateString());
        $this->assertNull($practice->granted_aid_amount);
        $this->assertSame($grant->id, $practice->grant_document_id);
        $this->assertSame(GrantApplicationStatus::Ammessa, $practice->status);
    }

    public function test_una_frase_che_nel_documento_non_c_e_si_segnala(): void
    {
        $practice = $this->practice(GrantApplicationStatus::Ammessa);
        $text = 'Provvedimento di concessione. Il codice unico di progetto assegnato è B11B21000000001. '.str_repeat('Testo della determina. ', 20);
        $grant = $this->document('provvedimento_concessione', 'concessione.pdf', Pdf::loadHTML('<p>'.$text.'</p>')->output(), $practice);
        $this->answer = [
            'cup' => $this->fact('B11B21000000001', 'codice unico di progetto assegnato è B11B21000000001'),
            'granted_aid_amount' => $this->fact(90000, 'agevolazione concessa pari a euro 90.000,00'),
        ];
        $this->readFacts($practice, $grant)->assertOk();

        $facts = $practice->refresh()->import_facts[$grant->id]['facts'];
        $this->assertTrue($facts['cup']['found']);
        $this->assertFalse($facts['granted_aid_amount']['found']);
    }

    public function test_la_data_di_presentazione_sposta_la_richiesta_messa_da_growth(): void
    {
        $practice = $this->practice(GrantApplicationStatus::Presentata);
        $this->assertTrue($practice->requested_at->isSameDay(Carbon::today()));
        $document = $this->document('domanda_presentata', 'domanda.pdf', '%PDF-1.4 prova', $practice);
        $this->answer = ['submitted_at' => $this->fact('2025-03-01')];
        $this->readFacts($practice, $document)->assertOk();

        $this->post(route('grant-applications.dossier.import.facts.apply', $practice), ['choices' => ['submitted_at' => $document->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('2025-03-01', $practice->refresh()->requested_at->toDateString());
    }

    public function test_dati_che_insieme_non_tornano_non_si_scrivono(): void
    {
        $practice = $this->practice(GrantApplicationStatus::Ammessa, data: ['submitted_at' => '2025-08-01']);
        $grant = $this->document('provvedimento_concessione', 'concessione.pdf', '%PDF-1.4 prova', $practice);
        $this->answer = ['granted_at' => $this->fact('2025-06-01')];
        $this->readFacts($practice, $grant)->assertOk();

        $this->post(route('grant-applications.dossier.import.facts.apply', $practice), ['choices' => ['granted_at' => $grant->id]])
            ->assertSessionHasErrors('choices');
        // Un dato mai letto non passa, qualunque cosa mandi la pagina.
        $this->post(route('grant-applications.dossier.import.facts.apply', $practice), ['choices' => ['status' => $grant->id]])
            ->assertSessionHasErrors('choices');
        $this->assertNull($practice->refresh()->granted_at);
    }

    public function test_senza_consenso_non_parte_nessuna_lettura(): void
    {
        $practice = $this->practice();
        $document = $this->document('domanda_presentata', 'domanda.pdf', '%PDF-1.4 prova', $practice);

        $this->readFacts($practice, $document, false)->assertStatus(422);
        $this->client->forceFill(['ai_processing_consent' => false])->save();
        $this->readFacts($practice, $document)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_con_due_bandi_ogni_pratica_usa_la_sua_domanda(): void
    {
        $first = $this->practice();
        $second = $this->practice(program: $this->grant('Bando Due'), data: ['code' => 'PR-2']);
        $mine = $this->document('domanda_presentata', 'prima.pdf', '%PDF-1.4 uno', $first);
        $its = $this->document('domanda_presentata', 'seconda.pdf', '%PDF-1.4 due', $second);
        $documents = app(PracticeDocuments::class);

        $this->assertSame($mine->id, $documents->pick($first, 'domanda_presentata')?->id);
        $this->assertSame($its->id, $documents->pick($second, 'domanda_presentata')?->id);
        // Il documento dell'altra pratica non si legge da qui.
        $this->readFacts($first, $its)->assertStatus(422);

        // Una domanda che non è di nessuna non si attribuisce da sola.
        $third = $this->practice(program: $this->grant('Bando Tre'), data: ['code' => 'PR-3']);
        $loose = $this->document('domanda_presentata', 'sciolta.pdf', '%PDF-1.4 tre');
        $this->assertNull($documents->pick($third, 'domanda_presentata'));
        $this->assertSame([['id' => $loose->id, 'tied' => false]], $documents->candidates($third, ['domanda_presentata'])
            ->map(fn (array $row): array => ['id' => $row['document']->id, 'tied' => $row['tied']])->all());
    }

    // ---------------------------------------------------------------- fatture

    private function registerInvoice(GrantApplication $practice, ClientDocument $document, bool $consent = false)
    {
        return $this->actingAs($this->admin)->postJson(
            route('grant-applications.dossier.import.invoice', [$practice, $document->id]), ['consent' => $consent]
        );
    }

    public function test_una_fattura_dell_archivio_diventa_una_spesa_una_volta_sola(): void
    {
        $practice = $this->practice();
        $invoice = $this->document('fattura', 'f1.xml', $this->invoice('1'), $practice);

        $this->registerInvoice($practice, $invoice)->assertOk()->assertJson(['method' => 'xml', 'warnings' => []]);
        $this->registerInvoice($practice, $invoice)->assertStatus(422);

        $expense = Expense::query()->sole();
        $this->assertSame([1000.0, '1', $practice->id], [(float) $expense->taxable_amount, $expense->invoice_number, $expense->grant_application_id]);
        $this->assertSame('caricata', $expense->status->value);
        $this->assertNotNull($invoice->refresh());
        Http::assertNothingSent();

        $this->actingAs($this->admin)->get(route('grant-applications.dossier.index', $practice))
            ->assertInertia(fn (Assert $page) => $page->where('archivedInvoices', []));
    }

    public function test_la_copia_di_una_fattura_gia_registrata_si_segnala(): void
    {
        $practice = $this->practice();
        $this->registerInvoice($practice, $this->document('fattura', 'f1.xml', $this->invoice('1'), $practice))->assertOk();

        $copy = $this->document('fattura', 'f1-copia.xml', $this->invoice('1')."\n", $practice);
        $this->assertStringContainsString('già registrata', (string) $this->registerInvoice($practice, $copy)->assertOk()->json('warnings.0'));
    }

    public function test_un_pdf_si_legge_solo_se_chi_lavora_lo_conferma(): void
    {
        $practice = $this->practice();
        $pdf = $this->document('fattura', 'f2.pdf', '%PDF-1.4 fattura', $practice);
        $this->answer = ['supplier_name' => 'Fornitore', 'invoice_number' => '2', 'invoice_date' => '2026-02-01',
            'taxable_amount' => 100, 'vat_amount' => 22, 'total_amount' => 122, 'lines' => []];

        $this->registerInvoice($practice, $pdf)->assertStatus(422);
        Http::assertNothingSent();

        $this->registerInvoice($practice, $pdf, true)->assertOk()->assertJson(['method' => 'ai']);
        $this->assertSame(Expense::SOURCE_AI_PDF, Expense::query()->sole()->source);
    }

    public function test_la_fattura_di_un_altra_pratica_resta_dov_e(): void
    {
        $first = $this->practice();
        $second = $this->practice(program: $this->grant('Bando Due'), data: ['code' => 'PR-2']);
        $invoice = $this->document('fattura', 'f1.xml', $this->invoice('1'), $first);

        $this->registerInvoice($second, $invoice)->assertStatus(422);
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_chi_non_segue_l_azienda_non_legge_e_non_registra(): void
    {
        $practice = $this->practice();
        $invoice = $this->document('fattura', 'f1.xml', $this->invoice('1'), $practice);
        $operator = User::factory()->create(['role' => UserRole::Editor, 'must_change_password' => false]);

        $this->actingAs($operator)->postJson(route('grant-applications.dossier.import.invoice', [$practice, $invoice->id]))->assertForbidden();
        $this->actingAs($operator)->postJson(route('grant-applications.dossier.import.facts.read', $practice), ['document_id' => $invoice->id, 'consent' => true])->assertForbidden();
        $this->actingAs($operator)->postJson(route('grant-applications.dossier.import.facts.apply', $practice), ['choices' => ['cup' => 1]])->assertForbidden();
    }
}
