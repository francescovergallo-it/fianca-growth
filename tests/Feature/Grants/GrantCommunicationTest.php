<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantCommunication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GrantCommunicationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake((string) config('finanza.documents.disk', 'local'));

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->application = $this->makeApplication('PRA-1');
    }

    private function makeApplication(string $code): GrantApplication
    {
        $client = Client::query()->create(['tenant_id' => 'default', 'company_name' => "Azienda {$code}", 'company_size' => 'piccola']);

        return app(GrantApplicationService::class)->create(['client_id' => $client->id, 'grant_program_id' => GrantProgram::factory()->create()->id, 'code' => $code], $this->admin);
    }

    private function data(array $extra = []): array
    {
        return ['direction' => 'ricevuta', 'channel' => 'pec', 'communicated_at' => today()->subDay()->toDateString(), 'subject' => 'Richiesta di chiarimenti', 'protocol_number' => '123/2026', ...$extra];
    }

    public function test_si_registra_con_protocollo_allegati_e_termine(): void
    {
        $this->actingAs($this->admin)->post(route('grant-applications.communications.store', $this->application), $this->data([
            'reply_due_at' => today()->addDays(5)->toDateString(),
            'files' => [UploadedFile::fake()->create('pec.pdf', 10, 'application/pdf')],
        ]))->assertSessionHasNoErrors();

        $row = GrantCommunication::query()->sole();
        $file = $row->files()->sole();

        $this->get(route('grant-applications.communications.index', $this->application))->assertInertia(fn (Assert $page) => $page
            ->where('communications.0.protocol_number', '123/2026')
            ->where('communications.0.files.0.name', 'pec.pdf')
            ->missing('communications.0.files.0.path'));
        $this->get(route('grant-applications.communications.download', [$this->application, $row, $file->id]))->assertDownload('pec.pdf');
    }

    public function test_il_termine_e_facoltativo_ma_non_prima_della_comunicazione(): void
    {
        $url = route('grant-applications.communications.store', $this->application);

        $this->actingAs($this->admin)->post($url, $this->data())->assertSessionHasNoErrors();
        $this->post($url, $this->data(['reply_due_at' => today()->subDays(3)->toDateString()]))->assertSessionHasErrors('reply_due_at');
        $this->assertSame(1, GrantCommunication::query()->count());
    }

    public function test_il_termine_che_si_avvicina_diventa_un_avviso_solo_per_lo_studio(): void
    {
        $row = $this->application->communications()->create([...$this->data(['reply_due_at' => today()->addDays(3)->toDateString()]), 'tenant_id' => 'default']);
        $alert = fn (): ?Alert => Alert::query()->where('type', AlertType::CommunicationReplyDue->value)->whereNull('resolved_at')->first();

        app(AlertEngine::class)->refreshAll();
        $this->assertNotNull($alert());
        $this->assertNull($alert()->client_message);

        $this->actingAs($this->admin)->post(route('grant-applications.communications.replied', [$this->application, $row]));
        app(AlertEngine::class)->refreshAll();
        $this->assertNull($alert());
    }

    public function test_il_cliente_non_vede_il_registro_e_chi_consulta_non_scrive(): void
    {
        $client = User::factory()->create(['role' => 'client', 'client_id' => $this->application->client_id, 'must_change_password' => false]);
        $status = $this->actingAs($client)->get(route('grant-applications.communications.index', $this->application))->status();
        $this->assertContains($status, [302, 403, 404]);

        $this->actingAs(User::factory()->viewer()->create())->post(route('grant-applications.communications.store', $this->application), $this->data())->assertForbidden();
        $this->assertSame(0, GrantCommunication::query()->count());
    }

    public function test_una_comunicazione_non_si_raggiunge_da_un_altra_pratica(): void
    {
        $row = $this->application->communications()->create([...$this->data(), 'tenant_id' => 'default']);
        $other = $this->makeApplication('PRA-2');

        $this->actingAs($this->admin)->delete(route('grant-applications.communications.destroy', [$other, $row]))->assertNotFound();
        $this->delete(route('grant-applications.communications.destroy', [$this->application, $row]))->assertRedirect();
        $this->assertSoftDeleted($row);
    }
}
