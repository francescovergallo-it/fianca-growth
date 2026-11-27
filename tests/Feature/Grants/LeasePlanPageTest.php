<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\LeaseInstalment;
use App\Models\Procurement;
use App\Models\User;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Il piano canoni del leasing, dalla scheda dell'acquisto.
 *
 * Due atti distinti: registrare il piano dal contratto, e decidere
 * l'ammissibilità canone per canone — che non si assume, e quando è «no»
 * porta il motivo.
 */
class LeasePlanPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->pratica = $this->pratica('Alfa', 'PR-1');
    }

    private function pratica(string $azienda, string $codice): GrantApplication
    {
        $cliente = Client::query()->create(['tenant_id' => 'default', 'company_name' => $azienda, 'company_size' => 'micro']);
        $programma = GrantProgram::query()->create(['tenant_id' => 'default', 'name' => 'Bando '.$codice, 'authority' => 'Regione', 'is_active' => true]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $cliente->id,
            'grant_program_id' => $programma->id,
            'code' => $codice,
            'created_by' => $this->admin->id,
        ]);
    }

    private function acquisto(GrantApplication $pratica, ExpenseNature $natura = ExpenseNature::Leasing): Procurement
    {
        return app(ProcurementService::class)->create($pratica, [
            'description' => 'Macchinario in leasing',
            'nature' => $natura->value,
        ], $this->admin);
    }

    private function righe(int $quante = 3): array
    {
        return collect(range(1, $quante))->map(fn (int $n): array => [
            'number' => $n,
            'due_date' => sprintf('2027-%02d-01', $n),
            'amount' => 1000,
        ])->all();
    }

    public function test_il_piano_si_registra_e_dichiara_se_manca_il_contratto(): void
    {
        $acquisto = $this->acquisto($this->pratica);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$this->pratica, $acquisto]), ['rows' => $this->righe()])
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'SENZA il contratto'));

        $this->assertSame(3, LeaseInstalment::query()->where('procurement_id', $acquisto->id)->count());

        // L'ammissibilità non si assume.
        $this->assertSame(3, LeaseInstalment::query()->whereNull('is_eligible')->count());
    }

    public function test_su_un_acquisto_non_in_leasing_non_si_registra(): void
    {
        $acquisto = $this->acquisto($this->pratica, ExpenseNature::BeneFisico);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$this->pratica, $acquisto]), ['rows' => $this->righe()])
            ->assertSessionHas('error');

        $this->assertSame(0, LeaseInstalment::query()->count());
    }

    public function test_due_canoni_con_lo_stesso_numero_non_passano(): void
    {
        $acquisto = $this->acquisto($this->pratica);
        $righe = $this->righe(2);
        $righe[1]['number'] = 1;

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$this->pratica, $acquisto]), ['rows' => $righe])
            ->assertSessionHasErrors('rows.0.number');
    }

    public function test_un_canone_non_ammissibile_vuole_il_motivo(): void
    {
        $acquisto = $this->acquisto($this->pratica);
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$this->pratica, $acquisto]), ['rows' => $this->righe(1)]);

        $canone = LeaseInstalment::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.eligibility', [$this->pratica, $canone]), ['is_eligible' => false])
            ->assertSessionHasErrors('eligibility_note');

        $this->assertNull($canone->fresh()->is_eligible);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.eligibility', [$this->pratica, $canone]), [
                'is_eligible' => false,
                'eligibility_note' => 'Quota interessi',
            ])
            ->assertSessionHas('success');

        $this->assertFalse($canone->fresh()->is_eligible);

        // E si può tornare a «da decidere».
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.eligibility', [$this->pratica, $canone]), ['is_eligible' => null])
            ->assertSessionHas('success');

        $this->assertNull($canone->fresh()->is_eligible);
    }

    public function test_il_canone_di_un_altra_pratica_non_si_tocca(): void
    {
        $altra = $this->pratica('Beta', 'PR-2');
        $acquisto = $this->acquisto($altra);
        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$altra, $acquisto]), ['rows' => $this->righe(1)]);

        $canone = LeaseInstalment::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.eligibility', [$this->pratica, $canone]), ['is_eligible' => true])
            ->assertNotFound();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.lease.store', [$this->pratica, $acquisto]), ['rows' => $this->righe(1)])
            ->assertNotFound();
    }
}
