<?php

namespace Tests\Feature\Grants;

use App\Jobs\ProcessDocumentIntake;
use App\Models\Client;
use App\Models\DocumentIntake;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\ImportBatchService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * La scheda «Import» del dossier.
 *
 * Dal Drive si passa da «Documenti da riconoscere»: in archivio non entra
 * niente senza conferma (vedi DocumentIntakeTest). Conferma e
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

    public function test_il_link_della_cartella_apre_un_lotto_da_confermare(): void
    {
        Queue::fake();
        config([
            'services.google_drive.shared_drive_id' => 'drive-di-prova',
            'services.google_drive.service_account_credentials' => 'finto.json',
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.drive', $this->pratica), [
                'folder' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOp?usp=sharing',
            ])
            ->assertRedirect();

        $lotto = DocumentIntake::query()->sole();
        $this->assertSame('1AbCdEfGhIjKlMnOp', $lotto->drive_folder_id);
        $this->assertSame($this->pratica->id, $lotto->grant_application_id);
        $this->assertSame($this->admin->id, $lotto->created_by);
        Queue::assertPushed(ProcessDocumentIntake::class, fn (ProcessDocumentIntake $job): bool => $job->intakeId === $lotto->id);
    }

    public function test_il_riquadro_del_drive_c_e_solo_se_il_drive_e_collegato(): void
    {
        $shows = fn (bool $drive) => fn (Assert $page) => $page->where('drive', $drive);
        $this->actingAs($this->admin);

        config(['services.google_drive.shared_drive_id' => null, 'services.google_drive.service_account_credentials' => null]);
        $this->get(route('grant-applications.dossier.index', $this->pratica))->assertInertia($shows(false));
        $this->get(route('document-intakes.index'))->assertInertia($shows(false));

        // La copia dei documenti dei clienti sul Drive resta spenta: leggere una cartella non la richiede.
        config(['services.google_drive.shared_drive_id' => 'drive-di-prova', 'services.google_drive.service_account_credentials' => 'finto.json']);
        $this->get(route('grant-applications.dossier.index', $this->pratica))->assertInertia($shows(true));
        $this->get(route('document-intakes.index'))->assertInertia($shows(true));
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
