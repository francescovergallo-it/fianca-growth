<?php

namespace Tests\Feature\Radar;

use App\Enums\AuditAction;
use App\Enums\GrantProgramStatus;
use App\Enums\ValidationState;
use App\Models\AuditLog;
use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;
use App\Services\Radar\RadarEnricher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * La coda del radar: chi la vede, chi scarta, chi porta nel catalogo, e
 * cosa diventa un avviso quando entra nel catalogo.
 */
class RadarWorkflowTest extends TestCase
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

    private function viewer(): User
    {
        return User::factory()->viewer()->create(['must_change_password' => false]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function voce(array $extra = []): RadarItem
    {
        return RadarItem::query()->create(array_merge([
            'uid' => uniqid('r', true),
            'source_key' => 'gal_magna_grecia',
            'source_name' => 'GAL Magna Grecia',
            'level' => 'gal',
            'title' => 'Avviso MiniPIA: contributi alle PMI per macchinari',
            'url' => 'https://gal.test/avviso-minipia/',
            'summary' => 'Investimenti produttivi a Taranto.',
            'deadline_on' => now()->addMonths(2)->toDateString(),
            'themes' => ['pia-minipia', 'impianti-macchinari', 'digitale'],
            'category' => 'territorio-jtf',
            'score' => 8.5,
            'status' => RadarItem::STATUS_NEW,
            'first_seen_at' => now(),
        ], $extra));
    }

    // ------------------------------------------------------------------
    // Chi vede, chi decide
    // ------------------------------------------------------------------

    public function test_lo_staff_vede_la_coda_e_il_cliente_no(): void
    {
        $this->voce();

        $this->actingAs($this->viewer())->get(route('radar.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Radar/Index')->has('items.data', 1));

        $cliente = User::factory()->create(['role' => 'client', 'must_change_password' => false]);
        $this->actingAs($cliente)->get(route('radar.index'))->assertForbidden();
    }

    public function test_aprire_una_voce_nuova_la_segna_come_vista(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->editor())->get(route('radar.show', $voce))->assertOk();

        $this->assertSame(RadarItem::STATUS_SEEN, $voce->fresh()?->status);
    }

    public function test_chi_solo_legge_non_cambia_lo_stato_aprendo(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->viewer())->get(route('radar.show', $voce))->assertOk();

        $this->assertSame(RadarItem::STATUS_NEW, $voce->fresh()?->status);
    }

    public function test_l_editor_scarta_ma_non_porta_nel_catalogo(): void
    {
        $voce = $this->voce();
        $editor = $this->editor();

        $this->actingAs($editor)->post(route('radar.promote', $voce))->assertForbidden();
        $this->assertSame(0, GrantProgram::query()->count());

        $this->actingAs($editor)
            ->post(route('radar.discard', $voce), ['reason' => 'Solo per enti del terzo settore'])
            ->assertRedirect(route('radar.index'));

        $voce->refresh();
        $this->assertSame(RadarItem::STATUS_DISCARDED, $voce->status);
        $this->assertSame('Solo per enti del terzo settore', $voce->discard_reason);
        $this->assertSame($editor->id, $voce->reviewed_by);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::RadarItemDiscarded->value)->exists());

        // Uno scarto si annulla.
        $this->actingAs($editor)->post(route('radar.restore', $voce))->assertRedirect();
        $this->assertSame(RadarItem::STATUS_SEEN, $voce->fresh()?->status);
    }

    public function test_chi_solo_legge_non_scarta(): void
    {
        $voce = $this->voce();

        $this->actingAs($this->viewer())->post(route('radar.discard', $voce))->assertForbidden();

        $this->assertSame(RadarItem::STATUS_NEW, $voce->fresh()?->status);
    }

    // ------------------------------------------------------------------
    // La promozione
    // ------------------------------------------------------------------

    /**
     * La bozza nasce da validare E spenta: il matcher abbina ai clienti solo
     * i bandi attivi, e un avviso letto da una pagina web non deve arrivare
     * a un'opportunità prima che qualcuno l'abbia letto sull'Avviso.
     */
    public function test_portata_nel_catalogo_la_voce_diventa_una_bozza_spenta_da_validare(): void
    {
        $voce = $this->voce([
            'notice_status' => 'aperto',
            'sheet' => [
                'e_un_bando' => true,
                'ente_erogatore' => 'GAL Magna Grecia',
                'oggetto' => 'Contributi per investimenti produttivi delle PMI',
                'territorio' => 'Comuni del GAL Magna Grecia',
                'apertura' => '2026-12-01',
                'contributo_max' => '200.000 euro',
                'intensita_aiuto' => '50%',
                'spese_ammissibili' => ['Macchinari', 'Impianti'],
                'confidenza' => 'media',
            ],
            'sheet_generated_at' => now(),
        ]);
        $admin = $this->admin();

        $risposta = $this->actingAs($admin)->post(route('radar.promote', $voce));

        $bando = GrantProgram::query()->sole();
        $risposta->assertRedirect(route('grant-programs.edit', $bando));

        $this->assertSame(ValidationState::DaValidare, $bando->validation_state);
        $this->assertFalse($bando->is_active);
        $this->assertSame('Avviso MiniPIA: contributi alle PMI per macchinari', $bando->name);
        $this->assertSame('GAL Magna Grecia', $bando->funding_entity);
        $this->assertSame('Contributi per investimenti produttivi delle PMI', $bando->description);
        $this->assertSame('https://gal.test/avviso-minipia/', $bando->official_url);
        $this->assertSame($voce->deadline_on?->toDateString(), $bando->window_closes_at?->toDateString());

        // I temi diventano categorie di bisogno: è così che il matcher
        // abbinerà il bando ai clienti, una volta attivato.
        $this->assertEqualsCanonicalizing(['macchinari', 'digitalizzazione'], $bando->need_categories);

        // Importi e intensità NON vanno nei campi: restano nelle note, da
        // verificare sull'Avviso.
        $this->assertStringContainsString('Contributo massimo: 200.000 euro', (string) $bando->notes);
        $this->assertStringContainsString('DA VERIFICARE', (string) $bando->notes);

        $voce->refresh();
        $this->assertSame(RadarItem::STATUS_PROMOTED, $voce->status);
        $this->assertSame($bando->id, $voce->grant_program_id);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::RadarItemPromoted->value)->exists());
    }

    public function test_un_avviso_sospeso_entra_come_sospeso(): void
    {
        $voce = $this->voce(['notice_status' => 'sospeso']);

        $this->actingAs($this->admin())->post(route('radar.promote', $voce));

        $this->assertSame(GrantProgramStatus::Suspended, GrantProgram::query()->sole()->status);
    }

    public function test_una_voce_si_porta_nel_catalogo_una_volta_sola(): void
    {
        $voce = $this->voce();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('radar.promote', $voce));
        $this->actingAs($admin)->post(route('radar.promote', $voce->fresh()))
            ->assertSessionHas('error');

        $this->assertSame(1, GrantProgram::query()->count());

        // E non si scarta: il bando si gestisce dalla sua scheda.
        $this->actingAs($admin)->post(route('radar.discard', $voce->fresh()), ['reason' => 'Fuori territorio'])->assertSessionHas('error');
        $this->assertSame(RadarItem::STATUS_PROMOTED, $voce->fresh()?->status);
    }

    // ------------------------------------------------------------------
    // La scheda del modello
    // ------------------------------------------------------------------

    public function test_la_scheda_passa_dal_gateway_e_si_salva_sulla_voce(): void
    {
        $voce = $this->voce(['body' => str_repeat('Contributi alle imprese per macchinari. ', 10)]);

        $gateway = Mockery::mock(AiGateway::class);
        $gateway->shouldReceive('tryGenerate')
            ->once()
            ->withArgs(fn (AiRequest $r): bool => $r->purpose === 'radar_scheda_bando'
                && $r->expectsJson
                && str_contains($r->prompt, 'Avviso MiniPIA')
                && str_contains((string) $r->systemPrompt, 'scrivi null'))
            ->andReturn(new AiResponse(
                text: "```json\n{\"e_un_bando\": true, \"oggetto\": \"Macchinari\", \"confidenza\": \"alta\"}\n```",
                model: 'test',
                provider: 'test',
            ));
        $this->app->instance(AiGateway::class, $gateway);

        $esito = app(RadarEnricher::class)->enrichPending();

        $this->assertSame(['done' => 1, 'not_a_call' => 0, 'failed' => 0], $esito);
        $this->assertSame('Macchinari', $voce->fresh()?->sheet['oggetto']);
    }

    public function test_con_due_righe_di_testo_non_si_chiama_il_modello(): void
    {
        $voce = $this->voce(['summary' => 'Breve.', 'body' => null]);

        $gateway = Mockery::mock(AiGateway::class);
        $gateway->shouldNotReceive('tryGenerate');
        $this->app->instance(AiGateway::class, $gateway);

        $scheda = app(RadarEnricher::class)->sheet($voce);

        $this->assertSame('testo insufficiente per l\'analisi', $scheda['errore']);
    }

    public function test_senza_modello_configurato_la_voce_resta_senza_scheda(): void
    {
        // Nei test il modello non è configurato: il gateway rifiuta e il
        // giro di domani riprova.
        $voce = $this->voce(['body' => str_repeat('Contributi alle imprese per macchinari. ', 10)]);

        $esito = app(RadarEnricher::class)->enrichPending();

        $this->assertSame(1, $esito['failed']);
        $this->assertNull($voce->fresh()?->sheet_generated_at);
    }
}
