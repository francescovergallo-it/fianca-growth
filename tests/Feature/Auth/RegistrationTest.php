<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * La registrazione pubblica è disattivata: gli utenti si creano dal pannello
 * admin (staff) o su invito firmato (clienti).
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_pagina_di_registrazione_non_esiste(): void
    {
        $this->assertFalse(config('fianca.registration_enabled'));

        $this->get('/register')->assertNotFound();
    }

    public function test_non_si_puo_registrare_un_utente_da_fuori(): void
    {
        $response = $this->post('/register', [
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'password' => 'password-molto-lunga',
            'password_confirmation' => 'password-molto-lunga',
        ]);

        $response->assertNotFound();
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'intruso@example.com']);
    }

    public function test_la_rotta_register_non_e_nemmeno_dichiarata(): void
    {
        $this->assertFalse(
            Route::has('register'),
            'La rotta register non deve esistere con la registrazione disattivata.'
        );
    }

    public function test_la_pagina_di_benvenuto_non_offre_la_registrazione(): void
    {
        $this->withoutVite()
            ->get('/')
            ->assertRedirect(route('login'));
    }
}
