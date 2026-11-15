<?php

namespace Tests\Feature\Auth;

use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSeedLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_admin_can_login(): void
    {
        $this->seed(AdminUserSeeder::class);

        $response = $this->post('/login', [
            'email' => 'francescovergallo@pan4a.it',
            'password' => env('PAN4A_ADMIN_PASSWORD', 'Pan4aAdmin!2026'),
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }
}
