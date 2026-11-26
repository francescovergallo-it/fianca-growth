<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Models\Client;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantExpenseCategory;
use App\Models\GrantExpenseCategoryMapping;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * La pagina del censimento: chi la vede, chi la scrive, cosa dichiara.
 *
 * Il catalogo lo **scrive l'amministrazione** e lo consulta tutto il
 * personale: è la stessa scelta già fatta per il catalogo dei bandi, e per lo
 * stesso motivo — una sottocategoria classificata male, o un'ammissibilità
 * sbagliata, non si vede subito, si vede in rendicontazione su tutte le
 * pratiche collegate insieme.
 */
class TaxonomyPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->editor = User::factory()->editor()->create();
    }

    private function categoria(string $nome = 'Hardware'): ExpenseTaxonomyCategory
    {
        return app(ExpenseTaxonomyService::class)->upsertCategory(['name' => $nome]);
    }

    private function capitolo(): GrantExpenseCategory
    {
        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        return GrantExpenseCategory::query()->create([
            'grant_program_id' => $programma->id,
            'code' => 'macchinari',
            'name' => 'Macchinari, impianti e attrezzature',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------
    // Accesso
    // ------------------------------------------------------------------

    public function test_la_pagina_si_apre_e_dichiara_le_voci_da_validare(): void
    {
        $categoria = $this->categoria();
        app(ExpenseTaxonomyService::class)->upsertSubcategory($categoria, [
            'name' => 'Computer',
            'nature' => ExpenseNature::BeneFisico->value,
        ]);

        $risposta = $this->actingAs($this->admin)->get(route('taxonomy.index'));

        $risposta->assertOk();

        $props = $risposta->viewData('page')['props'];

        /*
         * Il conteggio sta in pagina perché non si possa non vederlo: un
         * catalogo con metà delle voci da validare, usato come se fosse
         * completo, è il modo in cui una classificazione sbagliata entra in
         * rendicontazione.
         */
        $this->assertSame(1, $props['pending_validation']['categories']);
        $this->assertSame(1, $props['pending_validation']['subcategories']);
        $this->assertCount(1, $props['tree']);
    }

    public function test_il_personale_consulta_ma_non_scrive(): void
    {
        $risposta = $this->actingAs($this->editor)->get(route('taxonomy.index'));

        $risposta->assertOk();
        $this->assertFalse($risposta->viewData('page')['props']['can']['manage']);

        // E il divieto non è solo un pulsante nascosto: la rotta rifiuta.
        $this->actingAs($this->editor)
            ->post(route('taxonomy.categories.store'), ['name' => 'Di nascosto'])
            ->assertForbidden();

        $this->assertSame(0, ExpenseTaxonomyCategory::query()->count());
    }

    public function test_il_cliente_non_vede_il_censimento(): void
    {
        $cliente = User::factory()->clientUser(
            Client::query()->create([
                'tenant_id' => 'default',
                'company_name' => 'Alfa S.r.l.',
                'company_size' => 'micro',
            ])->id
        )->create(['must_change_password' => false]);

        $this->actingAs($cliente)->get(route('taxonomy.index'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Scrittura
    // ------------------------------------------------------------------

    public function test_l_amministrazione_aggiunge_categorie_e_sottocategorie(): void
    {
        $this->actingAs($this->admin)
            ->post(route('taxonomy.categories.store'), ['name' => 'Opere murarie e assimilate'])
            ->assertRedirect();

        $categoria = ExpenseTaxonomyCategory::query()->first();
        $this->assertNotNull($categoria);

        $this->actingAs($this->admin)
            ->post(route('taxonomy.subcategories.store', $categoria->id), [
                'name' => 'Vetrate divisorie',
                'nature' => ExpenseNature::Opera->value,
                'potential_technical_requirements' => 'SCIA (possibile)',
            ])
            ->assertRedirect();

        $sotto = ExpenseTaxonomySubcategory::query()->first();

        $this->assertNotNull($sotto);
        $this->assertSame(ExpenseNature::Opera, $sotto->nature);
        $this->assertSame(['SCIA (possibile)'], $sotto->potentialTechnicalRequirements());

        // Scrivere non è validare: resta da validare anche se la scrive
        // l'amministrazione.
        $this->assertSame('da_validare', $sotto->validation_state?->value);
    }

    public function test_l_ammissibilita_senza_risposta_viene_rifiutata(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria();

        $risposta = $this->actingAs($this->admin)->post(route('taxonomy.eligibility.store'), [
            'grant_expense_category_id' => $capitolo->id,
            'expense_taxonomy_category_id' => $categoria->id,
            // is_eligible mancante di proposito
        ]);

        /*
         * Obbligatoria: «vuoto» non deve poter diventare «ammissibile», né
         * dal foglio né dal modulo.
         */
        $risposta->assertSessionHasErrors('is_eligible');
        $this->assertSame(0, GrantExpenseCategoryMapping::query()->count());
    }

    public function test_la_validazione_e_un_atto_separato_con_nome_e_data(): void
    {
        $categoria = $this->categoria();

        $this->actingAs($this->admin)->post(route('taxonomy.validate'), [
            'type' => 'category',
            'id' => $categoria->id,
        ])->assertRedirect();

        $categoria->refresh();

        $this->assertSame('validata', $categoria->validation_state?->value);
        $this->assertSame($this->admin->id, $categoria->validated_by);
        $this->assertNotNull($categoria->validated_at);
    }

    // ------------------------------------------------------------------
    // Il foglio dalla pagina
    // ------------------------------------------------------------------

    public function test_il_foglio_si_scarica(): void
    {
        $this->categoria();

        $risposta = $this->actingAs($this->admin)->get(route('taxonomy.sheet.export'));

        $risposta->assertOk();
        $risposta->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );
    }

    public function test_la_prova_a_vuoto_dalla_pagina_non_scrive(): void
    {
        $file = $this->foglioMinimo();

        $risposta = $this->actingAs($this->admin)->post(route('taxonomy.sheet.import'), [
            'file' => new UploadedFile($file, 'censimento.xlsx', null, null, true),
            'dry_run' => true,
        ]);

        $risposta->assertRedirect();

        $this->assertSame(0, ExpenseTaxonomySubcategory::query()->count());
        $this->assertStringContainsString(
            'PROVA A VUOTO',
            (string) session('success')
        );

        @unlink($file);
    }

    public function test_i_problemi_dell_import_tornano_in_pagina(): void
    {
        $capitolo = $this->capitolo();

        $file = $this->foglioMinimo([
            ['Bando', 'Capitolo di spesa del bando', 'Categoria (codice)', 'Ammissibile'],
            ['MiniPIA', $capitolo->name, 'hardware', ''],
        ]);

        $this->actingAs($this->admin)->post(route('taxonomy.sheet.import'), [
            'file' => new UploadedFile($file, 'censimento.xlsx', null, null, true),
        ]);

        $problemi = session('import_problems');

        /*
         * Tornano tutti e non i primi tre: sono le righe su cui c'era
         * qualcosa da guardare, e troncarle nasconde esattamente quello che
         * serve per correggere il foglio.
         */
        $this->assertNotEmpty($problemi);
        $this->assertStringContainsString('Vuoto non vuol dire ammissibile', implode(' ', $problemi));

        @unlink($file);
    }

    // ------------------------------------------------------------------
    // La ricerca per la classificazione
    // ------------------------------------------------------------------

    public function test_la_ricerca_con_un_bando_porta_l_ammissibilita(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria();

        $sotto = app(ExpenseTaxonomyService::class)->upsertSubcategory($categoria, [
            'name' => 'Computer',
            'nature' => ExpenseNature::BeneFisico->value,
        ]);

        $risposta = $this->actingAs($this->admin)->getJson(route('taxonomy.search', [
            'q' => 'Computer',
            'program' => $capitolo->grant_program_id,
        ]));

        $risposta->assertOk();

        $risultati = $risposta->json('results');

        /*
         * Senza l'ammissibilità accanto, la ricerca risponderebbe «esiste
         * questa sottocategoria» e chi classifica la userebbe credendo che sia
         * anche ammissibile.
         */
        $this->assertCount(1, $risultati);
        $this->assertSame('unknown', $risultati[0]['eligibility']['status']);
    }

    /**
     * @param  array<int, array<int, string>>|null  $ammissibilita
     */
    private function foglioMinimo(?array $ammissibilita = null): string
    {
        $libro = new Spreadsheet;

        $foglio = $libro->getActiveSheet();
        $foglio->setTitle('Tassonomia');
        $foglio->fromArray([
            ['Categoria', 'Sottocategoria', 'Natura'],
            ['Hardware', 'Computer', 'bene_fisico'],
        ], null, 'A1');

        if ($ammissibilita !== null) {
            $secondo = $libro->createSheet();
            $secondo->setTitle('Ammissibilità');
            $secondo->fromArray($ammissibilita, null, 'A1');
        }

        $file = sys_get_temp_dir().'/censimento-'.uniqid().'.xlsx';

        (new Xlsx($libro))->save($file);

        return $file;
    }
}
