<?php

namespace Tests\Feature\ClientArea;

use App\Enums\AlertType;
use App\Enums\ClientNotificationType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Richiesta di approfondimento scritta dal cliente.
 *
 * Diventa un **avviso per lo studio**, non una email. La differenza è che un
 * avviso si assegna, si prende in carico e si chiude: una richiesta arrivata
 * per email la legge chi c'è, e se quel giorno non c'è nessuno non la legge
 * nessuno.
 */
class ClientRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private Client $other;

    private User $clientUser;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->other = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Altra azienda',
            'company_size' => 'piccola',
        ]);

        $this->clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
            'name' => 'Mario Rossi',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);
    }

    private function makeApplication(Client $client, string $code): GrantApplication
    {
        return app(GrantApplicationService::class)->create([
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => $code,
        ], $this->admin)->refresh();
    }

    public function test_la_richiesta_diventa_un_avviso_per_lo_studio(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Il fornitore mi ha mandato un preventivo in dollari: va bene o serve in euro?',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $alert = Alert::query()->where('type', AlertType::ClientRequest->value)->firstOrFail();

        $this->assertSame($this->client->id, $alert->client_id);
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);

        // Il testo del cliente sta in staff_message: è il campo che gli
        // operatori leggono.
        $this->assertStringContainsString('preventivo in dollari', $alert->staff_message);
        $this->assertStringContainsString('Mario Rossi', $alert->staff_message);
        $this->assertStringContainsString('Azienda di prova', $alert->staff_message);

        // E in client_message la conferma, così il cliente la vede finché
        // qualcuno non chiude l'avviso.
        $this->assertNotNull($alert->client_message);
        $this->assertStringNotContainsString('dollari', $alert->client_message);
    }

    /**
     * La conferma arriva nella campanella con il testo scritto dal cliente.
     *
     * Serve a sapere cosa aveva chiesto: una conferma generica non gli
     * ricorda niente dopo tre giorni.
     */
    public function test_il_cliente_vede_la_conferma_con_il_proprio_testo(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Quando scade la rendicontazione del bando macchinari?',
            ]);

        $notification = ClientNotification::query()
            ->forUser($this->clientUser)
            ->where('type', ClientNotificationType::Messaggio->value)
            ->firstOrFail();

        $this->assertStringContainsString('rendicontazione del bando', $notification->body);
    }

    public function test_la_richiesta_si_puo_legare_a_una_pratica(): void
    {
        $application = $this->makeApplication($this->client, 'PRA-001');

        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Su questa pratica, il bonifico va fatto prima o dopo la consegna?',
                'application_id' => $application->id,
            ])
            ->assertRedirect();

        $alert = Alert::query()->where('type', AlertType::ClientRequest->value)->firstOrFail();

        $this->assertSame($application->id, $alert->grant_application_id);
    }

    /**
     * Una pratica di un'altra azienda non lega niente.
     *
     * La richiesta si registra comunque — il cliente ha scritto qualcosa e
     * buttarla via sarebbe peggio — ma senza il riferimento, così non compare
     * sulla pratica di un'altra azienda.
     */
    public function test_una_pratica_altrui_non_si_lega_alla_richiesta(): void
    {
        $altrui = $this->makeApplication($this->other, 'PRA-ALTRA');

        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Tentativo di agganciarsi a una pratica non mia, con testo abbastanza lungo.',
                'application_id' => $altrui->id,
            ])
            ->assertRedirect();

        $alert = Alert::query()->where('type', AlertType::ClientRequest->value)->firstOrFail();

        $this->assertNull($alert->grant_application_id);
    }

    public function test_un_messaggio_troppo_corto_viene_rifiutato(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), ['message' => 'aiuto'])
            ->assertSessionHasErrors('message');

        $this->assertSame(0, Alert::query()->where('type', AlertType::ClientRequest->value)->count());
    }

    /**
     * Due richieste diverse sono due avvisi.
     *
     * La deduplica, che altrove è giusta, qui farebbe sparire la seconda
     * domanda del cliente.
     */
    public function test_due_richieste_diverse_sono_due_avvisi(): void
    {
        foreach (['Prima domanda, abbastanza lunga da passare.', 'Seconda domanda, diversa dalla prima.'] as $message) {
            $this->actingAs($this->clientUser)
                ->post(route('client-area.requests.store'), ['message' => $message]);
        }

        $this->assertSame(2, Alert::query()->where('type', AlertType::ClientRequest->value)->count());
    }

    /**
     * Oltre il limite si dice al cliente che ne abbiamo già diverse.
     *
     * Non è una difesa da un abuso: dieci richieste aperte sullo stesso tema
     * diventano dieci avvisi che nessuno riesce a lavorare, e il cliente
     * conclude che non lo ascoltiamo.
     */
    public function test_oltre_il_limite_la_richiesta_viene_respinta_con_una_spiegazione(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->clientUser)
                ->post(route('client-area.requests.store'), [
                    'message' => 'Richiesta numero '.$i.', con testo abbastanza lungo da passare.',
                ]);
        }

        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Undicesima richiesta, con testo abbastanza lungo da passare.',
            ])
            ->assertSessionHas('error');

        $this->assertSame(10, Alert::query()->where('type', AlertType::ClientRequest->value)->count());
    }

    /**
     * Il ricalcolo giornaliero NON chiude le richieste dei clienti.
     *
     * È la proprietà che tiene in piedi tutto il meccanismo: `closeResolved`
     * chiude gli avvisi schedulati che non ricalcola, e se `ClientRequest`
     * fosse schedulato una richiesta sparirebbe la mattina dopo senza che
     * nessuno l'abbia letta.
     */
    public function test_il_ricalcolo_giornaliero_non_chiude_le_richieste_dei_clienti(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Una domanda che deve sopravvivere al comando notturno.',
            ]);

        $this->artisan('fianca:refresh-grant-alerts')->assertExitCode(0);

        $alert = Alert::query()->where('type', AlertType::ClientRequest->value)->firstOrFail();

        $this->assertSame(Alert::STATUS_OPEN, $alert->refresh()->status);
        $this->assertFalse(AlertType::ClientRequest->isScheduled());
    }

    /**
     * Lo studio la vede nella sua pagina avvisi, il cliente no.
     */
    public function test_lo_studio_vede_la_richiesta_fra_i_suoi_avvisi(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Una domanda che lo studio deve trovare negli avvisi.',
            ]);

        $visibili = Alert::query()->visibleTo($this->admin)->get();

        $this->assertCount(1, $visibili);
        $this->assertStringContainsString('lo studio deve trovare', $visibili->first()->staff_message);

        // Il cliente non entra nella pagina interna degli avvisi.
        $this->actingAs($this->clientUser)
            ->get(route('alerts.index'))
            ->assertForbidden();
    }

    /**
     * Risposto e chiuso l'avviso, la conferma non resta appesa.
     */
    public function test_chiusa_la_richiesta_la_notifica_non_resta_non_letta(): void
    {
        $this->actingAs($this->clientUser)
            ->post(route('client-area.requests.store'), [
                'message' => 'Una domanda a cui lo studio risponde e chiude.',
            ]);

        $alert = Alert::query()->where('type', AlertType::ClientRequest->value)->firstOrFail();

        app(AlertEngine::class)
            ->resolve($alert, $this->admin, 'Risposto per telefono.');

        app(ClientNotifier::class)->syncFromAlerts();

        $this->assertSame(
            0,
            ClientNotification::query()->forUser($this->clientUser)->unread()->count()
        );
    }

    /**
     * Un operatore non usa questa rotta: è dell'Area Cliente.
     */
    public function test_un_operatore_non_apre_una_richiesta_da_qui(): void
    {
        $this->actingAs($this->admin)
            ->post(route('client-area.requests.store'), [
                'message' => 'Testo abbastanza lungo scritto da un operatore.',
            ])
            ->assertForbidden();
    }

    /**
     * La chiave di deduplica è unica per richiesta.
     *
     * Verificato sul dato: due richieste non devono condividere la chiave,
     * altrimenti `AlertEngine::raise()` aggiornerebbe la prima invece di
     * crearne una seconda.
     */
    public function test_ogni_richiesta_ha_una_chiave_sua(): void
    {
        foreach (range(1, 3) as $i) {
            $this->actingAs($this->clientUser)
                ->post(route('client-area.requests.store'), [
                    'message' => 'Richiesta '.$i.' con testo abbastanza lungo da passare.',
                ]);
        }

        $keys = Alert::query()
            ->where('type', AlertType::ClientRequest->value)
            ->pluck('dedupe_key');

        $this->assertCount(3, $keys->unique());

        foreach ($keys as $key) {
            $this->assertTrue(Str::startsWith($key, 'client_request:'));
        }
    }
}
