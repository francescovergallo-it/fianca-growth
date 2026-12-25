<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantPhaseConversion;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * I documenti di un bando, fase per fase.
 */
class GrantDocumentPhasesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $clientUser;

    private Client $client;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->admin = User::factory()->admin()->create();
        $this->client = Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro']);
        $this->clientUser = User::factory()->create(['role' => 'client', 'client_id' => $this->client->id]);
        $this->program = GrantProgram::factory()->create([
            'name' => 'Bando di prova',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);
    }

    private function type(string $code, bool $base = false): DocumentType
    {
        return DocumentType::query()->firstOrCreate(
            ['code' => $code],
            ['name' => 'Documento '.$code, 'is_base_document' => $base]
        );
    }

    /** @param  array<string, mixed>  $extra */
    private function requirement(string $code, GrantPhase $phase, array $extra = []): GrantDocumentRequirement
    {
        return $this->program->documentRequirements()->create($extra + [
            'document_type_id' => $this->type($code)->id,
            'phase' => $phase,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'is_active' => true,
        ]);
    }

    private function application(?Client $client = null): GrantApplication
    {
        return app(GrantApplicationService::class)->create([
            'client_id' => ($client ?? $this->client)->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-'.fake()->unique()->numerify('####'),
        ], $this->admin);
    }

    /**
     * Una pratica com'era prima delle fasi: nessuna riga di fase.
     */
    private function oldApplication(Status $status): GrantApplication
    {
        $application = $this->application();
        $application->phases()->delete();
        $application->forceFill(['status' => $status])->save();

        return $application->fresh();
    }

    private function granted(?GrantApplication $application = null): GrantApplication
    {
        $application ??= $this->application();
        $application->forceFill(['status' => Status::Presentata])->save();

        $this->actingAs($this->admin)->post(route('grant-applications.transition', $application), [
            'status' => 'ammessa',
            'granted_at' => now()->subDay()->toDateString(),
            'granted_aid_amount' => '10.000,50',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $application->fresh();
    }

    /** @return array<int, string> */
    private function titles(GrantApplication $application): array
    {
        return $application->documents()->get()->map(fn (GrantApplicationDocument $d): string => $d->documentType->code.'|'.$d->phaseKey())->sort()->values()->all();
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function saveProgram(array $rows, array $extra = []): void
    {
        $data = $extra + [
            'name' => $this->program->name,
            'aid_scheme' => 'not_applicable',
            'status' => 'open',
            'document_requirements' => $rows,
        ];
        $response = $this->actingAs($this->admin)->put(route('grant-programs.update', $this->program), $data);

        // Se tocca pratiche aperte passa dall'anteprima, come fa la pagina.
        if (session()->has('document_changes')) {
            $response = $this->put(route('grant-programs.update', $this->program), $data + ['documents_token' => session('document_changes')['token']]);
        }

        $response->assertSessionHasNoErrors();

        $this->program->refresh();
    }

    // ------------------------------------------------------------------
    // Il bando
    // ------------------------------------------------------------------

    public function test_dieci_documenti_si_salvano_insieme_e_il_gruppo_lo_da_il_tipo(): void
    {
        $rows = collect(range(1, 10))->map(fn (int $i): array => [
            'document_type_id' => $this->type('doc_'.$i, $i <= 5)->id,
            'phase' => 'application',
            // Quello che manda il modulo non conta.
            'scope' => $i <= 5 ? 'specific' : 'base',
        ])->all();

        $this->saveProgram($rows);

        $this->assertSame(10, $this->program->documentRequirements()->count());
        $this->assertSame(5, $this->program->documentRequirements()->where('scope', 'base')->count());
        $this->assertTrue($this->program->documentRequirements()->get()->every(
            fn (GrantDocumentRequirement $r): bool => ($r->scope === 'base') === $r->documentType->is_base_document
        ));
    }

    public function test_un_bando_con_la_sola_domanda_si_usa_e_le_altre_fasi_sono_da_configurare(): void
    {
        $this->requirement('visura', GrantPhase::Application);

        $this->assertSame(['visura|application'], $this->titles($this->application()));

        $this->actingAs($this->admin)->get(route('grant-programs.show', $this->program))
            ->assertInertia(fn (Assert $page) => $page
                ->where('program.document_phases.0.configured', true)
                ->where('program.document_phases.1.key', 'final_report')
                ->where('program.document_phases.1.configured', false)
                ->count('program.document_phases', 2));
    }

    public function test_salvare_il_bando_non_perde_note_modello_e_id(): void
    {
        $requirement = $this->requirement('visura', GrantPhase::Application, [
            'internal_notes' => 'Chiarito da una FAQ.',
            'template_path' => 'modelli/visura.pdf',
        ]);

        // Chi salva senza conoscere i due campi non li cancella.
        $this->saveProgram([['document_type_id' => $requirement->document_type_id, 'phase' => 'application']]);

        $saved = $this->program->documentRequirements()->sole();
        $this->assertSame($requirement->id, $saved->id);
        $this->assertSame('Chiarito da una FAQ.', $saved->internal_notes);
        $this->assertSame('modelli/visura.pdf', $saved->template_path);
    }

    public function test_salvare_il_bando_non_converte_di_nascosto_la_vecchia_valutazione(): void
    {
        $requirement = $this->requirement('visura', GrantPhase::Evaluation, ['scope' => 'base']);

        $this->saveProgram([['document_type_id' => $requirement->document_type_id, 'phase' => 'application']]);

        $saved = $this->program->documentRequirements()->sole();
        $this->assertSame($requirement->id, $saved->id);
        $this->assertSame(GrantPhase::Evaluation, $saved->phase);
        $this->assertSame('base', $saved->scope);
    }

    public function test_un_tipo_aggiunto_resta_allo_studio_che_lo_aggiunge(): void
    {
        $id = $this->actingAs($this->admin)
            ->postJson(route('document-types.store'), ['name' => ' Attestato  speciale ', 'is_base_document' => true])
            ->assertCreated()->assertJson(['name' => 'Attestato speciale', 'is_base_document' => true])->json('id');

        $this->postJson(route('document-types.store'), ['name' => 'attestato speciale', 'is_base_document' => false])
            ->assertJsonValidationErrors('name');

        Tenant::query()->firstOrCreate(['id' => 'studio-b'], ['name' => 'Studio B', 'is_active' => true]);
        $altro = User::factory()->admin()->create(['tenant_id' => 'studio-b']);
        app(TenantContext::class)->forget();

        $this->actingAs($altro);
        $this->assertNull(DocumentType::query()->find($id));
        $this->assertNotNull(DocumentType::query()->find($this->type('visura')->id));

        // Nemmeno scrivendo l'id a mano.
        $this->post(route('grant-programs.store'), [
            'name' => 'Bando B', 'aid_scheme' => 'not_applicable', 'status' => 'open',
            'document_requirements' => [['document_type_id' => $id, 'phase' => 'application']],
        ])->assertSessionHasErrors('document_requirements.0.document_type_id');
    }

    public function test_solo_un_amministratore_aggiunge_tipi_e_converte(): void
    {
        $operatore = User::factory()->create(['role' => 'supervisor']);

        $this->actingAs($operatore)->postJson(route('document-types.store'), ['name' => 'Prova', 'is_base_document' => true])->assertForbidden();
        $this->get(route('grant-programs.phases.preview'))->assertForbidden();
        $this->post(route('grant-programs.phases.apply'), ['token' => str_repeat('a', 64)])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // La pratica
    // ------------------------------------------------------------------

    public function test_la_concessione_apre_la_fase_solo_su_quella_pratica(): void
    {
        $this->requirement('visura', GrantPhase::Application);
        $this->requirement('quietanza', GrantPhase::FinalReport);

        $una = $this->application();
        $altra = $this->application();
        $this->assertSame(['visura|application'], $this->titles($una));

        $una = $this->granted($una);

        // Senza SAL si va dalla domanda alla rendicontazione finale.
        $this->assertSame(['quietanza|final_report', 'visura|application'], $this->titles($una));
        $this->assertSame(['visura|application'], $this->titles($altra));
        $this->assertSame(1, $altra->phases()->count());
        $this->assertSame(10000.5, $una->granted_aid_amount);
        $this->assertSame($this->admin->id, $una->phases()->where('phase', 'final_report')->sole()->opened_by);
    }

    public function test_la_concessione_porta_il_provvedimento_nell_archivio(): void
    {
        $this->type('provvedimento_concessione');
        $application = $this->application();
        $application->forceFill(['status' => Status::Presentata])->save();

        $this->actingAs($this->admin)->post(route('grant-applications.transition', $application), [
            'status' => 'ammessa',
            'granted_at' => now()->toDateString(),
            'granted_aid_amount' => '5000',
            'grant_document' => UploadedFile::fake()->create('decreto.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $documento = ClientDocument::query()->sole();
        $this->assertSame($documento->id, $application->fresh()->grant_document_id);
        $this->assertSame('provvedimento_concessione', $documento->documentType->code);
    }

    public function test_senza_data_e_importo_la_concessione_non_si_registra(): void
    {
        $application = $this->application();
        $application->forceFill(['status' => Status::Presentata])->save();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.transition', $application), ['status' => 'ammessa', 'granted_aid_amount' => '100'])
            ->assertSessionHas('error');

        $this->assertSame(Status::Presentata, $application->fresh()->status);
        $this->assertNull($application->fresh()->granted_aid_amount);
        $this->assertSame(1, $application->phases()->count());
    }

    public function test_i_sal_si_ripetono_con_file_separati(): void
    {
        $this->program->update(['has_interim_reports' => true]);
        $this->requirement('fattura', GrantPhase::InterimReport);
        $this->requirement('quietanza', GrantPhase::FinalReport);

        $pratica = $this->granted();
        $this->assertSame(['fattura|interim_report'], $this->titles($pratica));

        $service = app(GrantApplicationService::class);
        $pratica = $service->transition($pratica, Status::InRealizzazione, $this->admin);
        $pratica = $service->transition($pratica, Status::SalInCorso, $this->admin);
        // Il primo SAL era già aperto dalla concessione.
        $this->assertSame(['fattura|interim_report'], $this->titles($pratica));

        $pratica = $service->transition($pratica, Status::InRealizzazione, $this->admin);

        // La finale va aperta prima: i suoi documenti nessuno li ha ancora chiesti.
        $this->actingAs($this->admin)->post(route('grant-applications.transition', $pratica), ['status' => 'rendicontazione_finale'])
            ->assertSessionHas('error');

        $pratica = $service->transition($pratica->fresh(), Status::SalInCorso, $this->admin);
        $this->assertSame(['fattura|interim_report', 'fattura|interim_report:2'], $this->titles($pratica));

        $this->post(route('grant-applications.phases.store', $pratica), ['phase' => 'final_report'])->assertSessionHas('success');
        $this->assertContains('quietanza|final_report', $this->titles($pratica));
        $this->post(route('grant-applications.phases.store', $pratica), ['phase' => 'final_report'])->assertSessionHas('error');

        $this->get(route('grant-applications.show', $pratica))->assertInertia(fn (Assert $page) => $page
            ->where('phases.1.label', 'SAL 1')
            ->where('phases.2.label', 'SAL 2')
            ->where('phases.2.mandatory', 1)
            ->where('phases.2.mandatory_satisfied', 0));
    }

    public function test_prima_della_concessione_non_si_apre_niente(): void
    {
        $pratica = $this->application();

        $this->actingAs($this->admin)->post(route('grant-applications.phases.store', $pratica), ['phase' => 'final_report'])
            ->assertSessionHas('error');
        $this->assertSame(1, $pratica->phases()->count());
    }

    public function test_la_prima_concessione_avvisa_chi_gestisce_il_bando_e_la_configurazione_vale_per_tutte(): void
    {
        $this->requirement('visura', GrantPhase::Application);

        $una = $this->granted();
        $due = $this->granted();
        $mai = $this->application();

        $avviso = Alert::query()->where('type', AlertType::ProgramPhaseToConfigure)->open()->sole();
        $this->assertSame($this->admin->id, $avviso->assigned_to);
        $this->assertNull($avviso->client_message);
        $this->assertStringContainsString('2 pratiche', $avviso->staff_message);

        // Il ricalcolo della notte lo tiene aperto, senza doppioni.
        app(AlertEngine::class)->refreshAll();
        $this->assertSame(1, Alert::query()->where('type', AlertType::ProgramPhaseToConfigure)->open()->count());

        $this->saveProgram([
            ['document_type_id' => $this->type('visura')->id, 'phase' => 'application'],
            ['document_type_id' => $this->type('quietanza')->id, 'phase' => 'final_report'],
        ]);

        $this->assertContains('quietanza|final_report', $this->titles($una));
        $this->assertContains('quietanza|final_report', $this->titles($due));
        $this->assertSame(['visura|application'], $this->titles($mai));
        $this->assertSame(0, Alert::query()->where('type', AlertType::ProgramPhaseToConfigure)->open()->count());
    }

    // ------------------------------------------------------------------
    // Il cliente
    // ------------------------------------------------------------------

    public function test_il_cliente_non_riceve_fasi_chiuse_ne_note_interne(): void
    {
        $this->requirement('visura', GrantPhase::Application, [
            'client_instructions' => 'Serve aggiornata.', 'internal_notes' => 'SEGRETO-INTERNO',
        ]);
        $this->requirement('quietanza', GrantPhase::FinalReport, ['client_instructions' => 'ISTRUZIONI-FUTURE']);

        $pratica = $this->application();
        // Una riga di una fase chiusa può già esistere, sulle vecchie pratiche.
        $chiuso = $pratica->documents()->create([
            'document_type_id' => $this->type('quietanza')->id,
            'grant_document_requirement_id' => $this->program->documentRequirements()->where('phase', 'final_report')->value('id'),
            'phase' => GrantPhase::FinalReport, 'is_mandatory' => true, 'title' => 'TITOLO-FUTURO',
        ]);

        $this->actingAs($this->clientUser);

        foreach ([route('client-area.applications.show', $pratica->id), route('client-area.index')] as $url) {
            $body = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('Serve aggiornata.', $body);

            foreach (['SEGRETO-INTERNO', 'ISTRUZIONI-FUTURE', 'TITOLO-FUTURO', 'Rendicontazione finale'] as $nascosto) {
                $this->assertStringNotContainsString($nascosto, $body, $url);
            }
        }

        $this->post(route('client-area.documents.store'), [
            'document_type_id' => $this->type('quietanza')->id,
            'file' => UploadedFile::fake()->create('q.pdf', 10, 'application/pdf'),
            'requirement_id' => $chiuso->id,
        ])->assertSessionHasErrors('file');

        // Né con un tipo diverso da quello chiesto.
        $this->post(route('client-area.documents.store'), [
            'document_type_id' => $this->type('quietanza')->id,
            'file' => UploadedFile::fake()->create('q.pdf', 10, 'application/pdf'),
            'requirement_id' => $pratica->openDocuments()->sole()->id,
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, ClientDocument::query()->count());
        $this->assertNull($chiuso->fresh()->client_document_id);
    }

    public function test_avvisi_e_richieste_al_cliente_non_nominano_le_fasi_chiuse(): void
    {
        $this->requirement('visura', GrantPhase::Application);
        $this->requirement('quietanza', GrantPhase::FinalReport);
        $pratica = $this->application();

        app(DocumentRequestService::class)->requestMissingFor($pratica, $this->admin);
        app(AlertEngine::class)->refreshAll();

        $this->assertSame([$this->type('visura')->id], DocumentRequest::query()->pluck('document_type_id')->all());
        $this->assertSame(0, Alert::query()->where('client_message', 'like', '%quietanza%')->count());
        $this->assertSame(1, Alert::query()->where('client_message', 'like', '%visura%')->where('type', AlertType::MissingMandatoryDocuments)->count());
    }

    public function test_una_fase_aperta_e_vuota_non_e_una_pagina_vuota(): void
    {
        $this->requirement('visura', GrantPhase::Application);
        $pratica = $this->granted();

        $this->actingAs($this->clientUser)->get(route('client-area.applications.show', $pratica->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('phases.1.label', 'Rendicontazione finale')
                ->where('phases.1.message', 'Stiamo preparando l\'elenco dei documenti di questa fase. Per ora non dovete fare niente.')
                ->where('phases.0.mandatory', 1));
    }

    // ------------------------------------------------------------------
    // I dati già scritti
    // ------------------------------------------------------------------

    public function test_prima_della_conversione_una_pratica_concessa_vede_quello_che_vedeva(): void
    {
        $pratica = $this->oldApplication(Status::InRealizzazione);
        $prima = $this->oldApplication(Status::Presentata);

        foreach ([$pratica, $prima] as $p) {
            foreach ([GrantPhase::Evaluation, GrantPhase::InterimReport, GrantPhase::FinalReport] as $fase) {
                $p->documents()->create(['document_type_id' => $this->type($fase->value)->id, 'phase' => $fase]);
            }
        }

        $this->assertSame(3, $pratica->openDocuments()->count());
        $this->assertSame(1, $prima->openDocuments()->count());
    }

    public function test_la_conversione_mostra_e_poi_applica_senza_perdere_niente(): void
    {
        $unica = $this->requirement('visura', GrantPhase::Evaluation, ['scope' => 'base']);
        $doppiaVecchia = $this->requirement('statuto', GrantPhase::Evaluation, ['client_instructions' => 'Testo vecchio.']);
        $doppiaNuova = $this->requirement('statuto', GrantPhase::Application, ['client_instructions' => 'Testo nuovo.']);
        $spesa = $this->requirement('fattura', GrantPhase::Evaluation);

        $pratica = $this->oldApplication(Status::InPreparazione);
        $pratica->documents()->delete();

        $file = ClientDocument::query()->create([
            'client_id' => $this->client->id, 'document_type_id' => $this->type('statuto')->id,
            'title' => 'Statuto', 'path' => 'x/statuto.pdf', 'original_filename' => 'statuto.pdf',
        ]);
        $riga = fn (array $extra): GrantApplicationDocument => $pratica->documents()->create($extra + ['is_mandatory' => true]);
        $conFile = $riga(['grant_document_requirement_id' => $doppiaVecchia->id, 'document_type_id' => $this->type('statuto')->id, 'phase' => 'evaluation', 'client_document_id' => $file->id, 'note' => 'Nota da tenere']);
        $vuota = $riga(['grant_document_requirement_id' => $doppiaNuova->id, 'document_type_id' => $this->type('statuto')->id, 'phase' => 'application']);
        $futura = $riga(['document_type_id' => $this->type('quietanza')->id, 'phase' => 'final_report', 'google_drive_file_url' => 'https://drive.example/x']);
        $vecchia = $riga(['title' => 'Vecchia voce', 'phase' => 'application']);
        $vecchia->forceFill(['migrated_from_checklist_id' => 7])->save();

        $prima = DB::table('grant_document_requirements')->get()->toJson().DB::table('grant_application_documents')->get()->toJson();

        $conversion = app(GrantPhaseConversion::class);
        $this->assertTrue($conversion->isPending('default'));

        $token = '';
        $this->actingAs($this->admin)->get(route('grant-programs.phases.preview'))->assertOk()
            ->assertInertia(function (Assert $page) use (&$token): void {
                $page->where('preview.empty', false)->count('preview.programs.0.rows', 3)->count('preview.applications.0.review', 2);
                $token = $page->toArray()['props']['preview']['token'];
            });

        // Guardare non cambia niente.
        $this->assertSame($prima, DB::table('grant_document_requirements')->get()->toJson().DB::table('grant_application_documents')->get()->toJson());

        $this->post(route('grant-programs.phases.apply'), ['token' => $token])->assertSessionHas('success');

        $this->assertSame(GrantPhase::Application, $unica->fresh()->phase);
        $this->assertSame('specific', $unica->fresh()->scope);
        $this->assertTrue($spesa->fresh()->needs_review);

        // Le due righe uguali diventano una, con i due testi.
        $this->assertFalse($doppiaVecchia->fresh()->is_active);
        $this->assertSame('Testo nuovo.', $doppiaNuova->fresh()->client_instructions);
        $this->assertStringContainsString('Testo vecchio.', $doppiaNuova->fresh()->internal_notes);

        // Sulla pratica resta la riga con il file e la nota.
        $this->assertSame($file->id, $conFile->fresh()->client_document_id);
        $this->assertSame('Nota da tenere', $conFile->fresh()->note);
        $this->assertSame($doppiaNuova->id, $conFile->fresh()->grant_document_requirement_id);
        $this->assertNull($vuota->fresh());

        $this->assertTrue($futura->fresh()->needs_review);
        $this->assertSame('https://drive.example/x', $futura->fresh()->google_drive_file_url);
        $this->assertTrue($vecchia->fresh()->needs_review);
        $this->assertSame(['application'], $pratica->phases()->pluck('phase')->map->value->all());

        // Una seconda volta non c'è più niente da fare.
        $this->assertFalse($conversion->isPending('default'));
        $this->assertTrue($conversion->preview('default')['empty']);

        // Il documento incerto lo sistema una persona.
        $this->post(route('grant-applications.documents.review', [$pratica, $vecchia->id]), ['phase' => 'application'])
            ->assertSessionHas('success');
        $this->assertFalse($vecchia->fresh()->needs_review);

        // Risalvare il bando non cancella la riga disattivata.
        $this->saveProgram([['document_type_id' => $this->type('visura')->id, 'phase' => 'application']]);
        $this->assertNotNull($doppiaVecchia->fresh());
    }

    public function test_se_i_dati_cambiano_dopo_l_anteprima_non_si_applica_niente(): void
    {
        $requirement = $this->requirement('visura', GrantPhase::Evaluation);
        $conversion = app(GrantPhaseConversion::class);
        $token = $conversion->preview('default')['token'];

        $this->requirement('statuto', GrantPhase::Evaluation);

        try {
            $conversion->apply('default', $token, $this->admin);
            $this->fail('La conversione doveva fermarsi.');
        } catch (RuntimeException) {
            $this->assertSame(GrantPhase::Evaluation, $requirement->fresh()->phase);
        }
    }

    public function test_la_conversione_riguarda_un_solo_studio(): void
    {
        Tenant::query()->firstOrCreate(['id' => 'studio-b'], ['name' => 'Studio B', 'is_active' => true]);
        $altrui = GrantProgram::factory()->create(['tenant_id' => 'studio-b']);
        $riga = $altrui->documentRequirements()->create(['document_type_id' => $this->type('visura')->id, 'phase' => 'evaluation', 'scope' => 'specific']);
        $this->requirement('visura', GrantPhase::Evaluation);

        $conversion = app(GrantPhaseConversion::class);
        $conversion->apply('default', $conversion->preview('default')['token'], $this->admin);

        $this->assertSame(GrantPhase::Evaluation, $riga->fresh()->phase);
        $this->assertTrue($conversion->isPending('studio-b'));
    }
}
