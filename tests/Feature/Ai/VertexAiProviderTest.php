<?php

namespace Tests\Feature\Ai;

use App\Models\Client;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Ai\Providers\GeminiProvider;
use App\Services\Ai\Providers\VertexAiProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Vertex AI: lo stesso modello, in una regione dichiarata.
 *
 * Il valore di questo provider non è la qualità delle risposte — il modello è
 * lo stesso dell'API pubblica — ma il fatto che **la regione sta nell'host
 * dell'endpoint**. È l'unico modo per sapere dove viene elaborata una
 * richiesta che contiene dati di aziende clienti, anche mascherati.
 *
 * Per questo il test più importante qui non verifica una risposta: verifica
 * **verso dove parte la chiamata**.
 */
class VertexAiProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $credenziali;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Un file di credenziali finto: il provider verifica che il file
        // esista, non il suo contenuto.
        $this->credenziali = storage_path('framework/testing/vertex-finto.json');

        if (! is_dir(dirname($this->credenziali))) {
            mkdir(dirname($this->credenziali), 0777, true);
        }

        file_put_contents($this->credenziali, json_encode(['type' => 'service_account']));

        config([
            'fianca.ai.provider' => 'vertex_ai',
            'fianca.ai.region' => 'europe-west8',
            'fianca.ai.rate_limit_per_minute' => 60,
            'services.vertex_ai.project_id' => 'progetto-di-prova',
            'services.vertex_ai.location' => null,
            'services.vertex_ai.credentials' => $this->credenziali,
            'services.vertex_ai.model' => 'gemini-2.5-flash',
        ]);

        Cache::flush();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        RateLimiter::clear('ai:'.$this->admin->id);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->credenziali)) {
            unlink($this->credenziali);
        }

        parent::tearDown();
    }

    private function provider(): VertexAiProvider
    {
        return app(VertexAiProvider::class);
    }

    // ------------------------------------------------------------------
    // La regione
    // ------------------------------------------------------------------

    /**
     * L'endpoint porta la regione **nell'host**.
     *
     * È il motivo per cui questo provider esiste: con l'API Gemini pubblica
     * l'host è globale e non si sa dove venga elaborata la richiesta.
     */
    public function test_l_endpoint_porta_la_regione_nell_host(): void
    {
        $endpoint = $this->provider()->endpoint('progetto-di-prova', 'gemini-2.5-flash');

        $this->assertStringStartsWith('https://europe-west8-aiplatform.googleapis.com/', $endpoint);
        $this->assertStringContainsString('/projects/progetto-di-prova/', $endpoint);
        $this->assertStringContainsString('/locations/europe-west8/', $endpoint);
        $this->assertStringContainsString('/models/gemini-2.5-flash:generateContent', $endpoint);
    }

    /**
     * La regione compare due volte e devono coincidere.
     *
     * Vertex lo pretende: host e percorso discordanti producono un errore che
     * non nomina il problema.
     */
    public function test_host_e_percorso_hanno_la_stessa_regione(): void
    {
        config(['services.vertex_ai.location' => 'europe-west4']);

        $endpoint = $this->provider()->endpoint('p', 'm');

        $this->assertStringStartsWith('https://europe-west4-aiplatform', $endpoint);
        $this->assertStringContainsString('/locations/europe-west4/', $endpoint);
        $this->assertStringNotContainsString('europe-west8', $endpoint);
    }

    /**
     * Senza una regione propria si usa quella già dichiarata.
     *
     * Due valori per la stessa cosa finirebbero per discostarsi, e quello
     * sbagliato sarebbe quello che nessuno guarda.
     */
    public function test_la_regione_ricade_su_quella_dichiarata(): void
    {
        config([
            'services.vertex_ai.location' => null,
            'fianca.ai.region' => 'europe-west1',
        ]);

        $this->assertSame('europe-west1', $this->provider()->location());
    }

    /**
     * La richiesta parte davvero verso l'host regionale.
     *
     * L'endpoint calcolato bene non serve a niente se poi la chiamata va
     * altrove: qui si guarda l'URL effettivo.
     */
    public function test_la_chiamata_parte_verso_l_host_regionale(): void
    {
        $this->fakeVertex();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova',
            prompt: 'Ciao',
            actor: $this->admin,
        ));

        Http::assertSent(
            fn ($request): bool => str_starts_with(
                $request->url(),
                'https://europe-west8-aiplatform.googleapis.com/'
            )
        );

        // E non verso l'API pubblica.
        Http::assertNotSent(
            fn ($request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com')
        );
    }

    // ------------------------------------------------------------------
    // Il gateway lo riconosce
    // ------------------------------------------------------------------

    /**
     * Con `vertex_ai` il gateway non solleva più.
     *
     * Prima la configurazione ammetteva il valore e il gateway lo rifiutava:
     * una scelta dichiarata possibile e impossibile da usare.
     */
    public function test_il_gateway_risolve_vertex(): void
    {
        $this->assertInstanceOf(VertexAiProvider::class, app(AiGateway::class)->resolveProvider());
    }

    public function test_il_gateway_risolve_ancora_gemini(): void
    {
        config(['fianca.ai.provider' => 'gemini_api']);

        $this->assertInstanceOf(GeminiProvider::class, app(AiGateway::class)->resolveProvider());
    }

    public function test_un_provider_inventato_resta_un_errore(): void
    {
        config(['fianca.ai.provider' => 'motore_inventato']);

        $this->expectException(AiGatewayException::class);
        app(AiGateway::class)->resolveProvider();
    }

    /**
     * Il nome del provider finisce nel registro delle interazioni.
     *
     * Senza, non si potrebbe ricostruire *dove* è stata elaborata una
     * richiesta — che è l'unica ragione per cui questo provider esiste.
     */
    public function test_il_provider_finisce_nel_registro(): void
    {
        $this->fakeVertex();

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova',
            prompt: 'Ciao',
            actor: $this->admin,
        ));

        $this->assertDatabaseHas('ai_interactions', ['provider' => 'vertex_ai']);
    }

    // ------------------------------------------------------------------
    // Configurazione
    // ------------------------------------------------------------------

    public function test_senza_progetto_non_e_configurato(): void
    {
        config(['services.vertex_ai.project_id' => null]);

        $this->assertFalse($this->provider()->isConfigured());
    }

    /**
     * Un percorso di credenziali sbagliato NON è «configurato».
     *
     * Verificare solo che la variabile sia piena produrrebbe un
     * `isConfigured()` vero e un errore solo alla prima chiamata reale — cioè
     * in produzione, su un'elaborazione di un cliente.
     */
    public function test_un_percorso_di_credenziali_sbagliato_non_e_configurato(): void
    {
        config(['services.vertex_ai.credentials' => 'niente/di/reale.json']);

        $this->assertFalse($this->provider()->isConfigured());
    }

    public function test_con_progetto_e_credenziali_e_configurato(): void
    {
        $this->assertTrue($this->provider()->isConfigured());
    }

    /**
     * Le credenziali di Vertex non sono quelle di Drive.
     *
     * Una chiave sola per leggere i documenti dei clienti e per parlare col
     * modello significa che chi la compromette ottiene entrambe le cose.
     */
    public function test_le_credenziali_non_ricadono_su_quelle_di_drive(): void
    {
        config([
            'services.vertex_ai.credentials' => null,
            'services.google_drive.service_account_credentials' => $this->credenziali,
        ]);

        $this->assertFalse($this->provider()->isConfigured());
    }

    // ------------------------------------------------------------------
    // Il token
    // ------------------------------------------------------------------

    /**
     * Il token si prende dalla cache.
     *
     * Richiederlo a ogni chiamata aggiungerebbe un giro di rete a **ogni**
     * domanda dell'assistente, cioè a ogni messaggio su Telegram.
     */
    public function test_il_token_viene_dalla_cache(): void
    {
        // `fakeVertex()` imposta a sua volta il token: qui serve controllare
        // quale valore finisce nell'header, quindi si intercetta l'HTTP senza
        // toccare la cache.
        Http::fake(['*-aiplatform.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Risposta.']]]]],
        ])]);

        Cache::put('vertex-ai:access-token', 'token-in-cache', 60);

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova',
            prompt: 'Ciao',
            actor: $this->admin,
        ));

        Http::assertSent(
            fn ($request): bool => $request->hasHeader('Authorization', 'Bearer token-in-cache')
        );
    }

    /**
     * Un 401 invalida il token in cache.
     *
     * Senza, un token revocato resterebbe valido in cache per cinquanta
     * minuti e ogni chiamata fallirebbe: un guasto che si risolve da sé è
     * molto più difficile da diagnosticare di uno che non si risolve.
     */
    public function test_un_401_invalida_il_token_in_cache(): void
    {
        Cache::put('vertex-ai:access-token', 'token-scaduto', 3000);

        Http::fake(['*-aiplatform.googleapis.com/*' => Http::response(['error' => 'unauthorized'], 401)]);

        try {
            app(AiGateway::class)->generate(new AiRequest(
                purpose: 'Prova',
                prompt: 'Ciao',
                actor: $this->admin,
            ));
        } catch (AiGatewayException) {
            // L'errore è previsto: interessa cosa resta in cache.
        }

        $this->assertNull(Cache::get('vertex-ai:access-token'));
    }

    // ------------------------------------------------------------------
    // La risposta
    // ------------------------------------------------------------------

    /**
     * Le risposte spezzate in più parti si ricompongono.
     *
     * Vertex può spezzare una risposta lunga: prendere solo la prima parte la
     * taglierebbe a metà, e il troncamento non si distinguerebbe da un
     * modello che ha risposto corto.
     */
    public function test_le_risposte_in_piu_parti_si_ricompongono(): void
    {
        Http::fake(['*-aiplatform.googleapis.com/*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [
                    ['text' => 'Prima parte. '],
                    ['text' => 'Seconda parte.'],
                ]],
            ]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ])]);

        Cache::put('vertex-ai:access-token', 'token', 60);

        $risposta = app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova',
            prompt: 'Ciao',
            actor: $this->admin,
        ));

        $this->assertSame('Prima parte. Seconda parte.', $risposta->text);
    }

    /**
     * Il consenso del cliente vale anche qui.
     *
     * Il provider cambia, le regole del gateway no: mandare un documento
     * intero senza consenso resta vietato. La mascheratura e i controlli
     * stanno nel gateway proprio per non dipendere dal provider.
     */
    public function test_le_regole_del_gateway_valgono_anche_su_vertex(): void
    {
        $this->fakeVertex();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Senza Consenso Srl',
            'company_size' => 'micro',
        ]);

        $this->expectException(AiGatewayException::class);

        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'Prova con documento',
            prompt: 'Leggi',
            documents: [['mime_type' => 'application/pdf', 'content' => 'finto']],
            client: $client,
            actor: $this->admin,
        ));
    }

    private function fakeVertex(): void
    {
        Cache::put('vertex-ai:access-token', 'token-di-prova', 3000);

        Http::fake(['*-aiplatform.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Risposta.']]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ])]);
    }
}
