<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Mail\UserInvitationMail;
use App\Models\Client;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Users\UserProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserInvitationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Invitata',
            'company_size' => 'micro',
        ]);

        $this->admin = User::factory()->admin()->create();
    }

    public function test_solo_l_admin_puo_invitare(): void
    {
        $payload = [
            'email' => 'nuovo.cliente@example.com',
            'role' => 'client',
            'client_id' => $this->client->id,
        ];

        $this->actingAs(User::factory()->editor()->create())
            ->post(route('users.invitations.store'), $payload)
            ->assertForbidden();

        $this->actingAs(User::factory()->viewer()->create())
            ->post(route('users.invitations.store'), $payload)
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('users.invitations.store'), $payload)
            ->assertRedirect();

        $this->assertDatabaseHas('user_invitations', ['email' => 'nuovo.cliente@example.com']);
        Mail::assertSent(UserInvitationMail::class);
    }

    public function test_l_invito_salva_solo_l_hash_del_token(): void
    {
        [$invitation, $token] = $this->createInvitation();

        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertNotSame($token, $invitation->token_hash);
    }

    public function test_il_cliente_imposta_la_password_e_accede(): void
    {
        [$invitation, $token] = $this->createInvitation();
        $url = $this->signedUrl($invitation, $token);

        $this->get($url)->assertOk();

        $response = $this->post($url, [
            'password' => 'password-robusta-123',
            'password_confirmation' => 'password-robusta-123',
        ]);

        $response->assertRedirect(route('client-area.index'));
        $this->assertAuthenticated();

        $user = User::query()->where('email', $invitation->email)->firstOrFail();
        $this->assertSame(UserRole::Client, $user->role);
        $this->assertSame($this->client->id, $user->client_id);
        $this->assertFalse($user->must_change_password);

        $this->assertNotNull($invitation->refresh()->accepted_at);
        $this->assertSame($user->id, $invitation->accepted_user_id);
    }

    public function test_un_invito_e_monouso(): void
    {
        [$invitation, $token] = $this->createInvitation();
        $url = $this->signedUrl($invitation, $token);

        $this->post($url, [
            'password' => 'password-robusta-123',
            'password_confirmation' => 'password-robusta-123',
        ])->assertRedirect();

        $this->post('/logout');

        // Secondo tentativo con lo stesso link.
        $this->get($url)->assertForbidden();
        $this->post($url, [
            'password' => 'altra-password-123',
            'password_confirmation' => 'altra-password-123',
        ])->assertForbidden();
    }

    public function test_un_invito_scaduto_viene_rifiutato(): void
    {
        [$invitation, $token] = $this->createInvitation();

        // Firma ancora valida ma invito scaduto a database: il controllo
        // sulla scadenza non dipende solo dalla firma dell'URL.
        $url = URL::temporarySignedRoute(
            'invitations.accept',
            now()->addHour(),
            ['invitation' => $invitation->id, 'token' => $token]
        );

        $invitation->update(['expires_at' => now()->subMinute()]);

        $this->get($url)->assertForbidden();
        $this->post($url, [
            'password' => 'password-robusta-123',
            'password_confirmation' => 'password-robusta-123',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => $invitation->email]);
    }

    public function test_un_link_scaduto_nella_firma_viene_rifiutato(): void
    {
        [$invitation, $token] = $this->createInvitation();

        $url = URL::temporarySignedRoute(
            'invitations.accept',
            now()->subMinute(),
            ['invitation' => $invitation->id, 'token' => $token]
        );

        $this->get($url)->assertForbidden();
    }

    public function test_un_link_manomesso_viene_rifiutato(): void
    {
        [$invitation, $token] = $this->createInvitation();

        $this->get($this->signedUrl($invitation, $token).'&role=admin')
            ->assertForbidden();

        // Firma valida ma token sbagliato.
        $this->get($this->signedUrl($invitation, str_repeat('x', 64)))
            ->assertForbidden();
    }

    public function test_un_invito_revocato_non_funziona(): void
    {
        [$invitation, $token] = $this->createInvitation();
        $url = $this->signedUrl($invitation, $token);

        $this->actingAs($this->admin)
            ->delete(route('users.invitations.destroy', $invitation))
            ->assertRedirect();

        $this->post('/logout');

        $this->get($url)->assertForbidden();
        $this->assertNotNull($invitation->refresh()->revoked_at);
    }

    public function test_rinviare_un_invito_invalida_il_link_precedente(): void
    {
        [$invitation, $token] = $this->createInvitation();
        $vecchioUrl = $this->signedUrl($invitation, $token);

        $this->actingAs($this->admin)
            ->post(route('users.invitations.resend', $invitation))
            ->assertRedirect();

        $this->post('/logout');

        $this->get($vecchioUrl)->assertForbidden();
        $this->assertSame(2, UserInvitation::query()->where('email', $invitation->email)->count());
        $this->assertSame(1, UserInvitation::query()->pending()->where('email', $invitation->email)->count());
    }

    public function test_non_si_invita_un_utente_gia_attivo(): void
    {
        $esistente = User::factory()->editor()->create(['email' => 'gia.attivo@example.com']);

        $this->actingAs($this->admin)
            ->post(route('users.invitations.store'), [
                'email' => $esistente->email,
                'role' => 'client',
                'client_id' => $this->client->id,
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseMissing('user_invitations', ['email' => $esistente->email]);
    }

    public function test_un_invito_cliente_richiede_l_azienda(): void
    {
        $this->actingAs($this->admin)
            ->post(route('users.invitations.store'), [
                'email' => 'senza.azienda@example.com',
                'role' => 'client',
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertDatabaseMissing('user_invitations', ['email' => 'senza.azienda@example.com']);
    }

    /**
     * @return array{0: UserInvitation, 1: string}
     */
    private function createInvitation(): array
    {
        // Il token in chiaro non è recuperabile dal database: lo si ricava
        // generandolo qui e confrontando l'hash, come fa il link email.
        $token = Str::random(64);

        $invitation = UserInvitation::create([
            'email' => 'cliente.invitato@example.com',
            'role' => UserRole::Client,
            'client_id' => $this->client->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(72),
            'invited_by' => $this->admin->id,
        ]);

        return [$invitation, $token];
    }

    private function signedUrl(UserInvitation $invitation, string $token): string
    {
        return URL::temporarySignedRoute(
            'invitations.accept',
            $invitation->expires_at,
            ['invitation' => $invitation->id, 'token' => $token]
        );
    }

    public function test_il_service_e_l_unico_punto_di_creazione_utenti(): void
    {
        // Controprova funzionale: l'invito creato dal service produce un
        // utente con ruolo e azienda corretti.
        $service = app(UserProvisioningService::class);

        $invitation = $service->invite(
            email: 'da.service@example.com',
            role: UserRole::Client,
            actor: $this->admin,
            clientId: $this->client->id,
        );

        Mail::assertSent(UserInvitationMail::class, fn (UserInvitationMail $mail): bool => $mail->invitation->is($invitation)
            && str_contains($mail->acceptUrl, '/inviti/'.$invitation->id.'/accetta')
        );

        $this->assertDatabaseHas('user_invitations', [
            'email' => 'da.service@example.com',
            'role' => 'client',
            'client_id' => $this->client->id,
        ]);
    }
}
