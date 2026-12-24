<?php

namespace Tests\Feature\Drive;

use App\Enums\AuditAction;
use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use App\Jobs\CopyFileToDrive;
use App\Jobs\ProvisionDriveFolders;
use App\Jobs\RemoveFileFromDrive;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\DriveCopy;
use App\Models\DriveFolder;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\ProjectGrantChecklist;
use App\Models\SurveyArea;
use App\Models\SurveyQuestion;
use App\Models\SurveyResponse;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Drive\DriveCopyService;
use App\Services\Drive\DriveFolderBlueprint;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Drive\GoogleDriveContext;
use App\Services\Drive\GoogleDriveUploader;
use App\Services\Gemini\GeminiSurveyReportService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\Reading\GrantDocumentStore;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantRuntime;
use Closure;
use Database\Seeders\DocumentTypeSeeder;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Le cartelle dei bandi e la copia automatica dei file sul Drive.
 *
 * Google non viene mai chiamato: le due classi che gli parlano sono sostituite
 * da una versione che scrive in memoria.
 */
class DriveCopyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed(DocumentTypeSeeder::class);

        config([
            'finanza.documents.disk' => 'local',
            'services.google_drive.shared_drive_id' => 'drive-piattaforma',
            'services.google_drive.service_account_credentials' => 'finto.json',
        ]);

        FakeDrive::reset();
        $this->app->bind(DriveFolderProvisioner::class, FakeProvisioner::class);
        $this->app->bind(GoogleDriveUploader::class, FakeUploader::class);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = $this->makeClient();
        $this->clientCopies(true);
    }

    private function clientCopies(bool $on, string $tenant = 'default'): void
    {
        app(TenantRuntime::class)->forTenant($tenant, fn () => app(SettingsManager::class)
            ->setMany(['studio.drive_client_documents' => $on], $this->admin));
    }

    public function test_da_spento_partono_solo_i_pdf_dei_bandi(): void
    {
        $this->clientCopies(false);
        $program = GrantProgram::factory()->create(['official_url' => null]);
        $official = app(GrantDocumentStore::class)->upload(
            $program, UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\navviso"), 'avviso', $this->admin
        );
        $document = $this->upload();
        $expense = $this->expense($this->application());
        ProvisionDriveFolders::queueFor(ProvisionDriveFolders::TARGET_CLIENT, $this->client->id);
        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$official->id], DriveCopy::query()->pluck('source_id')->all());
        $this->assertNull($document->driveCopy()->first());
        $this->assertNull($expense->driveCopy()->first());
        Queue::assertNotPushed(ProvisionDriveFolders::class, fn ($job): bool => $job->target !== ProvisionDriveFolders::TARGET_PROGRAM);

        // Nemmeno la cartella, che porta il nome dell'azienda.
        app()->call([new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_CLIENT, $this->client->id), 'handle']);
        $this->artisan('fianca:drive-provision', ['--all-clients' => true, '--apply' => true])->assertFailed();
        app()->call([new CopyFileToDrive($official->driveCopy()->firstOrFail()->id), 'handle']);
        $this->assertCount(1, FakeDrive::$files);
        $this->assertStringNotContainsString('Azienda default', (string) json_encode(FakeDrive::$folders));
    }

    public function test_da_spento_nemmeno_questionario_e_checklist_vanno_sul_drive(): void
    {
        $project = Project::query()->create([
            'tenant_id' => 'default', 'client_id' => $this->client->id, 'name' => 'Commessa', 'google_drive_folder_id' => 'cartella-a-mano',
            'grant_reference_id' => GrantProgram::factory()->create(['google_drive_folder_id' => 'cartella-bando'])->id,
        ]);
        $checklist = ProjectGrantChecklist::query()->create(['project_id' => $project->id, 'document_name' => 'Doc', 'status' => 'todo']);
        $area = SurveyArea::query()->create(['code' => 'prova', 'name' => 'Area', 'sort_order' => 1]);
        $question = SurveyQuestion::query()->create(['area_id' => $area->id, 'code' => 'P1', 'question_text' => 'Domanda?', 'question_type' => 'text', 'sort_order' => 1]);
        SurveyResponse::query()->create(['project_id' => $project->id, 'question_id' => $question->id, 'response_value' => 'Risposta']);
        $report = $this->mock(GeminiSurveyReportService::class);
        $report->shouldReceive('forProject')->andReturnSelf();
        $report->shouldReceive('analyzeSurveyPdf')->andReturn([]);
        $this->actingAs($this->admin);
        $send = function () use ($project, $checklist): void {
            $this->post(route('projects.survey.finalize', $project))->assertSessionHas('success');
            $this->post(route('projects.grant-checklists.upload-drive', [$project, $checklist]), [
                'document' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            ])->assertRedirect();
        };

        $sent = ['id' => 'x', 'name' => 'x', 'webViewLink' => null];
        $uploader = $this->mock(GoogleDriveUploader::class);
        $uploader->shouldReceive('uploadContentToFolder')->once()->andReturn($sent);
        $uploader->shouldReceive('uploadToFolder')->once()->andReturn($sent);
        $send();

        // Da spento non si aggiunge nessun invio a quelli di prima.
        $this->clientCopies(false);
        $send();
    }

    public function test_spegnere_ferma_le_copie_in_coda_ma_non_le_eliminazioni(): void
    {
        $document = $this->upload();
        $copied = $this->runCopy($document);
        $waiting = $this->copyOf($this->upload('durc'));
        $this->clientCopies(false);

        // Nessun errore: non è un guasto. E accanto al documento non si legge niente.
        $this->runCopy($waiting->source);
        $this->assertCount(1, FakeDrive::$files);
        $this->assertNull(app(DriveCopyService::class)->describe($waiting->source->fresh()));

        // Riacceso, riparte solo con il comando.
        $this->clientCopies(true);
        $this->assertSame(DriveCopy::FAILED, $waiting->refresh()->status);
        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();
        $this->assertSame(DriveCopy::PENDING, $waiting->refresh()->status);
        $this->clientCopies(false);

        $document->delete();
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copied->refresh())->status);
        $this->assertCount(1, FakeDrive::$trash);
    }

    /** @return array<string, array{bool}> */
    public static function switchPositions(): array
    {
        return ['acceso' => [true], 'spento' => [false]];
    }

    #[DataProvider('switchPositions')]
    public function test_ogni_strada_verso_il_drive_rispetta_l_interruttore(bool $on): void
    {
        $this->clientCopies($on);
        $this->actingAs($this->admin);
        $copies = fn (): int => DriveCopy::query()->count();
        $folderJobs = fn (string $target): int => Queue::pushed(ProvisionDriveFolders::class, fn ($job): bool => $job->target === $target)->count();
        $expected = $on ? 1 : 0;

        // Azienda, commessa e pratica nuove, dalle pagine o dal servizio.
        $this->post(route('clients.store'), ['company_name' => 'Nuova Srl', 'company_size' => 'micro'])->assertRedirect();
        $this->assertSame($expected, $folderJobs(ProvisionDriveFolders::TARGET_CLIENT));
        $project = Project::query()->create(['tenant_id' => 'default', 'client_id' => $this->client->id, 'name' => 'Commessa']);
        ProvisionDriveFolders::queueFor(ProvisionDriveFolders::TARGET_PROJECT, $project->id);
        $this->assertSame($expected, $folderJobs(ProvisionDriveFolders::TARGET_PROJECT));
        $application = $this->application();
        $this->assertSame($expected, $folderJobs(ProvisionDriveFolders::TARGET_APPLICATION));

        // Documento, fattura e provvedimento di concessione.
        $document = $this->upload();
        $this->assertSame($expected, $copies());
        $expense = $this->expense($application);
        $this->assertSame($expected * 2, $copies());
        $application->forceFill(['status' => GrantApplicationStatus::Presentata])->save();
        $this->post(route('grant-applications.transition', $application), [
            'status' => 'ammessa', 'granted_aid_amount' => '100', 'granted_at' => '2026-12-01',
            'grant_document' => UploadedFile::fake()->create('decreto.pdf', 10, 'application/pdf'),
        ])->assertSessionHas('success');
        $this->assertNotNull($application->refresh()->grant_document_id);
        $this->assertSame($expected * 3, $copies());

        // «Riprova» e lo stato accanto ai file.
        DriveCopy::query()->update(['status' => DriveCopy::FAILED]);
        $this->post(route('clients.documents.drive-copy', [$this->client, $document]))->assertSessionHas($on ? 'success' : 'error');
        $this->post(route('grant-applications.expenses.drive-copy', [$application, $expense]))->assertSessionHas($on ? 'success' : 'error');
        $this->assertSame($on, app(DriveCopyService::class)->describe($document->fresh()) !== null);

        // Eliminare e ripristinare.
        $document->delete();
        $document->restore();
        $this->assertSame($expected * 3, $copies());

        // I comandi, uno per uno.
        foreach (['--client' => $this->client->id, '--project' => $project->id, '--application' => $application->id, '--all-clients' => true] as $option => $value) {
            $command = $this->artisan('fianca:drive-provision', [$option => $value, '--apply' => true]);
            $on ? $command->assertSuccessful() : $command->assertFailed();
        }

        // I lavori già in coda ricontrollano da soli.
        foreach ([[ProvisionDriveFolders::TARGET_CLIENT, $this->client->id], [ProvisionDriveFolders::TARGET_PROJECT, $project->id], [ProvisionDriveFolders::TARGET_APPLICATION, $application->id]] as [$target, $id]) {
            app()->call([new ProvisionDriveFolders($target, $id), 'handle']);
        }

        $this->assertSame($on, str_contains((string) json_encode(FakeDrive::$folders), 'Azienda default'));
        $this->assertSame([], FakeDrive::$files);
    }

    public function test_senza_una_scelta_salvata_e_spento_anche_se_la_configurazione_dice_altro(): void
    {
        AppSetting::query()->where('key', 'studio.drive_client_documents')->delete();
        app(SettingsManager::class)->flush();
        config(['services.google_drive.client_documents' => true]);

        $this->assertNull($this->upload()->driveCopy()->first());
    }

    public function test_accendere_e_spegnere_resta_nel_registro(): void
    {
        $this->clientCopies(false);
        $this->actingAs($this->admin);
        $meta = fn (): array => AuditLog::query()->where('action', AuditAction::SettingsUpdated)->latest('id')->firstOrFail()->meta;

        $this->put(route('settings.update'), ['studio.drive_client_documents' => true])->assertSessionHasNoErrors();
        $this->assertSame(['studio.drive_client_documents'], $meta()['attivate']);

        $this->post(route('settings.reset'), ['key' => 'studio.drive_client_documents'])->assertSessionHas('success');
        $this->assertSame(['studio.drive_client_documents'], $meta()['ripristinate']);
        $this->assertNull($this->upload()->driveCopy()->first());
    }

    public function test_ogni_studio_sceglie_per_se_e_solo_un_amministratore_puo_accendere(): void
    {
        // Lo studio B ha il suo Drive, ma non ha acceso la copia: quella di A non vale.
        $this->studio('studio-b', 'drive-b');
        $this->clientCopies(false, 'studio-b');
        $this->assertNull($this->upload(client: $this->makeClient('studio-b'))->driveCopy()->first());
        $this->assertNotNull($this->upload()->driveCopy()->first());

        $this->clientCopies(false);
        $supervisor = User::factory()->create(['role' => 'supervisor', 'must_change_password' => false]);
        $this->actingAs($supervisor)->put(route('settings.update'), ['studio.drive_client_documents' => true])->assertForbidden();
        $this->assertNull($this->upload()->driveCopy()->first());

        $this->actingAs($this->admin)->put(route('settings.update'), ['studio.drive_client_documents' => true])->assertSessionHasNoErrors();
        $this->assertNotNull($this->upload()->driveCopy()->first());
    }

    public function test_i_documenti_ufficiali_vanno_nella_cartella_del_bando(): void
    {
        $program = GrantProgram::factory()->create(['official_url' => null]);

        foreach (['avviso' => DriveFolderBlueprint::PROGRAM_AVVISO, 'rettifica' => DriveFolderBlueprint::PROGRAM_RETTIFICHE] as $kind => $node) {
            $document = app(GrantDocumentStore::class)->upload(
                $program, UploadedFile::fake()->createWithContent($kind.'.pdf', "%PDF-1.4\n".$kind), $kind, $this->admin
            );
            $copy = $document->driveCopy()->firstOrFail();
            app()->call([new CopyFileToDrive($copy->id), 'handle']);

            $this->assertSame(DriveCopy::COPIED, $copy->refresh()->status);
            $this->assertSame($this->node($node), collect(FakeDrive::$files)->last()['folder'] ?? null);
        }
    }

    public function test_i_pdf_dei_bandi_restano_sul_drive_anche_se_il_bando_si_elimina(): void
    {
        $program = GrantProgram::factory()->create(['official_url' => null]);
        $content = "%PDF-1.4\navviso";
        $document = app(GrantDocumentStore::class)->upload(
            $program, UploadedFile::fake()->createWithContent('avviso.pdf', $content), 'avviso', $this->admin
        );
        $copy = $document->driveCopy()->firstOrFail();
        app()->call([new CopyFileToDrive($copy->id), 'handle']);
        $file = $copy->refresh()->drive_file_id;

        // Lo stesso avviso, archiviato anche fra i documenti di un'azienda.
        $twin = $this->upload();
        Storage::disk('local')->put((string) $twin->path, $content);
        $twinCopy = $this->runCopy($twin);

        $this->actingAs($this->admin)->delete(route('grant-programs.destroy', $program))->assertSessionHas('success');
        $this->assertModelMissing($document);
        $this->artisan('fianca:drive-remove-deleted', ['--apply' => true])->assertSuccessful();
        Queue::assertNotPushed(RemoveFileFromDrive::class);

        $twin->delete();
        $this->runRemoval($twinCopy->refresh());
        $this->assertNotContains($file, FakeDrive::$trash);
        $this->assertArrayHasKey((string) $file, FakeDrive::$files);
        $this->assertSame(DriveCopy::COPIED, $copy->refresh()->status);
    }

    public function test_anche_i_documenti_dei_bandi_gia_in_archivio_si_copiano(): void
    {
        $program = GrantProgram::factory()->create(['official_url' => null]);
        $document = app(GrantDocumentStore::class)->upload(
            $program, UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\nvecchio"), 'avviso', $this->admin
        );
        DriveCopy::query()->delete();

        $this->artisan('fianca:drive-copy-existing', ['--apply' => true, '--client' => $this->client->id])->assertSuccessful();
        $this->assertNull($document->driveCopy()->first());
        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();
        $this->assertSame(DriveCopy::PENDING, $document->driveCopy()->firstOrFail()->status);
    }

    private function makeClient(string $tenant = 'default'): Client
    {
        return Client::query()->create([
            'tenant_id' => $tenant,
            'company_name' => 'Azienda '.$tenant,
            'company_size' => 'micro',
            'vat_number' => '01234567890',
        ]);
    }

    private function upload(string $type = 'visura_camerale', array $data = [], ?Client $client = null): ClientDocument
    {
        return app(ClientDocumentService::class)->store(
            $client ?? $this->client,
            DocumentType::query()->where('code', $type)->firstOrFail(),
            UploadedFile::fake()->createWithContent('scan_01.pdf', "%PDF-1.4\n".uniqid('', true)),
            ['title' => 'Documento di prova', ...$data],
            $this->admin,
        );
    }

    private function runCopy(ClientDocument|Expense $source): DriveCopy
    {
        $copy = $this->copyOf($source);
        app()->call([new CopyFileToDrive($copy->id), 'handle']);

        return $copy->refresh();
    }

    private function copyOf(ClientDocument|Expense $source): DriveCopy
    {
        return DriveCopy::withoutTenancy()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->id)
            ->sole();
    }

    private function node(string $node): string
    {
        return DriveFolder::withoutTenancy()->where('node', $node)->sole()->drive_folder_id;
    }

    private function application(string $code = 'PRA-1'): GrantApplication
    {
        return app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => GrantProgram::factory()->create()->id,
            'code' => $code,
            'planned_investment_amount' => 50000,
        ], $this->admin)->refresh();
    }

    /** Uno studio con un Drive suo, oppure senza. */
    private function studio(string $id, ?string $driveId): void
    {
        config(['fianca.tenancy_enforced' => true]);
        Tenant::query()->firstOrCreate(['id' => $id], ['name' => $id]);

        if ($driveId !== null) {
            app(TenantRuntime::class)->forTenant($id, fn () => app(SettingsManager::class)
                ->setMany(['studio.drive_shared_drive_id' => $driveId], $this->admin));
            $this->clientCopies(true, $id);
        }
    }

    // ------------------------------------------------------------------
    // Le cartelle dei bandi
    // ------------------------------------------------------------------

    public function test_un_bando_a_catalogo_accoda_la_sua_cartella(): void
    {
        $data = GrantProgram::factory()->raw(['name' => 'Bando nuovo']);
        $program = app(GrantCatalogueService::class)->create($data, $this->admin);

        Queue::assertPushed(
            ProvisionDriveFolders::class,
            fn (ProvisionDriveFolders $job): bool => $job->target === ProvisionDriveFolders::TARGET_PROGRAM
                && $job->modelId === $program->id
        );
    }

    public function test_la_cartella_del_bando_nasce_una_volta_sola_e_l_anno_non_cambia(): void
    {
        $program = GrantProgram::factory()->create(['name' => 'Bando macchinari', 'window_opens_at' => '2025-03-01']);
        $job = new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_PROGRAM, $program->id);

        app()->call([$job, 'handle']);
        $created = FakeDrive::$folders;

        $year = array_search('2025', array_column($created, 'name', 'id'), true);
        $this->assertSame($year, $created[$this->node(DriveFolderBlueprint::PROGRAM_ROOT)]['parent']);

        foreach (['Avviso e allegati', 'Rettifiche e FAQ', 'Modulistica'] as $name) {
            $this->assertContains($name, array_column($created, 'name'));
        }

        $program->update(['window_opens_at' => '2026-02-01']);
        app()->call([$job, 'handle']);

        $this->assertSame($created, FakeDrive::$folders);
        $this->assertNull($program->refresh()->google_drive_folder_id);
    }

    public function test_due_bandi_con_lo_stesso_nome_non_condividono_la_cartella(): void
    {
        foreach (['uno', 'due'] as $slug) {
            $program = GrantProgram::factory()->create(['name' => 'Stesso nome', 'slug' => $slug]);
            app(DriveFolderProvisioner::class)->ensureForProgram($program);
        }

        $this->assertCount(2, DriveFolder::query()
            ->where('node', DriveFolderBlueprint::PROGRAM_ROOT)->pluck('drive_folder_id')->unique());
    }

    public function test_due_studi_hanno_ognuno_la_cartella_nel_proprio_drive(): void
    {
        $this->studio('studio-b', 'drive-b');

        foreach (['default' => 'drive-piattaforma', 'studio-b' => 'drive-b'] as $tenant => $drive) {
            $program = GrantProgram::factory()->create(['tenant_id' => $tenant, 'name' => 'Bando comune', 'slug' => 'b-'.$tenant]);
            app()->call([new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_PROGRAM, $program->id), 'handle']);

            $root = DriveFolder::withoutTenancy()
                ->where('tenant_id', $tenant)
                ->where('node', DriveFolderBlueprint::PROGRAM_ROOT)
                ->sole();
            $this->assertSame($drive, FakeDrive::rootOf($root->drive_folder_id));
        }

        // Uscendo dallo studio B torna in vigore il Drive di prima.
        $this->assertSame('drive-piattaforma', config('services.google_drive.shared_drive_id'));
    }

    public function test_uno_studio_senza_drive_non_scrive_in_quello_della_piattaforma(): void
    {
        $this->studio('studio-c', null);
        $client = $this->makeClient('studio-c');

        $document = $this->upload(client: $client);
        app()->call([new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_CLIENT, $client->id), 'handle']);

        $this->assertSame([], FakeDrive::$folders);
        $this->assertSame(0, DriveCopy::withoutTenancy()->count());
        $this->assertNull(app(DriveCopyService::class)->describe($document));
    }

    public function test_il_comando_dei_bandi_non_scrive_senza_apply_e_non_duplica(): void
    {
        GrantProgram::factory()->count(2)->create();

        $this->artisan('fianca:drive-provision', ['--all-programs' => true])->assertSuccessful();
        $this->assertSame([], FakeDrive::$folders);

        $this->artisan('fianca:drive-provision', ['--all-programs' => true, '--apply' => true])->assertSuccessful();
        $created = FakeDrive::$folders;
        $this->artisan('fianca:drive-provision', ['--all-programs' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame($created, FakeDrive::$folders);
        $this->assertSame(2, DriveFolder::query()->where('node', DriveFolderBlueprint::PROGRAM_ROOT)->count());
    }

    // ------------------------------------------------------------------
    // La copia dei documenti
    // ------------------------------------------------------------------

    public function test_un_documento_caricato_arriva_nella_cartella_del_suo_tipo(): void
    {
        $document = $this->upload();

        $this->assertSame(DriveCopy::PENDING, $this->copyOf($document)->status);
        $this->assertSame([], FakeDrive::$files, 'Il salvataggio non deve aspettare Google.');
        Queue::assertPushed(CopyFileToDrive::class, 1);

        $copy = $this->runCopy($document);

        $this->assertSame(DriveCopy::COPIED, $copy->status);
        $this->assertSame($this->node(DriveFolderBlueprint::CLIENT_VISURE), FakeDrive::$files[$copy->drive_file_id]['folder']);
        $this->assertSame('Documento di prova.pdf', FakeDrive::$files[$copy->drive_file_id]['name']);
        $this->assertNull($document->refresh()->google_drive_file_id);
    }

    public function test_ripetere_la_copia_non_crea_doppioni(): void
    {
        $document = $this->upload();
        $this->runCopy($document);
        $this->runCopy($document);
        app(DriveCopyService::class)->request($document);

        $this->assertCount(1, FakeDrive::$files);
        $this->assertSame(1, DriveCopy::query()->count());
        Queue::assertPushed(CopyFileToDrive::class, 1);
    }

    public function test_una_nuova_versione_non_tocca_la_precedente(): void
    {
        $first = $this->runCopy($this->upload());
        $second = $this->runCopy($this->upload());

        $this->assertNotSame($first->drive_file_id, $second->drive_file_id);
        $this->assertCount(2, FakeDrive::$files);
        $this->assertSame('Documento di prova (versione 2).pdf', FakeDrive::$files[$second->drive_file_id]['name']);
    }

    public function test_un_documento_di_pratica_va_nella_pratica_solo_se_e_una(): void
    {
        $application = $this->application();
        $linked = $this->upload('preventivo');
        $this->link($application, $linked);

        $this->runCopy($linked);
        $copy = $this->copyOf($linked);
        $this->assertSame($this->node(DriveFolderBlueprint::APPLICATION_PREVENTIVI), FakeDrive::$files[$copy->drive_file_id]['folder']);

        $ambiguous = $this->upload('preventivo');
        $this->link($application, $ambiguous);
        $this->link($this->application('PRA-2'), $ambiguous);

        foreach ([$ambiguous, $this->upload('preventivo')] as $document) {
            $copy = $this->runCopy($document);
            $this->assertSame($this->node(DriveFolderBlueprint::CLIENT_ALTRO), FakeDrive::$files[$copy->drive_file_id]['folder']);
        }
    }

    private function link(GrantApplication $application, ClientDocument $document): void
    {
        $application->documents()->create([
            'document_type_id' => $document->document_type_id,
            'client_document_id' => $document->id,
            'title' => 'Preventivo '.$application->code,
            'phase' => GrantPhase::Application->value,
        ]);
    }

    public function test_infetti_riservati_e_firmati_restano_in_growth(): void
    {
        $service = app(DriveCopyService::class);
        $type = DocumentType::query()->where('code', 'altro')->sole();

        foreach (DocumentType::RESERVED_CODES as $code) {
            $document = new ClientDocument(['path' => 'x']);
            $document->setRelation('documentType', DocumentType::query()->where('code', $code)->sole());
            $this->assertStringContainsString('resta solo in Growth', (string) $service->exclusion($document));
        }

        foreach ([
            ['scan_status' => ClientDocument::SCAN_INFECTED],
            ['source' => ClientDocument::SOURCE_SIGNED_MODULE],
        ] as $attributes) {
            $document = (new ClientDocument)->forceFill(['path' => 'x', ...$attributes]);
            $document->setRelation('documentType', $type);
            $this->assertNotNull($service->exclusion($document));
        }

        $identity = $this->upload('documento_identita_legale_rappresentante', ['expires_at' => now()->addYear()->toDateString()]);
        $this->assertSame(0, DriveCopy::query()->count());
        $this->assertSame('escluso', $service->describe($identity)['status'] ?? null);
    }

    public function test_un_file_diventato_infetto_dopo_l_accodamento_non_parte(): void
    {
        $document = $this->upload();
        $document->forceFill(['scan_status' => ClientDocument::SCAN_INFECTED])->save();

        try {
            $this->runCopy($document);
            $this->fail('La copia doveva fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('antivirus', $exception->getMessage());
        }

        $this->assertSame([], FakeDrive::$files);
    }

    public function test_un_file_arrivato_dal_drive_ricorda_l_originale(): void
    {
        $document = $this->upload(data: ['drive_file_id' => 'originale-1']);
        $copy = $this->copyOf($document);

        $this->assertSame(DriveCopy::FROM_DRIVE, $copy->status);
        $this->assertSame('originale-1', $copy->drive_file_id);
        Queue::assertNotPushed(CopyFileToDrive::class);
    }

    public function test_con_drive_irraggiungibile_il_file_resta_e_si_puo_riprovare(): void
    {
        $document = $this->upload();
        FakeDrive::$down = true;
        $job = new CopyFileToDrive($this->copyOf($document)->id);

        try {
            app()->call([$job, 'handle']);
            $this->fail('Il Drive finto era spento.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }

        $this->actingAs($this->admin)
            ->get(route('clients.documents.index', $this->client))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.drive_copy.status', DriveCopy::FAILED)
                ->where('documents.0.drive_copy.error', 'Il Drive non risponde.')
                ->where('documents.0.drive_copy.can_retry', true));
        $this->get(route('clients.documents.download', [$this->client, $document]))->assertOk();

        FakeDrive::$down = false;
        $this->post(route('clients.documents.drive-copy', [$this->client, $document]))->assertSessionHas('success');
        $this->assertSame(DriveCopy::PENDING, $this->copyOf($document)->status);
        $this->assertSame(DriveCopy::COPIED, $this->runCopy($document)->status);
    }

    public function test_senza_drive_condiviso_tutto_resta_come_oggi(): void
    {
        config(['services.google_drive.shared_drive_id' => null]);
        $document = $this->upload();

        Queue::assertNothingPushed();
        $this->assertSame(0, DriveCopy::query()->count());
        $this->actingAs($this->admin)
            ->get(route('clients.documents.index', $this->client))
            ->assertInertia(fn ($page) => $page
                ->where('documents.0.id', $document->id)
                ->where('documents.0.drive_copy', null));
    }

    public function test_il_file_di_uno_studio_finisce_nel_suo_drive(): void
    {
        $this->studio('studio-b', 'drive-b');
        $document = $this->upload(client: $this->makeClient('studio-b'));
        $copy = $this->runCopy($document);

        $this->assertSame('studio-b', $copy->tenant_id);
        $this->assertSame('drive-b', FakeDrive::rootOf(FakeDrive::$files[$copy->drive_file_id]['folder']));
    }

    public function test_la_fattura_segue_lo_stesso_percorso(): void
    {
        $application = $this->application();
        Storage::disk('local')->put('fatture/f1.xml', '<xml/>');

        $expense = app(ExpenseService::class)->create($application, [
            'taxable_amount' => 100, 'vat_amount' => 22, 'total_amount' => 122,
            'disk' => 'local', 'path' => 'fatture/f1.xml', 'original_filename' => 'f1.xml', 'mime_type' => 'application/xml',
        ], $this->admin);
        $copy = $this->runCopy($expense);

        $this->assertSame($this->node(DriveFolderBlueprint::APPLICATION_FATTURE), FakeDrive::$files[$copy->drive_file_id]['folder']);
        $this->actingAs($this->admin)
            ->get(route('grant-applications.expenses.index', $application))
            ->assertInertia(fn ($page) => $page->where('expenses.0.drive_copy.status', DriveCopy::COPIED));

        // Senza file non c'è niente da copiare.
        app(ExpenseService::class)->create($application, ['taxable_amount' => 1], $this->admin);
        $this->assertSame(1, DriveCopy::query()->count());
    }

    public function test_la_riprova_e_riservata_a_chi_scrive_e_non_attraversa_i_clienti(): void
    {
        $document = $this->upload();
        $other = $this->makeClient();
        $clientUser = User::factory()->create([
            'role' => 'client', 'client_id' => $this->client->id, 'must_change_password' => false,
        ]);

        $this->actingAs($this->admin)
            ->post(route('clients.documents.drive-copy', [$other, $document]))->assertNotFound();

        $response = $this->actingAs($clientUser)
            ->post(route('clients.documents.drive-copy', [$this->client, $document]));
        $this->assertContains($response->getStatusCode(), [302, 403, 404]);
        $response->assertSessionMissing('success');
        Queue::assertPushed(CopyFileToDrive::class, 1);
    }

    public function test_i_documenti_gia_in_archivio_si_copiano_solo_con_apply(): void
    {
        config(['services.google_drive.shared_drive_id' => null]);
        $this->upload();
        config(['services.google_drive.shared_drive_id' => 'drive-piattaforma']);

        $this->artisan('fianca:drive-copy-existing')->assertSuccessful();
        Queue::assertNotPushed(CopyFileToDrive::class);

        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();
        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();
        Queue::assertPushed(CopyFileToDrive::class, 1);
    }

    // ------------------------------------------------------------------
    // Togliere la copia quando si elimina in Growth
    // ------------------------------------------------------------------

    private function runRemoval(DriveCopy $copy): DriveCopy
    {
        app()->call([new RemoveFileFromDrive($copy->id), 'handle']);

        return $copy->refresh();
    }

    private function expense(GrantApplication $application, string $name = 'f1.xml'): Expense
    {
        Storage::disk('local')->put('fatture/'.$name, '<xml>'.$name.'</xml>');

        return app(ExpenseService::class)->create($application, [
            'taxable_amount' => 100, 'vat_amount' => 22, 'total_amount' => 122,
            'disk' => 'local', 'path' => 'fatture/'.$name, 'original_filename' => $name, 'mime_type' => 'application/xml',
        ], $this->admin);
    }

    public function test_eliminare_un_documento_toglie_la_copia_senza_aspettare_il_drive(): void
    {
        $document = $this->upload();
        $other = $this->runCopy($this->upload('durc'));
        $copy = $this->runCopy($document);
        FakeDrive::$down = true;

        $this->actingAs($this->admin)
            ->delete(route('clients.documents.destroy', [$this->client, $document]))->assertSessionHas('success');

        $this->assertSoftDeleted($document);
        $this->assertSame(DriveCopy::REMOVING, $copy->refresh()->status);
        Queue::assertPushed(RemoveFileFromDrive::class, 1);

        FakeDrive::$down = false;
        $removed = $copy->drive_file_id;
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copy)->status);
        $this->assertNull($copy->drive_file_id);
        $this->assertSame([$removed], FakeDrive::$trash);
        $this->assertSame([$other->drive_file_id], array_keys(FakeDrive::$files));
        Storage::disk('local')->assertExists($document->path);

        // Rifarlo non tocca altro.
        $this->runRemoval($copy);
        $this->assertCount(1, FakeDrive::$trash);
    }

    public function test_un_originale_arrivato_dal_drive_non_si_tocca_mai(): void
    {
        $document = $this->upload(data: ['drive_file_id' => 'originale-1']);
        $document->delete();
        $this->client->delete();
        $this->artisan('fianca:drive-remove-deleted', ['--apply' => true])->assertSuccessful();

        Queue::assertNotPushed(RemoveFileFromDrive::class);
        $this->assertSame(DriveCopy::FROM_DRIVE, $this->copyOf($document)->status);
        $this->assertSame([], FakeDrive::$trash);
    }

    public function test_eliminato_prima_o_durante_la_copia_non_resta_niente(): void
    {
        // Prima: la copia in coda non parte.
        $waiting = $this->upload();
        $waiting->delete();
        $copy = $this->runCopy($waiting);
        $this->assertSame([], FakeDrive::$files);
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copy)->status);

        // Durante: l'invio arriva in fondo dopo l'eliminazione.
        $document = $this->upload();
        FakeDrive::$during = fn () => $document->delete();
        $copy = $this->runCopy($document);
        $this->assertSame(DriveCopy::REMOVING, $copy->status, 'La copia finita dopo non deve cancellare la richiesta di rimozione.');
        $this->assertCount(1, FakeDrive::$files);
        $this->runRemoval($copy);
        $this->assertSame([], FakeDrive::$files);

        // Interrotta: il file è salito ma Growth non ne sa l'id.
        $document = $this->upload();
        FakeDrive::$during = fn () => throw new RuntimeException('Connessione caduta.');
        try {
            $this->runCopy($document);
            $this->fail('La copia doveva interrompersi.');
        } catch (RuntimeException) {
        }
        $this->assertCount(1, FakeDrive::$files);
        $this->assertNull($this->copyOf($document)->drive_file_id);
        $document->delete();
        $this->runRemoval($this->copyOf($document));
        $this->assertSame([], FakeDrive::$files);
    }

    public function test_copia_e_rimozione_dello_stesso_file_non_girano_insieme(): void
    {
        $copy = (new CopyFileToDrive(7))->middleware()[0];
        $removal = (new RemoveFileFromDrive(7))->middleware()[0];

        $this->assertSame($copy->getLockKey(new CopyFileToDrive(7)), $removal->getLockKey(new RemoveFileFromDrive(7)));
        $this->assertNull($copy->releaseAfter);
        $this->assertSame(60, $removal->releaseAfter, 'La rimozione aspetta, non si scarta.');
        $this->assertLessThan(config('queue.connections.database.retry_after'), (new RemoveFileFromDrive(7))->timeout);
    }

    public function test_un_file_condiviso_resta_finche_serve_a_un_altro_documento(): void
    {
        $first = $this->upload();
        $second = $this->upload('durc');
        $a = $this->runCopy($first);
        $b = $this->runCopy($second);
        // Stesso contenuto nella stessa cartella: `uploadOnce` riusa il file.
        unset(FakeDrive::$files[$b->drive_file_id]);
        $b->update(['drive_file_id' => $a->drive_file_id, 'content_hash' => $a->content_hash]);

        $first->delete();
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($a)->status);
        $this->assertCount(1, FakeDrive::$files);

        $second->delete();
        $this->runRemoval($b->refresh());
        $this->assertSame([], FakeDrive::$files);
    }

    public function test_una_nostra_copia_scelta_dal_drive_passa_al_documento_che_la_usa(): void
    {
        $first = $this->upload();
        $a = $this->runCopy($first);
        $second = $this->upload('durc', ['drive_file_id' => $a->drive_file_id]);

        $first->delete();
        $this->runRemoval($a);
        $b = $this->copyOf($second);
        $this->assertCount(1, FakeDrive::$files);
        $this->assertSame(DriveCopy::COPIED, $b->status);

        $second->delete();
        $this->runRemoval($b->refresh());
        $this->assertSame([], FakeDrive::$files);
    }

    public function test_eliminare_spesa_pratica_o_azienda_toglie_le_copie_giuste(): void
    {
        $application = $this->application();
        $expense = $this->expense($application);
        $kept = $this->expense($application, 'f2.xml');
        $document = $this->upload();
        array_map(fn ($source) => $this->runCopy($source), [$expense, $kept, $document]);
        $status = fn (ClientDocument|Expense $source): string => $this->copyOf($source)->status;

        $expense->delete();
        $this->assertSame([DriveCopy::REMOVING, DriveCopy::COPIED], [$status($expense), $status($kept)]);

        // La pratica porta via le sue fatture, non i documenti dell'azienda.
        $application->delete();
        $this->assertSame([DriveCopy::REMOVING, DriveCopy::COPIED], [$status($kept), $status($document)]);

        $stranger = $this->runCopy($this->upload(client: $this->makeClient()));
        $this->client->delete();
        $this->assertSame(DriveCopy::REMOVING, $status($document));
        $this->assertSame(DriveCopy::COPIED, $stranger->refresh()->status);

        // E i documenti di un'azienda eliminata non si ricopiano.
        $this->artisan('fianca:drive-copy-existing', ['--apply' => true])->assertSuccessful();
        $this->assertSame(DriveCopy::REMOVING, $status($document));
    }

    public function test_ripristinare_rifa_la_copia_e_ferma_la_rimozione(): void
    {
        $document = $this->upload();
        $copy = $this->runCopy($document);
        $this->client->delete();
        $this->client->restore();

        $this->assertSame(DriveCopy::PENDING, $copy->refresh()->status);
        $this->runRemoval($copy);
        $this->assertSame([], FakeDrive::$trash, 'La rimozione rimasta in coda non deve agire.');

        $document->delete();
        $this->runRemoval($copy->refresh());
        $document->restore();
        $this->assertSame(DriveCopy::COPIED, $this->runCopy($document)->status);
        $this->assertCount(1, FakeDrive::$files);
    }

    public function test_un_eliminazione_definitiva_toglie_la_copia(): void
    {
        $document = $this->upload();
        $copy = $this->runCopy($document);
        $document->forceDelete();
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copy)->status);

        // Una riga sparita senza passare dal modello la trova il giro notturno.
        $document = $this->upload();
        $copy = $this->runCopy($document);
        ClientDocument::query()->whereKey($document->id)->toBase()->delete();
        Queue::fake();

        $this->artisan('fianca:drive-remove-deleted')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->artisan('fianca:drive-remove-deleted', ['--apply' => true])->assertSuccessful();
        $this->artisan('fianca:drive-remove-deleted', ['--apply' => true])->assertSuccessful();
        Queue::assertPushed(RemoveFileFromDrive::class, 1);
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copy)->status);
    }

    public function test_una_rimozione_non_riuscita_si_vede_e_si_riprova(): void
    {
        $document = $this->upload();
        $copy = $this->runCopy($document);
        $document->delete();
        FakeDrive::$down = true;
        $job = new RemoveFileFromDrive($copy->id);

        try {
            app()->call([$job, 'handle']);
            $this->fail('Il Drive finto era spento.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }

        $this->actingAs($this->admin);
        $this->get(route('clients.documents.index', $this->client))->assertInertia(fn ($page) => $page
            ->where('driveRemovals.0.title', 'Documento di prova')
            ->where('driveRemovals.0.error', 'Il Drive non risponde.'));
        // Eliminata anche l'azienda, resta visibile nell'elenco dei clienti.
        $this->client->delete();
        DriveCopy::query()->update(['status' => DriveCopy::NOT_REMOVED]);
        $this->get(route('clients.index'))->assertInertia(fn ($page) => $page->has('driveRemovals', 1));

        FakeDrive::$down = false;
        $this->post(route('drive-copies.remove', $copy))->assertSessionHas('success');
        $this->assertSame(DriveCopy::REMOVED, $this->runRemoval($copy->refresh())->status);
        $this->post(route('drive-copies.remove', $copy))->assertNotFound();
    }

    public function test_la_riprova_della_rimozione_rispetta_ruolo_assegnazione_e_studio(): void
    {
        $copy = $this->runCopy($this->upload());
        $copy->update(['status' => DriveCopy::NOT_REMOVED]);

        foreach (['viewer', 'editor', 'client'] as $role) {
            $user = User::factory()->create([
                'role' => $role, 'must_change_password' => false,
                'client_id' => $role === 'client' ? $this->client->id : null,
            ]);
            $this->actingAs($user)->post(route('drive-copies.remove', $copy))->assertSessionMissing('success');
            $role === 'client' || $this->get(route('clients.index'))
                ->assertInertia(fn ($page) => $page->has('driveRemovals', 0));
        }

        $this->studio('studio-b', 'drive-b');
        $stranger = User::factory()->admin()->create(['tenant_id' => 'studio-b', 'must_change_password' => false]);
        $this->actingAs($stranger)->post(route('drive-copies.remove', $copy))->assertNotFound();
        $this->assertSame(DriveCopy::NOT_REMOVED, $copy->refresh()->status);
    }

    public function test_senza_drive_collegato_la_rimozione_lo_dice_e_lo_studio_e_quello_giusto(): void
    {
        $this->studio('studio-b', 'drive-b');
        $document = $this->upload(client: $this->makeClient('studio-b'));
        $copy = $this->runCopy($document);
        app(TenantRuntime::class)->forTenant('studio-b', fn () => $document->delete());

        FakeDrive::$seen = [];
        $this->runRemoval($copy);
        $this->assertSame(['drive-b'], array_unique(FakeDrive::$seen));

        $document = $this->upload();
        $copy = $this->runCopy($document);
        $document->delete();
        config(['services.google_drive.shared_drive_id' => null]);
        $this->app->bind(DriveFolderProvisioner::class);
        $this->expectException(RuntimeException::class);
        $this->runRemoval($copy);
    }

    public function test_verso_google_parte_il_cestino_e_non_l_eliminazione_definitiva(): void
    {
        $sent = [];
        $replies = [
            [200, ['files' => [['id' => 'a']], 'nextPageToken' => 'p2']], [200, ['files' => [['id' => 'b']]]],
            [200, ['id' => 'a']],
            [404, ['error' => ['code' => 404, 'message' => 'File not found', 'errors' => [['reason' => 'notFound']]]]],
            [403, ['error' => ['code' => 403, 'message' => 'No', 'errors' => [['reason' => 'insufficientFilePermissions']]]]],
        ];
        $google = new GoogleClient;
        $google->setAccessToken('finto');
        $google->setHttpClient(new GuzzleClient(['handler' => HandlerStack::create(function ($request) use (&$sent, &$replies) {
            $sent[] = $request;
            [$code, $body] = array_shift($replies);

            return Create::promiseFor(new GuzzleResponse($code, ['Content-Type' => 'application/json'], json_encode($body)));
        })]));
        $uploader = new class(app(GoogleDriveContext::class), new Drive($google)) extends GoogleDriveUploader
        {
            public function __construct(GoogleDriveContext $context, private readonly Drive $fake)
            {
                parent::__construct($context);
            }

            protected function buildDriveClient(string $scope = Drive::DRIVE_FILE): ?Drive
            {
                return $this->fake;
            }
        };

        $this->assertSame(['a', 'b'], $uploader->findByHash(str_repeat('0', 64)));
        $this->assertStringContainsString('driveId=drive-piattaforma', (string) $sent[0]->getUri());
        $this->assertTrue($uploader->trash('a'));
        $this->assertSame('PATCH', $sent[2]->getMethod());
        $this->assertSame(['trashed' => true], json_decode((string) $sent[2]->getBody(), true));
        $this->assertStringContainsString('supportsAllDrives=true', (string) $sent[2]->getUri());
        $this->assertFalse($uploader->trash('sparito'));

        $this->expectExceptionMessage('Gestore dei contenuti');
        $uploader->trash('vietato');
    }
}

/** Il Drive finto: cartelle e file in memoria. */
class FakeDrive
{
    /** @var array<string, array{id: string, name: string, parent: string}> */
    public static array $folders = [];

    /** @var array<string, array{name: string, folder: string, hash: string}> */
    public static array $files = [];

    /** @var array<int, string> */
    public static array $trash = [];

    /** @var array<int, string|null> il Drive condiviso in uso a ogni ricerca */
    public static array $seen = [];

    /** Cosa succede mentre un file sta salendo. */
    public static ?Closure $during = null;

    public static bool $down = false;

    public static function reset(): void
    {
        self::$folders = [];
        self::$files = [];
        self::$trash = [];
        self::$seen = [];
        self::$during = null;
        self::$down = false;
    }

    public static function rootOf(string $id): string
    {
        while (isset(self::$folders[$id])) {
            $id = self::$folders[$id]['parent'];
        }

        return $id;
    }

    public static function assertUp(): void
    {
        self::$down && throw new RuntimeException('Il Drive non risponde.');
    }
}

class FakeProvisioner extends DriveFolderProvisioner
{
    protected function findFolders(string $parentId, string $name): array
    {
        FakeDrive::assertUp();

        return array_values(array_column(array_filter(
            FakeDrive::$folders,
            fn (array $folder): bool => $folder['parent'] === $parentId && $folder['name'] === $name
        ), 'id'));
    }

    protected function createFolder(string $parentId, string $name): string
    {
        $id = 'cartella-'.(count(FakeDrive::$folders) + 1);
        FakeDrive::$folders[$id] = ['id' => $id, 'name' => $name, 'parent' => $parentId];

        return $id;
    }
}

class FakeUploader extends GoogleDriveUploader
{
    public function uploadOnce(string $folderId, string $name, string $content, string $mimeType): string
    {
        FakeDrive::assertUp();
        $id = 'file-'.(count(FakeDrive::$files) + count(FakeDrive::$trash) + 1);
        FakeDrive::$files[$id] = ['name' => $name, 'folder' => $folderId, 'hash' => hash('sha256', $content)];
        [$during, FakeDrive::$during] = [FakeDrive::$during, null];
        $during !== null && $during();

        return $id;
    }

    public function findByHash(string $hash): array
    {
        FakeDrive::assertUp();
        FakeDrive::$seen[] = config('services.google_drive.shared_drive_id');

        return array_keys(array_filter(FakeDrive::$files, fn (array $file): bool => $file['hash'] === $hash));
    }

    public function trash(string $fileId): bool
    {
        FakeDrive::assertUp();

        if (! isset(FakeDrive::$files[$fileId])) {
            return false;
        }

        unset(FakeDrive::$files[$fileId]);
        FakeDrive::$trash[] = $fileId;

        return true;
    }
}
