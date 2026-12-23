<?php

namespace Tests\Feature\Drive;

use App\Enums\GrantPhase;
use App\Jobs\CopyFileToDrive;
use App\Jobs\ProvisionDriveFolders;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\DriveCopy;
use App\Models\DriveFolder;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Drive\DriveCopyService;
use App\Services\Drive\DriveFolderBlueprint;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Drive\GoogleDriveUploader;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantRuntime;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
}

/** Il Drive finto: cartelle e file in memoria. */
class FakeDrive
{
    /** @var array<string, array{id: string, name: string, parent: string}> */
    public static array $folders = [];

    /** @var array<string, array{name: string, folder: string, hash: string}> */
    public static array $files = [];

    public static bool $down = false;

    public static function reset(): void
    {
        self::$folders = [];
        self::$files = [];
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
        $id = 'file-'.(count(FakeDrive::$files) + 1);
        FakeDrive::$files[$id] = ['name' => $name, 'folder' => $folderId, 'hash' => hash('sha256', $content)];

        return $id;
    }
}
