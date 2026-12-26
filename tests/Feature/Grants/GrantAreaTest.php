<?php

namespace Tests\Feature\Grants;

use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Models\User;
use App\Services\Grants\GrantArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GrantAreaTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $extra */
    private function item(array $extra = []): RadarItem
    {
        return RadarItem::query()->create($extra + [
            'uid' => uniqid('r', true), 'source_key' => 'regione_puglia_feed', 'source_name' => 'Fonte', 'level' => 'regionale',
            'title' => 'Avviso di prova', 'url' => 'https://ente.test/', 'score' => 5, 'status' => RadarItem::STATUS_NEW, 'first_seen_at' => now(),
        ]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function avvisi(): array
    {
        $chamber = ['source_key' => 'cciaa_brindisi_taranto_rss', 'level' => 'camerale'];
        $ministry = ['source_key' => 'mimit_incentivi', 'level' => 'nazionale'];

        return [
            'fonte regionale' => [[], 'Regionale · Puglia'],
            'fonte camerale' => [$chamber, 'Locale · Puglia'],
            'misura dello Stato rilanciata dalla Camera' => [$chamber + ['title' => 'Nuova Sabatini, riapre lo sportello'], 'Nazionale'],
            'programma europeo rilanciato dalla Camera' => [$chamber + ['title' => 'Horizon Europe: bando per le PMI'], 'Europeo'],
            'fonte nazionale' => [$ministry, 'Nazionale'],
            'misura dello Stato per un territorio' => [$ministry + ['title' => 'Fondo per l\'area di Taranto'], 'Regionale · Puglia'],
            'la scheda vale più della fonte' => [$ministry + ['sheet' => ['territorio' => 'Regioni Basilicata e Calabria']], 'Regionale · Basilicata, Calabria'],
            'nazionale con una riserva' => [$ministry + ['sheet' => ['territorio' => 'Programmi da realizzare nel territorio nazionale; riserva del 40% per le regioni Abruzzo, Puglia e Sicilia']], 'Nazionale'],
            'riserva senza dire territorio nazionale' => [$ministry + ['sheet' => ['territorio' => 'Italia, con riserva per la Calabria']], 'Nazionale'],
            'regionale con una riserva' => [['sheet' => ['territorio' => 'Puglia, riserva per i comuni di Taranto']], 'Regionale · Puglia'],
            'fondi europei gestiti dalla regione' => [['title' => 'PR FESR 2021-2027, approvato dall\'Unione europea'], 'Regionale · Puglia'],
            'fonte non più in elenco' => [['source_key' => 'sparita'], 'Regionale'],
        ];
    }

    /** @param  array<string, mixed>  $extra */
    #[DataProvider('avvisi')]
    public function test_dove_vale_un_avviso(array $extra, string $expected): void
    {
        $area = app(GrantArea::class);

        $this->assertSame($expected, $area->label($area->ofRadarItem($this->item($extra))));
    }

    public function test_del_bando_conta_prima_quello_che_e_scritto(): void
    {
        $area = app(GrantArea::class);
        $of = fn (array $data): string => $area->label($area->ofProgram(new GrantProgram($data)));

        $this->assertSame('Locale · Puglia', $of(['name' => 'Misura', 'territory_level' => 'comunale', 'territory' => 'Comune di Taranto']));
        $this->assertSame('Europeo', $of(['name' => 'Misura', 'territory_level' => 'europeo']));
        $this->assertSame('Regionale · Toscana', $of(['name' => 'Misura', 'funding_entity' => 'Regione Toscana']));
        $this->assertSame('Nazionale', $of(['name' => 'Misura', 'territory' => 'Tutto il territorio nazionale']));
        $this->assertSame('Ambito da indicare', $of(['name' => 'Misura', 'funding_entity' => 'Ente di prova']));
    }

    public function test_il_radar_si_filtra_per_ambito_e_regione(): void
    {
        $this->item();
        $this->item(['sheet' => ['territorio' => 'Basilicata']]);
        $this->item(['source_key' => 'mimit_incentivi', 'level' => 'nazionale']);
        $this->item(['status' => RadarItem::STATUS_EXPIRED]);
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get(route('radar.index', ['scope' => 'regionale']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('items.data', 2)->where('areas.scopes', ['regionale' => 2, 'nazionale' => 1])->where('areas.regions', ['Basilicata' => 1, 'Puglia' => 1]));
        $this->get(route('radar.index', ['region' => 'Basilicata']))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('items.data', 1)->where('items.data.0.area', 'Regionale · Basilicata'));
        $this->get(route('radar.index', ['scope' => 'europeo']))->assertInertia(fn (AssertableInertia $page) => $page->has('items.data', 0));
        $this->get(route('radar.index', ['scope' => 'inventato', 'region' => 'Atlantide']))->assertInertia(fn (AssertableInertia $page) => $page->has('items.data', 3));
    }

    public function test_il_catalogo_si_filtra_allo_stesso_modo(): void
    {
        GrantProgram::factory()->create(['name' => 'Bando uno', 'territory' => 'Puglia', 'territory_level' => 'regionale', 'funding_entity' => 'Ente']);
        GrantProgram::factory()->create(['name' => 'Bando due', 'territory' => null, 'territory_level' => 'nazionale', 'funding_entity' => 'Ente']);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))->get(route('grant-programs.index', ['scope' => 'regionale', 'region' => 'Puglia']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('programs.data', 1)->where('programs.data.0.area', 'Regionale · Puglia')->where('filters.region', 'Puglia'));
    }
}
