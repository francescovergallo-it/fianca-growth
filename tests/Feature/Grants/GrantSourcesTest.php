<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use App\Enums\ValidationState;
use App\Mail\AlertDigestMail;
use App\Models\Alert;
use App\Models\Client;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use App\Models\GrantProgramSource;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\Reading\PublicFileClient;
use App\Services\Grants\Sources\GrantSourceChecker;
use App\Services\Grants\Sources\GrantSourceReview;
use App\Services\Grants\Sources\GrantSourceService;
use App\Services\Grants\Sources\RobotsRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Più fonti per bando, ricontrolli, possibili riaperture, nuove edizioni.
 */
class GrantSourcesTest extends TestCase
{
    use RefreshDatabase;

    private const INFO = 'https://ente.example/bando';

    private const PLATFORM = 'https://domande.example/bando';

    private User $admin;

    /** @var array<string, string|int> pagina o codice di errore per indirizzo */
    private array $web = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['radar.http.pause_seconds' => 0]);
        Carbon::setTestNow('2026-12-28 09:00:00');
        Queue::fake();
        $this->admin = User::factory()->admin()->create();
        $this->app->bind(PublicFileClient::class, fn (): PublicFileClient => new PublicFileClient(fn (): array => ['93.184.216.34']));

        Http::preventStrayRequests();
        Http::fake(function (OutgoingRequest $request) {
            $page = $this->web[$request->url()] ?? 404;

            return match (true) {
                $page === 0 => throw new ConnectionException('giù'),
                is_int($page) => Http::response('', $page),
                default => Http::response($page),
            };
        });
    }

    // ------------------------------------------------------------------ fonti

    public function test_il_link_ufficiale_e_una_fonte_e_segue_le_correzioni(): void
    {
        $catalogue = app(GrantCatalogueService::class);
        $program = $catalogue->create(['name' => 'Misura', 'status' => 'open', 'official_url' => self::INFO], $this->admin);
        $this->assertSame(self::INFO, $program->sources()->sole()->url);

        $catalogue->update($program, ['official_url' => self::PLATFORM], $this->admin);
        $this->assertSame(self::PLATFORM, $program->sources()->sole()->url);
    }

    public function test_aperto_da_una_parte_e_sospeso_dall_altra_sono_fonti_discordanti(): void
    {
        $program = $this->program();
        $platform = $this->source($program, self::PLATFORM, 'platform', 'Piattaforma');
        $this->web = [
            self::INFO => $this->page('Sportello aperto. Presentazione delle domande entro il 30 giugno 2027.'),
            self::PLATFORM => $this->page('L\'invio di nuove istanze è stato sospeso.'),
        ];

        $this->check($program);

        $program->refresh();
        $this->assertTrue($program->sources_conflict);
        $this->assertTrue($program->needsDeadlineCheck());
        $this->assertSame([$program->id], GrantProgram::query()->deadlineToCheck()->pluck('id')->all());
        $this->assertSame(GrantProgramStatus::Open, $program->effectiveStatus(), 'Sul bando non cambia niente da solo.');
        $this->assertStringContainsString('Fonti discordanti', (string) $this->alert($program, 'program_source_differs')?->staff_message);

        $this->actingAs($this->admin)->get(route('grant-programs.show', $program))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sources.conflict', fn (string $text): bool => str_contains($text, 'Aperto') && str_contains($text, 'Sospeso'))
            ->where('sources.items.1.proposal.differences.0.there', 'Sospeso'));

        // Seguita una, la scelta è fatta: il disaccordo si chiude.
        $this->post(route('grant-programs.sources.follow', [$program, $platform]), ['token' => $platform->refresh()->readingToken()])->assertSessionHasNoErrors();
        $program->refresh();
        $this->assertSame(GrantProgramStatus::Suspended, $program->effectiveStatus());
        $this->assertSame(self::PLATFORM, $program->window_source);
        $this->assertFalse($program->sources_conflict);
        $this->assertNull($this->alert($program, 'program_source_differs'));
    }

    public function test_una_fonte_guardata_a_mano_vale_come_le_altre(): void
    {
        $program = $this->program();
        $platform = $this->source($program, self::PLATFORM, 'platform', 'Piattaforma', true);
        $this->web = [self::INFO => $this->page('Sportello aperto.')];
        $this->check($program);
        $this->assertFalse($program->refresh()->sources_conflict);

        $this->actingAs($this->admin)->post(route('grant-programs.sources.read', [$program, $platform]), ['status' => 'suspended', 'note' => 'Avviso in alto'])->assertSessionHasNoErrors();

        $this->assertTrue($program->refresh()->sources_conflict);
        $this->assertDatabaseHas('grant_program_changes', ['field' => 'read_status', 'new_value' => 'Sospeso', 'user_id' => $this->admin->id]);
        Http::assertNotSent(fn (OutgoingRequest $r): bool => str_starts_with($r->url(), 'https://domande.example/bando'));
    }

    public function test_una_fonte_che_non_risponde_non_cambia_niente(): void
    {
        $program = $this->program();
        $this->web[self::INFO] = $this->page('Sportello aperto. Domande entro il 30 giugno 2027.');
        $this->check($program);
        $source = $program->sources()->sole();
        $read = $source->only(['read_deadline', 'read_status', 'last_success_at']);

        foreach ([0, 500, 403, 404, '<html><body><div id="app"></div></body></html>'] as $answer) {
            Carbon::setTestNow(Carbon::now()->addDay());
            $this->web[self::INFO] = $answer;
            $this->check($program);
            $source->refresh();
            $this->assertEquals($read, $source->only(['read_deadline', 'read_status', 'last_success_at']));
            $this->assertNotNull($source->last_error);
            $this->assertSame(GrantProgramStatus::Open, $program->refresh()->effectiveStatus());
        }

        $this->assertSame(5, $source->failures);
        $this->assertSame(0, Alert::query()->count());
    }

    public function test_un_divieto_del_sito_si_rispetta(): void
    {
        $this->web['https://ente.example/robots.txt'] = "User-agent: *\nDisallow: /bando\nAllow: /bando/pubblico\nDisallow: https://ente.example/altro/*";
        $rules = app(RobotsRules::class);
        $this->assertFalse($rules->allows(self::INFO));
        $this->assertTrue($rules->allows('https://ente.example/bando/pubblico'));
        $this->assertFalse($rules->allows('https://ente.example/altro/x'));
        $this->assertTrue($rules->allows('https://ente.example/'));

        $program = $this->program();
        $this->web[self::INFO] = $this->page('Sportello chiuso.');
        $this->check($program);
        $this->assertStringContainsString('a mano', (string) $program->sources()->sole()->last_error);
        Http::assertNotSent(fn (OutgoingRequest $r): bool => $r->url() === self::INFO);
    }

    // -------------------------------------------------------------- scadenze

    public function test_uno_sportello_a_esaurimento_non_e_un_errore(): void
    {
        $program = $this->program(['window_closes_at' => null, 'deadline_type' => 'until_exhausted']);
        $this->web[self::INFO] = $this->page('Sportello aperto fino a esaurimento delle risorse.');
        $this->check($program);

        $this->assertFalse($program->refresh()->needsDeadlineCheck());
        $this->assertSame(0, Alert::query()->count());
    }

    public function test_senza_scadenza_c_e_l_avviso_e_la_fonte_puo_darla(): void
    {
        $program = app(GrantCatalogueService::class)->create(['name' => 'Misura', 'status' => 'open', 'official_url' => self::INFO, 'deadline_type' => 'unknown'], $this->admin);
        $this->assertNotNull($this->alert($program, 'program_deadline_unverified'));
        $this->assertTrue(GrantProgram::query()->deadlineToCheck()->whereKey($program->id)->exists());

        $this->web[self::INFO] = $this->page('Presentazione delle domande entro il 30 giugno 2027.');
        $this->check($program);
        $this->follow($program);

        $this->assertSame('2027-06-30', $program->refresh()->window_closes_at?->toDateString());
        $this->assertNull($this->alert($program, 'program_deadline_unverified'));
    }

    // ----------------------------------------------------------- riaperture

    public function test_una_possibile_riapertura_aspetta_conferma_e_non_tocca_le_pratiche(): void
    {
        $program = $this->program(['window_closes_at' => '2026-11-30', 'validation_state' => ValidationState::Validata]);
        $practice = $this->practice($program);
        $this->web[self::INFO] = $this->page('Sportello chiuso.');
        $this->check($program);
        $this->assertSame(0, Alert::query()->where('type', 'program_reopening')->count());

        $this->web[self::INFO] = $this->page('Riapertura dei termini: domande entro il 31 marzo 2027.');
        $this->check($program);

        $alert = $this->alert($program, 'program_reopening');
        foreach (['Pagina ufficiale', '30/11/2026', '31/03/2027'] as $text) {
            $this->assertStringContainsString($text, (string) $alert?->staff_message);
        }
        $this->assertSame(GrantProgramStatus::Closed, $program->refresh()->effectiveStatus());

        $before = $practice->fresh()?->getAttributes();
        $this->follow($program);
        $program->refresh();
        $this->assertSame([GrantProgramStatus::Open, '2027-03-31'], [$program->effectiveStatus(), $program->window_closes_at?->toDateString()]);
        $this->assertSame(ValidationState::DaRivalidare, $program->validation_state);
        $this->assertSame($before, $practice->fresh()?->getAttributes());
        $this->assertNull($this->alert($program, 'program_reopening'));

        $history = GrantProgramChange::query()->where('field', 'status')->where('new_value', 'Aperto')->sole();
        $this->assertSame([$this->admin->id, self::INFO], [$history->user_id, $history->source]);
    }

    public function test_una_pagina_vecchia_che_dice_aperto_non_e_una_riapertura(): void
    {
        $program = $this->program(['window_closes_at' => '2026-11-30']);
        $this->web[self::INFO] = $this->page('Sportello aperto.');
        $this->check($program);
        $this->assertSame(0, Alert::query()->count());
    }

    public function test_una_riapertura_senza_data_toglie_la_vecchia(): void
    {
        $program = $this->program(['window_closes_at' => '2026-11-30']);
        $this->web[self::INFO] = $this->page('Sportello chiuso.');
        $this->check($program);
        $this->web[self::INFO] = $this->page('Sportello aperto.');
        $this->check($program);
        $this->follow($program);

        $program->refresh();
        $this->assertSame([GrantProgramStatus::Open, null, GrantDeadlineType::Unknown], [$program->effectiveStatus(), $program->window_closes_at, $program->deadline_type]);
    }

    public function test_dieci_controlli_uguali_un_avviso_e_chiuso_a_mano_torna_solo_se_cambia(): void
    {
        $program = $this->program(['window_closes_at' => '2026-11-30']);
        $this->web[self::INFO] = $this->page('Domande entro il 31 marzo 2027.');

        for ($i = 0; $i < 10; $i++) {
            $this->check($program);
            app(AlertEngine::class)->refreshAll();
        }
        $alert = Alert::query()->where('type', 'program_reopening')->sole();
        $this->assertSame(1, GrantProgramChange::query()->where('field', 'read_deadline')->count());

        app(AlertEngine::class)->resolve($alert, $this->admin);
        $this->check($program);
        app(AlertEngine::class)->refreshAll();
        $this->assertNull($this->alert($program, 'program_reopening'));

        $this->web[self::INFO] = $this->page('Domande entro il 30 aprile 2027.');
        $this->check($program);
        $this->assertNotNull($this->alert($program, 'program_reopening'));
    }

    public function test_lasciare_com_e_vale_finche_la_fonte_non_dice_altro(): void
    {
        $program = $this->program();
        $this->web[self::INFO] = $this->page('Avviso sospeso temporaneamente.');
        $this->check($program);
        $source = $program->sources()->sole();
        $this->actingAs($this->admin)->post(route('grant-programs.sources.keep', [$program, $source]), ['token' => $source->readingToken()])->assertSessionHasNoErrors();

        $this->check($program);
        $this->assertNull($this->alert($program, 'program_source_differs'));

        $this->web[self::INFO] = $this->page('Sportello chiuso.');
        $this->check($program);
        $this->assertNotNull($this->alert($program, 'program_source_differs'));
        $this->post(route('grant-programs.sources.follow', [$program, $source]), ['token' => $source->readingToken()])->assertSessionHasErrors('source');
        $this->assertSame(GrantProgramStatus::Open, $program->refresh()->effectiveStatus());
    }

    public function test_si_riporta_solo_il_dato_scelto_e_le_gare_non_contano(): void
    {
        $program = $this->program();
        $this->web[self::INFO] = $this->page('L\'invio di nuove istanze è stato sospeso.', '<p>Le banche presentano la propria offerta entro il 15 febbraio 2027.</p>');
        $this->check($program);
        $source = $program->sources()->sole();
        $this->assertNull($source->read_deadline);

        $this->web[self::INFO] = $this->page('L\'invio di nuove istanze è stato sospeso. Domande entro il 28 febbraio 2027.');
        $this->check($program);
        $this->actingAs($this->admin)->post(route('grant-programs.sources.follow', [$program, $source]), ['token' => $source->refresh()->readingToken(), 'only' => ['status']])->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame([GrantProgramStatus::Suspended, '2027-06-30'], [$program->effectiveStatus(), $program->window_closes_at?->toDateString()]);
        $this->assertNull($this->alert($program, 'program_source_differs'));
    }

    public function test_la_riapertura_va_nel_riepilogo_una_volta_sola(): void
    {
        Mail::fake();
        $program = $this->program(['window_closes_at' => '2026-11-30']);
        $this->web[self::INFO] = $this->page('Domande entro il 31 marzo 2027.');
        Carbon::setTestNow('2026-12-29 04:10:00');
        $this->check($program);
        $second = $this->program(['name' => 'Altro', 'official_url' => self::PLATFORM]);
        $this->web[self::PLATFORM] = $this->page('Sportello chiuso.');
        $this->check($second);
        $this->assertNotNull($this->alert($second, 'program_source_differs'));

        Carbon::setTestNow('2026-12-29 07:00:05');
        $this->artisan('fianca:send-alert-digest')->assertSuccessful();
        Mail::assertSent(AlertDigestMail::class, fn (AlertDigestMail $mail): bool => $mail->alerts->pluck('type.value')->all() === ['program_reopening']);

        Carbon::setTestNow('2026-12-30 07:00:05');
        $this->artisan('fianca:send-alert-digest')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    // -------------------------------------------------------- nuova edizione

    public function test_regole_o_documenti_nuovi_propongono_una_nuova_edizione(): void
    {
        $program = $this->program();
        $this->web[self::INFO] = $this->page('Dotazione finanziaria di 10 milioni di euro.');
        $this->check($program);
        $this->assertNull($program->sources()->sole()->text_changes);

        $this->web[self::INFO] = $this->page('Dotazione finanziaria di 25 milioni di euro.', '<p>Buone feste a tutti i visitatori</p><a href="/avviso-2027.pdf">Avviso 2027</a>');
        $this->check($program);
        $source = $program->sources()->sole();
        $this->assertSame(['Dotazione finanziaria di 25 milioni di euro.', 'Documento pubblicato: Avviso 2027'], $source->text_changes);
        $this->assertNotNull($this->alert($program, 'program_source_differs'));

        $this->actingAs($this->admin)->post(route('grant-programs.sources.acknowledge', [$program, $source]))->assertSessionHasNoErrors();
        $this->check($program);
        $this->assertNull($source->refresh()->text_changes);
        $this->assertNull($this->alert($program, 'program_source_differs'));
    }

    public function test_la_nuova_edizione_copia_le_regole_e_lascia_stare_quella_di_prima(): void
    {
        $type = DocumentType::factory()->create(['is_active' => true]);
        $program = $this->program(['edition' => '2026', 'window_closes_at' => '2026-11-30', 'total_budget' => 1000]);
        app(GrantCatalogueService::class)->update($program, [
            'expense_categories' => [['code' => 'MACCH', 'name' => 'Macchinari', 'max_share_percent' => 40, 'is_active' => true]],
            'aid_intensities' => [['category_code' => 'MACCH', 'percentage' => 45]],
            'rules' => [['type' => 'max_amount', 'message' => 'Massimo 10', 'severity' => 'warning', 'params' => ['amount' => 10]]],
            'document_requirements' => [['document_type_id' => $type->id, 'phase' => 'application', 'is_mandatory' => true, 'is_active' => true]],
        ], $this->admin);
        $practice = $this->practice($program->refresh());
        $this->web[self::INFO] = $this->page('Riapertura dei termini: domande entro il 31 marzo 2027.');
        $this->check($program);
        $before = $program->refresh()->only(['edition', 'status', 'window_closes_at', 'total_budget', 'validation_state']);

        $this->actingAs($this->admin)->post(route('grant-programs.editions.store', $program), ['edition' => '2026'])->assertSessionHasErrors('edition');
        $this->post(route('grant-programs.editions.store', $program), ['edition' => '2027'])->assertRedirect();

        $new = GrantProgram::query()->where('previous_edition_id', $program->id)->sole();
        $this->assertSame(['2027', false, ValidationState::DaValidare, '2027-03-31'], [$new->edition, $new->is_active, $new->validation_state, $new->window_closes_at?->toDateString()]);
        $this->assertSame([1, 1, 1, 1], [$new->expenseCategories()->count(), $new->aidIntensities()->count(), $new->rules()->count(), $new->documentRequirements()->count()]);
        $this->assertSame('MACCH', $new->aidIntensities()->sole()->expenseCategory?->code);
        $this->assertNotSame($program->slug, $new->slug);

        $this->assertEquals($before, $program->refresh()->only(['edition', 'status', 'window_closes_at', 'total_budget', 'validation_state']));
        $this->assertSame($program->id, $practice->fresh()?->grant_program_id);
        $this->assertFalse($program->sources()->sole()->is_active);
        $this->assertNull($this->alert($program, 'program_reopening'));
        $this->assertTrue($new->sources()->sole()->is_active);
        $this->assertNull(app(GrantSourceReview::class)->proposal($new, $new->sources()->sole()));
    }

    // -------------------------------------------------------------- frequenza

    public function test_i_bandi_si_ricontrollano_secondo_la_frequenza(): void
    {
        $open = $this->program(['name' => 'Aperto']);
        $closed = $this->program(['name' => 'Chiuso da poco', 'window_closes_at' => '2026-11-30', 'official_url' => self::PLATFORM]);
        $this->program(['name' => 'Chiuso da anni', 'window_closes_at' => '2024-11-30', 'official_url' => 'https://vecchio.example/']);
        $service = app(GrantSourceService::class);
        $due = fn (int $days = 1, int $closedDays = 7): array => array_map(fn (GrantProgram $p): int => $p->id, $service->due($days, $closedDays, 180));

        $this->assertSame([$open->id, $closed->id], $due());
        $this->web = [self::INFO => $this->page('Sportello aperto.'), self::PLATFORM => $this->page('Sportello chiuso.')];
        $this->artisan('fianca:controlla-fonti-bandi')->assertSuccessful();
        $this->assertSame([], $due());

        Carbon::setTestNow(Carbon::now()->addDay());
        $this->assertSame([$open->id], $due());
        $this->assertSame([], $due(0));

        Carbon::setTestNow(Carbon::now()->addDays(6));
        $this->assertSame([$open->id, $closed->id], $due());
    }

    // --------------------------------------------------------------- permessi

    public function test_solo_chi_amministra_il_catalogo_e_solo_nel_suo_studio(): void
    {
        $program = $this->program();
        $source = $program->sources()->sole();
        $calls = fn (): array => [
            $this->post(route('grant-programs.sources.store', $program), ['name' => 'x', 'role' => 'info', 'url' => self::PLATFORM]),
            $this->post(route('grant-programs.sources.check', $program)),
            $this->post(route('grant-programs.sources.read', [$program, $source]), ['status' => 'closed']),
            $this->post(route('grant-programs.sources.follow', [$program, $source]), ['token' => $source->readingToken()]),
            $this->post(route('grant-programs.sources.keep', [$program, $source]), ['token' => $source->readingToken()]),
            $this->post(route('grant-programs.sources.acknowledge', [$program, $source])),
            $this->post(route('grant-programs.editions.store', $program), ['edition' => 'x']),
            $this->delete(route('grant-programs.sources.destroy', [$program, $source])),
        ];

        $this->actingAs(User::factory()->editor()->create());
        foreach ($calls() as $response) {
            $response->assertForbidden();
        }

        config(['fianca.tenancy_enforced' => true]);
        Tenant::query()->firstOrCreate(['id' => 'studio-b'], ['name' => 'Studio B', 'is_active' => true]);
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => 'studio-b']));
        foreach ($calls() as $response) {
            $this->assertContains($response->status(), [403, 404]);
        }

        // Una fonte di un altro bando non si raggiunge da questo.
        $other = $this->program(['name' => 'Altro', 'official_url' => self::PLATFORM])->sources()->sole();
        $this->actingAs($this->admin)->delete(route('grant-programs.sources.destroy', [$program, $other->id]))->assertNotFound();
        $this->assertSame(2, GrantProgramSource::query()->withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------

    private function check(GrantProgram $program): void
    {
        // Un controllo nuovo ogni volta, come un giro nuovo.
        $this->app->forgetInstance(GrantSourceChecker::class);
        $this->app->make(GrantSourceService::class)->checkProgram($program->refresh());
    }

    private function follow(GrantProgram $program): void
    {
        $source = $program->sources()->firstOrFail();
        $this->actingAs($this->admin)
            ->post(route('grant-programs.sources.follow', [$program, $source]), ['token' => $source->readingToken()])
            ->assertSessionHasNoErrors();
    }

    private function alert(GrantProgram $program, string $type): ?Alert
    {
        return Alert::query()->where('grant_program_id', $program->id)->where('type', $type)->open()->first();
    }

    private function page(string $text, string $more = ''): string
    {
        return '<html><head><title>Bando</title></head><body><nav>Menu: sportello chiuso</nav><h1>Misura per le aziende</h1><p>'.$text.'</p>'
            .'<p>'.str_repeat('Pagina informativa del portale regionale con le notizie utili a chi vuole saperne di più. ', 4).'</p>'.$more.'</body></html>';
    }

    /** @param  array<string, mixed>  $data */
    private function program(array $data = []): GrantProgram
    {
        $program = GrantProgram::factory()->create($data + [
            'status' => 'open', 'window_opens_at' => null, 'window_closes_at' => '2027-06-30', 'deadline_type' => 'fixed', 'official_url' => self::INFO,
        ]);
        GrantProgramSource::followOfficialUrl($program);

        return $program;
    }

    private function source(GrantProgram $program, string $url, string $role, string $name, bool $manual = false): GrantProgramSource
    {
        return $program->sources()->create(['tenant_id' => $program->tenant_id, 'role' => $role, 'name' => $name, 'url' => $url, 'is_manual' => $manual]);
    }

    private function practice(GrantProgram $program): GrantApplication
    {
        $client = Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro']);

        return app(GrantApplicationService::class)->create(['client_id' => $client->id, 'grant_program_id' => $program->id], $this->admin);
    }
}
