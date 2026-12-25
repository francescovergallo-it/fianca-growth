<?php

namespace Tests\Feature\ClientArea;

use App\Enums\GrantApplicationStatus;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\MessageThread;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\TestCase;

/** «Visualizza come cliente»: si guarda, non si tocca, e resta scritto. */
class ClientPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantApplication $application;

    private MessageThread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda Vista', 'company_size' => 'micro']);
        $person = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id, 'grant_program_id' => GrantProgram::factory()->create()->id, 'code' => 'PRA-V', 'internal_notes' => 'NOTA-SEGRETA',
        ], $this->admin);
        $this->thread = app(MessageThreadService::class)->openByClient($person, 'Domanda', 'Quando arriva la risposta?', $this->application);
        app(MessageThreadService::class)->reply($this->thread, $this->admin, 'Entro venerdì.');
    }

    private function enter(?User $user = null): void
    {
        $this->actingAs($user ?? $this->admin)->post(route('clients.preview.start', $this->client))->assertRedirect(route('client-area.index'));
    }

    public function test_si_vede_quello_che_vede_il_cliente_con_l_indicatore_su_ogni_pagina(): void
    {
        $this->enter();

        foreach ([
            route('client-area.index'), route('client-area.applications.show', $this->application->id), route('client-area.documents.index'),
            route('client-area.profile.show'), route('client-area.threads.index'), route('client-area.threads.show', $this->thread->id),
            route('client-area.notifications.index'), route('client-area.guide.index'), route('client-area.privacy.show'),
        ] as $url) {
            $response = $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
                ->where('clientPreview.company_name', 'Azienda Vista')
                ->where('auth.can.manage', false));
            $this->assertStringNotContainsString('NOTA-SEGRETA', $response->getContent());
        }
    }

    public function test_guardare_non_segna_niente_come_letto(): void
    {
        $this->enter();
        $before = $this->thread->refresh()->getAttributes();
        $this->get(route('client-area.threads.show', $this->thread->id))->assertOk();
        $this->get(route('client-area.notifications.index'))->assertOk();

        $this->assertSame($before, $this->thread->refresh()->getAttributes());
        $this->assertSame(0, ClientNotification::query()->whereNotNull('read_at')->count());
    }

    public function test_nessuna_scrittura_dell_area_cliente_passa(): void
    {
        $this->enter();
        $writes = collect(Routes::getRoutes()->getRoutes())->filter(fn (Route $route): bool => str_starts_with((string) $route->getName(), 'client-area.') && ! in_array('GET', $route->methods(), true));
        $this->assertGreaterThan(10, $writes->count());

        foreach ($writes as $route) {
            $url = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $this->call($route->methods()[0], $url)->assertForbidden();
        }

        // Neanche aprire una notifica o scaricare: si torna alla home con una spiegazione.
        $notification = ClientNotification::query()->firstOrFail();
        $this->get(route('client-area.notifications.open', $notification->id))->assertRedirect(route('client-area.index'))->assertSessionHas('error');
        $this->assertNull($notification->refresh()->read_at);
    }

    public function test_entrata_e_uscita_restano_nel_registro_e_dopo_non_si_entra_piu(): void
    {
        $this->enter();
        $this->post(route('clients.preview.stop'))->assertRedirect(route('clients.show', $this->client));

        $this->assertSame(
            ['client_area_preview.ended', 'client_area_preview.started'],
            AuditLog::query()->where('client_id', $this->client->id)->where('user_id', $this->admin->id)
                ->where('action', 'like', 'client_area_preview.%')->orderBy('action')->get()->map(fn (AuditLog $log): string => $log->getRawOriginal('action'))->all()
        );
        $this->get(route('client-area.index'))->assertForbidden();
    }

    public function test_solo_chi_lavora_sull_azienda_e_solo_finche_ci_lavora(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $this->actingAs($editor)->post(route('clients.preview.start', $this->client))->assertForbidden();

        $editor->assignedClients()->attach($this->client);
        $this->enter($editor->fresh());
        $this->get(route('client-area.index'))->assertOk();

        $editor->assignedClients()->detach($this->client);
        $this->actingAs($editor->fresh())->get(route('client-area.index'))->assertForbidden();

        $person = User::query()->where('client_id', $this->client->id)->firstOrFail();
        $this->actingAs($person)->post(route('clients.preview.start', $this->client))->assertForbidden();
    }

    public function test_l_avviso_di_un_passaggio_si_corregge_e_puo_restare_fuori_dalla_email(): void
    {
        $this->application->forceFill(['status' => GrantApplicationStatus::InIstruttoria])->save();
        $this->actingAs($this->admin)->post(route('grant-applications.transition', $this->application), [
            'status' => 'non_ammessa', 'client_text' => 'L\'ente non ha accolto la domanda: vi chiamiamo domani.', 'client_notice' => 'platform',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $notification = ClientNotification::query()->where('type', 'pratica_aggiornata')->latest('id')->firstOrFail();
        $this->assertSame('L\'ente non ha accolto la domanda: vi chiamiamo domani.', $notification->body);
        $this->assertNotNull($notification->digested_at);
    }
}
