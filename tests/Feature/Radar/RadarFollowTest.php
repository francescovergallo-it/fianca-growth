<?php

namespace Tests\Feature\Radar;

use App\Models\Client;
use App\Models\GrantProgram;
use App\Models\RadarFollow;
use App\Models\RadarItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * «Segui», la vista per la riunione e l'anteprima delle aziende adatte.
 */
class RadarFollowTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->editor = User::factory()->editor()->create(['must_change_password' => false]);
    }

    /** @param  array<string, mixed>  $extra */
    private function voce(array $extra = []): RadarItem
    {
        return RadarItem::query()->create(array_merge([
            'uid' => uniqid('r', true), 'source_key' => 'gal_magna_grecia', 'source_name' => 'Fonte di prova', 'level' => 'gal',
            'title' => 'Avviso di prova', 'url' => 'https://gal.test/avviso/', 'themes' => ['digitale'], 'category' => 'territorio-jtf',
            'score' => 8, 'status' => RadarItem::STATUS_NEW, 'first_seen_at' => now(), 'deadline_on' => now()->addMonth()->toDateString(),
        ], $extra));
    }

    public function test_seguire_non_crea_il_bando_ne_cartelle_e_non_scarica(): void
    {
        Queue::fake();
        Http::fake();
        $voce = $this->voce();

        $this->actingAs($this->editor)->post(route('radar.follow', $voce), ['stage' => RadarFollow::TO_STUDY, 'note' => 'Sentire l\'ente'])
            ->assertSessionHas('success');

        $this->assertSame([RadarFollow::TO_STUDY, 'Sentire l\'ente', $this->editor->id], array_values(RadarFollow::query()->sole()->only(['stage', 'note', 'decided_by'])));
        $this->assertSame(0, GrantProgram::query()->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_la_riunione_raccoglie_le_scelte_e_la_coda_le_lascia(): void
    {
        $seguito = $this->voce(['title' => 'Seguito']);
        $scartato = $this->voce(['title' => 'Scartato']);
        $this->voce(['title' => 'Nuovo']);

        $this->actingAs($this->editor)->post(route('radar.follow', $seguito), ['stage' => RadarFollow::INTERESTING]);
        $this->actingAs($this->editor)->post(route('radar.discard', $scartato), ['reason' => 'Fuori territorio']);

        $this->get(route('radar.index'))->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.title', 'Nuovo')->where('counts.coda', 1));
        $this->get(route('radar.index', ['view' => 'riunione']))->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.title', 'Seguito'));
        $this->get(route('radar.index', ['view' => 'riunione', 'stage' => RadarFollow::DISCARDED]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.follow.note', 'Fuori territorio'));

        // Annullare lo scarto lo rimette fra quelli da guardare.
        $this->post(route('radar.restore', $scartato));
        $this->get(route('radar.index'))->assertInertia(fn ($page) => $page->has('items.data', 2));

        $this->delete(route('radar.unfollow', $seguito));
        $this->assertSame(0, RadarFollow::query()->count());
    }

    public function test_lo_scarto_vuole_il_motivo(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->editor)->post(route('radar.discard', $voce))->assertSessionHasErrors('reason');
        $this->actingAs($this->editor)->post(route('radar.bulk'), ['action' => 'discard', 'ids' => [$voce->id]])->assertSessionHasErrors('reason');
        // Né si aggira passando da «Segui».
        $this->actingAs($this->editor)->post(route('radar.follow', $voce), ['stage' => RadarFollow::DISCARDED])->assertSessionHasErrors('stage');

        $this->assertNotSame(RadarItem::STATUS_DISCARDED, $voce->fresh()?->status);
    }

    public function test_chi_solo_legge_non_segue(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $voce = $this->voce();

        $this->actingAs($viewer)->post(route('radar.follow', $voce), ['stage' => RadarFollow::INTERESTING])->assertForbidden();
        $this->actingAs($viewer)->delete(route('radar.unfollow', $voce))->assertForbidden();
    }

    public function test_le_scelte_di_un_altro_studio_non_si_vedono(): void
    {
        $voce = $this->voce();
        RadarFollow::query()->withoutGlobalScopes()->insert([
            'tenant_id' => 'altro', 'radar_item_id' => $voce->id, 'stage' => RadarFollow::INTERESTING, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->editor)->get(route('radar.index'))->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.follow', null));
        $this->get(route('radar.index', ['view' => 'riunione']))->assertInertia(fn ($page) => $page->has('items.data', 0));
    }

    public function test_l_anteprima_conta_le_aziende_e_apre_l_elenco(): void
    {
        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $base = ['tenant_id' => 'default', 'province' => 'TA', 'city' => 'Pulsano', 'company_size' => 'micro', 'company_size_computed' => 'micro'];
        Client::query()->create($base + ['company_name' => 'Dentro', 'ateco_code' => '25.62.00']);
        Client::query()->create($base + ['company_name' => 'Senza codice']);
        Client::query()->create($base + ['company_name' => 'Fuori', 'ateco_code' => '56.10.11']);

        $voce = $this->voce(['sheet' => [
            'territorio' => 'Puglia', 'dimensione_impresa' => 'PMI', 'settori_ammessi' => 'ATECO 25', 'regime_aiuto' => 'Regolamento (UE) 651/2014',
            'dotazione_finanziaria' => '12.600.000 €',
        ]]);

        $this->actingAs($admin)->get(route('radar.show', $voce))->assertInertia(fn ($page) => $page
            ->where('fit', ['total' => 3, 'possible' => 2, 'compatible' => 1, 'to_verify' => 1, 'incompatible' => 1])
            ->where('item.budget', '12.600.000 €'));

        $this->get(route('radar.fit', $voce))->assertInertia(fn ($page) => $page->component('Grants/Fit/Index')->has('rows', 3)
            ->where('rows.0.company_name', 'Dentro')->where('rows.1.outcome', 'da_verificare')->where('notice', null));
    }

    public function test_senza_requisiti_letti_nessun_numero(): void
    {
        $this->actingAs($this->editor)->get(route('radar.show', $this->voce()))->assertInertia(fn ($page) => $page->where('fit', null));
    }
}
