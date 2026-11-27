<?php

namespace Tests\Feature\Grants;

use App\Jobs\ImportDriveFolder;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Documents\ImportBatchService;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Tenancy\TenantRuntime;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

/**
 * La scheda «Import» del dossier.
 *
 * Dal Drive l'import si avvia dalla pagina e gira in coda: una cartella con
 * decine di file scadrebbe a metà in una richiesta web. Conferma e
 * annullamento valgono per qualunque import, e solo su quelli della pratica.
 */
class DossierImportPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create();
        $this->pratica = $this->pratica('Alfa S.r.l.', 'PR-1');
    }

    private function pratica(string $azienda, string $codice): GrantApplication
    {
        $cliente = Client::query()->create(['tenant_id' => 'default', 'company_name' => $azienda, 'company_size' => 'micro']);
        $programma = GrantProgram::query()->create(['tenant_id' => 'default', 'name' => 'MiniPIA '.$codice, 'authority' => 'Regione', 'is_active' => true]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $cliente->id,
            'grant_program_id' => $programma->id,
            'code' => $codice,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_il_link_della_cartella_avvia_l_import_in_coda(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.drive', $this->pratica), [
                'folder' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOp?usp=sharing',
            ])
            ->assertSessionHas('success');

        Queue::assertPushed(
            ImportDriveFolder::class,
            fn (ImportDriveFolder $job): bool => $job->folderId === '1AbCdEfGhIjKlMnOp'
                && $job->grantApplicationId === $this->pratica->id
                && $job->userId === $this->admin->id
        );
    }

    public function test_un_link_che_non_e_una_cartella_lo_dice(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.drive', $this->pratica), ['folder' => 'non è un link'])
            ->assertSessionHas('error');

        Queue::assertNothingPushed();
    }

    public function test_chi_legge_non_avvia_import(): void
    {
        Queue::fake();

        $lettore = User::factory()->viewer()->create();
        $lettore->assignedClients()->attach($this->pratica->client_id);

        $this->actingAs($lettore)
            ->post(route('grant-applications.dossier.import.drive', $this->pratica), ['folder' => '1AbCdEfGhIjKlMnOp'])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_il_job_importa_dal_drive_e_registra_l_import(): void
    {
        $browser = Mockery::mock(GoogleDriveBrowser::class);
        $browser->shouldReceive('browse')->andReturn([
            ['id' => 'f1', 'name' => 'Visura camerale.pdf', 'is_folder' => false],
        ]);

        $fetcher = Mockery::mock(GoogleDriveVisuraFetcher::class);
        $fetcher->shouldReceive('fetchDocumentByFileId')->andReturn(['content' => "%PDF-1.4\nprova\n%%EOF\n"]);

        $this->instance(GoogleDriveBrowser::class, $browser);
        $this->instance(GoogleDriveVisuraFetcher::class, $fetcher);

        (new ImportDriveFolder($this->pratica->id, 'CARTELLA', $this->admin->id))
            ->handle(app(DocumentFolderImporter::class), app(TenantRuntime::class));

        $import = ImportBatch::query()->firstOrFail();

        $this->assertSame(ImportBatch::SOURCE_DRIVE, $import->source);
        $this->assertSame($this->admin->id, $import->created_by);
        $this->assertSame(1, ClientDocument::query()->where('import_batch_id', $import->id)->count());
    }

    public function test_la_pagina_elenca_gli_import_e_dice_che_cosa_e_usato(): void
    {
        $import = app(ImportBatchService::class)->open($this->pratica, ImportBatch::SOURCE_FOLDER, 'C:/prova', $this->admin);

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertInertia(fn (Assert $page) => $page
                ->has('imports', 1)
                ->where('imports.0.id', $import->id)
                ->where('imports.0.in_use', 0)
                ->where('imports.0.status', ImportBatch::STATUS_PENDING));
    }

    public function test_conferma_e_annullamento_dalla_pagina(): void
    {
        $import = app(ImportBatchService::class)->open($this->pratica, ImportBatch::SOURCE_FOLDER, 'C:/prova', $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.cancel', [$this->pratica, $import]), ['note' => 'Sbagliata'])
            ->assertSessionHas('success');

        $this->assertSame(ImportBatch::STATUS_CANCELLED, $import->fresh()->status);

        // Annullato non si conferma.
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.confirm', [$this->pratica, $import]))
            ->assertSessionHas('error');
    }

    public function test_l_import_di_un_altra_pratica_non_si_tocca(): void
    {
        $altra = $this->pratica('Beta S.r.l.', 'PR-2');
        $estraneo = app(ImportBatchService::class)->open($altra, ImportBatch::SOURCE_FOLDER, 'C:/altro', $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.cancel', [$this->pratica, $estraneo]))
            ->assertNotFound();

        $this->assertSame(ImportBatch::STATUS_PENDING, $estraneo->fresh()->status);
    }
}
