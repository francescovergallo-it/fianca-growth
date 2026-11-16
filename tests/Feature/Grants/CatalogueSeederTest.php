<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantRuleType;
use App\Enums\ValidationState;
use App\Models\DocumentType;
use App\Models\GrantProgram;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\MiniPiaExampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seeder del catalogo.
 *
 * Due proprietà da garantire, e nessuna delle due è «il seeder funziona»:
 *
 * 1. I dati di esempio non devono poter passare per verificati. Il seeder
 *    MiniPIA contiene percentuali e soglie non controllate su fonte
 *    normativa: se arrivassero a database come «validate», un operatore le
 *    userebbe su una pratica reale in buona fede.
 *
 * 2. Rieseguire un seeder non deve duplicare né sovrascrivere il lavoro di
 *    chi ha corretto i valori a mano.
 */
class CatalogueSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_i_tipi_documento_si_installano_e_rieseguire_non_duplica(): void
    {
        $this->seed(DocumentTypeSeeder::class);
        $first = DocumentType::query()->count();

        $this->assertGreaterThan(0, $first);

        $this->seed(DocumentTypeSeeder::class);

        $this->assertSame($first, DocumentType::query()->count());
    }

    /**
     * Se un operatore corregge i giorni di validità della visura, il seeder
     * non deve riportarli al valore di esempio alla prossima installazione.
     */
    public function test_il_seeder_non_sovrascrive_i_giorni_di_validita_corretti(): void
    {
        $this->seed(DocumentTypeSeeder::class);

        $visura = DocumentType::query()->where('code', 'visura_camerale')->firstOrFail();
        $visura->update(['default_validity_days' => 90]);

        $this->seed(DocumentTypeSeeder::class);

        $this->assertSame(90, $visura->refresh()->default_validity_days);
    }

    public function test_il_bando_di_esempio_nasce_tutto_da_validare(): void
    {
        $this->seed(DocumentTypeSeeder::class);
        $this->seed(MiniPiaExampleSeeder::class);

        $program = GrantProgram::query()->where('slug', 'minipia-esempio')->firstOrFail();
        $program->load(['rules', 'expenseCategories', 'aidIntensities']);

        $this->assertSame(ValidationState::DaValidare, $program->validation_state);
        $this->assertTrue($program->hasUnvalidatedRules());

        foreach ($program->rules as $rule) {
            $this->assertSame(
                ValidationState::DaValidare,
                $rule->validation_state,
                "La regola «{$rule->message}» non deve risultare validata."
            );
        }

        foreach ($program->aidIntensities as $intensity) {
            $this->assertSame(ValidationState::DaValidare, $intensity->validation_state);
        }

        foreach ($program->expenseCategories as $category) {
            $this->assertSame(ValidationState::DaValidare, $category->validation_state);
        }
    }

    /**
     * La regola citata dal committente deve esistere come DATO, non come
     * codice: la percentuale sta in `params`, l'ambito in `scope`.
     */
    public function test_la_soglia_innovazione_marketing_e_un_dato_configurato(): void
    {
        $this->seed(DocumentTypeSeeder::class);
        $this->seed(MiniPiaExampleSeeder::class);

        $program = GrantProgram::query()->where('slug', 'minipia-esempio')->firstOrFail();

        $rule = $program->rules()
            ->where('type', GrantRuleType::MinShare->value)
            ->firstOrFail();

        $this->assertSame(10.0, $rule->param('percent'));
        $this->assertSame('innovazione_marketing', $rule->scopedThresholdGroup());
        $this->assertFalse($rule->isIncomplete());

        // I due capitoli che concorrono alla soglia sono marcati come tali:
        // è questo che rende la regola verificabile senza codice dedicato.
        $contributing = $program->expenseCategories()
            ->where('threshold_group', 'innovazione_marketing')
            ->where('counts_toward_threshold', true)
            ->pluck('code')
            ->all();

        $this->assertEqualsCanonicalizing(['INN', 'MKT'], $contributing);
    }

    public function test_rieseguire_il_bando_di_esempio_non_duplica_le_righe(): void
    {
        $this->seed(DocumentTypeSeeder::class);
        $this->seed(MiniPiaExampleSeeder::class);

        $program = GrantProgram::query()->where('slug', 'minipia-esempio')->firstOrFail();

        $counts = [
            'categories' => $program->expenseCategories()->count(),
            'intensities' => $program->aidIntensities()->count(),
            'rules' => $program->rules()->count(),
            'requirements' => $program->documentRequirements()->count(),
        ];

        $this->seed(MiniPiaExampleSeeder::class);

        $this->assertSame(1, GrantProgram::query()->where('slug', 'minipia-esempio')->count());
        $this->assertSame($counts['categories'], $program->expenseCategories()->count());
        $this->assertSame($counts['intensities'], $program->aidIntensities()->count());
        $this->assertSame($counts['rules'], $program->rules()->count());
        $this->assertSame($counts['requirements'], $program->documentRequirements()->count());
    }

    /**
     * Il bando di esempio non deve finire nel seed di default: in un database
     * reale sarebbe indistinguibile da un bando vero.
     */
    public function test_il_bando_di_esempio_non_e_nel_seed_predefinito(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(
            0,
            GrantProgram::query()->where('slug', 'minipia-esempio')->count(),
            'Il bando di esempio non deve essere installato dal seed predefinito.'
        );

        // I tipi di documento invece servono sempre: non contengono regole.
        $this->assertGreaterThan(0, DocumentType::query()->count());
    }
}
