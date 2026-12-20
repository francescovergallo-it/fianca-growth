<?php

namespace Tests\Feature\Ai;

use App\Jobs\ReadBankStatement;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Ai\Providers\HubAiProvider;
use App\Services\Hub\HubAiDelegation;
use App\Services\Hub\HubClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use ZipArchive;

/**
 * L'AI di Growth dall'hub FIANCA (AVVISO_MODULI_ai.md, aggiornamento del
 * 29/11/2026): niente fornitore diretto, documenti come blocchi, delega per
 * i lavori in coda, un messaggio per ogni esito.
 */
class HubAiProviderTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Project $project;

    private User $editor;

    /** @var array{0: int, 1: array<string, mixed>} */
    private array $esegui = [200, ['esito' => 'ok', 'testo' => 'risposta dall\'hub', 'token_input' => 10, 'token_output' => 5, 'importo_scalato' => 0.01]];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fianca.hub.accesso' => true,
            'fianca.hub.url' => 'https://hub.prova',
            'fianca.hub.modulo_chiave' => 'chiave-di-prova',
            // Anche con una chiave Gemini configurata non si deve usare.
            'services.gemini.api_key' => 'chiave-che-non-va-usata',
            'fianca.ai.provider' => 'gemini_api',
        ]);

        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda AI', 'company_size' => 'micro']);
        $this->project = Project::query()->create(['tenant_id' => 'default', 'client_id' => $this->client->id, 'name' => 'Commessa AI']);
        $this->editor = User::factory()->editor()->create();
        $this->editor->assignedClients()->attach($this->client->id);
        $this->client->grantAiConsent($this->editor);
        RateLimiter::clear('ai:'.$this->editor->id);

        Http::fake(function (HttpRequest $r) {
            $percorso = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                $percorso === '/api/ai/delega' && $r->method() === 'POST' => Http::response(['delega' => 'fianca_dlg_prova', 'scade_il' => now()->addHours(4)->toIso8601String(), 'tetto_eur' => 2.0], 201),
                $percorso === '/api/ai/delega' && $r->method() === 'DELETE' => Http::response(['esito' => 'ok']),
                in_array($percorso, ['/api/ai/esegui', '/api/ai/delegato/esegui'], true) => Http::response($this->esegui[1], $this->esegui[0]),
                $percorso === '/api/ai/stato' => Http::response(['attiva' => true, 'motivo' => null, 'modello' => 'claude']),
                default => Http::response(['errore' => 'non prevista'], 404),
            };
        });
    }

    private function collegato(): void
    {
        session()->put('hub', ['access_token' => 'gettone-persona', 'refresh_token' => 'r', 'scade_at' => now()->addHour()->getTimestamp(), 'verificato_at' => now()->getTimestamp(), 'acceso_at' => now()->getTimestamp(), 'amministratore' => false]);
    }

    private function chiedi(array $documenti = [], bool $json = false): AiResponse
    {
        return app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova',
            prompt: 'Riassumi.',
            documents: $documenti,
            project: $this->project->fresh(),
            actor: $this->editor,
            expectsJson: $json,
            systemPrompt: 'Sei un analista.',
            temperature: 1.7,
            maxOutputTokens: 20000,
        ));
    }

    public function test_il_testo_passa_dall_hub_e_mai_dal_fornitore(): void
    {
        $this->collegato();

        $risposta = $this->chiedi();

        $this->assertSame('risposta dall\'hub', $risposta->text);
        $this->assertSame('hub', $risposta->provider);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/esegui')
            && $r->hasHeader('Authorization', 'Bearer gettone-persona')
            && $r->hasHeader('X-Modulo-Codice')
            && $r['messaggi'][0]['content'] === 'Riassumi.'
            && $r['sistema'] === 'Sei un analista.'
            && $r['temperatura'] === 1.0
            && $r['max_tokens'] === 8192);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'googleapis'));
    }

    public function test_i_documenti_vanno_come_blocchi_e_il_word_diventa_testo(): void
    {
        $this->collegato();
        $this->client->grantAiConsent($this->editor);

        $this->chiedi([
            ['mime_type' => 'application/pdf', 'content' => '%PDF-1.4 visura'],
            ['mime_type' => 'image/jpg', 'content' => 'jpeg-finto'],
            ['mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'content' => $this->docx('Contratto di consulenza')],
        ]);

        Http::assertSent(function (HttpRequest $r) {
            if (! str_ends_with($r->url(), '/api/ai/esegui')) {
                return false;
            }
            $blocchi = $r['messaggi'][0]['content'];

            return $blocchi[0] === ['type' => 'text', 'text' => 'Riassumi.']
                && $blocchi[1]['type'] === 'document' && $blocchi[1]['media_type'] === 'application/pdf'
                && base64_decode($blocchi[1]['data']) === '%PDF-1.4 visura'
                && $blocchi[2]['type'] === 'image' && $blocchi[2]['media_type'] === 'image/jpeg'
                && $blocchi[3]['type'] === 'text' && str_contains($blocchi[3]['text'], 'Contratto di consulenza');
        });
    }

    public function test_oltre_venti_mega_in_tutto_non_parte(): void
    {
        $this->collegato();
        $this->client->grantAiConsent($this->editor);

        try {
            $this->chiedi([
                ['mime_type' => 'application/pdf', 'content' => str_repeat('a', 11 * 1024 * 1024)],
                ['mime_type' => 'application/pdf', 'content' => str_repeat('b', 11 * 1024 * 1024)],
            ]);
            $this->fail('Doveva fermarsi prima dell\'hub');
        } catch (AiGatewayException $e) {
            $this->assertSame('hub_rejected', $e->reason());
            $this->assertStringContainsString('20 MB', $e->userMessage());
        }

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/ai/esegui'));
    }

    public function test_la_risposta_json_si_chiede_nelle_istruzioni(): void
    {
        $this->collegato();
        $this->chiedi(json: true);

        Http::assertSent(fn (HttpRequest $r) => str_contains((string) $r['sistema'], 'solo con JSON'));
    }

    public function test_senza_nessuno_dietro_non_si_chiama_l_hub(): void
    {
        try {
            $this->chiedi();
            $this->fail('Doveva rifiutare');
        } catch (AiGatewayException $e) {
            $this->assertSame('hub_no_person', $e->reason());
        }

        Http::assertNothingSent();
    }

    public function test_ogni_esito_dell_hub_ha_la_sua_frase(): void
    {
        $this->collegato();

        foreach ([
            [402, 'saldo_insufficiente', 'hub_credit_exhausted', 'ricarica'],
            [429, 'tetto_superato', 'hub_cap_reached', 'domani'],
            [403, 'non_abilitata', 'hub_not_enabled', 'cruscotto FIANCA'],
            [422, 'richiesta_rifiutata', 'hub_rejected', 'leggere'],
            [503, 'fornitore_in_errore', 'provider_error', 'Riprova'],
        ] as [$stato, $esito, $motivo, $frase]) {
            $this->esegui = [$stato, ['esito' => $esito, 'errore' => 'il PDF è protetto']];
            RateLimiter::clear('ai:'.$this->editor->id);

            try {
                $this->chiedi();
                $this->fail("Doveva rifiutare: {$esito}");
            } catch (AiGatewayException $e) {
                $this->assertSame($motivo, $e->reason(), $esito);
                $this->assertStringContainsString($frase, $e->userMessage(), $esito);
            }
        }
    }

    public function test_un_lavoro_in_coda_usa_la_delega_e_la_restituisce(): void
    {
        $this->collegato();
        $job = (new ReadBankStatement(1))->conAiDiChiLoChiede();

        $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
        $this->assertSame('fianca_dlg_prova', $job->aiDelega);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/delega') && $r->method() === 'POST'
            && $r->hasHeader('Authorization', 'Bearer gettone-persona'));

        // Il lavoro gira senza la sessione della persona.
        session()->forget('hub');

        app(HubAiDelegation::class)->perIlLavoro($job->aiDelega, fn () => $this->chiedi());

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/delegato/esegui')
            && $r->hasHeader('X-Ai-Delega', 'fianca_dlg_prova')
            && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/delega') && $r->method() === 'DELETE');
        $this->assertNull(app(HubAiDelegation::class)->corrente());
    }

    public function test_lo_stato_dice_se_l_ai_c_e_per_l_azienda(): void
    {
        $this->collegato();

        $this->assertTrue(app(HubAiProvider::class)->stato()['attiva']);
    }

    private function docx(string $testo): string
    {
        $file = tempnam(sys_get_temp_dir(), 'prova');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>'.$testo.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $binario = (string) file_get_contents($file);
        @unlink($file);

        return $binario;
    }

    public function test_ogni_chiamata_dice_per_quale_cliente_lavora_l_installazione(): void
    {
        config(['fianca.hub.cliente_id' => 3]);

        app(HubClient::class)->aiStato('gettone');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/ai/stato')
            && $r->header('X-Fianca-Cliente') === ['3']);
    }
}
