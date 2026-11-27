<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\ImportBatch;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Documents\ImportBatchService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\ProcurementService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * L'import guidato di una pratica già gestita (§11.4).
 *
 * I passi si calcolano dai dati, non si spuntano; si salva solo la chiusura,
 * con nome e data, e la chiusura conferma insieme gli import ancora in attesa.
 */
class PracticeImportProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create();

        $cliente = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Alfa', 'company_size' => 'micro']);
        $programma = GrantProgram::query()->create(['tenant_id' => 'default', 'name' => 'MiniPIA', 'authority' => 'Regione', 'is_active' => true]);
        $programma->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 1, 'is_active' => true]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $cliente->id,
            'grant_program_id' => $programma->id,
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);
    }

    private function stato(): array
    {
        $props = [];

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.index', $this->pratica))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props']['importProgress'];
            });

        return $props;
    }

    private function passo(array $stato, string $chiave): array
    {
        return collect($stato['steps'])->firstWhere('key', $chiave);
    }

    /**
     * Porta la pratica con tutti i passi fatti, tranne quelli indicati.
     *
     * @param  array<int, string>  $salta
     */
    private function prepara(array $salta = []): ImportBatch
    {
        if (! in_array('domanda', $salta, true)) {
            ClientDocument::query()->create([
                'tenant_id' => 'default',
                'client_id' => $this->pratica->client_id,
                'document_type_id' => DocumentType::query()->where('code', 'domanda_presentata')->value('id'),
                'title' => 'Domanda MiniPIA',
                'version' => 1,
                'is_current' => true,
                'disk' => 'local',
                'path' => 'x/domanda.pdf',
                'original_filename' => 'domanda.pdf',
                'source' => ClientDocument::SOURCE_STAFF,
                'verification_status' => ClientDocument::VERIFICATION_PENDING,
            ]);
        }

        if (! in_array('piano', $salta, true)) {
            app(InvestmentPlanService::class)->createVersion(
                $this->pratica,
                InvestmentPlanVersion::KIND_SUBMITTED,
                [[
                    'grant_expense_category_id' => $this->pratica->program->expenseCategories()->value('id'),
                    'description' => 'Tornio',
                    'planned_amount' => 10000,
                ]],
                $this->admin
            );
        }

        if (! in_array('verifica', $salta, true)) {
            app(ProcurementService::class)->create($this->pratica, [
                'description' => 'Tornio',
                'nature' => ExpenseNature::BeneFisico->value,
            ], $this->admin);
        }

        return app(ImportBatchService::class)->open($this->pratica, ImportBatch::SOURCE_FOLDER, 'C:/prova', $this->admin);
    }

    public function test_una_pratica_vuota_ha_tutti_i_passi_da_fare(): void
    {
        $stato = $this->stato();

        $this->assertSame(0, $stato['completed_steps']);
        $this->assertFalse($stato['can_complete']);
    }

    public function test_i_passi_si_accendono_dai_dati(): void
    {
        $this->prepara();

        $stato = $this->stato();

        $this->assertSame(4, $stato['completed_steps']);
        $this->assertTrue($stato['can_complete']);
        $this->assertSame(1, $stato['pending_batches']);
    }

    public function test_senza_acquisti_la_verifica_non_e_fatta(): void
    {
        $this->prepara(['verifica']);

        /*
         * Coda vuota senza acquisti non è «verificato»: non c'è niente da
         * verificare, e «fatto» sarebbe falso.
         */
        $this->assertFalse($this->passo($this->stato(), 'verifica')['done']);
    }

    public function test_un_import_annullato_non_conta_come_documenti(): void
    {
        $import = $this->prepara();
        app(ImportBatchService::class)->cancel($import, $this->admin);

        $this->assertFalse($this->passo($this->stato(), 'documenti')['done']);
    }

    public function test_la_chiusura_si_rifiuta_finche_manca_un_passo_e_dice_quale(): void
    {
        $this->prepara(['piano']);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.complete', $this->pratica))
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Piano degli investimenti'));

        $this->assertNull($this->pratica->fresh()->import_completed_at);
    }

    public function test_la_chiusura_porta_nome_data_e_conferma_gli_import(): void
    {
        $import = $this->prepara();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.complete', $this->pratica))
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, '1 import confermati'));

        $pratica = $this->pratica->fresh();
        $this->assertNotNull($pratica->import_completed_at);
        $this->assertSame($this->admin->id, $pratica->import_completed_by);

        // Da qui l'import non si annulla più.
        $this->assertSame(ImportBatch::STATUS_CONFIRMED, $import->fresh()->status);
    }

    public function test_non_si_chiude_due_volte(): void
    {
        $this->prepara();

        $this->actingAs($this->admin)->post(route('grant-applications.dossier.import.complete', $this->pratica));

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.import.complete', $this->pratica))
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'già stato chiuso'));
    }

    public function test_chi_legge_non_chiude(): void
    {
        $this->prepara();

        $lettore = User::factory()->viewer()->create();
        $lettore->assignedClients()->attach($this->pratica->client_id);

        $this->actingAs($lettore)
            ->post(route('grant-applications.dossier.import.complete', $this->pratica))
            ->assertForbidden();
    }

    public function test_la_pagina_d_insieme_mostra_solo_le_pratiche_visibili(): void
    {
        $this->prepara();

        $altroCliente = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Beta', 'company_size' => 'micro']);
        GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'grant_program_id' => $this->pratica->grant_program_id,
            'code' => 'PR-ALTRUI',
            'created_by' => $this->admin->id,
        ]);

        $operatore = User::factory()->editor()->create();
        $operatore->assignedClients()->attach($this->pratica->client_id);

        $this->actingAs($operatore)
            ->get(route('grant-applications.imports.overview'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Grants/Imports/Index')
                ->has('applications', 1)
                ->where('applications.0.code', 'PR-1')
                ->where('applications.0.completed_steps', 4));
    }
}
