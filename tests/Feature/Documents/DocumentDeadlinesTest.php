<?php

namespace Tests\Feature\Documents;

use App\Enums\ClientNotificationType;
use App\Enums\GrantApplicationStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNotification;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantProgram;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Notifications\ClientNotifier;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Scadenze dei documenti, versioni nuove, archivio e documenti riservati.
 */
class DocumentDeadlinesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Client $client;

    private DocumentType $visura;

    private DocumentType $relazione;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-01 09:00');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = $this->company('Alfa');
        $this->customer = User::factory()->create(['role' => 'client', 'client_id' => $this->client->id, 'must_change_password' => false]);
        $this->visura = $this->type('visura_test', true, 180);
        $this->relazione = $this->type('relazione_test', false);
        $this->program = GrantProgram::factory()->create();
    }

    private function company(string $name): Client
    {
        return Client::query()->create(['tenant_id' => 'default', 'company_name' => $name, 'company_size' => 'micro']);
    }

    private function type(string $code, bool $base, ?int $days = null): DocumentType
    {
        return DocumentType::factory()->create([
            'code' => $code,
            'name' => 'Tipo '.$code,
            'is_base_document' => $base,
            'requires_year' => false,
            'default_validity_days' => $days,
            'expiry_source' => $days === null ? DocumentType::EXPIRY_NONE : DocumentType::EXPIRY_FIXED_DAYS,
        ]);
    }

    private function ask(DocumentType $type, ?int $maxAge = null): void
    {
        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => 'application',
            'scope' => $type->is_base_document ? 'base' : 'specific',
            'is_mandatory' => true,
            'max_age_days' => $maxAge,
        ]);
    }

    private function practice(): GrantApplication
    {
        return app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
        ], $this->admin);
    }

    /** @param  array<string, mixed>  $data */
    private function upload(DocumentType $type, array $data = [], bool $verify = true, string $source = ClientDocument::SOURCE_STAFF): ClientDocument
    {
        $document = app(ClientDocumentService::class)->store(
            $this->client, $type, UploadedFile::fake()->create('file.pdf', 10, 'application/pdf'), $data, $this->admin, $source
        );

        if (! $verify) {
            return $document;
        }

        $this->actingAs($this->admin)->post(route('clients.documents.verify', [$this->client, $document]))->assertSessionHas('success');

        return $document->refresh();
    }

    /** I promemoria di scadenza arrivati al cliente. */
    private function morning(string $date): int
    {
        Carbon::setTestNow($date.' 07:00');
        app(TenantRuntime::class)->forTenant('default', function (): void {
            app(AlertEngine::class)->refreshAll();
            app(ClientNotifier::class)->syncFromAlerts();
        });

        return ClientNotification::query()->withoutGlobalScopes()
            ->where('user_id', $this->customer->id)
            ->where('dedupe_key', 'like', 'document-expiry:%')
            ->count();
    }

    public function test_una_visura_in_scadenza_da_un_solo_promemoria_per_intervallo(): void
    {
        // Scade il 31/12/2026.
        $visura = $this->upload($this->visura, ['document_date' => '2026-07-04']);
        $this->assertSame('2026-12-31', $visura->expires_at->toDateString());

        $this->assertSame(1, $this->morning('2026-12-02'), 'a 29 giorni il primo');
        $this->assertSame(1, $this->morning('2026-12-03'), 'il giorno dopo niente');
        $this->assertSame(1, $this->morning('2026-12-20'));
        $this->assertSame(2, $this->morning('2026-12-24'), 'a 7 giorni il secondo');
        $this->assertSame(2, $this->morning('2026-12-28'));
        $this->assertSame(3, $this->morning('2027-01-01'), 'scaduta');
        $this->assertSame(3, $this->morning('2027-01-09'));

        // Un avviso chiuso a mano e riaperto non ripete il promemoria.
        Alert::query()->withoutGlobalScopes()->where('dedupe_key', 'document_expired:'.$visura->id)->update(['status' => Alert::STATUS_RESOLVED]);
        $this->assertSame(3, $this->morning('2027-01-10'));
    }

    public function test_un_promemoria_gia_mandato_prima_degli_intervalli_non_si_ripete(): void
    {
        $visura = $this->upload($this->visura, ['document_date' => '2026-07-04']);
        app(AlertEngine::class)->refreshAll();
        $alert = Alert::query()->where('dedupe_key', 'document_expiring:'.$visura->id)->firstOrFail();
        app(ClientNotifier::class)->notify($this->client, ClientNotificationType::Scadenza, 'x', 'x', 'alert:'.$alert->id);

        $this->assertSame(0, $this->morning('2026-12-02'));
        $this->assertSame(1, $this->morning('2026-12-24'));
    }

    public function test_gli_intervalli_si_scelgono_in_configurazioni(): void
    {
        $this->actingAs($this->admin)->put(route('settings.update'), ['studio.document_expiry_steps' => 'domani'])->assertSessionHasErrors();

        app(TenantRuntime::class)->forTenant('default', fn () => app(SettingsManager::class)->setMany(['studio.document_expiry_steps' => '10']));
        $this->upload($this->visura, ['document_date' => '2026-07-04']);

        $this->assertSame(0, $this->morning('2026-12-15'));
        $this->assertSame(1, $this->morning('2026-12-21'));
        $this->assertSame(1, $this->morning('2026-12-28'));
    }

    public function test_niente_promemoria_per_versioni_superate_e_pratiche_concluse(): void
    {
        $this->ask($this->visura);
        $practice = $this->practice();
        $this->upload($this->visura, ['document_date' => '2026-07-04']);
        $this->upload($this->visura, ['document_date' => '2026-11-30']);
        $this->assertSame(0, $this->morning('2026-12-24'), 'la vecchia versione tace');

        Carbon::setTestNow('2027-05-20 09:00');
        $practice->update(['status' => GrantApplicationStatus::Erogata]);
        $this->assertFalse($practice->refresh()->status->isOpen());
        $this->assertSame(0, $this->morning('2027-05-20'), 'tutto concluso: nessuno la chiede più');

        $practice->update(['status' => GrantApplicationStatus::InPreparazione]);
        $this->assertSame(1, $this->morning('2027-05-21'));
    }

    public function test_non_si_sollecitano_le_richieste_di_una_pratica_conclusa(): void
    {
        $practice = $this->practice();
        app(DocumentRequestService::class)->request($this->client, [
            'document_type_id' => $this->relazione->id, 'grant_application_id' => $practice->id, 'due_at' => '2026-11-01',
        ], $this->admin);

        $this->assertCount(1, app(DocumentRequestService::class)->dueForReminder());
        $practice->update(['status' => GrantApplicationStatus::Erogata]);
        $this->assertCount(0, app(DocumentRequestService::class)->dueForReminder());
    }

    public function test_un_bando_puo_volere_un_documento_piu_recente(): void
    {
        $this->ask($this->visura, maxAge: 90);
        $old = $this->upload($this->visura, ['document_date' => '2026-08-01']);
        $row = $this->practice()->documents()->firstOrFail();

        // Per lo studio vale ancora, per questo bando no: non si collega da sola.
        $this->assertTrue($old->isUsable());
        $this->assertSame(GrantApplicationDocument::STATUS_MISSING, $row->status);

        $new = $this->upload($this->visura, ['document_date' => '2026-11-20']);
        $this->assertSame($new->id, $row->refresh()->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_VERIFIED, $row->status);

        // Vale fino al 18/02/2027: il promemoria segue il bando, non i 180 giorni.
        $this->assertSame(0, $this->morning('2027-01-10'));
        $this->assertSame(1, $this->morning('2027-01-25'));
        $this->assertStringContainsString('90 giorni', (string) Alert::query()->withoutGlobalScopes()->where('dedupe_key', 'document_expiring:'.$new->id)->value('staff_message'));

        Carbon::setTestNow('2027-02-20 09:00');
        app(GrantApplicationService::class)->refreshDocumentStatuses($row->application);
        $this->assertSame(GrantApplicationDocument::STATUS_EXPIRED, $row->refresh()->status);
    }

    public function test_quello_gia_presentato_non_scade_dopo(): void
    {
        $this->ask($this->visura);
        $this->upload($this->visura, ['document_date' => '2026-11-20']);
        $practice = $this->practice();
        $practice->update(['status' => GrantApplicationStatus::Presentata]);

        Carbon::setTestNow('2027-12-01 09:00');
        app(GrantApplicationService::class)->refreshDocumentStatuses($practice->refresh());
        $this->assertSame(GrantApplicationDocument::STATUS_VERIFIED, $practice->documents()->firstOrFail()->status);
    }

    public function test_la_validita_scelta_da_uno_studio_non_tocca_gli_altri(): void
    {
        $this->actingAs($this->admin)->get(route('settings.document-validity.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/DocumentValidity')->has('types')->has('others'));

        $this->put(route('settings.document-validity.update'), ['days' => [$this->visura->id => 0]])->assertSessionHasErrors();
        $this->put(route('settings.document-validity.update'), ['days' => [$this->visura->id => 60, $this->relazione->id => null]])->assertSessionHas('success');

        $this->assertDatabaseCount('document_type_validities', 1);
        $this->assertSame('2027-01-19', $this->upload($this->visura, ['document_date' => '2026-11-20'])->expires_at->toDateString());

        $tenants = app(TenantRuntime::class);
        $this->assertSame(60, $tenants->forTenant('default', fn () => $this->visura->validityDays()));
        Tenant::factory()->create(['id' => 'altro']);
        $this->assertSame(180, $tenants->forTenant('altro', fn () => $this->visura->validityDays()));

        // Tornare al valore comune toglie la scelta.
        $this->put(route('settings.document-validity.update'), ['days' => [$this->visura->id => 180]]);
        $this->assertDatabaseCount('document_type_validities', 0);

        $operator = User::factory()->create(['role' => 'editor', 'must_change_password' => false]);
        $this->actingAs($operator)->put(route('settings.document-validity.update'), ['days' => [$this->visura->id => 1]])->assertForbidden();
    }

    public function test_un_documento_che_scade_non_si_verifica_senza_la_data(): void
    {
        $document = $this->upload($this->visura, [], verify: false, source: ClientDocument::SOURCE_DRIVE);
        $url = route('clients.documents.verify', [$this->client, $document]);

        $this->actingAs($this->admin)->post($url)->assertSessionHas('error');
        $this->assertFalse($document->refresh()->isVerified());

        $this->post($url, ['document_date' => '2026-11-20'])->assertSessionHas('success');
        $this->assertTrue($document->refresh()->isVerified());
        $this->assertSame('2027-05-19', $document->expires_at->toDateString());
    }

    public function test_la_versione_nuova_prende_il_posto_della_vecchia(): void
    {
        $this->ask($this->visura);
        $old = $this->upload($this->visura, ['document_date' => '2026-07-04']);
        $row = $this->practice()->documents()->firstOrFail();
        $this->assertSame($old->id, $row->client_document_id);

        $new = $this->upload($this->visura, ['document_date' => '2026-11-30'], verify: false);
        $this->assertSame($old->id, $row->refresh()->client_document_id, 'finché nessuno l\'ha verificata resta la vecchia');

        $this->actingAs($this->admin)->post(route('clients.documents.verify', [$this->client, $new]));
        $this->assertSame($new->id, $row->refresh()->client_document_id);
        $this->assertNotNull($old->fresh(), 'la vecchia versione resta in archivio');
    }

    public function test_si_collega_un_file_dell_archivio_a_un_documento_gia_richiesto(): void
    {
        $this->ask($this->relazione);
        $practice = $this->practice();
        $row = $practice->documents()->firstOrFail();
        $file = $this->upload($this->relazione, ['title' => 'Relazione tecnica']);
        $wrong = $this->upload($this->visura, ['document_date' => '2026-11-20']);
        app(DocumentRequestService::class)->requestMissingFor($practice, $this->admin);

        $this->actingAs($this->admin)->get(route('grant-applications.show', $practice))
            ->assertInertia(fn (AssertableInertia $page) => $page->where("linkable.{$row->id}.0.id", $file->id)->has("linkable.{$row->id}", 1));

        $url = route('grant-applications.documents.link', [$practice, $row->id]);
        $this->post($url, ['client_document_id' => $wrong->id])->assertSessionHas('error');
        $this->assertNull($row->refresh()->client_document_id);

        $this->post($url, ['client_document_id' => $file->id])->assertSessionHas('success');
        $this->assertSame($file->id, $row->refresh()->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_VERIFIED, $row->status);
        $this->assertSame($this->admin->id, $row->linked_by);
        $this->assertSame(0, DocumentRequest::query()->where('status', DocumentRequest::STATUS_PENDING)->count());

        // È specifico: un'altra pratica non può usarlo, e glielo si chiede.
        $other = $this->practice();
        $otherRow = $other->documents()->firstOrFail();
        $this->post(route('grant-applications.documents.link', [$other, $otherRow->id]), ['client_document_id' => $file->id])->assertSessionHas('error');
        $this->assertCount(1, app(DocumentRequestService::class)->requestMissingFor($other, $this->admin));
    }

    public function test_non_si_collega_il_file_di_un_altra_azienda_ne_senza_permesso(): void
    {
        $this->ask($this->relazione);
        $practice = $this->practice();
        $row = $practice->documents()->firstOrFail();
        $mine = $this->client;
        $this->client = $this->company('Beta');
        $theirs = $this->upload($this->relazione);
        $this->client = $mine;

        $url = route('grant-applications.documents.link', [$practice, $row->id]);
        $this->actingAs($this->admin)->post($url, ['client_document_id' => $theirs->id])->assertNotFound();

        $viewer = User::factory()->create(['role' => 'viewer', 'must_change_password' => false]);
        $viewer->assignedClients()->attach($mine);
        $this->actingAs($viewer)->post($url, ['client_document_id' => $theirs->id])->assertForbidden();
        $this->assertNull($row->refresh()->client_document_id);
    }

    public function test_i_documenti_riservati_li_apre_solo_chi_lavora_sull_azienda(): void
    {
        $reserved = $this->upload($this->type('centrale_rischi', true));
        $plain = $this->upload($this->visura, ['document_date' => '2026-11-20']);
        $url = fn (ClientDocument $d): string => route('clients.documents.download', [$this->client, $d]);

        $people = [];

        foreach (['viewer', 'editor'] as $role) {
            $people[$role] = User::factory()->create(['role' => $role, 'must_change_password' => false]);
            $people[$role]->assignedClients()->attach($this->client);
        }

        $this->actingAs($people['viewer'])->get($url($plain))->assertOk();
        $this->get($url($reserved))->assertForbidden();
        $this->get(route('clients.documents.index', $this->client))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'documents',
                fn ($rows): bool => collect($rows)->firstWhere('id', $reserved->id)['can_download'] === false
                    && collect($rows)->firstWhere('id', $plain->id)['can_download'] === true
            ));

        $this->actingAs($people['editor'])->get($url($reserved))->assertOk();

        $stranger = User::factory()->create(['role' => 'editor', 'must_change_password' => false]);
        $this->actingAs($stranger)->get($url($reserved))->assertForbidden();
        $this->actingAs($this->customer)->get(route('client-area.documents.download', $reserved->id))->assertOk();
    }
}
