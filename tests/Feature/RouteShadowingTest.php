<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Ogni indirizzo fisso arriva alla sua pagina.
 *
 * `clients/{client}` dichiarata prima di `clients/create` se la prende: la
 * pagina «Nuovo cliente» cercava il cliente numero «create» e rispondeva 404.
 */
class RouteShadowingTest extends TestCase
{
    use RefreshDatabase;

    public function test_nessuna_rotta_fissa_e_coperta_da_una_con_parametro(): void
    {
        $coperte = [];

        /** @var Route $rotta */
        foreach (Router::getRoutes()->getRoutes() as $rotta) {
            // I parametri si riempiono con un numero, come fanno gli id.
            $indirizzo = preg_replace('/\{[^}]+\}/', '1', $rotta->uri());
            $metodo = $rotta->methods()[0];

            try {
                $trovata = Router::getRoutes()->match(Request::create('/'.ltrim($indirizzo, '/'), $metodo));
            } catch (\Throwable) {
                continue; // parametro non numerico: non è il caso che si controlla
            }

            if ($trovata->uri() !== $rotta->uri()) {
                $coperte[] = $metodo.' '.$rotta->uri().' finisce su '.$trovata->uri();
            }
        }

        $this->assertSame([], $coperte);
    }

    public function test_un_cliente_si_crea_dal_modulo(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->actingAs($admin)->get('/clients/create')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Clients/Form'));

        $this->actingAs($admin)->post('/clients', [
            'company_name' => 'Azienda di prova srl', 'company_size' => 'piccola', 'contact_email' => 'prova@azienda.test',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $cliente = Client::query()->where('company_name', 'Azienda di prova srl')->firstOrFail();
        $this->actingAs($admin)->get("/clients/{$cliente->id}")->assertOk();

        // Chi guarda e basta continua a non poterne creare.
        $viewer = User::factory()->create(['role' => UserRole::Viewer, 'must_change_password' => false]);
        $this->actingAs($viewer)->get('/clients/create')->assertForbidden();
    }
}
