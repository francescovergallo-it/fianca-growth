<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\UserRole;
use App\Enums\ValidationState;
use App\Models\Alert;
use App\Models\Client;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantProgramValidation;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * La validazione del bando: un permesso, tre stati, uno storico, un obbligo facoltativo.
 */
class GrantValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->validator = User::factory()->create(['role' => UserRole::Editor]);
        $this->validator->forceFill(['can_validate_grants' => true])->save();
    }

    // ------------------------------------------------------------------
    // Il permesso
    // ------------------------------------------------------------------

    public function test_senza_permesso_non_si_valida_nemmeno_chiamando_il_server(): void
    {
        $program = $this->program();
        $token = $this->token($program);
        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $viewer->forceFill(['can_validate_grants' => true])->save();

        foreach ([$this->admin, User::factory()->create(['role' => UserRole::Editor]), $viewer] as $user) {
            $this->actingAs($user)->post(route('grant-programs.validate', $program), ['token' => $token])->assertForbidden();
            $this->get(route('grant-programs.show', $program))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.validate', false)->where('validation.summary', null)->where('program.validation_label', 'Da validare'));
        }

        $this->assertSame(ValidationState::DaValidare, $program->fresh()->validation_state);

        $this->actingAs($this->validator)->post(route('grant-programs.validate', $program), ['token' => $token])->assertSessionHasNoErrors();
        $this->assertSame(ValidationState::Validata, $program->fresh()->validation_state);
    }

    public function test_un_amministratore_deve_assegnarsi_il_permesso(): void
    {
        $program = $this->program();

        $this->actingAs($this->admin)->post(route('users.grant-validation-permission', $this->admin))->assertSessionHas('success');
        $this->assertTrue($this->admin->fresh()->canValidateGrants());
        $this->assertDatabaseHas('audit_logs', ['action' => 'grant_validation.permission_changed']);
        $this->actingAs($this->admin->fresh())->post(route('grant-programs.validate', $program), ['token' => $this->token($program)])->assertSessionHasNoErrors();

        // Non lo dà chi non amministra, e non si dà a un cliente.
        $this->actingAs($this->validator)->post(route('users.grant-validation-permission', $this->validator))->assertForbidden();
        $cliente = User::factory()->clientUser($this->client()->id)->create();
        $this->actingAs($this->admin)->post(route('users.grant-validation-permission', $cliente))->assertSessionHas('error');
        $this->assertFalse($cliente->fresh()->can_validate_grants);
    }

    public function test_un_altro_studio_non_valida(): void
    {
        config(['fianca.tenancy_enforced' => true]);
        Tenant::query()->firstOrCreate(['id' => 'studio-b'], ['name' => 'Studio B', 'is_active' => true]);
        $estraneo = User::factory()->admin()->create(['tenant_id' => 'studio-b']);
        $estraneo->forceFill(['can_validate_grants' => true])->save();
        $program = $this->program();

        $this->assertContains($this->actingAs($estraneo)->post(route('grant-programs.validate', $program), ['token' => $this->token($program)])->status(), [403, 404]);
        $this->assertSame(ValidationState::DaValidare, $program->fresh()->validation_state);
    }

    // ------------------------------------------------------------------
    // Riepilogo e conferma
    // ------------------------------------------------------------------

    public function test_il_riepilogo_segnala_i_dati_mancanti_ma_non_blocca(): void
    {
        $program = $this->program(['territory' => null, 'beneficiaries' => null, 'eligible_company_sizes' => null]);

        $this->actingAs($this->validator)->get(route('grant-programs.show', $program))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.validate', true)
            ->where('validation.summary.groups.0.rows.0.value', '30/06/2027')
            ->where('validation.summary.missing', fn ($missing): bool => collect($missing)->contains('Il territorio non è indicato.')
                && collect($missing)->contains('I beneficiari non sono indicati.')));

        $this->post(route('grant-programs.validate', $program), ['token' => $this->token($program), 'note' => 'Letto l\'Avviso.'])->assertSessionHasNoErrors();

        $step = $program->validations()->sole();
        $this->assertSame([$this->validator->id, $this->validator->name, 'Letto l\'Avviso.'], [$step->user_id, $step->user_name, $step->note]);
        $this->assertSame('30/06/2027', $step->snapshot['deadline']['value']);
        $this->assertNotNull($step->created_at);
    }

    public function test_se_il_bando_cambia_mentre_lo_si_guarda_la_conferma_non_vale(): void
    {
        $program = $this->program();
        $token = $this->token($program);
        $this->change($program, ['territory' => 'Altra regione']);

        $this->actingAs($this->validator)->post(route('grant-programs.validate', $program), ['token' => $token])->assertSessionHasErrors('token');
        $this->post(route('grant-programs.validate', $program))->assertSessionHasErrors('token');
        $this->assertSame(0, $program->validations()->count());
    }

    // ------------------------------------------------------------------
    // Da rivalidare
    // ------------------------------------------------------------------

    public function test_cambiare_la_scadenza_porta_a_da_rivalidare_e_si_vede_cosa_cambia(): void
    {
        $program = $this->validated();
        $this->change($program, ['window_closes_at' => '2027-09-30']);
        $this->change($program, ['window_closes_at' => '2027-10-31', 'territory' => 'Altra regione']);

        $this->assertSame(ValidationState::DaRivalidare, $program->fresh()->validation_state);
        $changes = collect(app(GrantValidationService::class)->changesSinceValidation($program))->keyBy('key');
        $this->assertSame(['30/06/2027', '31/10/2027'], [$changes['deadline']['before'], $changes['deadline']['after']]);
        $this->assertSame('Altra regione', $changes['territory']['after']);
        $this->assertCount(2, $changes);
    }

    public function test_ogni_dato_rilevante_chiede_una_nuova_validazione(): void
    {
        $chapter = ['code' => 'MACCH', 'name' => 'Macchinari', 'max_share_percent' => 40, 'is_active' => true];
        $cases = [
            'beneficiari' => ['beneficiaries' => 'Solo cooperative'],
            'territorio' => ['territory' => 'Altra regione'],
            'regime' => ['aid_scheme' => 'exemption'],
            'requisiti' => ['min_investment_amount' => 50000],
            'capitoli' => ['expense_categories' => [$chapter]],
            'intensità' => ['aid_intensities' => [['percentage' => 45]]],
            'spese' => ['excluded_expenses' => 'Beni usati'],
        ];

        foreach ($cases as $name => $data) {
            $program = $this->validated();
            $this->change($program, $data);
            $this->assertSame(ValidationState::DaRivalidare, $program->fresh()->validation_state, $name);
        }
    }

    public function test_note_interne_e_tag_non_cambiano_lo_stato(): void
    {
        $program = $this->program();
        $this->change($program, ['rules' => [['type' => 'max_amount', 'message' => 'Massimo 10', 'severity' => 'warning', 'params' => ['amount' => 10]]]]);
        $this->validate($program);
        $rule = $program->rules()->sole();

        $this->change($program, [
            'notes' => 'Chiamare l\'ente', 'tags' => ['esg'], 'description' => 'Testo', 'official_url' => 'https://ente.example/avviso',
            'rules' => [['id' => $rule->id, 'type' => 'max_amount', 'message' => 'Massimo 10', 'severity' => 'warning', 'params' => ['amount' => 10], 'note' => 'Vedi FAQ', 'source' => 'Art. 5']],
        ]);

        $program->refresh();
        $this->assertSame(ValidationState::Validata, $program->validation_state);
        $this->assertSame($this->validator->id, $program->validated_by);
        $this->assertFalse($program->hasUnvalidatedRules());
        $this->assertSame(1, $program->validations()->count());
    }

    public function test_contano_solo_i_documenti_della_domanda(): void
    {
        $type = DocumentType::factory()->create(['name' => 'Visura', 'is_active' => true]);
        $program = $this->validated();
        $catalogue = app(GrantCatalogueService::class);

        $catalogue->addDocument($program, $type, GrantPhase::FinalReport, true, null, $this->admin, null);
        $this->assertSame(ValidationState::Validata, $program->refresh()->validation_state);

        $catalogue->addDocument($program, $type, GrantPhase::Application, true, null, $this->admin, null);
        $this->assertSame(ValidationState::DaRivalidare, $program->refresh()->validation_state);
        $this->assertSame('Visura', app(GrantValidationService::class)->changesSinceValidation($program)[0]['label']);
    }

    public function test_un_bando_chiuso_che_riapre_va_rivalidato_uno_che_chiude_no(): void
    {
        $program = $this->validated();
        $this->change($program, ['status' => GrantProgramStatus::Closed->value]);
        $this->assertSame(ValidationState::Validata, $program->refresh()->validation_state);

        $this->change($program, ['status' => GrantProgramStatus::Open->value]);
        $this->assertSame(ValidationState::DaRivalidare, $program->refresh()->validation_state);
        $this->assertSame('reopened', app(GrantValidationService::class)->changesSinceValidation($program)[0]['key']);
    }

    public function test_lo_storico_conserva_tutte_le_validazioni(): void
    {
        $program = $this->validated();
        $this->change($program, ['territory' => 'Altra regione']);
        $this->validate($program);
        $this->change($program, ['territory' => 'Terza regione']);
        $this->validate($program);

        $this->assertSame(['validated', 'changed', 'validated', 'changed', 'validated'], $program->validations()->pluck('event')->all());
        $this->assertSame(
            ['Regione di prova', 'Altra regione', 'Terza regione'],
            $program->validations()->where('event', GrantProgramValidation::VALIDATED)->reorder('id')->get()->map(fn ($s) => $s->snapshot['territory']['value'])->all()
        );
        $this->assertSame([], app(GrantValidationService::class)->changesSinceValidation($program));

        // Il nome resta anche se la persona se ne va.
        $name = $this->validator->name;
        $this->validator->delete();
        $this->assertSame($name, $program->validations()->first()->user_name);
    }

    public function test_chi_era_gia_validato_resta_validato_e_entra_nello_storico(): void
    {
        $program = $this->program();
        $program->forceFill(['validation_state' => 'validata', 'validated_by' => $this->admin->id, 'validated_at' => '2026-12-01 10:00:00'])->save();
        $migration = require database_path('migrations/2026_12_29_100000_create_grant_program_validations.php');

        $migration->down();
        $migration->up();

        $this->assertSame(ValidationState::Validata, $program->fresh()->validation_state);
        $step = $program->validations()->sole();
        $this->assertSame([$this->admin->name, '2026-12-01 10:00:00', null], [$step->user_name, $step->created_at?->toDateTimeString(), $step->snapshot]);
        $this->assertSame(0, DB::table('users')->where('can_validate_grants', true)->count());
    }

    // ------------------------------------------------------------------
    // L'obbligo
    // ------------------------------------------------------------------

    public function test_con_l_obbligo_spento_il_lavoro_non_si_blocca_mai(): void
    {
        $this->actingAs($this->admin);

        foreach ([$this->program(), tap($this->validated(), fn ($p) => $this->change($p, ['territory' => 'Altra']))] as $program) {
            $this->apply($program)->assertSessionHasNoErrors();
            $this->assertSame(1, GrantApplication::query()->where('grant_program_id', $program->id)->count());
        }
    }

    public function test_con_l_obbligo_acceso_si_bloccano_le_pratiche_nuove_da_ogni_percorso(): void
    {
        $good = $this->validated();
        $todo = $this->program();
        $stale = $this->validated();
        $this->change($stale, ['territory' => 'Altra']);
        $this->actingAs($this->admin);
        $this->apply($todo);
        $old = GrantApplication::query()->sole();
        $this->requireValidation();

        foreach ([$todo, $stale] as $program) {
            // Dal modulo «Nuova pratica».
            $this->apply($program)->assertSessionHasErrors('grant_program_id');

            // Collegando in blocco le commesse.
            $project = Project::query()->create(['tenant_id' => 'default', 'client_id' => $this->client()->id, 'name' => 'Commessa di prova']);
            $this->post(route('grant-applications.to-link.store'), ['grant_program_id' => $program->id, 'project_ids' => [$project->id]])->assertSessionHasErrors('grant_program_id');
        }

        $this->assertSame(1, GrantApplication::query()->count());
        $this->apply($good)->assertSessionHasNoErrors();

        // La pratica già aperta continua, ma non si sposta su un bando non validato.
        $service = app(GrantApplicationService::class);
        $data = ['client_id' => $old->client_id, 'grant_program_id' => $todo->id];
        $this->put(route('grant-applications.update', $old), $data + ['internal_notes' => 'Avanti'])->assertSessionHasNoErrors();
        $this->put(route('grant-applications.update', $old), ['grant_program_id' => $stale->id, 'program_change_reason' => 'Bando sbagliato'] + $data)->assertSessionHasErrors('grant_program_id');
        $this->assertSame($todo->id, $old->fresh()->grant_program_id);
        $service->update($old->fresh(), ['grant_program_id' => $good->id, 'program_change_reason' => 'Bando giusto'], $this->admin);
        $this->assertSame($good->id, $old->fresh()->grant_program_id);
    }

    public function test_l_obbligo_non_si_accende_se_nessuno_puo_validare(): void
    {
        $this->validator->forceFill(['can_validate_grants' => false])->save();
        $this->actingAs($this->admin)->put(route('settings.update'), $this->settings())->assertSessionHasErrors();
        $this->assertFalse(app(GrantValidationService::class)->isRequired('default'));

        $this->validator->forceFill(['can_validate_grants' => true])->save();
        $this->put(route('settings.update'), $this->settings())->assertSessionHasNoErrors();
        $this->assertTrue(app(GrantValidationService::class)->isRequired('default'));
    }

    public function test_con_l_obbligo_acceso_l_ultimo_che_valida_non_si_toglie(): void
    {
        $this->actingAs($this->admin);
        $this->requireValidation();
        $role = ['name' => $this->validator->name, 'email' => $this->validator->email, 'role' => UserRole::Viewer->value];

        $this->post(route('users.grant-validation-permission', $this->validator))->assertSessionHas('error');
        $this->put(route('users.update', $this->validator), $role)->assertSessionHasErrors('role');
        $this->delete(route('users.destroy', $this->validator))->assertSessionHas('error');
        $this->assertTrue($this->validator->fresh()?->canValidateGrants());

        // Con un secondo validatore si può.
        $this->post(route('users.grant-validation-permission', $this->admin))->assertSessionHas('success');
        $this->put(route('users.update', $this->validator), $role)->assertSessionHasNoErrors();
        $this->assertFalse($this->validator->fresh()->can_validate_grants);
    }

    // ------------------------------------------------------------------
    // Vista e avviso
    // ------------------------------------------------------------------

    public function test_la_vista_mostra_solo_i_bandi_da_validare(): void
    {
        $this->validated();
        $todo = $this->program();
        $stale = $this->validated();
        $this->change($stale, ['territory' => 'Altra']);

        $this->actingAs($this->validator)->get(route('grant-programs.index', ['to_validate' => 1]))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('toValidateCount', 2)->has('programs.data', 2)
            ->where('programs.data', fn ($rows): bool => collect($rows)->pluck('id')->sort()->values()->all() === [$todo->id, $stale->id]));
    }

    public function test_un_avviso_solo_e_solo_a_chi_puo_validare(): void
    {
        $catalogue = app(GrantCatalogueService::class);
        $first = $catalogue->create(['name' => 'Primo bando', 'status' => 'open'], $this->admin);
        $second = $catalogue->create(['name' => 'Secondo tutto diverso', 'status' => 'open'], $this->admin);

        $alert = Alert::query()->where('type', 'programs_to_validate')->sole();
        $this->assertStringContainsString('2 bandi da validare', $alert->staff_message);
        $this->assertTrue(Alert::query()->visibleTo($this->validator)->whereKey($alert->id)->exists());
        $this->assertFalse(Alert::query()->visibleTo($this->admin)->whereKey($alert->id)->exists());

        // Chiuso a mano non rinasce ogni mattina, ma torna con un bando nuovo.
        $engine = app(AlertEngine::class);
        $engine->resolve($alert, $this->validator);
        $engine->refreshAll();
        $this->assertSame(0, Alert::query()->where('type', 'programs_to_validate')->open()->count());
        $third = $catalogue->create(['name' => 'Terza misura nuova', 'status' => 'open'], $this->admin);
        $this->assertSame(1, Alert::query()->where('type', 'programs_to_validate')->open()->count());

        foreach ([$first, $second, $third] as $program) {
            $this->validate($program);
        }
        $this->assertSame(0, Alert::query()->where('type', 'programs_to_validate')->open()->count());
    }

    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $data */
    private function program(array $data = []): GrantProgram
    {
        return GrantProgram::factory()->create($data + [
            'territory' => 'Regione di prova', 'beneficiaries' => 'Imprese', 'status' => 'open',
            'window_opens_at' => null, 'window_closes_at' => '2027-06-30', 'deadline_type' => 'fixed',
        ]);
    }

    private function validated(): GrantProgram
    {
        return tap($this->program(), fn (GrantProgram $program) => $this->validate($program));
    }

    private function validate(GrantProgram $program): void
    {
        app(GrantValidationService::class)->validate($program, $this->validator, $this->token($program));
        $program->refresh();
    }

    private function token(GrantProgram $program): string
    {
        return app(GrantValidationService::class)->summary($program)['token'];
    }

    /** @param  array<string, mixed>  $data */
    private function change(GrantProgram $program, array $data): void
    {
        app(GrantCatalogueService::class)->update($program->refresh(), $data, $this->admin);
    }

    private function client(): Client
    {
        return Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro']);
    }

    private function apply(GrantProgram $program): TestResponse
    {
        return $this->post(route('grant-applications.store'), ['client_id' => $this->client()->id, 'grant_program_id' => $program->id]);
    }

    private function requireValidation(): void
    {
        app(SettingsManager::class)->setMany([GrantValidationService::SETTING => true], $this->admin);
        $this->assertTrue(app(GrantValidationService::class)->isRequired('default'));
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return [GrantValidationService::SETTING => true];
    }
}
