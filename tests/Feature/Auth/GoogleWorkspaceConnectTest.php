<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoogleWorkspaceConnectTest extends TestCase
{
    use RefreshDatabase;

    public function test_connect_route_uses_absolute_fallback_redirect_uri(): void
    {
        config()->set('services.google_workspace.client_id', 'test-client-id');
        config()->set('services.google_workspace.client_secret', 'test-client-secret');
        config()->set('services.google_workspace.redirect_uri', '');

        $user = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($user)->get(route('google-workspace.connect'));

        $response->assertRedirect();
        $this->assertStringContainsString('accounts.google.com', (string) $response->headers->get('Location'));
        $this->assertStringContainsString(
            urlencode(route('google-workspace.callback', absolute: true)),
            (string) $response->headers->get('Location')
        );
    }
}
