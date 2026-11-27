<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ValidationState;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * La pagina delle tolleranze.
 *
 * Nessun valore di partenza, ogni riga nasce da validare e porta la fonte; la
 * scrive l'amministrazione, perché una soglia sbagliata non si vede: fa
 * sparire gli avvisi.
 */
class TolerancePageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->admin()->create();
    }

    public function test_senza_righe_la_pagina_lo_dice_e_non_ce_ne_sono(): void
    {
        $this->assertSame(0, ToleranceRule::query()->count());

        $this->actingAs($this->admin)
            ->get(route('taxonomy.tolerances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Taxonomy/Tolerances')->has('rules', 0));
    }

    public function test_una_riga_nasce_da_validare_e_vuole_la_fonte(): void
    {
        $this->actingAs($this->admin)
            ->post(route('taxonomy.tolerances.store'), [
                'comparison' => 'importo_assoluto',
                'amount_threshold' => 100,
                'severity' => 'warning',
            ])
            ->assertSessionHasErrors('note');

        $this->actingAs($this->admin)
            ->post(route('taxonomy.tolerances.store'), [
                'comparison' => 'importo_assoluto',
                'amount_threshold' => 100,
                'severity' => 'warning',
                'note' => 'Decisione dello studio, riunione del 26/11',
            ])
            ->assertSessionHas('success');

        $riga = ToleranceRule::query()->firstOrFail();
        $this->assertSame(ValidationState::DaValidare, $riga->validation_state);
        $this->assertTrue($riga->accepts(1000, 1100));
        $this->assertFalse($riga->accepts(1000, 1101));
    }

    public function test_la_soglia_scelta_e_obbligatoria(): void
    {
        $this->actingAs($this->admin)
            ->post(route('taxonomy.tolerances.store'), [
                'comparison' => 'percentuale',
                'severity' => 'warning',
                'note' => 'Prova',
            ])
            ->assertSessionHasErrors('percent_threshold');
    }

    public function test_la_sottocategoria_porta_con_se_la_sua_categoria(): void
    {
        $tassonomia = app(ExpenseTaxonomyService::class);
        $categoria = $tassonomia->upsertCategory(['name' => 'Hardware']);
        $altra = $tassonomia->upsertCategory(['name' => 'Opere']);
        $sotto = $tassonomia->upsertSubcategory($categoria, ['name' => 'Computer', 'nature' => ExpenseNature::BeneFisico->value]);

        $this->actingAs($this->admin)->post(route('taxonomy.tolerances.store'), [
            'expense_taxonomy_category_id' => $altra->id,
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'comparison' => 'importo_assoluto',
            'amount_threshold' => 50,
            'severity' => 'info',
            'note' => 'Prova',
        ]);

        // Una riga con categoria e sottocategoria discordi non si applicherebbe mai.
        $this->assertSame($categoria->id, ToleranceRule::query()->firstOrFail()->expense_taxonomy_category_id);
    }

    public function test_chi_non_amministra_legge_ma_non_scrive(): void
    {
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)
            ->get(route('taxonomy.tolerances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.update', false));

        $this->actingAs($editor)
            ->post(route('taxonomy.tolerances.store'), [
                'comparison' => 'importo_assoluto',
                'amount_threshold' => 100,
                'severity' => 'warning',
                'note' => 'Prova',
            ])
            ->assertForbidden();

        $this->assertSame(0, ToleranceRule::query()->count());
    }

    public function test_sul_censimento_chi_non_amministra_riceve_403_e_non_500(): void
    {
        /*
         * Fino al 27/11/2026 queste rotte chiamavano `update` sul bando con la
         * sola classe: per un editor era un errore del server, non un «non hai
         * il permesso». Con l'admin non si vedeva.
         */
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)
            ->post(route('taxonomy.validate'), ['type' => 'category', 'id' => 1])
            ->assertForbidden();

        $this->actingAs($editor)
            ->post(route('taxonomy.merge'), [])
            ->assertForbidden();
    }

    public function test_validare_e_disattivare(): void
    {
        $riga = ToleranceRule::query()->create([
            'comparison' => 'importo_assoluto',
            'amount_threshold' => 100,
            'severity' => 'warning',
            'is_active' => true,
            'validation_state' => ValidationState::DaValidare,
        ]);

        $this->actingAs($this->admin)->post(route('taxonomy.tolerances.validate', $riga));
        $this->assertSame(ValidationState::Validata, $riga->fresh()->validation_state);
        $this->assertSame($this->admin->id, $riga->fresh()->validated_by);

        $this->actingAs($this->admin)->post(route('taxonomy.tolerances.toggle', $riga));
        $this->assertFalse($riga->fresh()->is_active);
    }
}
