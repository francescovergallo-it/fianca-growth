<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * A chi va ogni bando quando i cataloghi si separano.
 */
class SeparateCatalogueMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function owners(): array
    {
        $migration = require database_path('migrations/2026_12_22_200000_separate_grant_catalogue_by_tenant.php');

        return (new ReflectionMethod($migration, 'owners'))->invoke($migration);
    }

    private function pratica(GrantProgram $bando, string $studio): void
    {
        $client = Client::withoutTenancy()->create(['tenant_id' => $studio, 'company_name' => 'Azienda '.$studio, 'company_size' => 'micro']);
        GrantApplication::withoutTenancy()->create(['tenant_id' => $studio, 'client_id' => $client->id, 'grant_program_id' => $bando->id, 'status' => 'richiesta']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);
    }

    public function test_il_bando_va_a_chi_lo_usa_poi_a_chi_lo_ha_scritto_poi_allo_studio_di_partenza(): void
    {
        $autore = User::factory()->admin()->create(['tenant_id' => 'studio-b']);
        $usato = GrantProgram::factory()->create();
        $scritto = GrantProgram::factory()->create(['created_by' => $autore->id]);
        $orfano = GrantProgram::factory()->create();
        $this->pratica($usato, 'studio-b');

        $this->assertSame(
            [$usato->id => 'studio-b', $scritto->id => 'studio-b', $orfano->id => 'default'],
            $this->owners()
        );
    }

    public function test_un_bando_usato_da_due_studi_ferma_la_migrazione(): void
    {
        $bando = GrantProgram::factory()->create();
        $this->pratica($bando, 'default');
        $this->pratica($bando, 'studio-b');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Bandi usati da più studi: #'.$bando->id);
        $this->owners();
    }
}
