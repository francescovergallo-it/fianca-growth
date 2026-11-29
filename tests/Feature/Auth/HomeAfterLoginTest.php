<?php

namespace Tests\Feature\Auth;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dopo l'accesso ognuno parte dalla sua pagina.
 *
 * Fino al 29/11/2026 tutti finivano su /dashboard, che è dello staff: un
 * cliente che entrava dalla pagina di accesso normale vedeva un 403.
 */
class HomeAfterLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_il_cliente_che_accede_arriva_alla_sua_area(): void
    {
        $azienda = $this->azienda();
        $cliente = User::factory()->clientUser($azienda->id)->create([
            'password' => bcrypt('password'),
            'must_change_password' => false,
        ]);

        $this->post('/login', ['email' => $cliente->email, 'password' => 'password'])
            ->assertRedirect(route('client-area.index', absolute: false));
    }

    public function test_lo_staff_che_accede_arriva_alla_panoramica(): void
    {
        $admin = User::factory()->admin()->create([
            'password' => bcrypt('password'),
            'must_change_password' => false,
        ]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_la_pagina_iniziale_manda_il_cliente_alla_sua_area(): void
    {
        $azienda = $this->azienda();
        $cliente = User::factory()->clientUser($azienda->id)->create(['must_change_password' => false]);

        $this->actingAs($cliente)->get('/')->assertRedirect(route('client-area.index', absolute: false));
    }

    private function azienda(): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'piccola',
            'province' => 'TA',
        ]);
    }
}
