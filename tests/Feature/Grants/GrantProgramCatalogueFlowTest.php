<?php

namespace Tests\Feature\Grants;

use App\Enums\AuditAction;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\ValidationState;
use App\Events\GrantProgramCatalogued;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantExpenseCategory;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\RadarItem;
use App\Models\Tenant;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\OpportunityMatcher;
use App\Services\Grants\TaxonomySheet;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Page;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Bando, catalogo, poi cliente.
 *
 * Nessuna pratica senza bando; il bando viene dal catalogo del proprio studio;
 * se manca si aggiunge senza perdere la pratica; cambiarlo non perde file.
 */
class GrantProgramCatalogueFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editor;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['fianca.tenancy_enforced' => true]);

        Tenant::query()->firstOrCreate(['id' => 'default'], ['name' => 'Studio']);
        Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->editor = User::factory()->editor()->create(['must_change_password' => false]);
        $this->client = $this->azienda('Azienda di prova');
        ClientUserAssignment::query()->create(['client_id' => $this->client->id, 'user_id' => $this->editor->id]);
    }

    private function azienda(string $nome, string $studio = 'default'): Client
    {
        return Client::withoutTenancy()->create(['tenant_id' => $studio, 'company_name' => $nome, 'company_size' => 'micro']);
    }

    private function come(User $user): static
    {
        app(TenantContext::class)->forget();

        return $this->actingAs($user);
    }

    private function adminB(): User
    {
        return User::factory()->admin()->create(['tenant_id' => 'studio-b', 'must_change_password' => false]);
    }

    private function bando(string $nome, array $extra = []): GrantProgram
    {
        return GrantProgram::factory()->create($extra + ['name' => $nome, 'official_url' => null]);
    }

    private function commessa(string $nome, ?Client $client = null): Project
    {
        $client ??= $this->client;

        return Project::withoutTenancy()->create([
            'tenant_id' => $client->tenant_id,
            'client_id' => $client->id,
            'name' => $nome,
            'status' => 'active',
            'current_phase' => 'ascolto',
            'total_investment_amount' => 50000,
        ]);
    }

    // ---- Nessuna pratica senza bando ---------------------------------

    public function test_il_server_rifiuta_una_pratica_senza_bando(): void
    {
        $this->come($this->editor)
            ->post(route('grant-applications.store'), ['client_id' => $this->client->id])
            ->assertSessionHasErrors('grant_program_id');

        $this->assertSame(0, GrantApplication::query()->count());
    }

    public function test_bastano_azienda_e_bando(): void
    {
        $this->come($this->editor)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->bando('Misura uno')->id,
            ])->assertSessionHasNoErrors();

        $pratica = GrantApplication::query()->sole();
        $this->assertNull($pratica->cup);
        $this->assertNull($pratica->granted_at);
    }

    public function test_un_bando_chiuso_si_puo_usare_e_la_pagina_lo_dice(): void
    {
        $chiuso = $this->bando('Misura chiusa', [
            'status' => GrantProgramStatus::Open,
            'window_closes_at' => now()->subDay()->toDateString(),
            'edition' => '2025',
        ]);

        $this->come($this->editor)->get(route('grant-applications.create'))
            ->assertInertia(fn (Page $page) => $page
                ->where('options.programs.0.status', 'closed')
                ->where('options.programs.0.edition', '2025')
                ->where('options.programs.0.territory', 'Puglia')
                ->where('options.can_propose', true));

        $this->post(route('grant-applications.store'), [
            'client_id' => $this->client->id,
            'grant_program_id' => $chiuso->id,
        ])->assertSessionHasNoErrors();
    }

    // ---- Cataloghi separati ------------------------------------------

    public function test_uno_studio_non_vede_e_non_usa_i_bandi_di_un_altro(): void
    {
        $altrui = $this->bando('Misura altrui', ['tenant_id' => 'studio-b']);
        $capitolo = GrantExpenseCategory::query()->create(['grant_program_id' => $altrui->id, 'code' => 'a', 'name' => 'A']);
        $soglia = ToleranceRule::query()->create([
            'grant_program_id' => $altrui->id, 'comparison' => ToleranceRule::COMPARISON_AMOUNT,
            'amount_threshold' => 10, 'severity' => 'warning', 'note' => 'fonte', 'is_active' => true,
            'validation_state' => ValidationState::DaValidare,
        ]);

        $this->come($this->admin);

        $this->get(route('grant-programs.index'))->assertInertia(fn (Page $p) => $p->has('programs.data', 0));
        $this->get(route('grant-applications.create'))->assertInertia(fn (Page $p) => $p->has('options.programs', 0));
        $this->get(route('grant-programs.show', $altrui))->assertNotFound();
        $this->get(route('grant-programs.option', $altrui))->assertNotFound();
        $this->put(route('grant-programs.update', $altrui), ['name' => 'Mio'])->assertNotFound();

        $this->post(route('grant-applications.store'), [
            'client_id' => $this->client->id, 'grant_program_id' => $altrui->id,
        ])->assertSessionHasErrors('grant_program_id');

        $this->post(route('projects.store'), [
            'client_id' => $this->client->id, 'name' => 'Commessa', 'grant_reference_id' => $altrui->id,
        ])->assertSessionHasErrors('grant_reference_id');

        $this->post(route('grant-applications.to-link.store'), [
            'project_ids' => [$this->commessa('Vecchia')->id], 'grant_program_id' => $altrui->id,
        ])->assertSessionHasErrors('grant_program_id');

        $this->post(route('taxonomy.tolerances.toggle', $soglia))->assertNotFound();
        $this->assertTrue($soglia->fresh()->is_active);
        $this->assertSame('A', $capitolo->fresh()->name);
        $this->assertSame(0, GrantApplication::query()->count());
    }

    public function test_un_superadmin_non_mescola_gli_studi(): void
    {
        $altrui = $this->bando('Misura altrui', ['tenant_id' => 'studio-b']);
        $super = User::factory()->create(['role' => 'superadmin', 'must_change_password' => false]);

        $this->come($super)->post(route('grant-applications.store'), [
            'client_id' => $this->client->id, 'grant_program_id' => $altrui->id,
        ])->assertSessionHasErrors('grant_program_id');
    }

    public function test_gli_abbinamenti_notturni_usano_il_catalogo_dello_studio_del_cliente(): void
    {
        $this->bando('Misura altrui', ['tenant_id' => 'studio-b']);
        $mio = $this->bando('Misura nostra');

        app(TenantContext::class)->forget();
        app(OpportunityMatcher::class)->matchForClient($this->client);

        $this->assertEmpty(
            GrantOpportunity::withoutTenancy()->where('grant_program_id', '!=', $mio->id)->get()
        );
    }

    public function test_lo_stesso_avviso_del_radar_si_mette_a_catalogo_in_ogni_studio(): void
    {
        $avviso = RadarItem::query()->create([
            'uid' => 'x1', 'source_key' => 's', 'source_name' => 'Fonte', 'level' => 'regionale',
            'title' => 'Avviso macchinari', 'url' => 'https://ente.test/avviso', 'status' => RadarItem::STATUS_NEW,
            'deadline_on' => now()->addMonth()->toDateString(), 'score' => 8, 'category' => 'altro', 'themes' => [],
        ]);

        $this->come($this->admin)->post(route('radar.promote', $avviso))->assertSessionMissing('error');
        $this->assertSame('promosso', $avviso->fresh()->statusHere());

        $this->come($this->adminB());
        $this->get(route('radar.show', $avviso))->assertInertia(fn (Page $p) => $p
            ->where('item.status', 'visto')->where('item.grant_program_id', null)->where('item.grant_program_name', null));
        $this->post(route('radar.promote', $avviso))->assertSessionMissing('error');

        $this->assertEqualsCanonicalizing(
            ['default', 'studio-b'],
            GrantProgram::withoutTenancy()->where('radar_item_id', $avviso->id)->pluck('tenant_id')->all()
        );
    }

    // ---- Doppioni ed evento ------------------------------------------

    public function test_prima_di_creare_un_doppione_si_chiede(): void
    {
        Event::fake([GrantProgramCatalogued::class]);
        $this->bando('Misura Nove', ['official_url' => 'https://www.ente.test/misura/', 'code' => 'AB 12']);
        $this->come($this->editor);

        foreach ([
            ['name' => 'Altro nome', 'official_url' => 'http://ente.test/misura?utm_source=x'],
            ['name' => 'Altro nome', 'code' => 'ab-12'],
            ['name' => 'misura nove'],
        ] as $dati) {
            $this->postJson(route('grant-programs.draft'), $dati + ['status' => 'open'])
                ->assertStatus(409)->assertJsonPath('duplicates.0.name', 'Misura Nove');
        }

        $this->assertSame(1, GrantProgram::query()->count());
        Event::assertNotDispatched(GrantProgramCatalogued::class);

        // Un nome simile non è un doppione, e un doppione confermato si crea.
        $this->postJson(route('grant-programs.draft'), ['name' => 'Misura Nove JTF', 'status' => 'open'])->assertCreated();
        $this->postJson(route('grant-programs.draft'), ['name' => 'Misura Nove', 'status' => 'open', 'confirm_duplicate' => true])->assertCreated();
        Event::assertDispatchedTimes(GrantProgramCatalogued::class, 2);
    }

    public function test_due_edizioni_dello_stesso_bando_non_sono_un_doppione(): void
    {
        $this->bando('Misura Dieci', ['edition' => '2025', 'official_url' => 'https://ente.test/m']);

        $this->come($this->editor)->postJson(route('grant-programs.draft'), [
            'name' => 'Misura Dieci', 'edition' => '2026', 'official_url' => 'https://ente.test/m', 'status' => 'open',
        ])->assertCreated();
    }

    public function test_anche_dal_catalogo_e_dalle_commesse_il_doppione_si_ferma(): void
    {
        $this->bando('Misura Nove');
        $this->come($this->admin);

        $this->post(route('grant-programs.store'), ['name' => 'Misura Nove', 'aid_scheme' => 'not_applicable', 'status' => 'open'])
            ->assertSessionHasErrors('duplicate')->assertSessionHas('duplicates');
        $this->post(route('projects.store'), [
            'client_id' => $this->client->id, 'name' => 'Commessa', 'new_grant_reference_name' => 'Misura Nove',
        ])->assertSessionHasErrors('new_grant_reference_name');

        $this->assertSame(1, GrantProgram::query()->count());
        $this->assertSame(0, Project::query()->count());
    }

    public function test_un_bando_creato_da_una_commessa_passa_dal_catalogo(): void
    {
        $this->come($this->admin)->post(route('projects.store'), [
            'client_id' => $this->client->id, 'name' => 'Commessa', 'new_grant_reference_name' => 'Misura nuova',
        ])->assertSessionHasNoErrors();

        $bando = GrantProgram::query()->sole();
        $this->assertNotNull($bando->slug);
        $this->assertSame($this->admin->id, $bando->created_by);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::GrantProgramCreated->value)->count());
    }

    public function test_il_foglio_excel_non_porta_i_capitoli_dell_altro_studio(): void
    {
        $altro = GrantProgram::factory()->create(['tenant_id' => 'studio-b', 'name' => 'Bando altrui']);
        foreach ([$this->bando('Bando nostro'), $altro] as $bando) {
            GrantExpenseCategory::query()->create(['grant_program_id' => $bando->id, 'code' => 'A', 'name' => 'Capitolo di '.$bando->name, 'sort_order' => 1]);
        }
        $this->come($this->admin);

        foreach ([null, $altro->id] as $richiesto) {
            $file = tempnam(sys_get_temp_dir(), 'tax').'.xlsx';
            app(TaxonomySheet::class)->export($file, $richiesto);
            $righe = IOFactory::load($file)->getSheetByName('Ammissibilità')?->toArray() ?? [];
            unlink($file);

            $capitoli = array_values(array_filter(array_column(array_slice($righe, 1), 1)));
            $this->assertSame($richiesto === null ? ['Capitolo di Bando nostro'] : [], $capitoli);
        }
    }

    // ---- Bozza dell'operatore ----------------------------------------

    public function test_l_operatore_aggiunge_una_bozza_spenta_e_la_usa_subito(): void
    {
        $id = $this->come($this->editor)
            ->postJson(route('grant-programs.draft'), ['name' => 'Misura mancante', 'edition' => '2026', 'status' => 'open', 'is_active' => true])
            ->assertCreated()->assertJsonPath('program.to_validate', true)->json('program.id');

        $bando = GrantProgram::query()->findOrFail($id);
        $this->assertFalse($bando->is_active);
        $this->assertSame(ValidationState::DaValidare, $bando->validation_state);
        $this->assertSame('default', $bando->tenant_id);

        $this->post(route('grant-applications.store'), ['client_id' => $this->client->id, 'grant_program_id' => $id])
            ->assertSessionHasNoErrors();

        // Il catalogo resta di chi amministra.
        $this->post(route('grant-programs.validate', $bando))->assertForbidden();
        $this->get(route('grant-programs.edit', $bando))->assertForbidden();
    }

    public function test_chi_legge_soltanto_non_aggiunge_bandi(): void
    {
        $lettore = User::factory()->viewer()->create(['must_change_password' => false]);

        $this->come($lettore)->postJson(route('grant-programs.draft'), ['name' => 'X', 'status' => 'open'])->assertForbidden();
        $this->assertSame(0, GrantProgram::query()->count());
    }

    // ---- Cambio di bando ---------------------------------------------

    public function test_cambiare_bando_non_perde_file_e_lascia_traccia(): void
    {
        $tipo = fn (string $code): DocumentType => DocumentType::query()->firstOrCreate(
            ['code' => $code], ['name' => ucfirst($code), 'category' => 'altro']
        );
        $chiede = function (GrantProgram $bando, string $code, bool $obbligatorio = true) use ($tipo): void {
            $bando->documentRequirements()->create([
                'document_type_id' => $tipo($code)->id, 'phase' => GrantPhase::cases()[0]->value,
                'is_mandatory' => $obbligatorio, 'scope' => 'base', 'is_active' => true,
            ]);
        };

        $vecchio = $this->bando('Misura vecchia');
        $nuovo = $this->bando('Misura nuova');
        foreach (['comune', 'consegnato', 'vuoto'] as $c) {
            $chiede($vecchio, $c);
        }
        $chiede($nuovo, 'comune', false);
        $chiede($nuovo, 'aggiunto');

        $pratica = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id, 'grant_program_id' => $vecchio->id,
        ], $this->admin);

        $file = fn (string $code): ClientDocument => ClientDocument::query()->create([
            'tenant_id' => 'default', 'client_id' => $this->client->id, 'document_type_id' => $tipo($code)->id,
            'title' => $code, 'original_filename' => $code.'.pdf', 'path' => 'x/'.$code.'.pdf',
        ]);
        foreach (['comune', 'consegnato'] as $c) {
            $pratica->documents()->where('document_type_id', $tipo($c)->id)
                ->update(['client_document_id' => $file($c)->id, 'status' => GrantApplicationDocument::STATUS_VERIFIED]);
        }

        $this->come($this->editor);
        $anteprima = $this->getJson(route('grant-applications.program-change', $pratica).'?grant_program_id='.$nuovo->id)->assertOk()->json();
        $this->assertSame(['Aggiunto'], $anteprima['added']);
        $this->assertSame(['Vuoto'], $anteprima['removed']);
        $this->assertSame(['Comune'], $anteprima['kept']);
        $this->assertSame(['Consegnato'], $anteprima['released']);

        $dati = ['client_id' => $this->client->id, 'grant_program_id' => $nuovo->id];
        $this->put(route('grant-applications.update', $pratica), $dati)->assertSessionHasErrors('program_change_reason');
        $this->assertSame($vecchio->id, $pratica->fresh()->grant_program_id);

        $this->put(route('grant-applications.update', $pratica), $dati + ['program_change_reason' => 'Il cliente passa alla linea nuova'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ClientDocument::query()->count());
        $righe = $pratica->fresh()->documents()->with('documentType')->get()->keyBy(fn ($d) => $d->documentType->code);
        $this->assertEqualsCanonicalizing(['comune', 'consegnato', 'aggiunto'], $righe->keys()->all());
        $this->assertNotNull($righe['comune']->client_document_id);
        $this->assertFalse($righe['comune']->is_mandatory);
        $this->assertNotNull($righe['consegnato']->client_document_id);
        $this->assertFalse($righe['consegnato']->is_mandatory);

        $traccia = AuditLog::query()->where('action', AuditAction::GrantApplicationProgramChanged->value)->sole();
        $this->assertSame($this->editor->id, $traccia->user_id);
        $this->assertSame('Misura vecchia', $traccia->meta['from']);
        $this->assertSame('Misura nuova', $traccia->meta['to']);
        $this->assertSame('Il cliente passa alla linea nuova', $traccia->meta['reason']);
    }

    public function test_senza_cambio_di_bando_il_motivo_non_serve(): void
    {
        $bando = $this->bando('Misura');
        $pratica = app(GrantApplicationService::class)->create(['client_id' => $this->client->id, 'grant_program_id' => $bando->id], $this->admin);

        $this->come($this->editor)->put(route('grant-applications.update', $pratica), [
            'client_id' => $this->client->id, 'grant_program_id' => $bando->id, 'cup' => 'E12',
        ])->assertSessionHasNoErrors();

        $this->assertSame('E12', $pratica->fresh()->cup);
    }

    public function test_un_bando_con_pratiche_non_si_elimina(): void
    {
        $bando = $this->bando('Misura');
        app(GrantApplicationService::class)->create(['client_id' => $this->client->id, 'grant_program_id' => $bando->id], $this->admin);

        $this->come($this->admin)->delete(route('grant-programs.destroy', $bando))->assertSessionHas('error');
        $this->assertNotNull($bando->fresh());
    }

    // ---- Commesse da collegare ---------------------------------------

    public function test_le_commesse_senza_bando_si_vedono_e_si_collegano_insieme(): void
    {
        $bando = $this->bando('Misura');
        $a = $this->commessa('Prima');
        $altra = $this->azienda('Azienda due');
        ClientUserAssignment::query()->create(['client_id' => $altra->id, 'user_id' => $this->editor->id]);
        $b = $this->commessa('Seconda', $altra);
        $nonMia = $this->commessa('Non assegnata', $this->azienda('Azienda tre'));

        $this->come($this->editor)->get(route('grant-applications.to-link'))->assertInertia(fn (Page $p) => $p->has('projects.data', 2));

        $this->post(route('grant-applications.to-link.store'), [
            'project_ids' => [$a->id, $b->id, $nonMia->id], 'grant_program_id' => $bando->id,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([$a->id, $b->id], GrantApplication::query()->pluck('project_id')->all());
        $this->assertSame($bando->id, $a->fresh()->grant_reference_id);
        $this->assertNull($nonMia->fresh()->grant_reference_id);

        // La commessa resta consultabile, e non si propone due volte.
        $this->get(route('projects.show', $a))->assertOk();
        $this->get(route('grant-applications.to-link'))->assertInertia(fn (Page $p) => $p->has('projects.data', 0));
    }

    public function test_due_commesse_della_stessa_azienda_non_creano_due_pratiche_uguali(): void
    {
        $bando = $this->bando('Misura');
        $a = $this->commessa('Prima');
        $b = $this->commessa('Seconda');

        $this->come($this->admin)->post(route('grant-applications.to-link.store'), [
            'project_ids' => [$a->id, $b->id], 'grant_program_id' => $bando->id,
        ])->assertSessionHas('error');

        $this->assertSame(1, GrantApplication::query()->count());
    }
}
