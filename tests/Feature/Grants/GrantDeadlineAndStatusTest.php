<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use App\Mail\AlertDigestMail;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientUserAssignment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use App\Models\RadarItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Radar\RadarPromotionService;
use App\Services\Radar\RadarScoring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

/**
 * Scadenza e stato dei bandi: ciò che non si sa si dice, le date lavorano da
 * sole, la scelta di una persona non viene sovrascritta.
 */
class GrantDeadlineAndStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['fianca.tenancy_enforced' => true]);
        Carbon::setTestNow(Carbon::parse('2027-03-10 10:00', 'Europe/Rome'));

        Tenant::query()->firstOrCreate(['id' => 'default'], ['name' => 'Studio']);
        Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);
        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    }

    /** @param  array<string, mixed>  $data */
    private function crea(array $data = []): GrantProgram
    {
        return app(GrantCatalogueService::class)->create(
            $data + ['name' => 'Misura '.uniqid(), 'aid_scheme' => 'not_applicable', 'status' => 'open'],
            $this->admin,
            true
        );
    }

    /** @param  array<string, mixed>  $data */
    private function modifica(GrantProgram $bando, array $data): GrantProgram
    {
        $this->actingAs($this->admin)->put(route('grant-programs.update', $bando), $data + [
            'name' => $bando->name,
            'aid_scheme' => 'not_applicable',
            'status' => $bando->effectiveStatus()->value,
            'deadline_type' => $bando->deadlineType()->value,
            'window_closes_at' => $bando->window_closes_at?->toDateString(),
        ])->assertSessionHasNoErrors();

        return $bando->refresh();
    }

    /** @param  array<string, mixed>  $extra */
    private function voce(array $extra = []): RadarItem
    {
        return RadarItem::query()->create($extra + [
            'uid' => uniqid(), 'source_key' => 'prova', 'source_name' => 'Fonte di prova', 'title' => 'Avviso '.uniqid(),
            'url' => 'https://fonte.test/avviso', 'summary' => 'Contributi', 'score' => 5, 'themes' => [],
            'content_hash' => 'x', 'status' => RadarItem::STATUS_NEW, 'first_seen_at' => now(),
        ]);
    }

    /** @return array<int, int> */
    private function elenco(string $rotta, array $filtri, string $chiave): array
    {
        $ids = [];
        $this->actingAs($this->admin)->get(route($rotta, $filtri))->assertOk()
            ->assertInertia(function (Page $page) use (&$ids, $chiave): void {
                $ids = array_column($page->toArray()['props'][$chiave]['data'], 'id');
            });

        return $ids;
    }

    // ---- Scadenza da verificare --------------------------------------

    public function test_un_bando_senza_scadenza_avvisa_una_volta_ed_entra_nel_filtro(): void
    {
        $senza = $this->crea();
        $discorde = $this->crea(['deadline_type' => 'conflicting', 'window_closes_at' => '2027-02-01']);
        $certo = $this->crea(['window_closes_at' => '2027-06-30']);
        $sportello = $this->crea(['deadline_type' => 'until_exhausted']);
        $chiuso = $this->crea(['status' => 'closed']);

        for ($i = 0; $i < 10; $i++) {
            app(AlertEngine::class)->refreshAll();
        }

        $avvisi = Alert::query()->where('type', AlertType::ProgramDeadlineUnverified->value)->get();
        $this->assertEqualsCanonicalizing([$senza->id, $discorde->id], $avvisi->pluck('grant_program_id')->all());
        $this->assertTrue($avvisi->every(fn (Alert $a): bool => $a->client_id === null && $a->client_message === null));

        $this->assertEqualsCanonicalizing(
            [$senza->id, $discorde->id],
            $this->elenco('grant-programs.index', ['deadline_to_check' => 1], 'programs')
        );
        // Un dubbio non chiude il bando, nemmeno se una delle date è passata.
        $this->assertSame(GrantProgramStatus::Open, $discorde->effectiveStatus());

        $this->get(route('grant-programs.show', $senza))->assertInertia(fn (Page $p) => $p
            ->where('program.needs_deadline_check', true)
            ->where('program.deadline_text', 'Da verificare, non trovata'));
    }

    public function test_scritta_la_scadenza_l_avviso_si_chiude_e_resta_lo_storico(): void
    {
        $bando = $this->crea();

        $this->modifica($bando, [
            'deadline_type' => 'fixed', 'window_closes_at' => '2027-04-30', 'window_closes_time' => '12:00',
            'window_source' => 'https://ente.test/avviso', 'window_note' => 'Letto all\'articolo 9',
        ]);

        $this->assertSame(Alert::STATUS_RESOLVED, Alert::query()->sole()->status);
        $cambio = GrantProgramChange::query()->where('field', 'deadline')->latest('id')->firstOrFail();
        $this->assertSame('Da verificare, non trovata', $cambio->old_value);
        $this->assertSame('30/04/2027 alle 12:00', $cambio->new_value);
        $this->assertSame('https://ente.test/avviso', $cambio->source);
        $this->assertSame('Letto all\'articolo 9', $cambio->note);
        $this->assertSame($this->admin->id, $cambio->user_id);

        // Salvare senza cambiare niente non aggiunge righe.
        $righe = GrantProgramChange::query()->count();
        $this->modifica($bando, ['window_closes_time' => '12:00', 'window_source' => 'https://ente.test/avviso']);
        $this->assertSame($righe, GrantProgramChange::query()->count());
    }

    public function test_un_avviso_chiuso_da_una_persona_non_rinasce(): void
    {
        $this->crea();
        $engine = app(AlertEngine::class);
        $engine->ignore(Alert::query()->sole(), $this->admin, 'La data uscirà a maggio');

        $engine->refreshAll();

        $this->assertSame(Alert::STATUS_IGNORED, Alert::query()->sole()->status);
    }

    public function test_data_certa_senza_data_e_ora_senza_data_non_passano(): void
    {
        $base = ['name' => 'Misura', 'aid_scheme' => 'not_applicable', 'status' => 'open'];
        $this->actingAs($this->admin);

        $this->post(route('grant-programs.store'), $base + ['deadline_type' => 'fixed'])->assertSessionHasErrors('window_closes_at');
        $this->post(route('grant-programs.store'), $base + ['window_closes_time' => '12:00'])->assertSessionHasErrors('window_closes_at');
        $this->assertSame(0, GrantProgram::query()->count());
    }

    // ---- Chi vede l'avviso -------------------------------------------

    public function test_l_avviso_e_interno_allo_studio(): void
    {
        $this->crea();
        $azienda = Client::withoutTenancy()->create(['tenant_id' => 'default', 'company_name' => 'Azienda', 'company_size' => 'micro']);
        $operatore = User::factory()->editor()->create(['must_change_password' => false]);
        ClientUserAssignment::query()->create(['client_id' => $azienda->id, 'user_id' => $operatore->id]);
        $cliente = User::factory()->create(['role' => 'client', 'client_id' => $azienda->id, 'must_change_password' => false]);
        $altro = User::factory()->admin()->create(['tenant_id' => 'studio-b', 'must_change_password' => false]);

        $this->actingAs($operatore)->get(route('alerts.index'))->assertInertia(fn (Page $p) => $p->has('alerts.data', 1));
        $this->assertSame(0, Alert::query()->visibleTo($cliente)->count());
        $this->actingAs($altro)->get(route('alerts.index'))->assertInertia(fn (Page $p) => $p->has('alerts.data', 0));

        $this->actingAs($operatore)->post(route('alerts.resolve', Alert::withoutTenancy()->sole()))->assertRedirect();
        $this->assertSame(Alert::STATUS_RESOLVED, Alert::withoutTenancy()->sole()->status);
    }

    public function test_l_avviso_non_va_nel_riepilogo_per_email(): void
    {
        Mail::fake();
        $this->crea();

        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        Mail::assertNotSent(AlertDigestMail::class);
        Mail::assertNotQueued(AlertDigestMail::class);
    }

    public function test_un_bando_dell_altro_studio_avvisa_l_altro_studio(): void
    {
        $bando = GrantProgram::factory()->create(['tenant_id' => 'studio-b', 'window_closes_at' => null]);

        app(AlertEngine::class)->refreshAll();

        $this->assertSame('studio-b', Alert::withoutTenancy()->where('grant_program_id', $bando->id)->sole()->tenant_id);
    }

    // ---- Lo stato e le date ------------------------------------------

    public function test_lo_stato_cambia_da_solo_in_ora_italiana(): void
    {
        $giorno = $this->crea(['status' => 'upcoming', 'window_opens_at' => '2027-03-20', 'window_closes_at' => '2027-03-31']);
        $ora = $this->crea(['window_closes_at' => '2027-03-31', 'window_closes_time' => '12:00']);

        foreach ([
            ['2027-03-19 23:59', 'upcoming', 'open'],
            ['2027-03-20 00:30', 'open', 'open'],
            ['2027-03-31 12:00', 'open', 'open'],
            ['2027-03-31 12:01', 'open', 'closed'],
            ['2027-03-31 23:59', 'open', 'closed'],
            // In UTC è ancora il 31.
            ['2027-04-01 00:30', 'closed', 'closed'],
        ] as [$quando, $statoGiorno, $statoOra]) {
            Carbon::setTestNow(Carbon::parse($quando, 'Europe/Rome')->utc());

            foreach ([[$giorno, $statoGiorno], [$ora, $statoOra]] as [$bando, $atteso]) {
                $this->assertSame($atteso, $bando->fresh()?->effectiveStatus()->value, $quando);

                // Il filtro dell'elenco dice la stessa cosa della scheda.
                foreach (GrantProgramStatus::cases() as $stato) {
                    $this->assertSame(
                        $stato->value === $atteso,
                        GrantProgram::query()->whereKey($bando->id)->withEffectiveStatus($stato)->exists(),
                        "{$quando} {$stato->value}"
                    );
                }
            }
        }
    }

    public function test_la_scelta_a_mano_prevale_finche_non_cambiano_le_date(): void
    {
        $bando = $this->crea(['window_closes_at' => '2027-03-01']);
        $this->assertSame(GrantProgramStatus::Closed, $bando->effectiveStatus());

        $this->modifica($bando, ['status' => 'open']);
        $this->assertSame(GrantProgramStatus::Open, $bando->effectiveStatus());
        $this->assertTrue(GrantProgram::query()->withEffectiveStatus(GrantProgramStatus::Open)->whereKey($bando->id)->exists());

        // Un salvataggio qualunque non la toglie.
        $this->modifica($bando, ['description' => 'Altro']);
        $this->assertSame(GrantProgramStatus::Open, $bando->effectiveStatus());

        // Una data nuova rimette in moto le date.
        $this->modifica($bando, ['window_closes_at' => '2027-03-20']);
        $this->assertSame(GrantProgramStatus::Open, $bando->effectiveStatus());
        Carbon::setTestNow('2027-03-25');
        $this->assertSame(GrantProgramStatus::Closed, $bando->fresh()?->effectiveStatus());
    }

    public function test_un_termine_prorogato_riapre_il_bando_senza_toccare_le_pratiche(): void
    {
        $bando = $this->crea(['window_closes_at' => '2027-03-01']);
        $azienda = Client::withoutTenancy()->create(['tenant_id' => 'default', 'company_name' => 'Azienda', 'company_size' => 'micro']);
        $pratica = GrantApplication::query()->create(['code' => 'P-1', 'status' => 'in_preparazione', 'client_id' => $azienda->id, 'grant_program_id' => $bando->id]);
        $prima = $pratica->fresh()?->getAttributes();

        // Il modulo rimanda «Chiuso», che è ciò che mostrava.
        $this->modifica($bando, ['window_closes_at' => '2027-05-01']);

        $this->assertSame(GrantProgramStatus::Open, $bando->effectiveStatus());
        $this->assertSame($prima, $pratica->fresh()?->getAttributes());
    }

    public function test_sospeso_non_si_propone_e_da_verificare_si(): void
    {
        $sospeso = $this->crea(['status' => 'suspended', 'is_active' => true, 'window_closes_at' => '2027-06-30']);
        $dubbio = $this->crea(['status' => 'to_verify', 'is_active' => true]);

        $this->assertSame([$dubbio->id], GrantProgram::query()->openOrUpcoming()->pluck('id')->all());
        $this->assertSame('Sospeso', $sospeso->effectiveStatus()->label());
    }

    // ---- Radar -------------------------------------------------------

    public function test_il_radar_segnala_le_scadenze_mancanti_ma_non_gli_sportelli(): void
    {
        $manca = $this->voce();
        $esaurimento = $this->voce(['deadline_type' => 'until_exhausted']);
        $this->voce(['deadline_on' => '2027-06-30']);
        $this->voce(['notice_status' => 'chiuso']);

        $this->assertSame([$manca->id], $this->elenco('radar.index', ['deadline_to_check' => 1], 'items'));

        $promozione = app(RadarPromotionService::class);
        $a = $promozione->promote($manca, $this->admin, true);
        $b = $promozione->promote($esaurimento, $this->admin, true);

        $this->assertSame(GrantProgramStatus::ToVerify, $a->status);
        $this->assertTrue($a->needsDeadlineCheck());
        $this->assertSame(GrantDeadlineType::UntilExhausted, $b->deadline_type);
        $this->assertFalse($b->needsDeadlineCheck());
        $this->assertSame($a->id, Alert::query()->sole()->grant_program_id);
        $this->assertSame('https://fonte.test/avviso', $a->window_source);
    }

    public function test_la_pagina_dice_altro_si_avvisa_e_non_si_sovrascrive(): void
    {
        $voce = $this->voce(['notice_status' => 'aperto', 'deadline_on' => '2027-06-30']);
        $bando = app(RadarPromotionService::class)->promote($voce, $this->admin, true);
        $this->actingAs($this->admin)->get(route('grant-programs.show', $bando))
            ->assertInertia(fn (Page $p) => $p->has('sourceWarnings', 0));

        $voce->fresh()?->update(['notice_status' => 'sospeso', 'deadline_on' => '2027-07-31']);

        $this->get(route('grant-programs.show', $bando))->assertInertia(fn (Page $p) => $p
            ->has('sourceWarnings', 2)
            ->where('program.status', 'open')
            ->where('program.window_closes_at', '2027-06-30'));
    }

    public function test_la_pagina_letta_bene(): void
    {
        $this->assertTrue(RadarScoring::declaresExhaustion('Avviso', 'Sportello aperto fino ad esaurimento delle risorse'));
        $this->assertFalse(RadarScoring::declaresExhaustion('Avviso', 'Chiuso per esaurimento delle risorse'));
        $this->assertNull(RadarScoring::noticeStatus('Avviso', 'Chiusura dello sportello: 30/06/2027'));
        $this->assertNull(RadarScoring::noticeStatus('Avviso', 'Chiusura dello sportello prevista per il 30 giugno 2027'));
        $this->assertSame('chiuso', RadarScoring::noticeStatus('Avviso', 'Comunicata la chiusura dello sportello.'));
    }
}
