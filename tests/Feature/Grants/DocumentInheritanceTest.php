<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Jobs\NotifyDocumentChanges;
use App\Mail\ClientDigestMail;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentChange;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantPhaseService;
use App\Services\Notifications\DocumentChangeNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * La pratica eredita i documenti dal bando, tranne le sue eccezioni.
 */
class DocumentInheritanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->program = GrantProgram::factory()->create([
            'name' => 'Bando di prova', 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
        $this->requirement('visura');
    }

    private function type(string $code): DocumentType
    {
        return DocumentType::query()->firstOrCreate(['code' => $code], ['name' => 'Documento '.$code, 'is_base_document' => false]);
    }

    /** @param  array<string, mixed>  $extra */
    private function requirement(string $code, GrantPhase $phase = GrantPhase::Application, array $extra = []): GrantDocumentRequirement
    {
        return $this->program->documentRequirements()->create($extra + [
            'document_type_id' => $this->type($code)->id, 'phase' => $phase, 'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC, 'is_active' => true,
        ]);
    }

    private function client(string $name): Client
    {
        $client = Client::query()->create(['company_name' => $name, 'company_size' => 'micro']);
        User::factory()->create(['role' => 'client', 'client_id' => $client->id]);

        return $client;
    }

    private function application(Status $status = Status::Richiesta, ?Client $client = null): GrantApplication
    {
        $application = app(GrantApplicationService::class)->create([
            'client_id' => ($client ?? $this->client('Azienda '.fake()->unique()->numerify('###')))->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-'.fake()->unique()->numerify('####'),
        ], $this->admin);
        $application->forceFill(['status' => $status])->save();

        return $application->fresh();
    }

    /** @return array<int, string> i documenti che la pratica chiede, in ordine */
    private function required(GrantApplication $application): array
    {
        return $application->documents()->required()->get()->map(fn (GrantApplicationDocument $d): string => $d->documentType->code)->sort()->values()->all();
    }

    private function row(GrantApplication $application, string $code): GrantApplicationDocument
    {
        return $application->documents()->where('document_type_id', $this->type($code)->id)->sole();
    }

    private function attach(GrantApplication $application, string $code): ClientDocument
    {
        $file = ClientDocument::query()->create([
            'client_id' => $application->client_id, 'document_type_id' => $this->type($code)->id, 'title' => 'File caricato',
            'status' => 'current', 'path' => 'x/file.pdf', 'disk' => 'local', 'original_filename' => 'file.pdf',
        ]);
        $this->row($application, $code)->update(['client_document_id' => $file->id, 'status' => 'provided']);

        return $file;
    }

    /**
     * @param  array<int, string|array<string, mixed>>  $documents  codici, tutti nella «Domanda», o righe intere
     * @param  array<string, mixed>  $extra
     */
    private function save(array $documents, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->put(route('grant-programs.update', $this->program), $extra + [
            'name' => $this->program->name, 'aid_scheme' => 'not_applicable', 'status' => 'open',
            'document_requirements' => array_map(fn ($d): array => is_array($d) ? $d : [
                'document_type_id' => $this->type($d)->id, 'phase' => 'application',
            ], $documents),
        ]);
    }

    /** @param  array<int, string|array<string, mixed>>  $documents */
    private function saveAndConfirm(array $documents, string $notice = 'none'): void
    {
        $this->save($documents)->assertSessionHasErrors('documents_token');
        $this->save($documents, ['documents_token' => session('document_changes')['token'], 'documents_notice' => $notice])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    /** @param  array<string, mixed>  $extra */
    private function add(GrantApplication $application, string $code, string $to = 'application', array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->post(route('grant-applications.documents.store', $application), $extra + [
            'document_type_id' => $this->type($code)->id, 'phase' => 'application', 'is_mandatory' => true, 'applies_to' => $to,
        ]);
    }

    private function exclude(GrantApplication $application, string $code, ?string $reason = null): TestResponse
    {
        return $this->actingAs($this->admin)->post(
            route('grant-applications.documents.exclude', [$application, $this->row($application, $code)->id]),
            ['reason' => $reason]
        );
    }

    // ------------------------------------------------------------------
    // Per tutte le pratiche
    // ------------------------------------------------------------------

    public function test_per_tutte_arriva_alle_tre_aperte_e_non_alla_conclusa(): void
    {
        $aperte = [$this->application(), $this->application(), $this->application(Status::InPreparazione)];
        $conclusa = $this->application(Status::Chiusa);

        $this->add($aperte[0], 'bilancio', 'program')->assertSessionHasErrors('documents_token');

        // Finora è solo un'anteprima.
        $anteprima = session('document_changes');
        $this->assertSame(3, $anteprima['involved']);
        $this->assertCount(4, $anteprima['applications']);
        $esclusa = collect($anteprima['applications'])->firstWhere('id', $conclusa->id);
        $this->assertSame([], $esclusa['changes']);
        $this->assertStringContainsString('Chiusa', $esclusa['skipped'][0]);
        $this->assertSame(1, $this->program->documentRequirements()->count());
        $this->assertSame(['visura'], $this->required($aperte[0]));

        $this->add($aperte[0], 'bilancio', 'program', ['documents_token' => $anteprima['token']])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        foreach ($aperte as $pratica) {
            $this->assertSame(['bilancio', 'visura'], $this->required($pratica));
            $this->assertSame('Dal bando', $this->row($pratica, 'bilancio')->originLabel());
        }

        $this->assertSame(['visura'], $this->required($conclusa));
        $this->assertSame(2, $this->program->documentRequirements()->count());
    }

    public function test_annullare_dall_anteprima_non_cambia_niente_e_non_avvisa(): void
    {
        Queue::fake();
        $pratica = $this->application();
        $prima = $this->program->fresh()->getAttributes();

        $this->save(['visura', 'bilancio'], ['name' => 'Nome nuovo', 'documents_notice' => 'platform_email'])
            ->assertSessionHasErrors('documents_token');

        $this->assertSame($prima, $this->program->fresh()->getAttributes());
        $this->assertSame(1, $this->program->documentRequirements()->count());
        $this->assertSame(['visura'], $this->required($pratica));
        $this->assertSame(0, GrantDocumentChange::query()->count());
        $this->assertSame(0, ClientNotification::query()->count());
        Queue::assertNotPushed(NotifyDocumentChanges::class);
    }

    public function test_se_i_dati_cambiano_dopo_l_anteprima_la_conferma_non_vale(): void
    {
        $pratica = $this->application();
        $this->save(['visura', 'bilancio']);
        $token = session('document_changes')['token'];

        $nuova = $this->application();
        $this->save(['visura', 'bilancio'], ['documents_token' => $token])->assertSessionHasErrors('documents_token');

        $this->assertTrue(session('document_changes')['stale']);
        $this->assertSame(['visura'], $this->required($pratica));
        $this->assertSame(['visura'], $this->required($nuova));
    }

    public function test_se_si_ferma_a_meta_non_resta_niente(): void
    {
        $una = $this->application();
        $due = $this->application();
        $this->save(['visura', 'bilancio']);
        $token = session('document_changes')['token'];

        // Si rompe scrivendo sulla seconda pratica.
        GrantApplicationDocument::creating(function (GrantApplicationDocument $row) use ($due): void {
            if ($row->grant_application_id === $due->id) {
                throw new RuntimeException('Guasto di prova');
            }
        });
        $this->save(['visura', 'bilancio'], ['documents_token' => $token, 'documents_notice' => 'platform'])->assertServerError();
        GrantApplicationDocument::flushEventListeners();

        $this->assertSame(1, $this->program->documentRequirements()->count());
        $this->assertSame(['visura'], $this->required($una));
        $this->assertSame(0, GrantDocumentChange::query()->count());
        $this->assertSame(0, ClientNotification::query()->count());
    }

    public function test_un_operatore_aggiunge_solo_alla_sua_pratica(): void
    {
        $pratica = $this->application();
        $operatore = User::factory()->create(['role' => 'editor']);
        $operatore->assignedClients()->attach($pratica->client_id);

        $this->add($pratica, 'bilancio', 'program', as: $operatore)->assertForbidden();
        $this->assertSame(1, $this->program->documentRequirements()->count());

        $this->add($pratica, 'bilancio', as: $operatore)->assertSessionHasNoErrors();
        $this->assertSame(['bilancio', 'visura'], $this->required($pratica));

        $this->actingAs($operatore)->get(route('grant-applications.show', $pratica))
            ->assertInertia(fn (Assert $page) => $page->where('can.edit_documents', true)->where('can.add_to_program', false));

        // Un altro cliente resta fuori portata, e il cliente non decide i suoi documenti.
        $altra = $this->application();
        $this->add($altra, 'bilancio', as: $operatore)->assertForbidden();
        $cliente = User::query()->where('client_id', $pratica->client_id)->where('role', 'client')->sole();
        $this->add($pratica, 'preventivo', as: $cliente)->assertForbidden();
    }

    public function test_un_documento_gia_nel_bando_non_si_aggiunge_due_volte(): void
    {
        $pratica = $this->application();

        $this->add($pratica, 'visura', 'program')->assertSessionHasErrors(['document_type_id' => 'Il bando chiede già questo documento nella stessa fase.']);
        $this->add($pratica, 'visura')->assertSessionHasErrors('document_type_id');
        $this->assertSame(['visura'], $this->required($pratica));
    }

    // ------------------------------------------------------------------
    // Le eccezioni della pratica
    // ------------------------------------------------------------------

    public function test_solo_per_questa_pratica_non_tocca_bando_ne_altre(): void
    {
        $qui = $this->application();
        $altra = $this->application();

        $this->add($qui, 'perizia', extra: ['client_instructions' => 'Con timbro.'])->assertSessionHasNoErrors();

        $this->assertSame(['perizia', 'visura'], $this->required($qui));
        $this->assertSame('Aggiunto qui', $this->row($qui, 'perizia')->originLabel());
        $this->assertSame(['visura'], $this->required($altra));
        $this->assertSame(1, $this->program->documentRequirements()->count());

        // Il bando che cambia non lo toglie; il bando che lo chiede a tutti non lo raddoppia.
        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(['bilancio', 'perizia', 'visura'], $this->required($qui));
        $this->saveAndConfirm(['visura', 'bilancio', 'perizia']);
        $this->assertSame(1, $qui->documents()->where('document_type_id', $this->type('perizia')->id)->count());
        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(['bilancio', 'perizia', 'visura'], $this->required($qui));
        $this->assertSame(['bilancio', 'visura'], $this->required($altra));

        // Il cliente legge le istruzioni scritte sulla pratica.
        $cliente = User::query()->where('client_id', $qui->client_id)->where('role', 'client')->sole();
        $this->actingAs($cliente)->get(route('client-area.applications.show', $qui->id))
            ->assertInertia(fn (Assert $page) => $page->where(
                'documents', fn ($documents): bool => collect($documents)->contains('instructions', 'Con timbro.')
            ));
    }

    public function test_un_documento_disattivato_non_ricompare(): void
    {
        $qui = $this->application();
        $altra = $this->application();
        $file = $this->attach($qui, 'visura');
        app(DocumentRequestService::class)->request($qui->client, ['document_type_id' => $this->type('visura')->id, 'grant_application_id' => $qui->id], $this->admin);

        $this->exclude($qui, 'visura', 'Ditta individuale')->assertSessionHas('success');

        $this->assertSame([], $this->required($qui));
        $this->assertSame(['visura'], $this->required($altra));
        $this->assertTrue($this->program->documentRequirements()->sole()->is_active);
        $this->assertSame($file->id, $this->row($qui, 'visura')->client_document_id);
        $this->assertNotNull($file->fresh());
        $this->assertSame(DocumentRequest::STATUS_WAIVED, DocumentRequest::query()->sole()->status);

        // Cambi del bando: un'aggiunta, l'obbligo, e perfino toglierlo e rimetterlo.
        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->saveAndConfirm([['document_type_id' => $this->type('visura')->id, 'phase' => 'application', 'is_mandatory' => false], 'bilancio']);
        $this->saveAndConfirm(['bilancio']);
        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(['bilancio'], $this->required($qui));
        $this->assertSame(['bilancio', 'visura'], $this->required($altra));
        $this->assertSame(1, $altra->documents()->where('document_type_id', $this->type('visura')->id)->count());

        // Né ricompare quando la pratica cambia stato.
        app(GrantApplicationService::class)->syncRequiredDocuments($qui, $this->admin);
        $this->assertSame(['bilancio'], $this->required($qui));

        // Lo studio lo vede e può riattivarlo.
        $this->actingAs($this->admin)->get(route('grant-applications.show', $qui))
            ->assertInertia(fn (Assert $page) => $page->where('application.documents', fn ($rows): bool => collect($rows)->contains(
                fn ($r): bool => ($r['not_required']['reason'] ?? null) === 'Ditta individuale' && $r['not_required']['by_program'] === false
            )));
        $this->delete(route('grant-applications.documents.readmit', [$qui, $this->row($qui, 'visura')->id]))->assertSessionHas('success');
        $this->assertSame(['bilancio', 'visura'], $this->required($qui));
    }

    public function test_un_documento_disattivato_non_blocca_e_non_arriva_al_cliente(): void
    {
        $pratica = $this->application(Status::InPreparazione);
        $pratica->update(['planned_investment_amount' => 10000]);
        $cliente = User::query()->where('client_id', $pratica->client_id)->where('role', 'client')->sole();
        $presenta = fn (): TestResponse => $this->actingAs($this->admin)->post(route('grant-applications.transition', $pratica), ['status' => 'presentata']);

        $presenta();
        $this->assertSame(Status::InPreparazione, $pratica->fresh()->status);

        $this->exclude($pratica, 'visura');
        $this->assertCount(0, app(DocumentRequestService::class)->requestMissingFor($pratica->fresh(), $this->admin));
        $this->actingAs($cliente)->get(route('client-area.applications.show', $pratica->id))
            ->assertInertia(fn (Assert $page) => $page->where('documents', [])->missing('application.document_history'));

        $presenta();
        $this->assertSame(Status::Presentata, $pratica->fresh()->status);
        $this->assertSame([], $this->required($pratica));
    }

    public function test_una_pratica_conclusa_non_si_modifica_e_un_id_di_un_altra_pratica_non_vale(): void
    {
        $chiusa = $this->application(Status::Chiusa);
        $altra = $this->application();

        $this->add($chiusa, 'bilancio')->assertSessionHasErrors('document_type_id');
        $this->exclude($chiusa, 'visura')->assertSessionHas('error');
        $this->assertSame(['visura'], $this->required($chiusa));

        $this->post(route('grant-applications.documents.exclude', [$altra, $this->row($chiusa, 'visura')->id]))->assertNotFound();
        $this->assertSame(['visura'], $this->required($altra));
    }

    public function test_un_altro_studio_non_vede_e_non_tocca_niente(): void
    {
        config(['fianca.tenancy_enforced' => true]);
        Tenant::query()->firstOrCreate(['id' => 'studio-b'], ['name' => 'Studio B', 'is_active' => true]);
        $estraneo = User::factory()->admin()->create(['tenant_id' => 'studio-b']);
        $pratica = $this->application();
        $riga = $this->row($pratica, 'visura');

        $this->assertContains($this->add($pratica, 'bilancio', as: $estraneo)->status(), [403, 404]);
        $this->assertContains($this->add($pratica, 'bilancio', 'program', as: $estraneo)->status(), [403, 404]);
        $this->assertContains($this->post(route('grant-applications.documents.exclude', [$pratica, $riga->id]))->status(), [403, 404]);

        $this->assertNull($riga->fresh()->not_required_at);
        $this->assertSame(1, GrantApplicationDocument::query()->count());
        $this->assertSame(1, GrantDocumentRequirement::query()->count());
    }

    // ------------------------------------------------------------------
    // Fasi presentate
    // ------------------------------------------------------------------

    public function test_una_domanda_presentata_tiene_i_suoi_documenti(): void
    {
        $presentata = $this->application(Status::Presentata);
        $aperta = $this->application();
        $this->program->documentRequirements()->update(['client_instructions' => 'Istruzioni di allora']);

        $this->save(['bilancio']);
        $voce = collect(session('document_changes')['applications'])->firstWhere('id', $presentata->id);
        $this->assertSame([], $voce['changes']);
        $this->assertStringContainsString('la domanda è già presentata', implode(' ', $voce['skipped']));

        $this->saveAndConfirm(['bilancio']);
        $this->assertSame(['bilancio'], $this->required($aperta));
        $this->assertSame(['visura'], $this->required($presentata));
        $this->assertSame('Istruzioni di allora', $this->row($presentata, 'visura')->instructionsForClient());

        // A mano sì, finché la pratica è in corso.
        $this->add($presentata, 'integrazione')->assertSessionHasNoErrors();
        $this->assertSame(['integrazione', 'visura'], $this->required($presentata));

        // Un ricorso accolto non riapre l'elenco.
        $presentata->forceFill(['status' => Status::InIstruttoria])->save();
        app(GrantApplicationService::class)->syncRequiredDocuments($presentata->fresh(), $this->admin);
        $this->assertSame(['integrazione', 'visura'], $this->required($presentata));
    }

    public function test_ogni_sal_si_ferma_quando_e_presentato(): void
    {
        $this->program->update(['has_interim_reports' => true]);
        $this->requirement('fatture', GrantPhase::InterimReport);
        $pratica = $this->application(Status::InRealizzazione);
        $fasi = app(GrantPhaseService::class);
        $pratica->phases()->create(['phase' => GrantPhase::InterimReport, 'number' => 1]);
        $pratica->phases()->create(['phase' => GrantPhase::InterimReport, 'number' => 2]);
        app(GrantApplicationService::class)->syncRequiredDocuments($pratica, $this->admin);

        $this->assertNull($fasi->frozenReason($pratica, GrantPhase::InterimReport, 1));
        $pratica->statusHistory()->create(['from_status' => 'sal_in_corso', 'to_status' => 'in_realizzazione', 'changed_at' => now()]);

        $sal = fn (string $code): array => ['document_type_id' => $this->type($code)->id, 'phase' => 'interim_report'];
        $this->saveAndConfirm(['visura', $sal('fatture'), $sal('foto')]);

        $this->assertSame([2], $pratica->documents()->where('document_type_id', $this->type('foto')->id)->pluck('phase_number')->all());
        $this->assertSame([1, 2], $pratica->documents()->where('document_type_id', $this->type('fatture')->id)->orderBy('phase_number')->pluck('phase_number')->all());
    }

    public function test_non_ammessa_ed_erogata_non_ricevono_modifiche(): void
    {
        $ferme = [$this->application(Status::NonAmmessa), $this->application(Status::Erogata), $this->application(Status::Archiviata), $this->application(Status::Rinunciata)];
        $this->application();

        $this->saveAndConfirm(['visura', 'bilancio']);

        foreach ($ferme as $pratica) {
            $this->assertSame(['visura'], $this->required($pratica));
        }
    }

    // ------------------------------------------------------------------
    // Togliere dal bando
    // ------------------------------------------------------------------

    public function test_togliere_dal_bando_conserva_il_file_e_lo_segnala(): void
    {
        $this->requirement('bilancio');
        $conFile = $this->application();
        $senza = $this->application();
        $file = $this->attach($conFile, 'bilancio');

        $this->save(['visura']);
        $this->assertStringContainsString('Il file già caricato resta', json_encode(session('document_changes'), JSON_UNESCAPED_UNICODE));

        $this->saveAndConfirm(['visura']);
        $this->assertSame(['visura'], $this->required($conFile));
        $this->assertSame(['visura'], $this->required($senza));
        $this->assertSame($file->id, $this->row($conFile, 'bilancio')->client_document_id);
        $this->assertNotNull($file->fresh());

        $tolti = fn (GrantApplication $p, int $quanti) => $this->get(route('grant-applications.show', $p))
            ->assertInertia(fn (Assert $page) => $page->where('application.documents', fn ($rows): bool => collect($rows)->where('not_required.by_program', true)->count() === $quanti));
        $tolti($conFile, 1);
        $tolti($senza, 0);

        // Rimesso: torna la stessa riga, con il suo file.
        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(['bilancio', 'visura'], $this->required($conFile));
        $this->assertSame($file->id, $this->row($conFile, 'bilancio')->client_document_id);
    }

    public function test_una_pratica_rimasta_indietro_si_aggiorna_al_primo_salvataggio(): void
    {
        $pratica = $this->application();
        $this->requirement('bilancio');
        $this->assertSame(['visura'], $this->required($pratica));

        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(['bilancio', 'visura'], $this->required($pratica));

        // Da qui in poi salvare senza cambiare i documenti non chiede niente.
        $this->save(['visura', 'bilancio'])->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------------
    // Avvisi e storico
    // ------------------------------------------------------------------

    public function test_un_solo_messaggio_per_cliente_e_nessun_doppione(): void
    {
        $cliente = $this->client('Due pratiche');
        $this->application(client: $cliente);
        $this->application(client: $cliente);
        $conclusa = $this->application(Status::Chiusa);

        $this->saveAndConfirm(['visura', 'bilancio', 'preventivo'], 'platform');

        $avviso = ClientNotification::query()->sole();
        $this->assertSame($cliente->id, $avviso->client_id);
        $this->assertNotSame($conclusa->client_id, $avviso->client_id);
        $this->assertStringContainsString('Documento bilancio, Documento preventivo', $avviso->body);
        $this->assertSame(2, substr_count($avviso->body, 'Documento bilancio'));

        // Il lavoro riparte dopo un errore: chi l'ha già ricevuto non lo riceve due volte.
        $gruppo = GrantDocumentChange::query()->firstOrFail()->batch;
        $this->assertSame(0, app(DocumentChangeNotice::class)->send($gruppo, false));
        $this->assertSame(1, ClientNotification::query()->count());

        // «Solo in piattaforma» non entra nel riepilogo email.
        Mail::fake();
        $this->artisan('fianca:send-client-digest');
        Mail::assertNothingSent();
    }

    public function test_piattaforma_ed_email_entra_nel_riepilogo_e_nessun_avviso_non_avvisa(): void
    {
        $this->application();

        $this->saveAndConfirm(['visura', 'bilancio']);
        $this->assertSame(0, ClientNotification::query()->count());

        $this->saveAndConfirm(['visura', 'bilancio', 'preventivo'], 'platform_email');
        Mail::fake();
        $this->artisan('fianca:send-client-digest');
        $this->artisan('fianca:send-client-digest');
        Mail::assertSent(ClientDigestMail::class, 1);
    }

    public function test_si_avvisa_solo_chi_ha_quella_fase_aperta(): void
    {
        $this->program->update(['has_interim_reports' => true]);
        $avanti = $this->application(Status::InRealizzazione);
        $avanti->phases()->create(['phase' => GrantPhase::InterimReport, 'number' => 1]);
        $this->application();

        $this->saveAndConfirm(['visura', ['document_type_id' => $this->type('fatture')->id, 'phase' => 'interim_report']], 'platform');

        $this->assertSame([$avanti->client_id], ClientNotification::query()->pluck('client_id')->all());
    }

    public function test_lo_storico_dice_chi_cosa_e_per_chi(): void
    {
        $pratica = $this->application();
        $this->add($pratica, 'perizia');
        $this->exclude($pratica, 'visura', 'Non serve');
        $this->saveAndConfirm(['visura', 'bilancio']);

        $this->get(route('grant-applications.show', $pratica))->assertInertia(fn (Assert $page) => $page
            ->has('application.document_history', 3)
            ->where('application.document_history.0.scope_label', 'Per tutto il bando')
            ->where('application.document_history.0.user_name', $this->admin->name)
            ->where('application.document_history.1.scope_label', 'Solo questa pratica')
            ->where('application.document_history.1.reason', 'Non serve')
            ->where('application.document_history.2.text', 'Aggiunto'));

        $cliente = User::query()->where('client_id', $pratica->client_id)->where('role', 'client')->sole();
        $this->assertStringNotContainsString('Non serve', $this->actingAs($cliente)->get(route('client-area.applications.show', $pratica->id))->getContent());
    }
}
