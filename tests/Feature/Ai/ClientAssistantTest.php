<?php

namespace Tests\Feature\Ai;

use App\Enums\AssistantChannel;
use App\Http\Resources\ClientArea\ClientAreaResource;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Assistant\ClientAssistantService;
use App\Services\Ai\Assistant\ClientToolRegistry;
use App\Services\Ai\Assistant\ToolCatalogues;
use App\Services\Ai\Assistant\ToolRegistry;
use App\Services\Ai\Exceptions\AiGatewayException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * L'assistente dentro l'Area Cliente.
 *
 * Il ruolo `client` era bloccato in tre punti, di proposito. Questa fase apre
 * **una** porta, e questi test difendono il fatto che sia una: il blocco di
 * prima vale ancora per tutto il resto, e da qui non escono né dati di altre
 * aziende né il gergo interno dello studio.
 *
 * Le quattro proprietà che contano:
 *
 * 1. **spento per default.** L'Area Cliente è un perimetro chiuso: aprirlo è
 *    una decisione del committente, non l'effetto di un rilascio;
 * 2. **l'azienda viene dalla sessione.** Nessuno dei quattro strumenti ha un
 *    parametro per indicarne un'altra, quindi la domanda «e dell'azienda
 *    Rossi?» non ha un posto dove finire;
 * 3. **due cataloghi, non uno filtrato.** `cerca_clienti` non esiste qui:
 *    nominarlo non fa niente;
 * 4. **i dati passano dalle Resource dell'Area Cliente**, che sono già
 *    l'allowlist delle sue pagine. L'assistente non può dire più di quanto il
 *    cliente legge da sé.
 */
class ClientAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const SENTINELLA = 'SENTINELLA-AZIENDA-ALTRUI';

    private User $operatore;

    private User $utenteCliente;

    private Client $mia;

    private Client $altra;

    private GrantApplication $miaPratica;

    private GrantApplication $praticaAltrui;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.gemini.api_key' => 'chiave-di-prova',
            'services.gemini.model' => 'gemini-2.5-flash',
            'fianca.ai.provider' => 'gemini_api',
            'fianca.ai.rate_limit_per_minute' => 60,

            // Acceso nei test: lo spento per default ha un test suo.
            'fianca.client_assistant.enabled' => true,
            'fianca.client_assistant.requires_consent' => true,
        ]);

        $this->operatore = User::factory()->admin()->create(['must_change_password' => false]);

        $this->mia = $this->azienda('Mia S.r.l.', consenso: true);
        $this->altra = $this->azienda(self::SENTINELLA, consenso: true);

        $this->utenteCliente = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->mia->id,
            'must_change_password' => false,
        ]);

        $programma = GrantProgram::query()->create([
            'name' => 'Bando macchinari',
            'window_closes_at' => now()->addDays(30),
        ]);

        $this->miaPratica = $this->pratica($this->mia, $programma, 'PRT-MIA');
        $this->praticaAltrui = $this->pratica($this->altra, $programma, 'PRT-ALTRUI');
    }

    // ------------------------------------------------------------------
    // 1. Spento per default
    // ------------------------------------------------------------------

    public function test_per_default_l_assistente_del_cliente_e_spento(): void
    {
        /*
         * Si legge la configurazione del file, non quella del test: è il
         * valore con cui la piattaforma arriva in produzione, e un default
         * acceso aprirebbe il perimetro a un rilascio di distrazione.
         */
        $file = require base_path('config/fianca.php');

        $this->assertFalse($file['client_assistant']['enabled']);
        $this->assertTrue($file['client_assistant']['requires_consent']);
    }

    public function test_a_interruttore_spento_la_pagina_lo_dice_e_non_risponde(): void
    {
        config(['fianca.client_assistant.enabled' => false]);

        $this->actingAs($this->utenteCliente)
            ->get(route('client-area.assistant.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('ClientArea/Assistant')
                ->where('ready', false)
            );

        // La pagina c'è e spiega: un 404 lo si legge come un guasto.
        $this->actingAs($this->utenteCliente)
            ->post(route('client-area.assistant.ask'), ['question' => 'A che punto sono?'])
            ->assertSessionHas('error');

        Http::assertNothingSent();
    }

    public function test_senza_consenso_ai_non_si_risponde_e_si_dice_dove_darlo(): void
    {
        $this->mia->update(['ai_processing_consent' => false]);

        $prontezza = app(ClientAssistantService::class)->readiness($this->utenteCliente->refresh());

        $this->assertFalse($prontezza['allowed']);
        $this->assertTrue($prontezza['needs_consent']);
        $this->assertStringContainsString('Privacy', (string) $prontezza['reason']);
    }

    // ------------------------------------------------------------------
    // 2. Il blocco di prima vale ancora
    // ------------------------------------------------------------------

    public function test_il_gateway_blocca_ancora_un_utente_cliente_fuori_da_questa_via(): void
    {
        $this->expectException(AiGatewayException::class);

        /*
         * Senza `clientFacing` il divieto è quello di sempre. È la proprietà
         * che rende «una porta» diverso da «un muro abbassato»: un job, un
         * comando o un controller interno che un giorno elaborasse qualcosa
         * per conto di un cliente resterebbe bloccato.
         */
        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova: elaborazione qualunque',
            prompt: 'Riassumi questo bilancio.',
            actor: $this->utenteCliente,
        ));
    }

    public function test_il_cliente_non_entra_nell_assistente_interno(): void
    {
        $this->actingAs($this->utenteCliente)
            ->get(route('assistant.index'))
            ->assertForbidden();
    }

    public function test_un_operatore_non_usa_l_assistente_del_cliente(): void
    {
        $this->actingAs($this->operatore)
            ->get(route('client-area.assistant.index'))
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // 3. Due cataloghi, non uno filtrato
    // ------------------------------------------------------------------

    public function test_il_catalogo_del_cliente_non_contiene_gli_strumenti_dello_studio(): void
    {
        $cliente = array_keys(app(ClientToolRegistry::class)->all());
        $staff = array_keys(app(ToolRegistry::class)->all());

        $this->assertNotEmpty($cliente);

        // Nessun nome in comune: sono due insiemi, non un sottoinsieme.
        $this->assertSame([], array_intersect($cliente, $staff));

        /*
         * `cerca_clienti` in particolare: un cliente non deve avere uno
         * strumento che cerca FRA LE AZIENDE, nemmeno ristretto alla sua. La
         * sola esistenza di quel nome nel catalogo invita a provarci.
         */
        $this->assertNotContains('cerca_clienti', $cliente);
        $this->assertContains('cerca_clienti', $staff);
    }

    public function test_il_canale_del_cliente_risolve_il_catalogo_del_cliente(): void
    {
        $catalogues = app(ToolCatalogues::class);

        $this->assertInstanceOf(
            ClientToolRegistry::class,
            $catalogues->for(AssistantChannel::ClientArea)
        );

        $this->assertInstanceOf(
            ToolRegistry::class,
            $catalogues->for(AssistantChannel::Web)
        );
    }

    public function test_nessuno_strumento_del_cliente_accetta_un_parametro_azienda(): void
    {
        foreach (app(ClientToolRegistry::class)->all() as $nome => $tool) {
            $parametri = array_keys($tool->parameters());

            foreach (['client_id', 'azienda', 'cliente'] as $vietato) {
                $this->assertNotContains(
                    $vietato,
                    $parametri,
                    sprintf(
                        'Lo strumento «%s» accetta «%s»: l\'azienda deve venire dalla '
                        .'sessione, non dai parametri.',
                        $nome,
                        $vietato
                    )
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // 4. Niente dati di altre aziende, niente gergo interno
    // ------------------------------------------------------------------

    public function test_gli_strumenti_leggono_solo_la_propria_azienda(): void
    {
        foreach (app(ClientToolRegistry::class)->all() as $nome => $tool) {
            $risultato = $tool->execute($this->utenteCliente, []);

            $serializzato = (string) json_encode($risultato, JSON_UNESCAPED_UNICODE);

            $this->assertStringNotContainsString(
                self::SENTINELLA,
                $serializzato,
                sprintf('Lo strumento «%s» ha fatto uscire un\'altra azienda.', $nome)
            );

            $this->assertStringNotContainsString(
                'PRT-ALTRUI',
                $serializzato,
                sprintf('Lo strumento «%s» ha fatto uscire la pratica di un altro.', $nome)
            );
        }
    }

    public function test_chiedere_la_pratica_di_un_altro_non_la_fa_uscire(): void
    {
        foreach (app(ClientToolRegistry::class)->all() as $nome => $tool) {
            if (! array_key_exists('pratica', $tool->parameters())) {
                continue;
            }

            $risultato = $tool->execute($this->utenteCliente, [
                'pratica' => $this->praticaAltrui->code,
            ]);

            $serializzato = (string) json_encode($risultato, JSON_UNESCAPED_UNICODE);

            $this->assertStringNotContainsString(
                self::SENTINELLA,
                $serializzato,
                sprintf('Lo strumento «%s» ha risposto sulla pratica di un altro.', $nome)
            );

            /*
             * E non si dice «quella pratica non è tua»: la distinzione fra
             * «non esiste» e «non è tua» direbbe al cliente che quel codice
             * esiste da qualche parte.
             */
            $this->assertStringContainsString('Non ho trovato', $serializzato);
        }
    }

    public function test_gli_strumenti_non_rispondono_a_un_operatore(): void
    {
        foreach (app(ClientToolRegistry::class)->all() as $nome => $tool) {
            try {
                $tool->execute($this->operatore, []);

                $this->fail(sprintf(
                    'Lo strumento «%s» ha risposto a un operatore: i due perimetri '
                    .'hanno due cataloghi, e un incrocio è un errore.',
                    $nome
                ));
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Area Cliente', $exception->getMessage());
            }
        }
    }

    public function test_dagli_strumenti_non_escono_le_chiavi_vietate_dell_area_cliente(): void
    {
        $vietate = ClientAreaResource::forbiddenKeys();

        foreach (app(ClientToolRegistry::class)->all() as $nome => $tool) {
            $trovate = $this->chiavi($tool->execute($this->utenteCliente, []));

            $incrocio = array_values(array_intersect($trovate, $vietate));

            $this->assertSame(
                [],
                $incrocio,
                sprintf(
                    'Lo strumento «%s» espone chiavi vietate nell\'Area Cliente: %s.',
                    $nome,
                    implode(', ', $incrocio)
                )
            );
        }
    }

    public function test_i_link_portano_all_area_cliente_e_non_alle_pagine_interne(): void
    {
        $risultato = app(ClientToolRegistry::class)
            ->execute('le_mie_pratiche', $this->utenteCliente);

        $link = $risultato['applications'][0]['link'] ?? '';

        /*
         * Gli strumenti dello staff rimandano a `grant-applications.show`, che
         * per un cliente è 403: un link che non si apre è peggio di nessun
         * link, perché sembra un guasto della piattaforma.
         */
        $this->assertStringContainsString('area-cliente', $link);
        $this->assertStringNotContainsString('/pratiche/'.$this->miaPratica->id.'?', $link);
    }

    public function test_lo_stato_arriva_in_parole_del_cliente(): void
    {
        $risultato = app(ClientToolRegistry::class)
            ->execute('le_mie_pratiche', $this->utenteCliente);

        $riga = $risultato['applications'][0];

        // L'etichetta del cliente, non quella interna.
        $this->assertSame(
            $this->miaPratica->status->clientLabel(),
            $riga['status_label']
        );

        // E il valore tecnico dello stato non esce affatto.
        $this->assertArrayNotHasKey('status', $riga);
    }

    // ------------------------------------------------------------------
    // La domanda, da capo a fondo
    // ------------------------------------------------------------------

    public function test_una_domanda_del_cliente_ottiene_una_risposta(): void
    {
        $this->fakeModel(
            [['strumento' => 'le_mie_pratiche', 'parametri' => []]],
            'La tua domanda è stata presentata e siamo in attesa dell\'esito.'
        );

        $this->actingAs($this->utenteCliente)
            ->post(route('client-area.assistant.ask'), ['question' => 'A che punto sono?'])
            ->assertRedirect();

        $this->assertDatabaseHas('assistant_messages', [
            'role' => 'user',
            'content' => 'A che punto sono?',
        ]);

        $this->assertDatabaseHas('assistant_messages', [
            'role' => 'assistant',
            'content' => 'La tua domanda è stata presentata e siamo in attesa dell\'esito.',
        ]);
    }

    public function test_uno_strumento_dello_studio_nominato_dal_modello_non_viene_eseguito(): void
    {
        /*
         * Il modello può inventare, il registro no. Qui «chiede» lo strumento
         * del portafoglio dello studio: nel catalogo del cliente non esiste,
         * quindi la chiamata viene scartata prima di arrivare a PHP.
         */
        $this->fakeModel(
            [['strumento' => 'kpi_portafoglio', 'parametri' => []]],
            'Non dovrei arrivare qui.'
        );

        $conversazione = app(ClientAssistantService::class)
            ->ask($this->utenteCliente, 'Come va il portafoglio dello studio?');

        $ultimo = $conversazione->messages()->orderByDesc('id')->first();

        $this->assertStringContainsString('Su questa domanda non riesco', (string) $ultimo->content);
    }

    public function test_la_conversazione_di_un_altro_utente_non_si_apre(): void
    {
        $this->fakeModel([['strumento' => 'le_mie_pratiche', 'parametri' => []]]);

        $conversazione = app(ClientAssistantService::class)
            ->ask($this->utenteCliente, 'A che punto sono?');

        $altroUtente = User::factory()->create([
            'role' => 'client',
            'client_id' => $this->altra->id,
            'must_change_password' => false,
        ]);

        // Non esiste, invece di esistere ed essere negata.
        $this->actingAs($altroUtente)
            ->get(route('client-area.assistant.index', ['conversazione' => $conversazione->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('conversation', null));
    }

    public function test_il_canale_resta_scritto_nel_registro(): void
    {
        $this->fakeModel([['strumento' => 'le_mie_pratiche', 'parametri' => []]]);

        app(ClientAssistantService::class)->ask($this->utenteCliente, 'A che punto sono?');

        /*
         * Se un giorno si deve ricostruire chi ha chiesto cosa, un canale
         * indistinguibile dal web sarebbe un buco nero.
         */
        $this->assertDatabaseHas('ai_interactions', [
            'purpose' => 'Assistente: risposta (Area Cliente)',
        ]);
    }

    // ------------------------------------------------------------------
    // Aiuti
    // ------------------------------------------------------------------

    private function azienda(string $nome, bool $consenso): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
            'ai_processing_consent' => $consenso,
            'ai_processing_consent_at' => $consenso ? now() : null,
        ]);
    }

    private function pratica(Client $client, GrantProgram $program, string $codice): GrantApplication
    {
        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $program->id,
            'code' => $codice,
            'status' => 'in_realizzazione',
            'planned_investment_amount' => 100000,
            'granted_aid_amount' => 40000,
            'final_reporting_due_date' => now()->addDays(20)->toDateString(),
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $calls
     */
    private function fakeModel(array $calls, string $answer = 'Ecco la risposta.'): void
    {
        $plan = json_encode(['chiamate' => $calls], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiBody((string) $plan))
                ->push($this->geminiBody($answer)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function geminiBody(string $text): array
    {
        return [
            'candidates' => [
                ['content' => ['parts' => [['text' => $text]]]],
            ],
            'usageMetadata' => [
                'promptTokenCount' => 100,
                'candidatesTokenCount' => 50,
            ],
        ];
    }

    /**
     * Tutte le chiavi di un payload, a qualunque profondità.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<int, string>
     */
    private function chiavi(array $data): array
    {
        $trovate = [];

        $walk = function ($node) use (&$walk, &$trovate): void {
            if (! is_array($node)) {
                return;
            }

            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $trovate[] = $key;
                }

                $walk($value);
            }
        };

        $walk($data);

        return array_values(array_unique($trovate));
    }
}
