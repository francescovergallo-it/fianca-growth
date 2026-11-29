<?php

namespace Tests\Feature\Radar;

use App\Jobs\RadarCollectJob;
use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Models\RadarRun;
use App\Models\User;
use App\Services\Radar\RadarRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Il giro a mano e le scelte su più avvisi alla volta.
 */
class RadarActionsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['must_change_password' => false]);
    }

    private function editor(): User
    {
        return User::factory()->editor()->create(['must_change_password' => false]);
    }

    private function voce(string $titolo): RadarItem
    {
        return RadarItem::query()->create([
            'uid' => uniqid('r', true),
            'source_key' => 'gal',
            'source_name' => 'GAL',
            'title' => $titolo,
            'url' => 'https://gal.test/'.md5($titolo),
            'themes' => ['impianti-macchinari'],
            'score' => 7.0,
            'status' => RadarItem::STATUS_NEW,
        ]);
    }

    // ------------------------------------------------------------------
    // «Fai il giro adesso»
    // ------------------------------------------------------------------

    public function test_l_admin_avvia_il_giro_in_coda(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('radar.run'))->assertSessionHas('success');

        Queue::assertPushed(RadarCollectJob::class, fn (RadarCollectJob $job): bool => $job->requestedBy === $admin->id);
    }

    public function test_chi_non_amministra_non_avvia_il_giro(): void
    {
        Queue::fake();

        $this->actingAs($this->editor())->post(route('radar.run'))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_con_un_giro_in_corso_non_ne_parte_un_secondo(): void
    {
        Queue::fake();
        RadarRun::query()->create(['started_at' => now()->subMinutes(3)]);

        $this->actingAs($this->admin())->post(route('radar.run'))->assertSessionHas('error');

        Queue::assertNothingPushed();
    }

    /**
     * Un giro interrotto da un errore resta senza fine: dopo due ore non
     * blocca più il tasto.
     */
    public function test_un_giro_rimasto_appeso_non_blocca_per_sempre(): void
    {
        Queue::fake();
        RadarRun::query()->create(['started_at' => now()->subHours(3)]);

        $this->actingAs($this->admin())->post(route('radar.run'))->assertSessionHas('success');

        Queue::assertPushed(RadarCollectJob::class);
    }

    public function test_il_blocco_impedisce_due_giri_insieme(): void
    {
        Http::preventStrayRequests();
        config(['radar.sources' => [], 'radar.http.pause_seconds' => 0]);

        $lock = Cache::lock(RadarRunner::LOCK, 60);
        $lock->get();

        try {
            $esito = app(RadarRunner::class)->run(withAi: false);
            $this->assertFalse($esito['started']);
            $this->assertSame(0, RadarRun::query()->count());
        } finally {
            $lock->release();
        }

        $esito = app(RadarRunner::class)->run(withAi: false);
        $this->assertTrue($esito['started']);
        $this->assertNotNull(RadarRun::query()->sole()->finished_at);
    }

    // ------------------------------------------------------------------
    // La selezione
    // ------------------------------------------------------------------

    public function test_l_admin_porta_nel_catalogo_piu_avvisi_insieme(): void
    {
        $a = $this->voce('Bando contributi macchinari A');
        $b = $this->voce('Bando contributi macchinari B');
        $c = $this->voce('Bando contributi macchinari C');

        $this->actingAs($this->admin())
            ->post(route('radar.bulk'), ['action' => 'promote', 'ids' => [$a->id, $b->id]])
            ->assertSessionHas('success');

        $this->assertSame(2, GrantProgram::query()->count());
        $this->assertFalse(GrantProgram::query()->where('is_active', true)->exists());
        $this->assertSame(RadarItem::STATUS_PROMOTED, $a->fresh()?->status);
        $this->assertSame(RadarItem::STATUS_PROMOTED, $b->fresh()?->status);
        // Quello non scelto resta in coda.
        $this->assertSame(RadarItem::STATUS_NEW, $c->fresh()?->status);
    }

    public function test_un_avviso_gia_nel_catalogo_non_blocca_gli_altri(): void
    {
        $admin = $this->admin();
        $gia = $this->voce('Bando gia portato nel catalogo');
        $nuovo = $this->voce('Bando contributi nuovo');

        $this->actingAs($admin)->post(route('radar.bulk'), ['action' => 'promote', 'ids' => [$gia->id]]);

        $this->actingAs($admin)
            ->post(route('radar.bulk'), ['action' => 'promote', 'ids' => [$gia->id, $nuovo->id]])
            ->assertSessionHas('success')
            ->assertSessionHas('error');

        $this->assertSame(2, GrantProgram::query()->count());
        $this->assertSame(RadarItem::STATUS_PROMOTED, $nuovo->fresh()?->status);
    }

    public function test_l_editor_scarta_in_blocco_ma_non_porta_nel_catalogo(): void
    {
        $a = $this->voce('Bando A da scartare');
        $b = $this->voce('Bando B da scartare');
        $editor = $this->editor();

        $this->actingAs($editor)
            ->post(route('radar.bulk'), ['action' => 'promote', 'ids' => [$a->id]])
            ->assertForbidden();
        $this->assertSame(0, GrantProgram::query()->count());

        $this->actingAs($editor)
            ->post(route('radar.bulk'), ['action' => 'discard', 'ids' => [$a->id, $b->id], 'reason' => 'Fuori territorio'])
            ->assertSessionHas('success');

        $this->assertSame('Fuori territorio', $a->fresh()?->discard_reason);
        $this->assertSame(RadarItem::STATUS_DISCARDED, $b->fresh()?->status);
    }

    public function test_la_pagina_dice_se_un_giro_e_in_corso(): void
    {
        RadarRun::query()->create(['started_at' => now()->subMinute()]);

        $this->actingAs($this->admin())->get(route('radar.index'))
            ->assertInertia(fn ($page) => $page->whereNot('runningSince', null)->where('lastRun', null));
    }
}
