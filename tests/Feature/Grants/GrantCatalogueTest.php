<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Enums\GrantPhase;
use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use App\Models\Client;
use App\Models\DocumentType;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Services\Grants\Validation\GrantValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Catalogo bandi.
 *
 * Il punto di questi test non è il CRUD: è che nessuna regola normativa possa
 * entrare in piattaforma presentandosi come verificata, e che modificare un
 * bando non distrugga la classificazione delle spese già imputate.
 */
class GrantCatalogueTest extends TestCase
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

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'Bando di prova',
            'aid_scheme' => AidScheme::DeMinimis->value,
            'status' => 'open',
            'is_active' => true,
            'expense_categories' => [
                [
                    'code' => 'PROD',
                    'name' => 'Investimento produttivo',
                    'counts_toward_threshold' => false,
                    'is_active' => true,
                ],
                [
                    'code' => 'INN',
                    'name' => 'Innovazione',
                    'counts_toward_threshold' => true,
                    'threshold_group' => 'innovazione_marketing',
                    'is_active' => true,
                ],
            ],
            'rules' => [
                [
                    'type' => GrantRuleType::MinShare->value,
                    'message' => 'Innovazione almeno il 10% del totale.',
                    'severity' => RuleSeverity::Blocking->value,
                    'params' => ['percent' => 10],
                    'scope' => ['threshold_group' => 'innovazione_marketing'],
                    'is_active' => true,
                ],
            ],
            'aid_intensities' => [],
            'document_requirements' => [],
        ], $overrides);
    }

    public function test_l_admin_crea_un_bando_con_capitoli_e_regole(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $this->validPayload());

        $response->assertRedirect();

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->assertSame('bando-di-prova', $program->slug);
        $this->assertSame(2, $program->expenseCategories()->count());
        $this->assertSame(1, $program->rules()->count());

        $rule = $program->rules()->firstOrFail();
        $this->assertSame(10.0, $rule->param('percent'));
        $this->assertSame('innovazione_marketing', $rule->scopedThresholdGroup());
    }

    /**
     * Il requisito di fondo del capitolo: nessun dato normativo entra in
     * piattaforma presentandosi come verificato.
     */
    public function test_un_bando_appena_creato_e_da_validare(): void
    {
        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $this->validPayload());

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->assertSame(ValidationState::DaValidare, $program->validation_state);
        $this->assertNotNull($program->validation_state->notice());

        foreach ($program->expenseCategories as $category) {
            $this->assertSame(ValidationState::DaValidare, $category->validation_state);
        }

        foreach ($program->rules as $rule) {
            $this->assertSame(ValidationState::DaValidare, $rule->validation_state);
        }

        $this->assertTrue($program->hasUnvalidatedRules());
    }

    public function test_la_validazione_resta_attribuita_a_chi_la_dichiara(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['can_validate_grants' => true])->save();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload());
        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('grant-programs.validate', $program), ['token' => app(GrantValidationService::class)->summary($program)['token']])
            ->assertRedirect();

        $program->refresh()->load(['rules', 'expenseCategories', 'aidIntensities']);

        $this->assertSame(ValidationState::Validata, $program->validation_state);
        $this->assertSame($admin->id, $program->validated_by);
        $this->assertNotNull($program->validated_at);
        $this->assertFalse($program->hasUnvalidatedRules());
    }

    /**
     * Cambiare i numeri di un bando validato lo porta a «da rivalidare»:
     * nessuno ha verificato il valore nuovo.
     */
    public function test_modificare_un_bando_validato_lo_porta_da_rivalidare(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload());
        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();
        app(GrantValidationService::class)->validate($program, $admin, app(GrantValidationService::class)->summary($program)['token']);

        $this->assertSame(ValidationState::Validata, $program->refresh()->validation_state);

        $payload = $this->validPayload();
        $payload['name'] = 'Bando di prova rivisto';
        $payload['rules'][0]['id'] = $program->rules()->value('id');
        $payload['rules'][0]['params']['percent'] = 15;

        $this->actingAs($admin)
            ->put(route('grant-programs.update', $program), $payload)
            ->assertRedirect();

        $program->refresh();

        $this->assertSame(ValidationState::DaRivalidare, $program->validation_state);
        $this->assertNull($program->validated_by);

        $rule = $program->rules()->firstOrFail();
        $this->assertSame(15.0, $rule->param('percent'));
        $this->assertSame(ValidationState::DaValidare, $rule->validation_state);
    }

    /**
     * Un capitolo rimosso dal form NON viene cancellato: le spese già
     * classificate devono continuare a sapere a cosa appartengono.
     */
    public function test_un_capitolo_rimosso_viene_disattivato_non_cancellato(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload());
        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $originalInnId = $program->expenseCategories()->where('code', 'INN')->value('id');

        $payload = $this->validPayload();
        unset($payload['expense_categories'][1]);
        $payload['expense_categories'] = array_values($payload['expense_categories']);

        $this->actingAs($admin)->put(route('grant-programs.update', $program), $payload);

        $inn = $program->expenseCategories()->withoutGlobalScopes()->find($originalInnId);

        $this->assertNotNull($inn, 'Il capitolo non deve essere cancellato.');
        $this->assertFalse($inn->is_active);
    }

    /**
     * Il `code` è la chiave con cui si riconosce un capitolo fra un
     * salvataggio e il successivo: se restasse stabile solo per fortuna, un
     * riordino del form staccherebbe le spese.
     */
    public function test_il_capitolo_mantiene_lo_stesso_id_dopo_una_modifica(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload());
        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $before = $program->expenseCategories()->pluck('id', 'code')->all();

        $payload = $this->validPayload();
        // Ordine invertito e nome cambiato: l'identità sta nel codice.
        $payload['expense_categories'] = array_reverse($payload['expense_categories']);
        $payload['expense_categories'][0]['name'] = 'Innovazione tecnologica';

        $this->actingAs($admin)->put(route('grant-programs.update', $program), $payload);

        $after = $program->expenseCategories()->pluck('id', 'code')->all();

        $this->assertSame($before['PROD'], $after['PROD']);
        $this->assertSame($before['INN'], $after['INN']);
        $this->assertSame(
            'Innovazione tecnologica',
            $program->expenseCategories()->where('code', 'INN')->value('name')
        );
    }

    /**
     * Una regola senza il suo parametro non verifica nulla, e sulla bussola
     * somiglia a una regola rispettata. È il caso peggiore: va bloccato in
     * validazione.
     */
    public function test_una_regola_senza_parametro_viene_rifiutata(): void
    {
        $payload = $this->validPayload();
        $payload['rules'][0]['params'] = [];

        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $payload)
            ->assertSessionHasErrors('rules.0.params.percent');

        $this->assertSame(0, GrantProgram::query()->count());
    }

    public function test_una_regola_di_quota_senza_ambito_viene_rifiutata(): void
    {
        $payload = $this->validPayload();
        $payload['rules'][0]['scope'] = [];

        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $payload)
            ->assertSessionHasErrors('rules.0.scope');
    }

    public function test_due_capitoli_con_lo_stesso_codice_vengono_rifiutati(): void
    {
        $payload = $this->validPayload();
        $payload['expense_categories'][1]['code'] = 'PROD';

        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $payload)
            ->assertSessionHasErrors('expense_categories.1.code');
    }

    public function test_la_quota_massima_non_puo_essere_sotto_la_minima(): void
    {
        $payload = $this->validPayload();
        $payload['expense_categories'][0]['min_share_percent'] = 40;
        $payload['expense_categories'][0]['max_share_percent'] = 20;

        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $payload)
            ->assertSessionHasErrors('expense_categories.0.max_share_percent');
    }

    public function test_lo_sportello_non_puo_chiudere_prima_di_aprire(): void
    {
        $payload = $this->validPayload();
        $payload['window_opens_at'] = '2026-06-01';
        $payload['window_closes_at'] = '2026-05-01';

        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), $payload)
            ->assertSessionHasErrors('window_closes_at');
    }

    public function test_l_operatore_consulta_il_catalogo_ma_non_lo_modifica(): void
    {
        $program = GrantProgram::factory()->create();
        $editor = $this->editor();

        $this->actingAs($editor)->get(route('grant-programs.index'))->assertOk();
        $this->actingAs($editor)->get(route('grant-programs.show', $program))->assertOk();

        $this->actingAs($editor)->get(route('grant-programs.create'))->assertForbidden();
        $this->actingAs($editor)
            ->post(route('grant-programs.store'), $this->validPayload())
            ->assertForbidden();
        $this->actingAs($editor)
            ->put(route('grant-programs.update', $program), $this->validPayload())
            ->assertForbidden();
        $this->actingAs($editor)
            ->post(route('grant-programs.validate', $program))
            ->assertForbidden();
    }

    public function test_l_utente_cliente_non_entra_nel_catalogo(): void
    {
        $client = Client::query()->create([
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $clientUser = User::factory()->create([
            'role' => 'client',
            'client_id' => $client->id,
            'must_change_password' => false,
        ]);

        $this->actingAs($clientUser)
            ->get(route('grant-programs.index'))
            ->assertForbidden();
    }

    /**
     * Eliminare un bando collegato a commesse le lascerebbe senza regole da
     * verificare: va impedito e spiegato.
     */
    public function test_un_bando_collegato_a_commesse_non_si_elimina(): void
    {
        $program = GrantProgram::factory()->create();

        $client = Client::query()->create([
            'company_name' => 'Azienda collegata',
            'company_size' => 'micro',
        ]);

        Project::query()->create([
            'client_id' => $client->id,
            'name' => 'Commessa collegata',
            'current_phase' => 'analisi',
            'status' => 'active',
            'grant_reference_id' => $program->id,
        ]);

        $this->actingAs($this->admin())
            ->delete(route('grant-programs.destroy', $program))
            ->assertSessionHas('error');

        $this->assertNotNull(GrantProgram::query()->find($program->id));
    }

    public function test_un_bando_senza_collegamenti_si_elimina(): void
    {
        $program = GrantProgram::factory()->create();

        $this->actingAs($this->admin())
            ->delete(route('grant-programs.destroy', $program))
            ->assertRedirect(route('grant-programs.index'));

        $this->assertNull(GrantProgram::query()->find($program->id));
    }

    public function test_i_documenti_richiesti_si_salvano_per_fase(): void
    {
        $type = DocumentType::factory()->base(180)->create(['name' => 'Visura camerale']);

        $payload = $this->validPayload([
            'document_requirements' => [
                [
                    'document_type_id' => $type->id,
                    'phase' => GrantPhase::FinalReport->value,
                    'is_mandatory' => true,
                    'scope' => GrantDocumentRequirement::SCOPE_BASE,
                    'client_instructions' => 'Serve la visura aggiornata.',
                    'is_active' => true,
                ],
                [
                    'document_type_id' => $type->id,
                    'phase' => GrantPhase::Application->value,
                    'is_mandatory' => true,
                    'scope' => GrantDocumentRequirement::SCOPE_BASE,
                    'is_active' => true,
                ],
            ],
        ]);

        $this->actingAs($this->admin())->post(route('grant-programs.store'), $payload);

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();
        $program->load('documentRequirements');

        // Lo stesso documento in due fasi diverse sono due requisiti distinti.
        $this->assertSame(2, $program->documentRequirements()->count());
        $this->assertCount(1, $program->requirementsForPhase(GrantPhase::Application));
        $this->assertTrue(
            $program->requirementsForPhase(GrantPhase::FinalReport)->first()->isReusableFromArchive()
        );
    }

    public function test_ogni_modifica_del_catalogo_finisce_nel_registro(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload());

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'grant_program.created',
            'user_id' => $admin->id,
        ]);
    }

    // ------------------------------------------------------------------
    // Vincolo e rendicontazione: i campi si SALVANO
    // ------------------------------------------------------------------

    public function test_la_durata_del_vincolo_si_salva_davvero(): void
    {
        $admin = User::factory()->admin()->create();

        /*
         * Fino al 27/11/2026 il campo era nel modulo e nella validazione ma
         * non nell'elenco dei campi salvati: si scriveva «36», si salvava, e
         * il valore si perdeva senza nessun errore.
         */
        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload([
            'retention_months' => 36,
        ]));

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->assertSame(36, (int) $program->retention_months);

        $this->actingAs($admin)
            ->get(route('grant-programs.edit', $program))
            ->assertInertia(fn ($page) => $page->where('program.retention_months', 36));
    }

    public function test_i_dati_della_rendicontazione_si_salvano_e_tornano_alla_pagina(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload([
            'partial_payment_reporting' => 'pro_quota',
            'spending_constraint' => 'vincolo_categoria',
            'requires_cup_in_payment_reason' => '1',
            'requires_invoice_in_payment_reason' => '0',
            'integration_response_days' => 15,
            'requires_supplier_release' => '1',
            'requires_sworn_appraisal_related' => '0',
            'supplier_release_template' => 'Testo del modello',
            'incentive_reference_event' => 'data_fissa',
            'incentive_reference_date' => '2026-03-01',
        ]))->assertSessionHasNoErrors();

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->assertSame('pro_quota', $program->partial_payment_reporting);
        $this->assertSame('vincolo_categoria', $program->spending_constraint->value);
        $this->assertTrue($program->requires_cup_in_payment_reason);
        $this->assertFalse($program->requires_invoice_in_payment_reason);
        $this->assertSame(15, $program->integration_response_days);
        $this->assertTrue($program->requires_supplier_release);
        $this->assertFalse($program->requires_sworn_appraisal_related);
        $this->assertSame('data_fissa', $program->incentive_reference_event);
        $this->assertSame('2026-03-01', $program->incentive_reference_date->toDateString());

        $this->actingAs($admin)
            ->get(route('grant-programs.edit', $program))
            ->assertInertia(fn ($page) => $page
                ->where('program.integration_response_days', 15)
                ->where('program.requires_invoice_in_payment_reason', false)
                ->where('program.incentive_reference_date', '2026-03-01'));
    }

    public function test_non_letto_resta_diverso_da_no(): void
    {
        $admin = User::factory()->admin()->create();

        // Il modulo manda '' per «non letto»: deve arrivare null, non false.
        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload([
            'requires_supplier_release' => '',
            'requires_cup_in_payment_reason' => '',
        ]))->assertSessionHasNoErrors();

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        $this->assertNull($program->requires_supplier_release);
        $this->assertNull($program->requires_cup_in_payment_reason);
    }

    public function test_la_data_fissa_vuole_la_data(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('grant-programs.store'), $this->validPayload([
            'incentive_reference_event' => 'data_fissa',
        ]))->assertSessionHasErrors('incentive_reference_date');
    }

    public function test_la_soglia_d_investimento_del_requisito_si_salva_e_torna(): void
    {
        $tipo = DocumentType::factory()->create(['name' => 'Dichiarazione DNSH']);

        $this->actingAs($this->admin())->post(route('grant-programs.store'), $this->validPayload([
            'document_requirements' => [[
                'document_type_id' => $tipo->id,
                'phase' => GrantPhase::Application->value,
                'is_mandatory' => true,
                'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
                'min_investment_amount' => 250000,
                'is_active' => true,
            ]],
        ]))->assertSessionHasNoErrors();

        $program = GrantProgram::query()->where('name', 'Bando di prova')->firstOrFail();

        /*
         * Il controllo sulla soglia funzionava dal 27/11, ma la soglia non si
         * poteva scrivere: mancava da validazione, salvataggio e pagina.
         */
        $this->assertSame(250000.0, (float) $program->documentRequirements()->value('min_investment_amount'));

        $this->actingAs($this->admin())
            ->get(route('grant-programs.edit', $program))
            ->assertInertia(fn ($page) => $page->where('program.document_requirements.0.min_investment_amount', 250000));
    }
}
