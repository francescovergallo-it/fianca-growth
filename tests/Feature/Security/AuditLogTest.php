<?php

namespace Tests\Feature\Security;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_l_accesso_riuscito_viene_registrato(): void
    {
        $user = User::factory()->editor()->create([
            'password' => Hash::make('password-corretta-123'),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password-corretta-123',
        ]);

        $log = AuditLog::query()->where('action', AuditAction::LoginSucceeded->value)->firstOrFail();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($user->email, $log->actor_email);
        $this->assertNotNull($log->ip);
    }

    public function test_l_accesso_fallito_viene_registrato_senza_la_password(): void
    {
        $user = User::factory()->editor()->create([
            'password' => Hash::make('password-corretta-123'),
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password-sbagliata-999',
        ]);

        $log = AuditLog::query()->where('action', AuditAction::LoginFailed->value)->firstOrFail();

        $this->assertSame($user->email, $log->actor_email);

        // La password tentata non deve comparire da nessuna parte.
        $serialized = json_encode($log->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('password-sbagliata-999', $serialized);
    }

    public function test_l_uscita_viene_registrata(): void
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)->post('/logout');

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::Logout->value,
            'user_id' => $user->id,
        ]);
    }

    public function test_il_cambio_di_ruolo_ha_una_voce_dedicata(): void
    {
        $editor = User::factory()->editor()->create();

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => $editor->name,
                'email' => $editor->email,
                'password' => '',
                'role' => 'admin',
            ])
            ->assertRedirect();

        $log = AuditLog::query()->where('action', AuditAction::UserRoleChanged->value)->firstOrFail();

        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame($editor->id, $log->subject_id);
        $this->assertSame('editor', $log->meta['from']);
        $this->assertSame('admin', $log->meta['to']);

        // Una modifica di ruolo non va confusa con una semplice modifica dati.
        $this->assertDatabaseMissing('audit_logs', ['action' => AuditAction::UserUpdated->value]);
    }

    public function test_una_modifica_senza_cambio_ruolo_e_registrata_come_tale(): void
    {
        $editor = User::factory()->editor()->create();

        $this->actingAs($this->admin)
            ->put(route('users.update', $editor), [
                'name' => 'Nome Cambiato',
                'email' => $editor->email,
                'password' => '',
                'role' => 'editor',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::UserUpdated->value,
            'subject_id' => $editor->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => AuditAction::UserRoleChanged->value]);
    }

    public function test_l_eliminazione_conserva_email_e_ruolo(): void
    {
        $editor = User::factory()->editor()->create(['email' => 'da.eliminare@example.com']);

        $this->actingAs($this->admin)
            ->delete(route('users.destroy', $editor))
            ->assertRedirect();

        $log = AuditLog::query()->where('action', AuditAction::UserDeleted->value)->firstOrFail();

        $this->assertSame('da.eliminare@example.com', $log->meta['email']);
        $this->assertSame('editor', $log->meta['role']);
        $this->assertDatabaseMissing('users', ['id' => $editor->id]);
    }

    public function test_gli_inviti_vengono_registrati(): void
    {
        Mail::fake();

        $client = $this->makeClient();

        $this->actingAs($this->admin)
            ->post(route('users.invitations.store'), [
                'email' => 'invitato@example.com',
                'role' => 'client',
                'client_id' => $client->id,
            ])
            ->assertRedirect();

        $log = AuditLog::query()->where('action', AuditAction::InvitationSent->value)->firstOrFail();

        $this->assertSame('invitato@example.com', $log->meta['email']);
        $this->assertSame($client->id, $log->client_id);
        // Il token non deve comparire nel registro.
        $this->assertArrayNotHasKey('token', (array) $log->meta);
    }

    public function test_gli_export_vengono_registrati(): void
    {
        $client = $this->makeClient();
        Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'name' => 'Commessa Export',
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard.export-csv'))
            ->assertOk();

        $log = AuditLog::query()->where('action', AuditAction::ExportGenerated->value)->firstOrFail();

        $this->assertSame('dashboard', $log->meta['what']);
        $this->assertSame('csv', $log->meta['format']);
        $this->assertSame($this->admin->id, $log->user_id);
    }

    public function test_le_modifiche_di_configurazione_registrano_le_chiavi_non_i_valori(): void
    {
        // Superadmin: la chiave di Claude e' un'impostazione di piattaforma, e
        // un amministratore di studio riceve 403 (vedi TenantSettingsTest).
        $this->actingAs(User::factory()->superadmin()->create())
            ->put(route('settings.update'), [
                'ai.claude.api_key' => 'sk-ant-non-deve-finire-nel-registro',
                'mail.host' => 'smtp.example.com',
            ])
            ->assertRedirect();

        $log = AuditLog::query()->where('action', AuditAction::SettingsUpdated->value)->firstOrFail();

        $this->assertContains('ai.claude.api_key', $log->meta['keys']);
        $this->assertContains('mail.host', $log->meta['keys']);

        $serialized = json_encode($log->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('sk-ant-non-deve-finire-nel-registro', $serialized);
        $this->assertStringNotContainsString('smtp.example.com', $serialized);
    }

    public function test_il_registro_e_visibile_solo_all_admin(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get(route('audit.index'))
            ->assertForbidden();

        $this->actingAs(User::factory()->viewer()->create())
            ->get(route('audit.index'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('audit.index'))
            ->assertOk();
    }

    public function test_i_filtri_del_registro(): void
    {
        $audit = app(AuditLogger::class);
        $client = $this->makeClient();
        $editor = User::factory()->editor()->create();

        $audit->log(AuditAction::LoginSucceeded, actor: $editor);
        $audit->log(AuditAction::ExportGenerated, actor: $this->admin);
        $audit->log(AuditAction::DocumentDownloaded, actor: $this->admin, clientId: $client->id);

        // Filtro per azione
        $response = $this->actingAs($this->admin)
            ->get(route('audit.index', ['action' => AuditAction::ExportGenerated->value]));
        $response->assertOk();
        $this->assertSame(1, $response->viewData('page')['props']['logs']['total']);

        // Filtro per utente
        $response = $this->actingAs($this->admin)
            ->get(route('audit.index', ['user_id' => $editor->id]));
        $this->assertSame(1, $response->viewData('page')['props']['logs']['total']);

        // Filtro per cliente
        $response = $this->actingAs($this->admin)
            ->get(route('audit.index', ['client_id' => $client->id]));
        $this->assertSame(1, $response->viewData('page')['props']['logs']['total']);

        // Un'azione inesistente viene rifiutata dalla validazione
        $this->actingAs($this->admin)
            ->get(route('audit.index', ['action' => 'azione.inventata']))
            ->assertSessionHasErrors('action');
    }

    public function test_una_riga_di_audit_non_si_modifica(): void
    {
        $log = app(AuditLogger::class)->log(AuditAction::LoginSucceeded, actor: $this->admin);

        $this->assertNotNull($log);

        $log->ip = '10.0.0.1';
        $this->assertFalse($log->save());

        $this->assertNotSame('10.0.0.1', $log->fresh()->ip);
    }

    public function test_il_cliente_viene_dedotto_dal_soggetto(): void
    {
        $client = $this->makeClient();
        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'name' => 'Commessa dedotta',
        ]);

        $log = app(AuditLogger::class)->log(
            action: AuditAction::DocumentDownloaded,
            subject: $project,
            actor: $this->admin,
        );

        $this->assertSame($client->id, $log->client_id);
    }

    public function test_un_errore_nell_audit_non_blocca_l_operazione(): void
    {
        // Senza la tabella, il logger non deve lanciare eccezioni.
        Schema::drop('audit_logs');

        $this->assertNull(app(AuditLogger::class)->log(AuditAction::LoginSucceeded, actor: $this->admin));
    }

    public function test_ogni_azione_ha_etichetta_e_categoria(): void
    {
        foreach (AuditAction::cases() as $action) {
            $this->assertNotSame('', $action->label(), "Etichetta mancante per {$action->value}");
            $this->assertNotSame('', $action->category(), "Categoria mancante per {$action->value}");
        }
    }

    private function makeClient(): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Audit',
            'company_size' => 'micro',
        ]);
    }
}
