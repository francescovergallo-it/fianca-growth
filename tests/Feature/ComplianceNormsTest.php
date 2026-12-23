<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ComplianceStatus;
use App\Models\NormativeReference;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\NormativeReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * L'elenco comune delle norme e quelle che ogni studio aggiunge per sé.
 */
class ComplianceNormsTest extends TestCase
{
    use RefreshDatabase;

    public function test_l_elenco_si_carica_e_si_rilancia_senza_doppioni(): void
    {
        $this->seed(NormativeReferenceSeeder::class);
        $this->norma('studio-a', 'GDPR', 'Nota interna sul GDPR');
        NormativeReference::query()->where('tenant_id', '*')->where('code', 'GDPR')->update(['name' => 'Vecchio nome']);
        $this->seed(NormativeReferenceSeeder::class);

        $comuni = NormativeReference::query()->where('tenant_id', NormativeReference::PLATFORM)->get();

        $this->assertCount(25, $comuni);
        $this->assertCount(10, $comuni->where('is_mandatory', true));
        $this->assertTrue($comuni->every(fn (NormativeReference $n): bool => filled($n->applies_to)));
        $this->assertSame('Reg. UE 2016/679 - Protezione dei dati personali', $comuni->firstWhere('code', 'GDPR')?->name);
        $this->assertDatabaseHas('normative_references', ['tenant_id' => 'studio-a', 'name' => 'Nota interna sul GDPR']);
    }

    public function test_la_pagina_mostra_obbligo_e_condizione_qualunque_sia_il_settore(): void
    {
        $this->seed(NormativeReferenceSeeder::class);
        [$user, $project] = $this->studio('studio-a');
        $project->client?->update(['sector' => 'Un settore scritto a mano']);

        $this->actingAs($user)->get(route('projects.compliance.index', $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Compliance/Index')
                ->has('norms', 25)
                ->where('norms.0.code', 'ART_2086_CC')
                ->where('norms.0.is_mandatory', true)
                ->where('norms.0.applies_to', 'Società e imprese collettive')
                ->where('norms.0.is_custom', false)
                ->where('norms.10.is_mandatory', false));
    }

    public function test_una_norma_aggiunta_a_mano_la_vede_solo_il_suo_studio(): void
    {
        $this->seed(NormativeReferenceSeeder::class);
        [$userA, $projectA] = $this->studio('studio-a');
        [$userB, $projectB] = $this->studio('studio-b');

        $dati = ['status' => 'partial', 'custom_norm_code' => 'INTERNA', 'custom_norm_name' => 'Regola interna A'];
        $this->actingAs($userA)->post(route('projects.compliance.store', $projectA), $dati)->assertSessionHasNoErrors();

        $norma = NormativeReference::query()->where('code', 'INTERNA')->sole();
        $this->assertSame('studio-a', $norma->tenant_id);

        $this->actingAs($userA)->get(route('projects.compliance.index', $projectA))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('norms', 26));
        $this->actingAs($userB)->get(route('projects.compliance.index', $projectB))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('norms', 25));

        // Nemmeno indicandone il numero a mano.
        $this->actingAs($userB)->post(route('projects.compliance.store', $projectB), [
            'status' => 'partial', 'normative_id' => $norma->id,
        ])->assertSessionHasErrors('normative_id');

        // Lo stesso codice nell'altro studio è un'altra norma.
        $this->actingAs($userB)->post(route('projects.compliance.store', $projectB), [
            ...$dati, 'custom_norm_name' => 'Regola interna B',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, NormativeReference::query()->where('code', 'INTERNA')->count());
    }

    public function test_scrivere_a_mano_un_codice_comune_usa_la_norma_comune(): void
    {
        $this->seed(NormativeReferenceSeeder::class);
        [$user, $project] = $this->studio('studio-a');

        $this->actingAs($user)->post(route('projects.compliance.store', $project), [
            'status' => 'compliant', 'custom_norm_code' => 'GDPR', 'custom_norm_name' => 'Privacy',
        ])->assertSessionHasNoErrors();

        $comune = NormativeReference::query()->where('code', 'GDPR')->sole();
        $this->assertSame($comune->id, (int) ComplianceStatus::query()->sole()->normative_id);
    }

    private function norma(string $tenant, string $code, string $name): NormativeReference
    {
        return NormativeReference::query()->create([
            'tenant_id' => $tenant, 'code' => $code, 'name' => $name, 'category' => 'altro',
        ]);
    }

    /** @return array{User, Project} */
    private function studio(string $id): array
    {
        Tenant::query()->create(['id' => $id, 'name' => $id]);
        $user = User::factory()->admin()->create(['tenant_id' => $id]);
        $client = Client::query()->create(['tenant_id' => $id, 'company_name' => 'Azienda '.$id, 'company_size' => 'micro']);
        $project = Project::query()->create(['tenant_id' => $id, 'client_id' => $client->id, 'name' => 'Commessa '.$id]);

        return [$user, $project];
    }
}
