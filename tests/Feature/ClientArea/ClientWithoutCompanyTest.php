<?php

namespace Tests\Feature\ClientArea;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Persona del cliente entrata ma non ancora collegata a un'azienda.
 *
 * Con l'identità dall'hub la persona accede prima che lo studio le spunti
 * l'azienda in Utenti. In quella finestra l'Area Cliente non deve dare un 403
 * né rimandare al login né mostrare una pagina vuota: deve dirle, chiaro, che
 * lo studio la deve ancora collegare.
 */
class ClientWithoutCompanyTest extends TestCase
{
    use RefreshDatabase;

    private function clientWithoutCompany(): User
    {
        return User::factory()->create([
            'role' => UserRole::Client,
            'client_id' => null,
            'must_change_password' => false,
        ]);
    }

    public function test_area_cliente_senza_azienda_mostra_il_messaggio_e_non_rimanda_al_login(): void
    {
        $user = $this->clientWithoutCompany();

        $response = $this->actingAs($user)->get(route('client-area.index'));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('ClientArea/Home')
                ->where('notLinked', true)
                ->where('companyName', null)
        );
    }
}
