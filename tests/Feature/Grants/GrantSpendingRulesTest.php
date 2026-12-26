<?php

namespace Tests\Feature\Grants;

use App\Enums\AidForm;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\SpendingConstraint;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantRule;
use App\Models\GrantRuleOverride;
use App\Models\InvestmentPlanVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Grants\CompassService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

/**
 * Regole di spesa e rendicontazione: quota, importo e contributo restano cose
 * diverse, un blocco si supera solo con un motivo, le regole dubbie si vedono.
 */
class GrantSpendingRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['fianca.tenancy_enforced' => true]);

        Tenant::query()->firstOrCreate(['id' => 'default'], ['name' => 'Studio']);
        Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);
        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function dati(array $extra = []): array
    {
        return $extra + [
            'name' => 'Misura di prova',
            'aid_scheme' => 'not_applicable',
            'status' => 'open',
            'deadline_type' => 'until_exhausted',
            'expense_categories' => [
                ['code' => '001', 'name' => 'Opere'],
                ['code' => '002', 'name' => 'Attrezzatura'],
            ],
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function bando(array $extra = []): GrantProgram
    {
        return app(GrantCatalogueService::class)->create($this->dati($extra), $this->admin, true);
    }

    private function pratica(GrantProgram $bando, float $opere = 98000, float $attrezzatura = 2000): GrantApplication
    {
        $pratica = GrantApplication::query()->create([
            'client_id' => Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda '.uniqid(), 'company_size' => 'micro'])->id,
            'grant_program_id' => $bando->id,
        ]);
        $pratica->forceFill([
            'status' => Status::InRealizzazione->value,
            'granted_at' => now()->subMonths(2)->toDateString(),
        ])->save();

        $this->piano($pratica, $opere, $attrezzatura);

        return $pratica->refresh();
    }

    private function piano(GrantApplication $pratica, float $opere, float $attrezzatura): void
    {
        $bando = $pratica->program;

        app(InvestmentPlanService::class)->createVersion(
            application: $pratica,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [
                ['grant_expense_category_id' => $this->capitolo($bando, '001'), 'description' => 'Opere', 'planned_amount' => $opere],
                ['grant_expense_category_id' => $this->capitolo($bando, '002'), 'description' => 'Macchine', 'planned_amount' => $attrezzatura],
            ],
            actor: $this->admin,
        );
        $pratica->refresh();
    }

    private function capitolo(GrantProgram $bando, string $codice): int
    {
        return (int) $bando->expenseCategories()->where('code', $codice)->value('id');
    }

    /** @return array<string, mixed> */
    private function quotaMinima(string $gravita = 'blocking', float $percento = 10): array
    {
        return [
            'type' => 'min_share', 'message' => 'Attrezzatura almeno 10%.', 'severity' => $gravita,
            'params' => ['percent' => $percento], 'scope' => ['category_codes' => ['002']],
        ];
    }

    // ---- Capitoli ----------------------------------------------------

    public function test_quota_e_intensita_restano_separate(): void
    {
        $this->post(route('grant-programs.store'), $this->dati([
            'max_aid_amount' => '500.000,00',
            'expense_categories' => [[
                'code' => '002', 'name' => 'Attrezzatura', 'description' => 'Macchine e impianti',
                'min_share_percent' => 30, 'max_share_percent' => 40,
                'min_amount' => '5.000,00', 'max_amount' => '50.000,00',
            ]],
            'aid_intensities' => [['category_code' => '002', 'company_size' => 'micro', 'percentage' => 70]],
        ]))->assertSessionHasNoErrors();

        $bando = GrantProgram::query()->sole();
        $capitolo = $bando->expenseCategories()->sole();
        $intensita = $bando->aidIntensities()->sole();

        $this->assertSame([30.0, 40.0], [$capitolo->min_share_percent, $capitolo->max_share_percent]);
        $this->assertSame([5000.0, 50000.0], [$capitolo->min_amount, $capitolo->max_amount]);
        $this->assertSame('Macchine e impianti', $capitolo->description);
        $this->assertSame(70.0, $intensita->percentage);
        $this->assertSame(500000.0, $bando->max_aid_amount);
        $this->assertSame('002 — Attrezzatura', $capitolo->label());
    }

    public function test_fra_percentuale_e_importo_vince_il_piu_restrittivo(): void
    {
        $capitolo = $this->bando()->expenseCategories()->first();
        $capitolo->fill(['min_share_percent' => 10, 'min_amount' => 20000, 'max_share_percent' => 40, 'max_amount' => 50000]);

        $this->assertSame(['min' => 20000.0, 'max' => 40000.0], $capitolo->limitsFor(100000));
        $this->assertSame(['min' => 30000.0, 'max' => 50000.0], $capitolo->limitsFor(300000));
        // Senza un totale la percentuale non si calcola: resta l'importo.
        $this->assertSame(['min' => 20000.0, 'max' => 50000.0], $capitolo->limitsFor(0));
    }

    public function test_la_bussola_applica_il_limite_del_capitolo(): void
    {
        $bando = $this->bando(['expense_categories' => [
            ['code' => '001', 'name' => 'Opere', 'max_share_percent' => 60, 'max_amount' => 90000],
            ['code' => '002', 'name' => 'Attrezzatura', 'min_amount' => 5000],
        ]]);

        $righe = collect(app(CompassService::class)->forApplication($this->pratica($bando))['categories'])->keyBy('code');

        $this->assertSame(60000.0, $righe['001']['limit_max']);
        $this->assertTrue($righe['001']['plan_over_max']);
        $this->assertFalse($righe['001']['over_category_max']);
        $this->assertTrue($righe['002']['plan_below_min']);
    }

    public function test_l_importo_massimo_non_scende_sotto_il_minimo(): void
    {
        $this->post(route('grant-programs.store'), $this->dati(['expense_categories' => [
            ['code' => 'A', 'name' => 'A', 'min_amount' => 100, 'max_amount' => 50],
        ]]))->assertSessionHasErrors('expense_categories.0.max_amount');
    }

    public function test_con_una_pratica_il_codice_non_cambia_e_il_nome_si(): void
    {
        $bando = $this->bando();
        $id = $this->capitolo($bando, '002');
        $this->pratica($bando);

        $righe = [['id' => $this->capitolo($bando, '001'), 'code' => '001', 'name' => 'Opere'], ['id' => $id, 'code' => '099', 'name' => 'Attrezzatura']];
        $this->put(route('grant-programs.update', $bando), $this->dati(['expense_categories' => $righe]))
            ->assertSessionHasErrors('expense_categories.1.code');

        $righe[1] = ['id' => $id, 'code' => '002', 'name' => 'Attrezzature e impianti'];
        $this->put(route('grant-programs.update', $bando), $this->dati(['expense_categories' => $righe]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Attrezzature e impianti', $bando->expenseCategories()->whereKey($id)->value('name'));
        $this->assertSame(2, $bando->expenseCategories()->count());
    }

    public function test_senza_pratiche_correggere_i_codici_non_crea_capitoli(): void
    {
        $bando = $this->bando();
        $primo = $this->capitolo($bando, '001');
        $secondo = $this->capitolo($bando, '002');

        // Lo scambio è il caso peggiore: i due codici si incontrano.
        $this->put(route('grant-programs.update', $bando), $this->dati(['expense_categories' => [
            ['id' => $primo, 'code' => '002', 'name' => 'Opere'],
            ['id' => $secondo, 'code' => '001', 'name' => 'Attrezzatura'],
        ]]))->assertSessionHasNoErrors();

        $this->assertSame([$primo => '002', $secondo => '001'], $bando->expenseCategories()->reorder('id')->pluck('code', 'id')->all());
    }

    // ---- Regole ------------------------------------------------------

    public function test_una_regola_su_un_capitolo_inesistente_si_rifiuta(): void
    {
        $regola = ['scope' => ['category_codes' => ['777']]] + $this->quotaMinima();
        $this->post(route('grant-programs.store'), $this->dati(['rules' => [$regola]]))->assertSessionHasErrors('rules.0.scope');

        $regola['scope'] = ['threshold_group' => 'nessuno'];
        $this->post(route('grant-programs.store'), $this->dati(['rules' => [$regola]]))->assertSessionHasErrors('rules.0.scope');
    }

    public function test_fonte_e_nota_restano_sulla_regola(): void
    {
        $bando = $this->bando(['rules' => [$this->quotaMinima() + ['source' => 'Art. 6', 'note' => 'Da rileggere']]]);
        $regola = $bando->rules()->sole();

        $this->assertSame(['Art. 6', 'Da rileggere'], [$regola->source, $regola->note]);
    }

    public function test_un_avviso_non_ferma_ne_la_spesa_ne_la_pratica(): void
    {
        $pratica = $this->pratica($this->bando(['rules' => [$this->quotaMinima('warning')]]));

        app(ExpenseService::class)->create($pratica, [
            'grant_expense_category_id' => $this->capitolo($pratica->program, '001'),
            'invoice_number' => 'F1', 'invoice_date' => now()->toDateString(),
            'taxable_amount' => 98000, 'vat_amount' => 0, 'total_amount' => 98000,
        ], $this->admin);

        $this->assertSame(1, Expense::query()->count());
        $this->assertSame([], app(CompassService::class)->violatedBlocks($pratica));
        $this->post(route('grant-applications.transition', $pratica), ['status' => 'rendicontazione_finale']);
        $this->assertSame(Status::RendicontazioneFinale, $pratica->refresh()->status);
    }

    public function test_un_blocco_si_supera_solo_con_un_motivo_e_resta_registrato(): void
    {
        $bando = $this->bando(['rules' => [$this->quotaMinima()]]);
        $pratica = $this->pratica($bando);
        $altra = $this->pratica($bando);
        $regola = $bando->rules()->sole();
        $rotta = route('grant-applications.rule-overrides.store', [$pratica, $regola]);

        $this->post(route('grant-applications.transition', $pratica), ['status' => 'rendicontazione_finale']);
        $this->assertSame(Status::InRealizzazione, $pratica->refresh()->status);

        $this->post($rotta, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($rotta, ['reason' => 'Deroga scritta dell\'ente'])->assertSessionHas('success');

        $superato = GrantRuleOverride::query()->sole();
        $this->assertSame($this->admin->id, $superato->user_id);
        $this->assertStringContainsString('10%', $superato->violation);
        $this->assertTrue(AuditLog::query()->where('action', 'grant_rule.overridden')->exists());

        // Vale per questa pratica, non per le altre dello stesso bando.
        $this->assertSame([], app(CompassService::class)->blockingViolations($pratica));
        $this->assertCount(1, app(CompassService::class)->blockingViolations($altra));

        $this->get(route('grant-applications.show', $pratica))->assertInertia(fn (Page $p) => $p
            ->where('ruleBlocks.current.0.override.reason', 'Deroga scritta dell\'ente')
            ->where('can.override_rules', true));

        $this->post(route('grant-applications.transition', $pratica), ['status' => 'rendicontazione_finale']);
        $this->assertSame(Status::RendicontazioneFinale, $pratica->refresh()->status);
    }

    public function test_il_superamento_decade_se_il_bando_cambia_la_regola_o_si_revoca(): void
    {
        $bando = $this->bando(['rules' => [$this->quotaMinima()]]);
        $pratica = $this->pratica($bando);
        $regola = $bando->rules()->sole();
        $bussola = app(CompassService::class);
        $supera = fn () => $this->post(
            route('grant-applications.rule-overrides.store', [$pratica, $regola]),
            ['reason' => 'Deroga scritta dell\'ente']
        );

        $supera();
        $this->assertSame([], $bussola->blockingViolations($pratica));

        $regola->update(['params' => ['percent' => 20]]);
        $this->assertCount(1, $bussola->blockingViolations($pratica));

        $supera();
        $this->assertSame([], $bussola->blockingViolations($pratica));
        $this->delete(route('grant-applications.rule-overrides.destroy', [$pratica, GrantRuleOverride::query()->latest('id')->first()]));
        $this->assertCount(1, $bussola->blockingViolations($pratica));
        $this->assertSame(2, GrantRuleOverride::query()->count());
    }

    public function test_se_lo_sforamento_cresce_il_blocco_torna(): void
    {
        $bando = $this->bando(['rules' => [$this->quotaMinima()]]);
        $pratica = $this->pratica($bando, 92000, 8000);
        $bussola = app(CompassService::class);
        $supera = fn () => $this->post(
            route('grant-applications.rule-overrides.store', [$pratica, $bando->rules()->sole()]),
            ['reason' => 'Deroga scritta dell\'ente']
        )->assertSessionHas('success');

        $supera();
        $this->assertSame(2.0, GrantRuleOverride::query()->sole()->accepted_gap);

        // Uno scarto che a video non si vede, o un miglioramento: resta superato.
        $this->piano($pratica, 92030, 7970);
        $this->assertSame([], $bussola->blockingViolations($pratica));
        $this->piano($pratica, 91000, 9000);
        $this->assertSame([], $bussola->blockingViolations($pratica));

        // Dal 2% al 6% sotto: serve un nuovo motivo, e la pratica non passa.
        $this->piano($pratica, 96000, 4000);
        $this->assertCount(1, $bussola->blockingViolations($pratica));
        $this->post(route('grant-applications.transition', $pratica), ['status' => 'rendicontazione_finale']);
        $this->assertSame(Status::InRealizzazione, $pratica->refresh()->status);

        $supera();
        $this->assertSame([], $bussola->blockingViolations($pratica));

        // Revocare vale per tutti: il primo superamento non deve riaffiorare
        // quando lo sforamento torna quello di prima.
        $this->delete(route('grant-applications.rule-overrides.destroy', [$pratica, GrantRuleOverride::query()->latest('id')->first()]));
        $this->piano($pratica, 92000, 8000);
        $this->assertCount(1, $bussola->blockingViolations($pratica));
        $this->assertSame(2, GrantRuleOverride::query()->whereNotNull('revoked_at')->count());
    }

    public function test_sugli_importi_lo_sforamento_si_misura_in_euro(): void
    {
        $bando = $this->bando(['rules' => [
            ['type' => 'max_total', 'message' => 'Troppo.', 'severity' => 'blocking', 'params' => ['amount' => 90000]],
        ]]);
        $pratica = $this->pratica($bando, 91000, 0);
        $bussola = app(CompassService::class);
        $this->post(route('grant-applications.rule-overrides.store', [$pratica, $bando->rules()->sole()]), ['reason' => 'Accordo con l\'ente']);

        $this->assertSame(1000.0, GrantRuleOverride::query()->sole()->accepted_gap);
        $this->assertSame([], $bussola->blockingViolations($pratica));
        $this->piano($pratica, 91500, 0);
        $this->assertCount(1, $bussola->blockingViolations($pratica));

        // Un superamento senza misura non si può confrontare: il blocco vale.
        $this->piano($pratica, 91000, 0);
        GrantRuleOverride::query()->update(['accepted_gap' => null]);
        $this->assertCount(1, $bussola->blockingViolations($pratica));
    }

    public function test_chi_non_amministra_non_supera_il_blocco(): void
    {
        $bando = $this->bando(['rules' => [$this->quotaMinima()]]);
        $pratica = $this->pratica($bando);
        $operatore = User::factory()->editor()->create(['must_change_password' => false]);
        $operatore->assignedClients()->attach($pratica->client_id);

        $this->actingAs($operatore)
            ->post(route('grant-applications.rule-overrides.store', [$pratica, $bando->rules()->sole()]), ['reason' => 'Ci provo lo stesso'])
            ->assertForbidden();

        $this->assertSame(0, GrantRuleOverride::query()->count());
    }

    public function test_l_altro_studio_non_supera_blocchi_ne_scarica_modelli(): void
    {
        Storage::fake('local');
        $bando = $this->bando(['rules' => [$this->quotaMinima()]]);
        $pratica = $this->pratica($bando);
        $this->post(route('grant-programs.release-model.store', $bando), ['file' => UploadedFile::fake()->create('m.pdf', 5, 'application/pdf')]);
        $estraneo = User::factory()->admin()->create(['tenant_id' => 'studio-b', 'must_change_password' => false]);

        $this->actingAs($estraneo)
            ->post(route('grant-applications.rule-overrides.store', [$pratica, $bando->rules()->sole()]), ['reason' => 'Non è la mia pratica'])
            ->assertNotFound();
        $this->get(route('grant-programs.release-model.download', $bando))->assertNotFound();
    }

    public function test_la_regola_di_un_altro_bando_non_si_supera_qui(): void
    {
        $pratica = $this->pratica($this->bando(['rules' => [$this->quotaMinima()]]));
        $altro = $this->bando(['name' => 'Altra misura', 'rules' => [$this->quotaMinima()]]);

        $this->post(route('grant-applications.rule-overrides.store', [$pratica, $altro->rules()->sole()]), ['reason' => 'Regola sbagliata'])
            ->assertNotFound();
    }

    // ---- Regole ambigue ----------------------------------------------

    public function test_le_regole_in_conflitto_si_segnalano_senza_toccarle(): void
    {
        $bando = $this->bando([
            'spending_constraint' => 'altro',
            'expense_categories' => [
                ['code' => '001', 'name' => 'Opere'],
                ['code' => '002', 'name' => 'Attrezzatura', 'min_share_percent' => 15, 'threshold_group' => 'beni'],
            ],
            'rules' => [
                $this->quotaMinima(),
                ['type' => 'max_share', 'message' => 'm', 'severity' => 'warning', 'params' => ['percent' => 5], 'scope' => ['category_codes' => ['002']]],
                ['type' => 'min_total', 'message' => 'm', 'severity' => 'warning', 'params' => ['amount' => 200000]],
                ['type' => 'max_total', 'message' => 'm', 'severity' => 'warning', 'params' => ['amount' => 100000]],
                ['type' => 'deadline', 'message' => 'm', 'severity' => 'blocking', 'params' => ['months' => 12, 'event' => 'granted_at']],
            ],
        ]);
        $prima = GrantRule::query()->orderBy('id')->get()->toArray();

        $this->get(route('grant-programs.show', $bando))->assertInertia(fn (Page $p) => $p
            ->where('program.rule_issues', function ($issues): bool {
                $testo = collect($issues)->implode("\n");
                foreach (['il capitolo dice 15%', 'quota minima supera la quota massima', 'investimento minimo supera', 'può solo avvisare', '«beni» non è usato', 'Variazioni:'] as $atteso) {
                    $this->assertStringContainsString($atteso, $testo);
                }

                return true;
            }));

        $this->assertSame($prima, GrantRule::query()->orderBy('id')->get()->toArray());
        $this->assertSame(SpendingConstraint::Altro, $bando->refresh()->spending_constraint);
    }

    public function test_un_bando_in_ordine_non_segnala_niente(): void
    {
        $this->get(route('grant-programs.show', $this->bando(['rules' => [$this->quotaMinima()]])))
            ->assertInertia(fn (Page $p) => $p->where('program.rule_issues', []));
    }

    // ---- Rendicontazione ---------------------------------------------

    public function test_le_regole_di_rendicontazione_si_salvano_con_la_fonte(): void
    {
        $this->post(route('grant-programs.store'), $this->dati([
            'partial_payment_reporting' => 'pro_quota',
            'spending_constraint' => 'vincolo_categoria_preventivo',
            'requires_invoice_in_payment_reason' => '1',
            'sworn_appraisal' => 'conditional',
            'sworn_appraisal_condition' => 'Oltre 100.000 euro',
            'supplier_release_url' => 'https://ente.test/modello',
            'aid_forms' => array_map(fn (AidForm $f): string => $f->value, AidForm::cases()),
            'reporting_sources' => ['invoice_in_payment' => ['source' => 'Art. 12', 'note' => null]],
        ]))->assertSessionHasNoErrors();

        $bando = GrantProgram::query()->sole();
        $this->assertSame(SpendingConstraint::CategoriaEPreventivo, $bando->spending_constraint);
        $this->assertTrue($bando->spending_constraint->requiresRequestForItemChange());
        $this->assertTrue($bando->requires_invoice_in_payment_reason);
        $this->assertSame('Art. 12', $bando->reporting_sources['invoice_in_payment']['source']);
        $this->assertSame('https://ente.test/modello', $bando->supplier_release_url);
    }

    public function test_salvare_il_bando_non_perde_la_vecchia_fonte_del_cup(): void
    {
        $bando = $this->bando(['reporting_sources' => ['cup' => ['source' => 'Art. 9', 'note' => null]]]);
        $bando->update(['requires_cig' => true]);

        $this->put(route('grant-programs.update', $bando), $this->dati(['reporting_sources' => ['variations' => ['source' => 'Art. 3', 'note' => null]]]))
            ->assertSessionHasNoErrors();

        $bando->refresh();
        $this->assertSame('Art. 9', $bando->reporting_sources['cup']['source']);
        $this->assertSame('Art. 3', $bando->reporting_sources['variations']['source']);
        $this->assertTrue($bando->requires_cig);
    }

    public function test_due_regole_opposte_sulle_pagate_in_parte_non_si_salvano(): void
    {
        $this->post(route('grant-programs.store'), $this->dati(['partial_payment_reporting' => ['none', 'pro_quota']]))
            ->assertSessionHasErrors('partial_payment_reporting');
        $this->post(route('grant-programs.store'), $this->dati(['sworn_appraisal' => 'conditional']))
            ->assertSessionHasErrors('sworn_appraisal_condition');
    }

    public function test_il_modello_di_liberatoria_si_collega_e_il_testo_resta(): void
    {
        Storage::fake('local');
        $bando = $this->bando(['supplier_release_template' => 'Il sottoscritto dichiara']);
        $carica = fn (string $nome) => $this->post(
            route('grant-programs.release-model.store', $bando),
            ['file' => UploadedFile::fake()->create($nome, 20, 'application/pdf')]
        );

        $carica('modello.pdf')->assertSessionHas('success');
        $vecchio = $bando->refresh()->supplier_release_file_path;
        $this->get(route('grant-programs.release-model.download', $bando))->assertDownload('modello.pdf');

        $carica('nuovo.pdf');
        $bando->refresh();
        $this->assertSame('nuovo.pdf', $bando->supplier_release_file_name);
        $this->assertSame('Il sottoscritto dichiara', $bando->supplier_release_template);
        Storage::disk('local')->assertMissing($vecchio);

        $this->post(route('grant-programs.release-model.store', $bando), ['file' => UploadedFile::fake()->create('x.exe', 5)])
            ->assertSessionHasErrors('file');

        $this->delete(route('grant-programs.release-model.destroy', $bando));
        $this->assertNull($bando->refresh()->supplier_release_file_path);
        $this->assertSame('Il sottoscritto dichiara', $bando->supplier_release_template);
    }
}
