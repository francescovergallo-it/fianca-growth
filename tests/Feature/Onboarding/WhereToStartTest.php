<?php

namespace Tests\Feature\Onboarding;

use App\Models\Client;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Documents\DocumentRequestService;
use App\Services\Grants\OnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * «Da dove partire», lato studio e lato cliente (29/11/2026).
 */
class WhereToStartTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['must_change_password' => false]);
    }

    private function azienda(string $nome = 'Azienda di prova'): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'piccola',
            'province' => 'TA',
        ]);
    }

    // ------------------------------------------------------------------
    // I primi passi dello studio
    // ------------------------------------------------------------------

    public function test_l_admin_vede_i_primi_passi_e_si_spuntano_da_soli(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->has('firstSteps', 8)
                ->where('firstSteps.4.key', 'client')
                ->where('firstSteps.4.done', false));

        $this->azienda();

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('firstSteps.4.done', true));
    }

    public function test_chi_non_amministra_non_vede_i_primi_passi(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('firstSteps', []));
    }

    public function test_un_bando_spento_non_conta_come_catalogo_pronto(): void
    {
        GrantProgram::query()->create([
            'name' => 'Bando spento',
            'slug' => 'bando-spento',
            'is_active' => false,
        ]);

        $this->actingAs($this->admin())->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('firstSteps.6.key', 'catalogue')
                ->where('firstSteps.6.done', false));
    }

    // ------------------------------------------------------------------
    // La scheda cliente come centro
    // ------------------------------------------------------------------

    public function test_la_scheda_cliente_porta_a_tutte_le_sezioni(): void
    {
        $azienda = $this->azienda();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('clients.show', $azienda))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('hub.onboarding', null)
                ->where('hub.applications_total', 0)
                ->where('hub.client_users', 0)
                ->where('hub.can_invite', true));

        app(OnboardingService::class)->start($azienda, $admin);

        $this->actingAs($admin)->get(route('clients.show', $azienda))
            ->assertInertia(fn ($page) => $page->where('hub.onboarding.status', 'richiesta'));
    }

    // ------------------------------------------------------------------
    // La prima pagina del cliente
    // ------------------------------------------------------------------

    public function test_il_cliente_vede_l_avvio_e_le_richieste_della_sua_azienda_e_basta(): void
    {
        Mail::fake();
        Notification::fake();

        $mia = $this->azienda('Mia');
        $altra = $this->azienda('Altra');
        $admin = $this->admin();

        app(OnboardingService::class)->start($mia, $admin);
        app(DocumentRequestService::class)->request($mia, ['title' => 'Ultimo bilancio depositato', 'due_at' => now()->addDays(10)->toDateString()], $admin);
        app(DocumentRequestService::class)->request($altra, ['title' => 'Richiesta di un altro cliente'], $admin);

        $cliente = User::factory()->clientUser($mia->id)->create(['must_change_password' => false]);

        $this->actingAs($cliente)->get(route('client-area.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('onboarding.label', 'Abbiamo ricevuto la vostra richiesta')
                ->where('onboarding.step', 1)
                ->where('onboarding.total_steps', 8)
                ->has('todo.requests', 1)
                ->where('todo.requests.0.title', 'Ultimo bilancio depositato'));
    }

    public function test_al_primo_accesso_il_cliente_trova_la_guida_aperta(): void
    {
        $mia = $this->azienda('Nuova');
        $cliente = User::factory()->clientUser($mia->id)->create(['must_change_password' => false]);

        $this->actingAs($cliente)->get(route('client-area.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ClientArea/Home')
                ->where('archive.is_new', true)
                ->where('archive.documents', 0));
    }
}
